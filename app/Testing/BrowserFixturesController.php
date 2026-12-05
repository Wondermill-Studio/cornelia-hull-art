<?php

namespace App\Testing;

use App\Enums\ActivityAction;
use App\Enums\PageStatus;
use App\Models\Page;
use App\Support\ActivityRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Lets a browser test make the records it needs under names of its own, and
 * read what is stored, in the isolated browser-testing instance and nowhere
 * else (docs/browser-testing.md: "each test creates what it needs").
 *
 * The routes exist only when the application is that instance
 * (BrowserTestingServiceProvider, after BrowserTestingInstance has checked
 * that its databases and storage are its own). They carry no session, so
 * they sign no one in and change nothing about anyone's account.
 */
final class BrowserFixturesController
{
    public static function routes(): void
    {
        Route::prefix('e2e/fixtures')->group(function () {
            Route::post('pages', [self::class, 'createPage']);
            Route::get('pages/{id}', [self::class, 'showPage'])->whereNumber('id');
            Route::patch('pages/{id}', [self::class, 'changePage'])->whereNumber('id');
            Route::delete('settings', [self::class, 'resetSettings']);
            Route::post('activity', [self::class, 'addActivity']);
        });
    }

    /** What a page put on the site through a fixture says, unless told otherwise. */
    public const PUBLISHED_BODY = '<p>Words on the page.</p>';

    /**
     * A page with the given title, introduction and main text, on the site
     * if asked. A page on the site gets a main text if none is given, as it
     * could not have been put there without one.
     */
    public function createPage(Request $request): JsonResponse
    {
        $publish = $request->input('status') === PageStatus::Published->value;

        $page = Page::query()->create([
            'title' => $request->string('title', 'Browser test page')->toString(),
            'intro' => $request->input('intro'),
            'body' => $request->input('body', $publish ? self::PUBLISHED_BODY : null),
            'meta_description' => $request->input('meta_description'),
        ]);

        if ($publish) {
            $page->publish();
        }

        return $this->row($page->id, 201);
    }

    /**
     * The page's row exactly as stored, to compare before and after.
     */
    public function showPage(int $id): JsonResponse
    {
        return $this->row($id);
    }

    /**
     * Changes a page as someone else would, somewhere else.
     */
    public function changePage(Request $request, int $id): JsonResponse
    {
        $page = Page::query()->findOrFail($id);
        $page->fill($request->only(['title', 'intro', 'body', 'meta_description']))->save();

        return $this->row($id);
    }

    /**
     * Puts every site setting back to what it is before anyone has saved
     * one: the registry's default theme, the theme's own headline, no words
     * and no contact email. A test that saves settings (they are shared by
     * every test, so only one at a time; see tests/Browser/settings-lock.ts)
     * calls this when it is done.
     */
    public function resetSettings(): Response
    {
        DB::table('settings')->delete();

        return response()->noContent();
    }

    /**
     * Writes lines in the activity log as the system (no person), so a test
     * can have more than a page of them.
     */
    public function addActivity(Request $request): JsonResponse
    {
        $count = min(max($request->integer('count', 1), 1), 100);
        $summary = $request->string('summary', 'Browser test entry')->toString();

        foreach (range(1, $count) as $number) {
            ActivityRecorder::record(ActivityAction::Created, null, "{$summary} {$number}", actor: null);
        }

        return new JsonResponse(['added' => $count], 201);
    }

    private function row(int $id, int $status = 200): JsonResponse
    {
        $row = DB::table('pages')->where('id', $id)->first();

        abort_if($row === null, 404);

        return new JsonResponse((array) $row, $status);
    }
}

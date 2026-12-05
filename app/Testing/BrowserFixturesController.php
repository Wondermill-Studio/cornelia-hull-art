<?php

namespace App\Testing;

use App\Enums\PageStatus;
use App\Models\Page;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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

    private function row(int $id, int $status = 200): JsonResponse
    {
        $row = DB::table('pages')->where('id', $id)->first();

        abort_if($row === null, 404);

        return new JsonResponse((array) $row, $status);
    }
}

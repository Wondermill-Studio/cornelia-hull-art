<?php

namespace Tests\Feature\Saving;

use App\Enums\ActivityAction;
use App\Models\Page;
use App\Saving\PageForm;
use App\Saving\RecordForm;
use App\Saving\RecordSaver;
use App\Saving\ValidationLevel;
use App\Support\ActivityRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * The save contract's own guarantees, apart from any one screen: one
 * transaction or nothing, and a change to rows that belong to a record (a
 * piece's photos or prints, in work package 7) is a change of the record.
 */
class RecordSaverTest extends TestCase
{
    use RefreshDatabase;

    private function request(Page $page, string $title, ?string $saveId = null): Request
    {
        return Request::create('/irrelevant', 'PUT', [
            'save_id' => $saveId ?? (string) Str::uuid(),
            'lock_version' => $page->lock_version,
            'values' => ['title' => $title, 'intro' => ''],
        ]);
    }

    public function test_a_save_that_fails_part_way_leaves_nothing_behind(): void
    {
        $page = Page::factory()->create(['title' => 'Before']);
        $before = (array) DB::table('pages')->where('id', $page->id)->first();

        $form = new class extends RecordForm
        {
            public function fields(): array
            {
                return ['title', 'intro'];
            }

            public function rules(Model $record, ValidationLevel $level): array
            {
                return ['title' => ['nullable', 'string'], 'intro' => ['nullable', 'string']];
            }

            public function levelFor(Model $record): ValidationLevel
            {
                return ValidationLevel::Draft;
            }

            public function apply(Model $record, array $values): bool
            {
                // A row that belongs to the record, then the record, then a failure.
                ActivityRecorder::record(ActivityAction::Created, $record, 'part of the save');
                $record->setAttribute('title', $values['title']);
                $record->save();

                throw new RuntimeException('The photo list could not be written.');
            }

            public function values(Model $record): array
            {
                return ['title' => $record->getAttribute('title'), 'intro' => ''];
            }

            public function meta(Model $record): array
            {
                return ['status' => 'draft'];
            }
        };

        try {
            app(RecordSaver::class)->save($this->request($page, 'After'), $page, $form);
            $this->fail('The failure should have reached the caller.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The photo list could not be written.', $exception->getMessage());
        }

        $this->assertSame($before, (array) DB::table('pages')->where('id', $page->id)->first());
        $this->assertSame(0, DB::table('activity_log')->count());
    }

    public function test_a_change_only_to_rows_that_belong_to_the_record_takes_a_new_version(): void
    {
        $page = Page::factory()->create(['title' => 'Same']);
        $saveId = (string) Str::uuid();

        $form = new class extends RecordForm
        {
            public function fields(): array
            {
                return ['title', 'intro'];
            }

            public function rules(Model $record, ValidationLevel $level): array
            {
                return app(PageForm::class)->rules($record, $level);
            }

            public function levelFor(Model $record): ValidationLevel
            {
                return ValidationLevel::Draft;
            }

            public function apply(Model $record, array $values): bool
            {
                return true;
            }

            public function values(Model $record): array
            {
                return ['title' => $record->getAttribute('title'), 'intro' => ''];
            }

            public function meta(Model $record): array
            {
                return ['status' => 'draft'];
            }
        };

        $response = app(RecordSaver::class)->save($this->request($page, 'Same', $saveId), $page, $form);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, $response->getData(true)['record']['lock_version']);
        $this->assertSame($saveId, DB::table('pages')->where('id', $page->id)->value('last_save_id'));
    }
}

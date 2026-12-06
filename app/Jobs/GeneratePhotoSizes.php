<?php

namespace App\Jobs;

use App\Enums\SizesState;
use App\Models\Photograph;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\PhotoSizes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes one photograph's web sizes on the queue (plan section 6). A thin
 * wrapper: the work is PhotoSizes, the image work PhotoConverter; this only
 * says how often to try and what to do when it gives up.
 *
 * Tried a bounded number of times with a pause between; a file that cannot
 * be read is not tried again. When it gives up, the photograph is marked
 * failed, with the reason in her words and "Try again" in the studio; one
 * that already had sizes keeps them instead (PhotoSizes::markFailed). The
 * source is untouched either way. Two jobs for one photograph never run at
 * once; a second one asked for while the first runs is dropped, as the
 * first is already making the same sizes.
 */
final class GeneratePhotoSizes implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $photographId)
    {
        $this->tries = max(1, (int) config('photos.generation.tries', 3));
        $this->timeout = max(10, (int) config('photos.generation.timeout', 80));
        $this->onQueue((string) config('photos.generation.queue', 'default'));
    }

    /**
     * Asks for the sizes of a photograph once the current transaction has
     * committed, and shows it as "Preparing…" meanwhile, or as regenerating
     * if it has sizes already (it keeps them until the new ones are made).
     */
    public static function queueFor(Photograph $photo): void
    {
        app(PhotoSizes::class)->markPending($photo);
        self::dispatch($photo->id)->afterCommit();
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        /** @var list<int> $backoff */
        $backoff = config('photos.generation.backoff_seconds', [10, 60]);

        return $backoff;
    }

    /**
     * @return list<object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('photograph-sizes-'.$this->photographId))
            ->dontRelease()
            ->expireAfter($this->timeout + 30)];
    }

    public function handle(PhotoSizes $sizes): void
    {
        $photo = Photograph::withTrashed()->find($this->photographId);

        if ($photo === null) {
            return;
        }

        $photo->forceFill(['sizes_attempts' => $photo->sizes_attempts + 1])->saveQuietly();

        try {
            $sizes->generate($photo);
        } catch (ConversionFailed $failed) {
            if ($failed->isPermanent()) {
                $this->fail($failed);

                return;
            }

            throw $failed;
        }
    }

    public function failed(?Throwable $exception): void
    {
        $photo = Photograph::withTrashed()->find($this->photographId);

        if ($photo === null || $photo->sizes_state === SizesState::Ready) {
            return;
        }

        $reason = $exception instanceof ConversionFailed ? $exception->reason : 'other';

        // The library's own words go to the log only, never to the studio.
        Log::warning('A photograph\'s sizes could not be made.', [
            'photograph' => $photo->id,
            'reason' => $reason,
            'detail' => $exception?->getPrevious()?->getMessage() ?? $exception?->getMessage(),
        ]);

        app(PhotoSizes::class)->markFailed($photo, $reason);
    }
}

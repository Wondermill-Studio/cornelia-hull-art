<?php

namespace App\Jobs;

use App\Enums\SizesState;
use App\Models\ArtworkThumbnail;
use App\Photos\Conversion\ConversionFailed;
use App\Photos\ThumbnailSizes;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Makes one piece's authored thumbnail on the queue, as GeneratePhotoSizes
 * makes a photograph's sizes: a thin wrapper around ThumbnailSizes that
 * says how often to try and what to do when it gives up.
 *
 * Two jobs for one piece never run at once; a second asked for while the
 * first runs is dropped. If the definition changed while the first ran,
 * the first asks for another itself (ThumbnailSizes::generate()), so the
 * latest crop is always made.
 */
final class GenerateThumbnail implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $artworkId)
    {
        $this->tries = max(1, (int) config('photos.generation.tries', 3));
        $this->timeout = max(10, (int) config('photos.generation.timeout', 80));
        $this->onQueue((string) config('photos.generation.queue', 'default'));
    }

    /**
     * Asks for the thumbnail once the current transaction has committed,
     * and marks it as waiting meanwhile.
     */
    public static function queueFor(ArtworkThumbnail $thumbnail): void
    {
        app(ThumbnailSizes::class)->markPending($thumbnail);
        self::dispatch($thumbnail->artwork_id)->afterCommit();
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
        return [(new WithoutOverlapping('artwork-thumbnail-'.$this->artworkId))
            ->dontRelease()
            ->expireAfter($this->timeout + 30)];
    }

    public function handle(ThumbnailSizes $sizes): void
    {
        $thumbnail = ArtworkThumbnail::query()->where('artwork_id', $this->artworkId)->first();

        if ($thumbnail === null) {
            return;
        }

        $thumbnail->forceFill(['render_attempts' => $thumbnail->render_attempts + 1])->saveQuietly();

        try {
            $sizes->generate($thumbnail);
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
        $thumbnail = ArtworkThumbnail::query()->where('artwork_id', $this->artworkId)->first();

        if ($thumbnail === null || ($thumbnail->render_state === SizesState::Ready && $thumbnail->isCurrent())) {
            return;
        }

        $reason = $exception instanceof ConversionFailed ? $exception->reason : 'other';

        Log::warning('A piece\'s thumbnail could not be made.', [
            'artwork' => $this->artworkId,
            'reason' => $reason,
            'detail' => $exception?->getPrevious()?->getMessage() ?? $exception?->getMessage(),
        ]);

        app(ThumbnailSizes::class)->markFailed($thumbnail, $reason);
    }
}

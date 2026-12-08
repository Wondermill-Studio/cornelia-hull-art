<?php

namespace App\Notifications\Shop;

use App\Shop\Orders\OrderEmails;
use App\Shop\Requests\RequestEmails;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * How the shop's queued emails are tried, and what happens when one
 * cannot be sent after all.
 *
 * **Tried for most of a day.** A mail server that is down, or a mailbox
 * provider that refuses for an hour, is ordinary. So an email is tried
 * eight times, with waits that grow from a minute to twelve hours (about
 * twenty-three hours in all), instead of three times within seconds.
 *
 * **Said when it fails for good.** The row that says what became of the
 * email (TiedToItsRecord) was written as "sent" when the email was handed
 * to the queue. When the queue gives it up, the row becomes "failed", the
 * order's or the request's history says plainly that the email could not
 * be sent, and the log has an error. The log names the row's marker and
 * the kind of error, never the mail server's words, which may quote an
 * address.
 *
 * Nothing is sent again by itself after that: a day of failures is not
 * mended by a ninth try, and the history tells the studio what to do.
 */
trait KeepsTrying
{
    public int $tries = 8;

    public int $timeout = 60;

    /** Whose email this is: an order's or a request's. */
    public ?string $recordOf = null;

    /** The marker of the row that says what became of it. */
    public ?string $recordMarker = null;

    /**
     * Seconds to wait before each further try: one, five and fifteen
     * minutes, then one, three, six and twelve hours.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 10800, 21600, 43200];
    }

    public function follows(string $of, string $marker): void
    {
        $this->recordOf = $of;
        $this->recordMarker = $marker;
    }

    /** The queue has given this email up. */
    public function failed(?Throwable $error = null): void
    {
        if ($this->recordMarker === null) {
            Log::error('An email of the shop could not be sent, and nothing records which.', ['email' => class_basename($this), 'error' => $error !== null ? $error::class : null]);

            return;
        }

        try {
            $this->recordOf === TiedToItsRecord::REQUEST
                ? RequestEmails::couldNotBeSent($this->recordMarker)
                : OrderEmails::couldNotBeSent($this->recordMarker);
        } catch (Throwable $failure) {
            Log::error('An email of the shop could not be sent, and that could not be written to its history.', [
                'marker' => $this->recordMarker, 'error' => $failure::class,
            ]);
        }

        Log::error('An email of the shop could not be sent after trying for a day. Its history says so.', [
            'email' => class_basename($this), 'marker' => $this->recordMarker, 'error' => $error !== null ? $error::class : null,
        ]);
    }
}

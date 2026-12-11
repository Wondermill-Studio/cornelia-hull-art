<?php

namespace App\Inquiries;

use App\Models\Inquiry;
use App\Notifications\NewInquiry;
use App\Security\Allowance;
use App\Security\MailAllowance;
use App\Site\PublicCatalog;
use App\Support\SiteSettings;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Takes a message from the Contact form (D-146, D-147): checks the form's
 * stamp and the limits, stores the message, and tells the contact address
 * by email if the day's allowance has one left.
 *
 * Protection against abuse, with no outside service:
 *
 * - The hidden field and the size, form and link checks happen before this
 *   (App\Http\Controllers\Site\ContactController, SendInquiryRequest).
 * - The stamp: the form must come from a Contact page made at least
 *   min_seconds and at most stamp_hours ago (InquiryStamp).
 * - posts_per_address_per_hour posts of the form from one network address,
 *   whatever they hold, counted before anything is checked (countPost).
 * - per_address_per_hour messages from one network address, and per_day
 *   from everyone, each counted atomically before anything is stored
 *   (App\Security\Allowance). The address is only ever a keyed hash in a
 *   cache key that lapses with its hour; it is never stored with the
 *   message or logged.
 *
 * A refusal here is said in words on the form, which keeps what was typed:
 * each of these can happen to a real person. None says anything about the
 * site that is not public.
 *
 * Only a piece that is public can be attached. Any other address (a draft,
 * a hidden or trashed piece, one that never existed) is treated exactly as
 * no piece at all, so the form cannot be used to learn what exists.
 */
final class ReceiveInquiry
{
    public const HOUR = 3600;

    public const DAY = 86400;

    private const SITE_KEY = 'inquiries:site';

    private const TOO_MANY_FROM_ADDRESS = 'Several messages have been sent from your connection in the last hour, so this one was not sent. Please try again later.';

    public function __construct(
        private readonly PublicCatalog $catalog,
        private readonly SiteSettings $settings,
    ) {}

    /**
     * @param  array{name: string, email: string, message: string}  $fields  Checked and tidied already.
     * @param  string|null  $piece  The address of the piece asked about, as sent.
     *
     * @throws ValidationException When the stamp or a limit refuses it.
     */
    public function __invoke(array $fields, mixed $stamp, ?string $piece, ?string $networkAddress): Inquiry
    {
        self::admit($stamp, $networkAddress);

        $inquiry = Inquiry::query()->create([
            'name' => $fields['name'],
            'email' => $fields['email'],
            'message' => $fields['message'],
            'artwork_id' => $piece !== null ? $this->catalog->pieces()->where('artworks.slug', $piece)->value('artworks.id') : null,
        ]);

        $this->tellTheStudio($inquiry);

        return $inquiry;
    }

    /**
     * The stamp and the limits, for anything a stranger sends through a
     * form of the site: a Contact message, and a request for a piece or a
     * commission (App\Shop\Requests\ReceiveRequest), which count together
     * (plan section 12). Counts it when it passes.
     *
     * @param  string  $thing  What was being sent, for the words of a refusal: "message", "request".
     *
     * @throws ValidationException When the stamp or a limit refuses it.
     */
    public static function admit(mixed $stamp, ?string $networkAddress, string $thing = 'message'): void
    {
        match (InquiryStamp::check($stamp)) {
            InquiryStamp::UNUSABLE => throw ValidationException::withMessages([
                'started' => 'This page has been open for a long time, so your '.$thing.' was not sent. What you wrote is still here: please press “Send '.$thing.'” again.',
            ]),
            InquiryStamp::TOO_SOON => throw ValidationException::withMessages([
                'form' => 'That was very quick, so your '.$thing.' was not sent yet. Please read it through and press “Send '.$thing.'” again.',
            ]),
            default => null,
        };

        $addressKey = self::addressKey($networkAddress);

        if (Allowance::take($addressKey, self::HOUR) > self::perAddressPerHour()) {
            throw ValidationException::withMessages(['form' => self::TOO_MANY_FROM_ADDRESS]);
        }

        if (Allowance::take(self::SITE_KEY, self::DAY) > self::perDay()) {
            Allowance::giveBack($addressKey);

            throw ValidationException::withMessages([
                'form' => 'A great many messages have arrived today, so this one was not sent. Please try again tomorrow.',
            ]);
        }
    }

    /**
     * Counts one post of the form from a network address, whatever it
     * holds, before it is looked at (SendInquiryRequest). The limits above
     * count only messages that pass every check; without this one, forms
     * that are refused could be sent without end. Generous: a person
     * correcting a form never meets it.
     *
     * @throws ValidationException Past posts_per_address_per_hour.
     */
    public static function countPost(?string $networkAddress): void
    {
        if (Allowance::take(self::addressKey($networkAddress, 'posts'), self::HOUR) > self::postsPerAddressPerHour()) {
            throw ValidationException::withMessages(['form' => self::TOO_MANY_FROM_ADDRESS]);
        }
    }

    /**
     * Never fewer than the messages one address may send: raising that
     * number must not be undone by this one.
     */
    public static function postsPerAddressPerHour(): int
    {
        return max(self::perAddressPerHour(), (int) config('site.inquiries.posts_per_address_per_hour', 30));
    }

    public static function perAddressPerHour(): int
    {
        return max(0, (int) config('site.inquiries.per_address_per_hour', 5));
    }

    public static function perDay(): int
    {
        return max(0, (int) config('site.inquiries.per_day', 100));
    }

    /**
     * The limiter's key for a network address: a keyed hash, so the cache
     * never holds the address itself.
     */
    public static function addressKey(?string $networkAddress, string $counting = 'from'): string
    {
        return "inquiries:{$counting}:".hash_hmac('sha256', (string) $networkAddress, (string) config('app.key'));
    }

    /**
     * An email to the contact address, if there is one and the day's
     * allowance has one left. Without either, the message waits in the
     * studio like any other.
     */
    private function tellTheStudio(Inquiry $inquiry): void
    {
        $to = $this->settings->contactEmail();

        if ($to === null || $to === '' || ! MailAllowance::forInquiryNotice()) {
            return;
        }

        Notification::route('mail', $to)->notify(new NewInquiry($inquiry));
    }
}

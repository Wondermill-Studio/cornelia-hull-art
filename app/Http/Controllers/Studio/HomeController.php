<?php

namespace App\Http\Controllers\Studio;

use App\Enums\ListingStatus;
use App\Enums\StudioPermission;
use App\Http\Controllers\Controller;
use App\Models\Artwork;
use App\Models\Inquiry;
use App\Models\User;
use App\Support\MailReadiness;
use App\Support\SiteSettings;
use App\Support\Studio\ArtworkSummary;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Studio Home: a greeting, what needs attention and the big actions.
 */
class HomeController extends Controller
{
    /** How many drafts Home lists; the rest are counted. */
    public const DRAFTS_SHOWN = 5;

    public function __invoke(Request $request, SiteSettings $settings, MailReadiness $mail): Response
    {
        $user = $request->user();

        return Inertia::render('studio/home', [
            // Only for people who may work on artwork; null hides the section.
            'drafts' => $user instanceof User && $user->holds(StudioPermission::ManageArtwork)
                ? $this->drafts()
                : null,
            // Only for people who may read visitors' messages; null hides it.
            'messages' => $user instanceof User && $user->holds(StudioPermission::ManageInquiries)
                ? ['waiting' => Inquiry::query()->waiting()->count()]
                : null,
            // Only for people who may change Site settings, where it is
            // put right; null hides it.
            'settings' => $user instanceof User && $user->holds(StudioPermission::ManageSiteSettings)
                ? [
                    'noContactEmail' => $this->emailsHaveNowhereToGo($settings),
                    // On the live site (and staging, which runs as it):
                    // the host's mail settings are not fit to go live
                    // (site:check-mail). Elsewhere development's own mail
                    // settings are as they should be.
                    // The contact email is said above, by itself.
                    'mailNotReady' => app()->environment('production') && $mail->settingsOfTheHost() !== [],
                ]
                : null,
        ]);
    }

    /**
     * Whether the site takes orders or requests and has no contact email.
     * Nothing is refused for it (an order can still be placed and paid,
     * and its buyer is still emailed), but the studio is not emailed the
     * news, and the buyer's emails carry no address for her reply: they
     * are sent without a Reply-To, never with an empty one, so a reply
     * goes to the address the site sends from (OrderMail, RequestMail).
     * Site settings says the same beside the shop (ShopReadiness); Home
     * says it where it is seen without looking.
     */
    private function emailsHaveNowhereToGo(SiteSettings $settings): bool
    {
        return ($settings->shopEnabled() || $settings->commissionsEnabled())
            && trim((string) $settings->contactEmail()) === '';
    }

    /**
     * Draft pieces, most recently changed first.
     *
     * @return array{count: int, recent: array<int, array<string, mixed>>}
     */
    private function drafts(): array
    {
        $drafts = Artwork::query()->where('status', ListingStatus::Draft);

        return [
            'count' => (clone $drafts)->count(),
            'recent' => $drafts
                ->latest('updated_at')
                ->latest('id')
                ->limit(self::DRAFTS_SHOWN)
                ->get()
                ->map(fn (Artwork $artwork) => ArtworkSummary::from($artwork))
                ->values()
                ->all(),
        ];
    }
}

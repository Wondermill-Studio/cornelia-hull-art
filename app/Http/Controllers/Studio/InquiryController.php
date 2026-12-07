<?php

namespace App\Http\Controllers\Studio;

use App\Enums\ActivityAction;
use App\Enums\StudioPermission;
use App\Http\Controllers\Controller;
use App\Models\Inquiry;
use App\Models\User;
use App\Support\ActivityRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Messages (D-150): what visitors sent through the Contact form, newest
 * first, each marked "waiting for an answer" until someone marks it
 * answered. Marking can be taken back. Nothing here deletes a message or
 * sends an email: she answers from her own email.
 *
 * Everything in a message was typed by a stranger. It is sent to the
 * screen as plain text, and the screen shows it as text.
 */
class InquiryController extends Controller
{
    public const PER_PAGE = 25;

    /** The value of `show` that lists only messages waiting for an answer. */
    public const WAITING = 'waiting';

    /** How much of a message the list shows. */
    public const EXCERPT = 140;

    public function index(Request $request): Response
    {
        $onlyWaiting = $request->query('show') === self::WAITING;

        $inquiries = Inquiry::query()
            ->with('artwork')
            ->when($onlyWaiting, fn ($query) => $query->waiting())
            ->latest('created_at')
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('studio/inquiries/index', [
            'inquiries' => $inquiries->getCollection()->map(fn (Inquiry $inquiry): array => [
                'id' => $inquiry->id,
                'name' => $inquiry->name,
                'excerpt' => Str::limit((string) preg_replace('/\s+/u', ' ', $inquiry->message), self::EXCERPT, '…'),
                'piece' => self::pieceTitle($inquiry),
                'at' => $inquiry->created_at->toIso8601String(),
                'handled' => $inquiry->isHandled(),
            ])->values()->all(),
            'paging' => [
                'from' => $inquiries->firstItem(),
                'to' => $inquiries->lastItem(),
                'total' => $inquiries->total(),
                'page' => $inquiries->currentPage(),
                'lastPage' => $inquiries->lastPage(),
                'previousUrl' => $inquiries->previousPageUrl(),
                'nextUrl' => $inquiries->nextPageUrl(),
            ],
            'show' => $onlyWaiting ? self::WAITING : 'all',
            'waiting' => Inquiry::query()->waiting()->count(),
            // To tell "none yet" from "none waiting".
            'hasAny' => Inquiry::query()->exists(),
        ]);
    }

    public function show(Request $request, Inquiry $inquiry): Response
    {
        $piece = $inquiry->artwork;
        $user = $request->user();

        return Inertia::render('studio/inquiries/show', [
            'inquiry' => [
                'id' => $inquiry->id,
                'name' => $inquiry->name,
                'email' => $inquiry->email,
                'message' => $inquiry->message,
                'at' => $inquiry->created_at->toIso8601String(),
                'handled' => $inquiry->isHandled(),
                'handledAt' => $inquiry->handled_at?->toIso8601String(),
                'piece' => $piece !== null ? [
                    'title' => self::pieceTitle($inquiry),
                    // A piece in the trash has no editor until it is restored.
                    'url' => ! $piece->trashed() && $user instanceof User && $user->holds(StudioPermission::ManageArtwork)
                        ? route('studio.artwork.edit', $piece->id)
                        : null,
                    'trashed' => $piece->trashed(),
                ] : null,
            ],
        ]);
    }

    public function markHandled(Inquiry $inquiry): RedirectResponse
    {
        // One conditional update, so two people marking at the same moment
        // change it once and log once.
        if (Inquiry::query()->whereKey($inquiry->id)->waiting()->update(['handled_at' => now()]) === 1) {
            ActivityRecorder::record(ActivityAction::InquiryHandled, $inquiry, self::summary($inquiry));
        }

        return to_route('studio.inquiries.show', $inquiry->id);
    }

    public function markWaiting(Inquiry $inquiry): RedirectResponse
    {
        if (Inquiry::query()->whereKey($inquiry->id)->whereNotNull('handled_at')->update(['handled_at' => null]) === 1) {
            ActivityRecorder::record(ActivityAction::InquiryReopened, $inquiry, self::summary($inquiry));
        }

        return to_route('studio.inquiries.show', $inquiry->id);
    }

    /**
     * For the activity log: who the message is from, never what it says.
     */
    private static function summary(Inquiry $inquiry): string
    {
        return 'Message from '.$inquiry->name;
    }

    private static function pieceTitle(Inquiry $inquiry): ?string
    {
        $piece = $inquiry->artwork;

        if ($piece === null) {
            return null;
        }

        return trim($piece->title) !== '' ? $piece->title : 'Untitled piece';
    }
}

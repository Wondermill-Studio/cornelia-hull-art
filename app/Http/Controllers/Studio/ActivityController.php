<?php

namespace App\Http\Controllers\Studio;

use App\Enums\ActivityAction;
use App\Http\Controllers\Controller;
use App\Models\ActivityLogEntry;
use App\Models\User;
use App\Support\Studio\ActivityLinks;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Activity (work package 13): who changed what, newest first, read-only. It
 * can be narrowed to one person (or the system) and to one kind of action.
 * Nothing here can edit or delete an entry; the model refuses too.
 */
class ActivityController extends Controller
{
    public const PER_PAGE = 25;

    /** The value of the person filter that means "no person". */
    public const SYSTEM = 'system';

    public function index(Request $request): Response
    {
        $person = $this->person($request);
        $kind = $request->query('action');
        $action = ActivityAction::tryFrom(is_string($kind) ? $kind : '');

        $entries = ActivityLogEntry::query()
            ->with('user')
            ->when($person === self::SYSTEM, fn ($query) => $query->whereNull('user_id'))
            ->when(is_int($person), fn ($query) => $query->where('user_id', $person))
            ->when($action !== null, fn ($query) => $query->where('action', $action))
            ->latest('created_at')
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $links = ActivityLinks::for($entries->getCollection());

        return Inertia::render('studio/activity', [
            'entries' => $entries->getCollection()->map(fn (ActivityLogEntry $entry): array => [
                'id' => $entry->id,
                'at' => $entry->created_at->toIso8601String(),
                'actionLabel' => $entry->action->label(),
                // How the person is shown; see who().
                'who' => $this->who($entry),
                'summary' => $entry->summary,
                'url' => $links[$entry->id] ?? null,
            ])->values()->all(),
            'paging' => [
                'from' => $entries->firstItem(),
                'to' => $entries->lastItem(),
                'total' => $entries->total(),
                'page' => $entries->currentPage(),
                'lastPage' => $entries->lastPage(),
                'previousUrl' => $entries->previousPageUrl(),
                'nextUrl' => $entries->nextPageUrl(),
            ],
            'filters' => [
                'person' => $person === null ? '' : (string) $person,
                'action' => $action === null ? '' : $action->value,
            ],
            'people' => $this->people(),
            'actions' => array_map(fn (ActivityAction $action): array => [
                'value' => $action->value,
                'label' => $action->label(),
            ], ActivityAction::cases()),
            // Whether anything at all is in the log, to tell "nothing yet"
            // from "nothing matches".
            'hasAny' => ActivityLogEntry::query()->exists(),
        ]);
    }

    /**
     * @return int|'system'|null
     */
    private function person(Request $request): int|string|null
    {
        $value = $request->query('person');

        if ($value === self::SYSTEM) {
            return self::SYSTEM;
        }

        return is_string($value) && ctype_digit($value) && strlen($value) < 18 ? (int) $value : null;
    }

    /**
     * @return array{name: string, note: string|null}
     */
    private function who(ActivityLogEntry $entry): array
    {
        if ($entry->user_id === null) {
            return ['name' => 'The system', 'note' => null];
        }

        $user = $entry->user;

        if ($user === null) {
            return ['name' => 'Someone who is no longer here', 'note' => null];
        }

        return ['name' => $user->name, 'note' => $user->isDisabled() ? 'This person can no longer sign in' : null];
    }

    /**
     * Everyone who appears in the log, for the person filter, and whether the
     * system does.
     *
     * @return array{people: list<array{id: int, name: string}>, system: bool}
     */
    private function people(): array
    {
        $ids = ActivityLogEntry::query()->whereNotNull('user_id')->distinct()->pluck('user_id');

        return [
            'people' => array_values(User::query()->whereIn('id', $ids)->orderBy('name')->orderBy('id')->get(['id', 'name'])
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->all()),
            'system' => ActivityLogEntry::query()->whereNull('user_id')->exists(),
        ];
    }
}

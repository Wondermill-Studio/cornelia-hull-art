<?php

namespace App\Http\Controllers\Studio;

use App\Actions\Account\ResetTwoFactor;
use App\Actions\People\ChangeRole;
use App\Actions\People\DisablePerson;
use App\Actions\People\EnablePerson;
use App\Actions\People\SendSetUpLink;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\SetUpLink;
use App\Models\User;
use App\Support\MailNotSent;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response as Decision;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * People (work package 11; plan section 9): everyone who can sign in, and
 * everyone invited, with what the person looking may do to each.
 *
 * Every route here needs the People permission and a password or passkey
 * confirmed in the last 15 minutes (routes/studio.php; D-088). Every change
 * is decided by App\Policies\UserPolicy and made inside the people lock by
 * the domain actions in App\Actions\People, which also log it. Nobody acts on
 * themselves here (UserPolicy::managePerson). What the screen offers is
 * worked out from the same policy, so it offers nothing the server would
 * refuse; a refusal (someone else changed things meanwhile) comes back as a
 * message in words, and nothing changes.
 *
 * The screen says what was done itself (person-item.tsx), including "emailed".
 * On a test site that withholds the email (App\Security\MailOnlyTo), the
 * answer carries other words, which the screen shows instead (MailNotSent).
 *
 * "Last signed in" is not shown: nothing records it, and nothing is added
 * just to show it.
 */
class PeopleController extends Controller
{
    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $gate = Gate::forUser($actor);

        $people = User::query()->with('roles')->withExists('passkeys')->orderBy('name')->orderBy('id')->get();
        $links = SetUpLink::query()->whereIn('user_id', $people->modelKeys())->get()->keyBy('user_id');

        $invitations = Invitation::query()->pending()->with('inviter')->latest('sent_at')->latest('id')->get();

        return Inertia::render('studio/people', [
            'people' => $people->map(fn (User $person): array => $this->personRow($actor, $person, $links->get($person->id)))->values()->all(),
            'invitations' => $invitations->map(fn (Invitation $invitation): array => [
                'id' => $invitation->id,
                'name' => $invitation->name,
                'email' => $invitation->email,
                'roleLabel' => $invitation->role->label(),
                'invitedBy' => $invitation->inviter?->name,
                'sentAt' => $invitation->sent_at->toIso8601String(),
                'expiresAt' => $invitation->expires_at->toIso8601String(),
                'expired' => $invitation->isExpired(),
                'resend' => $this->decision($gate->inspect('resendInvitation', [User::class, $invitation])),
                'cancel' => $this->decision($gate->inspect('cancelInvitation', [User::class, $invitation])),
            ])->values()->all(),
            'inviteRoles' => array_values(array_map(
                fn (UserRole $role): array => ['value' => $role->value, 'label' => $role->label()],
                array_filter(UserRole::cases(), fn (UserRole $role) => $gate->allows('invite', [User::class, $role])),
            )),
            'youAreOwner' => $actor->isOwner(),
        ]);
    }

    public function changeRole(Request $request, User $person, ChangeRole $changeRole): RedirectResponse
    {
        /** @var array{role: string} $data */
        $data = $request->validate(
            ['role' => ['required', Rule::enum(UserRole::class)]],
            ['role.required' => 'Choose a role.', 'role.enum' => 'Choose a role from the list.'],
        );

        return $this->act($request, $person, fn (User $actor) => $changeRole($actor, $person, UserRole::from($data['role'])));
    }

    public function disable(Request $request, User $person, DisablePerson $disable): RedirectResponse
    {
        return $this->act($request, $person, fn (User $actor) => $disable($actor, $person));
    }

    public function enable(Request $request, User $person, EnablePerson $enable): RedirectResponse
    {
        return $this->act($request, $person, fn (User $actor) => $enable($actor, $person));
    }

    public function resetTwoFactor(Request $request, User $person, ResetTwoFactor $reset): RedirectResponse
    {
        return $this->act($request, $person, function (User $actor) use ($reset, $person): void {
            $target = $reset($actor, $person);

            MailNotSent::say($target->email, __(':name’s second step is reset.', ['name' => $target->name]));
        });
    }

    public function sendSetUpLink(Request $request, User $person, SendSetUpLink $send): RedirectResponse
    {
        return $this->act($request, $person, function (User $actor) use ($send, $person): void {
            $target = $send($actor, $person);

            MailNotSent::say($target->email, __('A new set-up link was made for :name, and any earlier link no longer works.', ['name' => $target->name]));
        });
    }

    /**
     * One People action on one person: never on oneself
     * (UserPolicy::managePerson), then the action, which checks its own
     * ability under the people lock. A refusal is answered in words.
     *
     * @param  Closure(User): mixed  $action
     */
    private function act(Request $request, User $person, Closure $action): RedirectResponse
    {
        $actor = $this->actor($request);

        try {
            Gate::forUser($actor)->authorize('managePerson', $person);
            $action($actor);
        } catch (AuthorizationException $refused) {
            throw ValidationException::withMessages(['person' => [$refused->getMessage()]]);
        }

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private function personRow(User $actor, User $person, ?SetUpLink $link): array
    {
        $gate = Gate::forUser($actor);
        $role = $person->studioRole();
        $twoFactor = $person->hasAuthenticatorApp() || (bool) $person->getAttribute('passkeys_exists');
        $manage = $gate->inspect('managePerson', $person);

        $row = [
            'id' => $person->id,
            'name' => $person->name,
            'email' => $person->email,
            'role' => $role?->value,
            'roleLabel' => $role?->label() ?? 'No role',
            'disabled' => $person->isDisabled(),
            'twoFactor' => $twoFactor,
            'setUpLink' => $twoFactor || $link === null ? null : [
                'expiresAt' => $link->expires_at->toIso8601String(),
                'expired' => $link->expires_at->isPast(),
            ],
            'isYou' => $actor->is($person),
            // Why nothing can be done to this person at all.
            'note' => $manage->allowed() ? null : $manage->message(),
            'roles' => [],
            'roleReason' => null,
            'disable' => null,
            'enable' => null,
            'resetTwoFactor' => null,
            'sendSetUpLink' => null,
        ];

        if ($manage->denied()) {
            return $row;
        }

        $refusals = [];

        foreach (UserRole::cases() as $candidate) {
            if ($candidate === $role) {
                continue;
            }

            $decision = $gate->inspect('changeRole', [$person, $candidate]);

            if ($decision->allowed()) {
                $row['roles'][] = ['value' => $candidate->value, 'label' => $candidate->label()];
            } else {
                $refusals[] = $decision->message();
            }
        }

        if ($row['roles'] === []) {
            $row['roleReason'] = $refusals[0] ?? null;
        }

        $row[$person->isDisabled() ? 'enable' : 'disable'] = $this->decision(
            $gate->inspect($person->isDisabled() ? 'enable' : 'disable', $person),
        );
        $row['resetTwoFactor'] = $this->decision($gate->inspect('resetTwoFactor', $person));
        $row['sendSetUpLink'] = $this->decision($gate->inspect('sendSetUpLink', $person));

        return $row;
    }

    /**
     * @return array{allowed: bool, reason: string|null}
     */
    private function decision(Decision $decision): array
    {
        return ['allowed' => $decision->allowed(), 'reason' => $decision->allowed() ? null : $decision->message()];
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}

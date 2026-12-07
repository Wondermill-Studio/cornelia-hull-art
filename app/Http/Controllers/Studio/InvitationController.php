<?php

namespace App\Http\Controllers\Studio;

use App\Actions\People\CancelInvitation;
use App\Actions\People\InvitePerson;
use App\Actions\People\ResendInvitation;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Invitation;
use App\Models\User;
use App\Security\SignInLimits;
use App\Support\MailNotSent;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Inviting from People: send, send again, cancel (plan section 9,
 * "Accounts"). Same route protections as the rest of People. Who may invite
 * whom is decided by UserPolicy inside the actions, under the people lock; a
 * refusal comes back as words beside the form or the row.
 *
 * The screen says "sent" itself (invite-form.tsx, invitation-item.tsx). On a
 * test site that withholds the email (App\Security\MailOnlyTo), the answer
 * carries other words, which the screen shows instead (MailNotSent).
 */
class InvitationController extends Controller
{
    public function store(Request $request, InvitePerson $invite): RedirectResponse
    {
        /** @var array{name: string, email: string, role: string} $data */
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required', 'string', 'max:255', 'email',
                // Sign-in takes only plain addresses (SignInLimits); one it
                // would refuse could never be used.
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! SignInLimits::isAcceptableAddress($value)) {
                        $fail('Check the email address: it has a character in it that cannot be used.');
                    }
                },
            ],
            'role' => ['required', Rule::enum(UserRole::class)],
        ], [
            'name.required' => 'Type the person’s name.',
            'name.max' => 'The name can be up to :max characters.',
            'email.required' => 'Type the person’s email address.',
            'email.email' => 'Check the email address: it does not look complete.',
            'email.max' => 'The email address can be up to :max characters.',
            'role.required' => 'Choose what they may do.',
            'role.enum' => 'Choose what they may do from the list.',
        ]);

        $actor = $this->actor($request);

        $invitation = $this->refusalsAsWords('role', fn () => $invite($actor, $data['name'], $data['email'], UserRole::from($data['role'])));

        MailNotSent::say($invitation->email, __('The invitation to :name is in the list of people invited.', ['name' => $invitation->name]));

        return back();
    }

    public function resend(Request $request, Invitation $invitation, ResendInvitation $resend): RedirectResponse
    {
        $actor = $this->actor($request);

        $invitation = $this->refusalsAsWords('invitation', fn () => $resend($actor, $invitation));

        MailNotSent::say($invitation->email, __('The invitation to :name has a new link, and the earlier link no longer works.', ['name' => $invitation->name]));

        return back();
    }

    public function cancel(Request $request, Invitation $invitation, CancelInvitation $cancel): RedirectResponse
    {
        $actor = $this->actor($request);

        $this->refusalsAsWords('invitation', fn () => $cancel($actor, $invitation));

        return back();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $action
     * @return T
     */
    private function refusalsAsWords(string $field, Closure $action): mixed
    {
        try {
            return $action();
        } catch (AuthorizationException $refused) {
            throw ValidationException::withMessages([$field => [$refused->getMessage()]]);
        }
    }

    private function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}

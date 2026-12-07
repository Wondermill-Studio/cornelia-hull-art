<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Account\EmailChange;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\EmailChangeRequest;
use App\Models\User;
use App\Support\MailNotSent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My account, "Change email address" (App\Actions\Account\EmailChange). The
 * screen and asking or cancelling need fresh authentication
 * (routes/studio.php); confirming is the signed link sent to the new address.
 */
class EmailController extends Controller
{
    public function show(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('studio/account/email', [
            'email' => $user->email,
            'pendingEmail' => $user->pending_email,
            'pendingSince' => $user->pending_email_requested_at?->toIso8601String(),
            'linkMinutes' => EmailChange::LINK_MINUTES,
            // On a test site that withholds the link (App\Security\MailOnlyTo).
            'linkNotSent' => $user->pending_email !== null && MailNotSent::to($user->pending_email),
        ]);
    }

    public function store(EmailChangeRequest $request, EmailChange $emailChange): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $email = (string) $request->validated('email');

        $emailChange->request($user, $email);

        if (MailNotSent::say($email, __('Your email address stays as it is.'))) {
            return to_route('account-email.show');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('We have sent a link to your new email address. Open it to finish the change.')]);

        return to_route('account-email.show');
    }

    public function destroy(Request $request, EmailChange $emailChange): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $emailChange->cancel($user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('The change is cancelled. Your email address stays as it was.')]);

        return to_route('account-email.show');
    }

    /**
     * The link from the email. Only the person who asked, signed in, can use
     * it; anyone else is refused.
     */
    public function confirm(Request $request, EmailChange $emailChange, string $id, string $hash): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless(hash_equals((string) $user->getKey(), $id), 403);

        try {
            $email = $emailChange->confirm($user, $hash);
        } catch (ValidationException $exception) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $exception->validator->errors()->first('email')]);

            return to_route('profile.edit');
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('You now sign in with :email.', ['email' => $email])]);

        return to_route('profile.edit');
    }
}

<?php

namespace App\Http\Responses;

use App\Models\User;
use App\Support\MailNotSent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Contracts\EmailVerificationNotificationSentResponse;
use Laravel\Fortify\Fortify;
use Symfony\Component\HttpFoundation\Response;

/**
 * The answer to "Send the confirmation email again", asked by a signed-in
 * person for her own address. Fortify's own answer, except on a test site
 * that withholds the email (App\Security\MailOnlyTo): then the status says
 * it was not sent, and the screens say so (profile.tsx, verify-email.tsx).
 */
final class VerificationLinkSent implements EmailVerificationNotificationSentResponse
{
    public const NOT_SENT = 'verification-link-not-sent';

    /**
     * @param  Request  $request
     */
    public function toResponse($request): Response
    {
        if ($request->wantsJson()) {
            return new JsonResponse('', 202);
        }

        $user = $request->user();

        return back()->with(
            'status',
            $user instanceof User && MailNotSent::to($user->email) ? self::NOT_SENT : Fortify::VERIFICATION_LINK_SENT,
        );
    }
}

<?php

namespace App\Http\Responses;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse;

/**
 * Where a failed "Choose a new password" form goes back to: the reset page
 * itself, rebuilt from the token and address the form sent, not "the
 * previous address".
 *
 * The reset page's address holds the reset token, so it is kept out of the
 * stored session (App\Http\Middleware\StartSession); back() would then have
 * only the browser's Referer to go on. Two kinds of failure come here:
 * - a refused reset (unknown or expired token, wrong address): Fortify asks
 *   for this response (bound in FortifyServiceProvider);
 * - a validation failure (a short or mismatched password): bootstrap/app.php
 *   points the ValidationException's redirect here.
 */
final class PasswordResetFailure implements FailedPasswordResetResponse
{
    public function __construct(private readonly string $status) {}

    public static function url(Request $request): string
    {
        $token = $request->input('token');
        $email = $request->input('email');

        if (! is_string($token) || preg_match('/\A[A-Za-z0-9]{1,128}\z/', $token) !== 1) {
            return route('password.request');
        }

        return route('password.reset', array_filter([
            'token' => $token,
            'email' => is_string($email) ? mb_substr($email, 0, 255) : null,
        ]));
    }

    /**
     * @param  Request  $request
     *
     * @throws ValidationException
     */
    public function toResponse($request): RedirectResponse
    {
        if ($request->wantsJson()) {
            throw ValidationException::withMessages(['email' => [trans($this->status)]]);
        }

        return redirect()->to(self::url($request))
            ->withInput($request->only('email'))
            ->withErrors(['email' => trans($this->status)]);
    }
}

<?php

namespace App\Actions\Fortify;

/**
 * The id of the session making the current request, if there is one: the
 * session RevokeAccess keeps when a person changes their own credentials.
 */
final class CurrentSession
{
    public static function id(): ?string
    {
        $request = request();

        return $request->hasSession() ? $request->session()->getId() : null;
    }
}

<?php

namespace Tests\Support;

use App\Http\Controllers\Auth\SetUpLinkController;
use App\Models\User;
use App\Security\SetUpLinks;

/**
 * For tests that sign in with the password to an account that has no second
 * factor: since security review finding M-5 that works only in a browser
 * that has just opened a set-up link for the account (App\Security\SetUpLinks).
 */
trait OpensSetUpLinks
{
    /**
     * Makes a set-up link for the person, as an owner's reset would email
     * it, and opens it in this test's session. Returns the link.
     */
    protected function openSetUpLinkFor(User $user): string
    {
        $link = SetUpLinks::issue($user);

        $this->get($link)
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', SetUpLinkController::OPENED);

        return $link;
    }
}

<?php

/*
 * Plain words for the password broker's answers on "Choose a new password".
 * Only the lines changed here; the framework's own file supplies the rest.
 *
 * "token" is also the answer for a turned-off account (D-087), so it says
 * only that the link no longer works.
 *
 * "user" (no account has that email address) says exactly the same as
 * "token": otherwise anyone could type an address into a reset link and
 * learn whether it has an account, which the neutral "Forgot your
 * password?" answer exists to prevent (D-100).
 */
return [

    'reset' => 'Your new password is saved. Sign in with it now.',
    'sent' => 'If that email address has a studio account, a link to choose a new password is on its way. It may take a few minutes.',
    'throttled' => 'Please wait a minute before asking again.',
    'token' => 'This link to choose a new password no longer works. Ask for a new one with “Forgot your password?” on the sign-in page.',
    'user' => 'This link to choose a new password no longer works. Ask for a new one with “Forgot your password?” on the sign-in page.',

];

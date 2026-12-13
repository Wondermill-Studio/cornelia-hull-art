<?php

/*
 * Plain words for the sign-in messages Laravel and Fortify show (the studio
 * glossary: "sign in", "email address", no "credentials"). Only the lines
 * changed here; the framework's own file supplies anything else.
 *
 * "failed" is the one answer for an unknown address, a wrong password and a
 * turned-off account alike (FortifyServiceProvider::refuseDisabledAccounts),
 * so it must say nothing about which it was.
 */
return [

    'failed' => 'The email address or password is not right. Please check them and try again.',
    'password' => 'That is not the right password. Please try again.',
    'throttle' => 'Too many tries. Please wait :seconds seconds, then try again.',

];

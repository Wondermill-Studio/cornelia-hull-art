<?php

/*
 * Plain words for the validation messages the sign-in and account screens
 * can show. Only the lines changed here; the framework's own file supplies
 * every other message, merged key by key (Illuminate\Translation\FileLoader).
 *
 * "password.*" belong to the password rule only. The "custom" lines apply to
 * these field names wherever no form gives its own words: a form's own
 * messages (the invitation form, the email change form) still win.
 */
return [

    'password' => [
        'letters' => 'Your password needs at least one letter.',
        'mixed' => 'Your password needs at least one capital letter and one small letter.',
        'numbers' => 'Your password needs at least one number.',
        'symbols' => 'Your password needs at least one sign that is not a letter or a number, such as ! ? # or %.',
        'uncompromised' => 'This password has appeared in a list of passwords stolen from other websites, so it is not safe to use. Please choose a different one.',
    ],

    'custom' => [
        'email' => [
            'required' => 'Type your email address.',
            'email' => 'That does not look like an email address. Check it and try again.',
        ],
        'password' => [
            'required' => 'Type your password.',
            'min' => 'Your password needs to be at least :min characters long.',
            'confirmed' => 'The two passwords are not the same. Please type the same password in both boxes.',
        ],
        'current_password' => [
            'required' => 'Type your current password.',
            'current_password' => 'That is not your current password. Please try again.',
        ],
    ],

];

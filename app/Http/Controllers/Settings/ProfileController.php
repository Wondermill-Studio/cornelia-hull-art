<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Name and email: the name is changed here; the email address is shown here
 * and changed on its own screen (EmailController).
 */
class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('studio/account/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's name.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->forceFill(['name' => $request->validated('name')])->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Name saved.')]);

        return to_route('profile.edit');
    }
}

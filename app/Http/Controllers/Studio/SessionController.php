<?php

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What the editor's save queue needs when a save is refused because she was
 * signed out (plan section 7, "The session expires"):
 *
 * - check(): who is signed in, in JSON. Signed out, it answers 401 like a
 *   save. Like every response it also refreshes the XSRF-TOKEN cookie, so a
 *   queue that was told its form token is stale (419) can send again.
 * - signedInAgain(): where "Sign in again" leads. It opens in a new tab;
 *   signed out, the studio sends that tab to the sign-in form first and
 *   back here afterwards. The page tells the editor's tab and closes itself.
 *   `for` names who the editor is waiting for: if someone else signed in
 *   instead, the page says so and stays open, offering to sign them out so
 *   that the right person can sign in. The editor saves nothing meanwhile
 *   (App\Saving\RecordSaver refuses a save for someone else).
 */
class SessionController extends Controller
{
    public function check(Request $request): JsonResponse
    {
        return new JsonResponse([
            'user_id' => $request->user()?->getAuthIdentifier(),
        ]);
    }

    public function signedInAgain(Request $request): Response
    {
        $for = filter_var($request->query('for'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $user = $request->user();

        return Inertia::render('auth/signed-in-again', [
            'someoneElse' => $for !== false && $user !== null && (int) $user->getAuthIdentifier() !== $for,
            'expectedUserId' => $for === false ? null : $for,
        ]);
    }
}

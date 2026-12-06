<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\RecoveryCodes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Fortify\Http\Controllers\RecoveryCodeController as FortifyRecoveryCodeController;

/**
 * GET /user/two-factor-recovery-codes: Fortify's, bound in its place, except
 * that the codes are given out once, right after they were made
 * (RecoveryCodes). Any other time the answer is a plain refusal.
 */
final class RecoveryCodeController extends FortifyRecoveryCodeController
{
    /**
     * @return mixed
     */
    public function index(Request $request)
    {
        if (! RecoveryCodes::takeShowing()) {
            return new JsonResponse([
                'message' => __('Recovery codes are shown only once, when they are made. Make new ones if you need them.'),
            ], 403);
        }

        return parent::index($request);
    }
}

<?php

namespace App\Http\Controllers\Settings;

use App\Enums\ActivityAction;
use App\Http\Controllers\Controller;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Security\TrustedDevices;
use App\Support\ActivityRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Inertia\Inertia;
use Inertia\Response;

/**
 * My account, "Trusted devices": the browsers where she is not asked for a
 * code, and revoking one or all of them. Every route needs fresh
 * authentication (routes/studio.php). Only her own devices are ever listed or
 * touched; another person's device number is answered as not found.
 */
class TrustedDeviceController extends Controller
{
    public function index(Request $request, TrustedDevices $trustedDevices): Response
    {
        /** @var User $user */
        $user = $request->user();

        $current = $trustedDevices->current($request, $user);

        $devices = $user->trustedDevices()
            ->unexpired()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (TrustedDevice $device): array => [
                'id' => $device->id,
                'label' => $device->label,
                'trustedAt' => $device->created_at->toIso8601String(),
                'lastUsedAt' => $device->last_used_at?->toIso8601String(),
                'expiresAt' => $device->expires_at->toIso8601String(),
                'isCurrent' => $current?->is($device) ?? false,
            ])
            ->values()
            ->all();

        return Inertia::render('studio/account/trusted-devices', [
            'devices' => $devices,
            'days' => TrustedDevices::DAYS,
            'hasAuthenticatorApp' => $user->hasAuthenticatorApp(),
        ]);
    }

    public function destroy(Request $request, TrustedDevices $trustedDevices, int $device): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $found = $user->trustedDevices()->whereKey($device)->firstOrFail();

        $trustedDevices->revoke($user, $found, $request);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':device will be asked for a code next time.', ['device' => $found->label])]);

        return to_route('trusted-devices.index');
    }

    public function destroyAll(Request $request, TrustedDevices $trustedDevices): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $count = $trustedDevices->revokeAll($user);

        Cookie::queue($trustedDevices->forgetCookie());

        if ($count > 0) {
            ActivityRecorder::record(
                ActivityAction::DeviceRevoked,
                $user,
                sprintf('%s: %s, no longer trusted, from My account', $user->name, $count === 1 ? 'its one trusted device' : "all {$count} trusted devices"),
                $user,
            );
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Every device will be asked for a code next time.')]);

        return to_route('trusted-devices.index');
    }
}

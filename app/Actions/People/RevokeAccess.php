<?php

namespace App\Actions\People;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Ends every way a person is currently signed in. The one place that does
 * so: disabling calls it now; work package 12 calls it on a credential change
 * (keeping the session that made the change) and adds trusted devices to it.
 *
 * - Database sessions: their rows are deleted. Sessions are stored in the
 *   database (config/session.php); with any other driver they cannot be
 *   listed, and SignOutDisabledAccounts is what ends them.
 * - "Remember me": the remember token is replaced, so an old cookie no
 *   longer matches.
 * - Trusted devices: none exist yet. Package 12 revokes them all here.
 */
final class RevokeAccess
{
    public function __invoke(User $user, ?string $exceptSessionId = null): void
    {
        $this->endSessions($user, $exceptSessionId);

        $user->setRememberToken(Str::random(60));
        $user->save();

        // Work package 12: revoke every trusted device of $user here.
    }

    private function endSessions(User $user, ?string $exceptSessionId): void
    {
        if (config('session.driver') !== 'database') {
            return;
        }

        /** @var string|null $connection */
        $connection = config('session.connection');

        DB::connection($connection)
            ->table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->getKey())
            ->when($exceptSessionId !== null, fn ($query) => $query->where('id', '!=', $exceptSessionId))
            ->delete();
    }
}

<?php

namespace Tests\Feature\Security;

use App\Actions\Account\EmailChange;
use App\Actions\Account\ResetTwoFactor;
use App\Actions\Fortify\DisableTwoFactorAuthentication;
use App\Actions\Fortify\GenerateNewRecoveryCodes;
use App\Actions\Passkeys\DeletePasskey;
use App\Actions\People\DisablePerson;
use App\Actions\People\RevokeAccess;
use App\Enums\RevocationReason;
use App\Models\User;
use App\Security\FactorEnrolment;
use App\Support\StudioRoles;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Ending someone's access while her own requests keep saving her sessions
 * (App\Support\ReadCommittedTransaction).
 *
 * The transactions that end access read first (her roles, the policy's
 * checks, whether she has a second step) and delete her sessions after. At
 * REPEATABLE READ, MariaDB 11.6 and later (innodb_snapshot_isolation) then
 * refuse the delete with error 1020 when one of her sessions was saved in
 * between, and the whole reset or turning off is undone. Whoever held her
 * session needed only to keep making requests.
 *
 * Here her request is a second database connection that saves one of her
 * sessions right after the transaction's first plain read, the moment the
 * snapshot is taken, so the order is exact without two processes. Without
 * READ COMMITTED each of these tests fails with error 1020 on MariaDB 11.6
 * or later; on older MariaDB and on MySQL the snapshot is not checked and
 * they pass either way. The transactions that make no plain read before
 * they delete, and the two console commands, are checked more simply: that
 * READ COMMITTED is set before they write.
 *
 * The transactions must be the outermost and their data committed, for the
 * other connection to see it, so these tests do not run inside the usual
 * test transaction and empty the tables they used afterwards.
 *
 * The same race with two processes and about 300 saves a second, by hand:
 * run App\Actions\Account\ResetTwoFactor (or DisablePerson) in one
 * `php artisan tinker` against cornelia_test while another updates the
 * person's session row in a loop; it fails without READ COMMITTED.
 */
class RevocationUnderConcurrentSavesTest extends TestCase
{
    use RefreshDatabase;

    private const HER_REQUESTS = 'her_requests';

    /** What these tests write, children first. */
    private const TABLES = [
        'sessions', 'passkeys', 'trusted_devices', 'set_up_links', 'activity_log', 'invitations',
        'model_has_roles', 'model_has_permissions', 'role_has_permissions', 'roles', 'permissions', 'users',
    ];

    /** @var list<string> */
    private array $emptyBefore = [];

    private bool $saved = false;

    /**
     * @return list<string>
     */
    protected function connectionsToTransact(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::TABLES as $table) {
            if (! DB::table($table)->exists()) {
                $this->emptyBefore[] = $table;
            }
        }

        $this->assertContains('users', $this->emptyBefore, 'These tests commit their data and expect to start without people.');

        config([
            'session.driver' => 'database',
            'database.connections.'.self::HER_REQUESTS => config('database.connections.'.config('database.default')),
        ]);

        Notification::fake();
    }

    protected function tearDown(): void
    {
        DB::purge(self::HER_REQUESTS);

        Schema::withoutForeignKeyConstraints(function (): void {
            foreach ($this->emptyBefore as $table) {
                DB::table($table)->delete();
            }
        });

        parent::tearDown();
    }

    public function test_an_owners_reset_ends_her_sessions_while_she_keeps_saving_one(): void
    {
        $owner = User::factory()->owner()->create();
        $her = User::factory()->editor()->create();
        $her->passkeys()->forceCreate(['name' => 'Lost laptop', 'credential_id' => 'c1', 'credential' => ['x' => 'y']]);
        $session = $this->sessionOf($her);

        $this->saveAfterTheFirstPlainRead($session);
        app(ResetTwoFactor::class)($owner, $her);

        $this->assertTrue($this->saved, 'Her session was not saved during the reset.');
        $this->assertSame(0, DB::table('sessions')->where('user_id', $her->id)->count());
        $this->assertSame(0, DB::table('passkeys')->where('user_id', $her->id)->count());
    }

    public function test_turning_her_off_ends_her_sessions_while_she_keeps_saving_one(): void
    {
        $owner = User::factory()->owner()->create();
        $her = User::factory()->editor()->create();
        $session = $this->sessionOf($her);

        $this->saveAfterTheFirstPlainRead($session);
        app(DisablePerson::class)($owner, $her);

        $this->assertTrue($this->saved, 'Her session was not saved while she was turned off.');
        $this->assertTrue($her->fresh()?->isDisabled());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $her->id)->count());
    }

    public function test_her_first_second_step_ends_her_other_sessions_while_one_of_them_is_saved(): void
    {
        $her = User::factory()->editor()->withoutTwoFactor()->create();
        $other = $this->sessionOf($her);

        $session = app('session')->driver('database');
        $session->setId($this->sessionOf($her));
        $session->start();
        request()->setLaravelSession($session);
        $this->actingAs($her);

        $this->saveAfterTheFirstPlainRead($other);
        app(FactorEnrolment::class)->add($her, fn (User $locked) => $locked->passkeys()->forceCreate([
            'name' => 'New laptop', 'credential_id' => 'c2', 'credential' => ['x' => 'y'],
        ]));

        $this->assertTrue($this->saved, 'Her other session was not saved during the enrolment.');
        $this->assertSame([$session->getId()], DB::table('sessions')->where('user_id', $her->id)->pluck('id')->all());
        $this->assertSame(1, DB::table('passkeys')->where('user_id', $her->id)->count());
    }

    public function test_turning_off_her_app_ends_her_sessions_while_she_keeps_saving_one(): void
    {
        $her = User::factory()->editor()->create();
        $her->passkeys()->forceCreate(['name' => 'Laptop', 'credential_id' => 'c3', 'credential' => ['x' => 'y']]);
        $session = $this->sessionOf($her);

        $this->saveAfterTheFirstPlainRead($session);
        app(DisableTwoFactorAuthentication::class)($her);

        $this->assertTrue($this->saved, 'Her session was not saved while the app was turned off.');
        $this->assertNull($her->fresh()?->two_factor_secret);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $her->id)->count());
    }

    public function test_removing_a_passkey_ends_her_sessions_while_she_keeps_saving_one(): void
    {
        $her = User::factory()->editor()->withoutTwoFactor()->create();
        $old = $her->passkeys()->forceCreate(['name' => 'Old laptop', 'credential_id' => 'c4', 'credential' => ['x' => 'y']]);
        $her->passkeys()->forceCreate(['name' => 'New laptop', 'credential_id' => 'c5', 'credential' => ['x' => 'y']]);
        $session = $this->sessionOf($her);

        $this->saveAfterTheFirstPlainRead($session);
        app(DeletePasskey::class)($her, $old);

        $this->assertTrue($this->saved, 'Her session was not saved while a passkey was removed.');
        $this->assertSame(['New laptop'], DB::table('passkeys')->where('user_id', $her->id)->pluck('name')->all());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $her->id)->count());
    }

    public function test_confirming_a_new_email_address_ends_her_sessions_while_she_keeps_saving_one(): void
    {
        $her = User::factory()->editor()->create();
        $her->forceFill(['pending_email' => 'new-address@example.test', 'pending_email_requested_at' => now()])->save();
        $session = $this->sessionOf($her);

        $this->saveAfterTheFirstPlainRead($session);
        app(EmailChange::class)->confirm($her, EmailChange::hash('new-address@example.test'));

        $this->assertTrue($this->saved, 'Her session was not saved while her address changed.');
        $this->assertSame('new-address@example.test', $her->fresh()?->email);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $her->id)->count());
    }

    /**
     * These make no plain read before they delete her sessions, so no
     * snapshot is taken that a save could conflict with, and the race above
     * cannot be set up for them. What is checked instead is that each runs
     * its own transaction at READ COMMITTED, so a plain read added later
     * cannot bring the failure back.
     */
    public function test_new_recovery_codes_run_at_read_committed(): void
    {
        $her = User::factory()->editor()->create();
        $this->sessionOf($her);
        $codes = $her->two_factor_recovery_codes;

        $statements = $this->statements();
        app(GenerateNewRecoveryCodes::class)($her);

        $this->assertReadCommittedBefore('update `users`', $statements());
        $this->assertNotSame($codes, $her->fresh()?->two_factor_recovery_codes);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $her->id)->count());
    }

    public function test_revoking_her_access_on_its_own_runs_at_read_committed(): void
    {
        $her = User::factory()->editor()->create();
        $this->sessionOf($her);

        $statements = $this->statements();
        app(RevokeAccess::class)($her, RevocationReason::AccountDisabled);

        $this->assertReadCommittedBefore('delete from `sessions`', $statements());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $her->id)->count());
    }

    /**
     * The two commands end no sessions, so there is no save of hers to race
     * with; they are checked the same simpler way.
     */
    public function test_a_set_up_link_from_the_command_line_is_made_at_read_committed(): void
    {
        $her = User::factory()->editor()->withoutTwoFactor()->create();

        $statements = $this->statements();
        $this->artisan('studio:set-up-link')
            ->expectsQuestion('Email address of the account', $her->email)
            ->assertSuccessful();

        $this->assertReadCommittedBefore('insert into `set_up_links`', $statements());
    }

    public function test_an_owner_from_the_command_line_is_created_at_read_committed(): void
    {
        StudioRoles::sync();

        $statements = $this->statements();
        $this->artisan('studio:create-owner')
            ->expectsQuestion('Name', 'Cornelia Example')
            ->expectsQuestion('Email address', 'owner@example.test')
            ->expectsQuestion('Password', 'a long and unusual password 7')
            ->expectsQuestion('Password again', 'a long and unusual password 7')
            ->assertSuccessful();

        $this->assertReadCommittedBefore('insert into `users`', $statements());
    }

    private function sessionOf(User $user): string
    {
        $id = Str::random(40);

        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'payload' => base64_encode(serialize([])),
            'last_activity' => time(),
        ]);

        return $id;
    }

    /**
     * Once a transaction on the default connection has made its first plain
     * (not locking) read, her request saves the session, and commits.
     */
    private function saveAfterTheFirstPlainRead(string $sessionId): void
    {
        $default = DB::connection()->getName();

        DB::listen(function (QueryExecuted $query) use ($default, $sessionId): void {
            if ($this->saved
                || $query->connectionName !== $default
                || $query->connection->transactionLevel() === 0
                || ! str_starts_with(strtolower(ltrim($query->sql)), 'select')
                || str_contains(strtolower($query->sql), 'for update')) {
                return;
            }

            $this->saved = true;

            DB::connection(self::HER_REQUESTS)->table('sessions')->where('id', $sessionId)->update([
                'payload' => base64_encode(serialize(['saved' => 'meanwhile'])),
                'last_activity' => time(),
            ]);
        });
    }

    /**
     * Collects the statements run on the default connection from now on.
     *
     * @return callable(): list<string>
     */
    private function statements(): callable
    {
        $default = DB::connection()->getName();
        $run = [];

        DB::listen(function (QueryExecuted $query) use ($default, &$run): void {
            if ($query->connectionName === $default) {
                $run[] = strtolower($query->sql);
            }
        });

        return function () use (&$run): array {
            return $run;
        };
    }

    /**
     * READ COMMITTED was set, outside any transaction, before the first
     * statement that starts with $first.
     *
     * @param  list<string>  $statements
     */
    private function assertReadCommittedBefore(string $first, array $statements): void
    {
        $set = array_search('set transaction isolation level read committed', $statements, true);
        $write = null;

        foreach ($statements as $index => $statement) {
            if (str_starts_with($statement, $first)) {
                $write = $index;

                break;
            }
        }

        $this->assertNotNull($write, "No statement starts with: {$first}");
        $this->assertNotFalse($set, 'READ COMMITTED was not set.');
        $this->assertLessThan($write, $set, "READ COMMITTED was set only after: {$first}");
    }
}

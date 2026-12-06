<?php

namespace App\Console\Commands;

use App\Concerns\PasswordValidationRules;
use App\Concerns\ProfileValidationRules;
use App\Enums\ActivityAction;
use App\Enums\UserRole;
use App\Models\User;
use App\Support\ActivityRecorder;
use App\Support\PersonName;
use App\Support\ReadCommittedTransaction;
use App\Support\StudioRoles;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Creates an owner on the server: the only way an account appears without an
 * invitation (plan section 9, "Accounts"). It asks for the password, hidden
 * and twice, and takes no password on the command line, so none ends up in
 * shell history or a process list. It will not run without a terminal.
 *
 * The new owner has no second factor yet, so the password alone does not
 * get her in (App\Security\SetUpLinks). The command ends by printing a
 * set-up link: opened in a browser, it lets that browser sign in with the
 * password once and go straight to setting up two-factor. It prints the link
 * on the terminal only, never a password. If the link expires unused,
 * studio:set-up-link prints a new one.
 */
#[Signature('studio:create-owner')]
#[Description('Create a studio owner, asking for name, email and password')]
class CreateOwner extends Command
{
    use PasswordValidationRules, ProfileValidationRules;

    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('studio:create-owner asks for the password, so it only runs interactively.');

            return self::FAILURE;
        }

        StudioRoles::sync();

        if (User::query()->enabledOwners()->exists()
            && ! $this->confirm('There is already an owner. Create another owner?', false)) {
            $this->line('Nothing created.');

            return self::FAILURE;
        }

        $input = [
            'name' => PersonName::normalize((string) $this->ask('Name')),
            'email' => Str::lower(trim((string) $this->ask('Email address'))),
            'password' => (string) $this->secret('Password'),
            'password_confirmation' => (string) $this->secret('Password again'),
        ];

        $validator = Validator::make($input, [
            ...$this->profileRules(),
            'password' => $this->passwordRules(),
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            $this->line('Nothing created.');

            return self::FAILURE;
        }

        $user = ReadCommittedTransaction::run(function () use ($input): User {
            $user = new User;
            $user->forceFill([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
                'email_verified_at' => now(),
            ])->save();

            $user->assignRole(UserRole::Owner->value);

            ActivityRecorder::record(ActivityAction::Created, $user, $user->name.' (owner), from the command line');

            return $user;
        });

        $this->info("Owner {$user->email} created.");

        IssueSetUpLink::printFor($this, $user);

        return self::SUCCESS;
    }
}

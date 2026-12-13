<?php

namespace App\Console\Commands;

use App\Enums\ActivityAction;
use App\Models\User;
use App\Security\SetUpLinks;
use App\Support\ActivityRecorder;
use App\Support\ReadCommittedTransaction;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Prints a new set-up link (App\Security\SetUpLinks) for an account that has
 * no second factor yet: the console's "Send a new set-up link", for an owner
 * made by studio:create-owner whose link expired before she used it, when
 * there is no other owner to send one from People.
 *
 * Only on a terminal, like studio:create-owner, so the link never ends up in
 * a deploy log; anyone at the server's console could change the database
 * anyway. Any earlier link stops working. Logged, without the link.
 */
#[Signature('studio:set-up-link')]
#[Description('Print a new set-up link for an account without two-factor sign-in')]
class IssueSetUpLink extends Command
{
    public function handle(): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('studio:set-up-link prints a sign-in link, so it only runs interactively.');

            return self::FAILURE;
        }

        $email = Str::lower(trim((string) $this->ask('Email address of the account')));
        $user = User::query()->where('email', $email)->first();

        if ($user === null || $user->isDisabled() || $user->hasSecondFactor()) {
            $this->error('There is no enabled account with that address that still has to set up two-factor sign-in.');

            return self::FAILURE;
        }

        self::printFor($this, $user);

        return self::SUCCESS;
    }

    /**
     * Makes a new link for the person and prints it with what to do.
     */
    public static function printFor(Command $command, User $user): void
    {
        $link = ReadCommittedTransaction::run(function () use ($user): string {
            $link = SetUpLinks::issue($user);

            ActivityRecorder::record(ActivityAction::SetUpLinkSent, $user, sprintf('%s: a set-up link was printed on the command line', $user->name), null);

            return $link;
        });

        $command->newLine();
        $command->line(sprintf(
            'To sign in for the first time, open this link in a browser within %d hours, sign in with the password, and set up two-factor sign-in. It works once:',
            SetUpLinks::HOURS,
        ));
        $command->newLine();
        $command->line($link);
        $command->newLine();
    }
}

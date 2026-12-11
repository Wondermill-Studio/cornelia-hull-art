<?php

namespace App\Console\Commands;

use App\Support\MailReadiness;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * For whoever deploys the site: is its email set up to go live? Run on the
 * host before customer emails or the shop are turned on, and after any
 * change of mail settings (docs/staging-plan.md). It judges the settings
 * as a live site's, wherever it runs, so on a development machine it
 * fails on purpose. It only reads, and sends nothing.
 *
 * Exit code 0 only when nothing is wrong (App\Support\MailReadiness).
 */
#[Signature('site:check-mail')]
#[Description('Check that the site\'s email has a real sender, is really sent, and that replies have somewhere to go (reads only; sends nothing)')]
class CheckMail extends Command
{
    public function handle(MailReadiness $readiness): int
    {
        $this->line('Environment: '.$this->laravel->environment());
        $this->line('Mailer: '.(string) config('mail.default'));
        $this->line('Sent from: '.(string) config('mail.from.address'));

        if (filled(config('site.mail.only_to'))) {
            $this->line('Mail goes only to the listed addresses (MAIL_ONLY_TO is set).');
        }

        $faults = $readiness->faults();

        foreach ($faults as $fault) {
            $this->error($fault);
        }

        if ($faults !== []) {
            return self::FAILURE;
        }

        $this->info('Nothing wrong was found.');

        return self::SUCCESS;
    }
}

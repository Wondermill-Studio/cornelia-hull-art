<?php

namespace App\Console\Commands;

use App\Support\DeploymentTarget;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Marks this site's database as belonging to its deployment target
 * (SITE_TARGET), so that site:check-target notices a target set up with
 * another one's database (D-271). Run once, when a hosted site is
 * installed.
 *
 * It only ever adds the mark. A database already marked for this target
 * is left as it is; one marked for another target is refused, and the
 * mark is never changed here: that is a deliberate decision about whose
 * data this is, taken by hand.
 */
#[Signature('site:mark-target')]
#[Description('Mark the database as this deployment target\'s (adds the mark once; never changes it)')]
class MarkTarget extends Command
{
    public function handle(Config $config): int
    {
        $target = DeploymentTarget::from($config);

        if (! DeploymentTarget::isKnown($target)) {
            $this->error('SITE_TARGET names no target: it must be "development", "staging" or "production".');

            return self::FAILURE;
        }

        try {
            DB::table('settings')->insert(['key' => DeploymentTarget::MARKER_KEY, 'value' => json_encode($target)]);
            $this->info('The database is now marked as '.$target.'\'s.');

            return self::SUCCESS;
        } catch (QueryException) {
            // The key is the table's primary key: the mark is there already.
        }

        $marked = json_decode((string) DB::table('settings')->where('key', DeploymentTarget::MARKER_KEY)->value('value'));

        if ($marked === $target) {
            $this->info('The database is already marked as '.$target.'\'s.');

            return self::SUCCESS;
        }

        $this->error('The database is marked as '.(is_string($marked) ? '"'.$marked.'"' : 'an unreadable target').'\'s, not "'.$target.'". Nothing was changed.');

        return self::FAILURE;
    }
}

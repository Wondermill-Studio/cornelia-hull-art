<?php

namespace Database\Seeders;

use App\Support\DeploymentTarget;
use App\Support\SiteSettings;
use RuntimeException;

/**
 * Puts the seed package's words (database/seeders/site-content) over what is
 * there: the home page's headline and welcome, the six pages' titles,
 * lines and main texts, and which pages are the shop's policies (the
 * owner's request, 12 December 2026; D-293). For staging and development,
 * where the words are being worked on; it refuses on production, where
 * the words are hers.
 *
 * It touches nothing else: no person, no piece, no other setting, no
 * other page. A page of the package that is in the trash stays there.
 * Run on purpose with
 * `php artisan db:seed --class=SiteContentReplaceSeeder --force`.
 */
class SiteContentReplaceSeeder extends SiteContentSeeder
{
    protected bool $replace = true;

    public function run(SiteSettings $settings): void
    {
        if (DeploymentTarget::from(config()) === DeploymentTarget::PRODUCTION) {
            throw new RuntimeException('The replacing seeder does not run on production: it would write over her words.');
        }

        parent::run($settings);
    }
}

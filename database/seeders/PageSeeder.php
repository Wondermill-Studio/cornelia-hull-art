<?php

namespace Database\Seeders;

use App\Pages\SystemPages;
use Illuminate\Database\Seeder;

/**
 * The system pages (About, Contact, and any page added in code that shows
 * her words), as drafts with no words in them: Cornelia writes them. It
 * only creates a page that has never existed, so it never touches her
 * text (App\Pages\SystemPages). Safe to repeat.
 */
class PageSeeder extends Seeder
{
    public function run(): void
    {
        SystemPages::provision();
    }
}

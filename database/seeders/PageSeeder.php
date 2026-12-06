<?php

namespace Database\Seeders;

use App\Models\Page;
use Illuminate\Database\Seeder;

/**
 * The two system pages, About and Contact, as drafts with no words in them:
 * Cornelia writes them. It only creates a page that has never existed, so it
 * never touches her text. Safe to repeat.
 */
class PageSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['about' => 'About', 'contact' => 'Contact'] as $slug => $title) {
            if (Page::withTrashed()->where('slug', $slug)->exists()) {
                continue;
            }

            (new Page)->forceFill(['title' => $title, 'slug' => $slug, 'is_system' => true])->save();
        }
    }
}

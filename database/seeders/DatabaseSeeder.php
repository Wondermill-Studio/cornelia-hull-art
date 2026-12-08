<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Everything the site needs on day one, and nothing else: no people, no
 * passwords and no sample artworks (the first owner is created by a command
 * that asks for the password). Safe to run any number of times.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RolesAndPermissionsSeeder::class,
            CategorySeeder::class,
            SubjectSeeder::class,
            PageSeeder::class,
        ]);
    }
}

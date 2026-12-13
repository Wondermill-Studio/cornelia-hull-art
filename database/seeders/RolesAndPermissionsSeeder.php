<?php

namespace Database\Seeders;

use App\Support\StudioRoles;
use Illuminate\Database\Seeder;

/**
 * The studio's three roles and seven permissions. Creates no people. Safe to
 * run on a live site at any time: php artisan db:seed --class=RolesAndPermissionsSeeder --force
 */
class RolesAndPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        StudioRoles::sync();
    }
}

<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

/**
 * The three collections. They are fixed, so running this again puts the names
 * and order back as they should be. Safe to repeat.
 */
class CategorySeeder extends Seeder
{
    public function run(): void
    {
        $categories = [
            ['slug' => 'stones', 'name' => 'Stones', 'singular' => 'Stone', 'sort_order' => 1],
            ['slug' => 'painted-objects', 'name' => 'Painted objects', 'singular' => 'Painted object', 'sort_order' => 2],
            ['slug' => 'paintings-and-drawings', 'name' => 'Paintings and drawings', 'singular' => 'Painting or drawing', 'sort_order' => 3],
        ];

        Category::unguarded(function () use ($categories): void {
            foreach ($categories as $category) {
                Category::query()->updateOrCreate(
                    ['slug' => $category['slug']],
                    ['name' => $category['name'], 'singular' => $category['singular'], 'sort_order' => $category['sort_order']],
                );
            }
        });
    }
}

<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

/**
 * The three starting collections. They are managed in Site settings
 * afterwards, so this only adds one that has never existed: it never renames,
 * reorders or brings back a collection that was removed. Safe to repeat.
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

        foreach ($categories as $category) {
            if (Category::withTrashed()->where('slug', $category['slug'])->exists()) {
                continue;
            }

            (new Category)->forceFill($category)->save();
        }
    }
}

<?php

namespace Database\Seeders;

use App\Models\Subject;
use Illuminate\Database\Seeder;

/**
 * The six starting subjects: the four the site began with, and Florals and
 * People, which the catalog uses (D-296). They are managed in Site settings afterwards, so
 * this only adds one that has never existed: it never renames, reorders or
 * brings back a subject that was moved to the trash. Safe to repeat.
 */
class SubjectSeeder extends Seeder
{
    public function run(): void
    {
        $subjects = [
            'landscapes' => ['Landscapes', 1],
            'wildlife' => ['Wildlife', 2],
            'animals-and-pets' => ['Animals and Pets', 3],
            'whimsy' => ['Whimsy', 4],
            'florals' => ['Florals', 5],
            'people' => ['People', 6],
        ];

        foreach ($subjects as $slug => [$name, $order]) {
            if (Subject::withTrashed()->where('slug', $slug)->exists()) {
                continue;
            }

            (new Subject)->forceFill(['name' => $name, 'slug' => $slug, 'sort_order' => $order])->save();
        }
    }
}

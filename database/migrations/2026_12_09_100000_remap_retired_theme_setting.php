<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, string> */
    private const REMAP = [
        'misty-lake' => 'morning-mist',
        'alpine-dusk' => 'blue-hour',
        'winter-birches' => 'birch-shore',
    ];

    public function up(): void
    {
        $this->remap(self::REMAP);
    }

    public function down(): void
    {
        $this->remap(array_flip(self::REMAP));
    }

    /**
     * @param  array<string, string>  $map
     */
    private function remap(array $map): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        $raw = DB::table('settings')->where('key', 'theme')->value('value');

        if (! is_string($raw)) {
            return;
        }

        $decoded = json_decode($raw, true);

        if (! is_string($decoded) || ! isset($map[$decoded])) {
            return;
        }

        DB::table('settings')
            ->where('key', 'theme')
            ->update(['value' => json_encode($map[$decoded], JSON_THROW_ON_ERROR)]);
    }
};

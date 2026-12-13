<?php

namespace App\Models;

use Database\Factories\SettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One row of the site settings. Use App\Support\SiteSettings, which knows the
 * valid keys, rather than this model directly.
 *
 * @property string $key
 * @property mixed $value JSON.
 */
class Setting extends Model
{
    /** @use HasFactory<SettingFactory> */
    use HasFactory;

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['key', 'value'];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return ['value' => 'json'];
    }
}

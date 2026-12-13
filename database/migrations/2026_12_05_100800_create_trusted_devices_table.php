<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Devices a person has chosen to trust for 90 days after a correct
 * two-factor code (plan section 9, "Trusted devices"; App\Security\TrustedDevices).
 *
 * Only the SHA-256 hash of the device's token is stored, never the token. A
 * revoked device is deleted; the activity log records that it was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trusted_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Lowercase hex SHA-256 of the 256-bit token: always 64 characters.
            $table->char('token_hash', 64)->unique();
            // "Chrome on Windows": read from the browser when it was trusted.
            $table->string('label', 100);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('last_used_at')->nullable();
            // Fixed when the device is trusted; never moved by use.
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trusted_devices');
    }
};

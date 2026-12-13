<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two kinds of emailed link of work package 11 (plan section 9,
 * "Accounts"). Both keep only the SHA-256 hash of a random token
 * (App\Security\LinkToken), never the token; both expire after 72 hours.
 *
 * - invitations: someone invited by name, email and role. Not an account:
 *   the user row is made only when the invitation is accepted
 *   (App\Actions\People\AcceptInvitation), so a pending invitation can never
 *   sign in or ask for a password reset. Once accepted, cancelled or sent
 *   again, the old hash is gone, so the old link matches nothing.
 * - set_up_links: lets one browser sign in with the password to an account
 *   that has no second factor yet, once (App\Security\SetUpLinks). A link
 *   that is used is deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->index();
            // App\Enums\UserRole.
            $table->string('role', 20);
            // Lowercase hex SHA-256 of the token; null once the invitation is
            // accepted or cancelled.
            $table->char('token_hash', 64)->nullable()->unique();
            // Whoever sent it last. Their rights are checked again when it is
            // accepted.
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at');
            $table->timestamp('expires_at')->index();
            $table->timestamp('accepted_at')->nullable();
            // The account it became.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('set_up_links', function (Blueprint $table) {
            $table->id();
            // One at a time per person: issuing a new link deletes the old.
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('set_up_links');
        Schema::dropIfExists('invitations');
    }
};

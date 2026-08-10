<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adaptive 2FA: a device that has already completed the OTP challenge once
 * (with "remember this device" checked) skips it on subsequent logins — see
 * TrustedDeviceService and AuthController::login(). token_hash is a plain
 * sha256 digest (not bcrypt) because it must be looked up by exact match on
 * every login; the raw token itself is never stored, only handed to the
 * client once at creation time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trusted_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('label')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trusted_devices');
    }
};

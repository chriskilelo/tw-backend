<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FR-AUTH-002 AC2: activation links last 72 hours, password reset links 60
 * minutes (FR-AUTH-011). Each password broker keeps its tokens in its own
 * table (config/auth.php, brokers `activations` and `users`), so the two
 * expiry windows never apply to each other's tokens. Same shape as
 * password_reset_tokens, which Laravel's DatabaseTokenRepository expects.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('account_activation_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('account_activation_tokens');
    }
};

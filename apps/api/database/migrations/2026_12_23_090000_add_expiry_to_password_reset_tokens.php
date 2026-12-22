<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Password links: "forgot password" lasts an hour, "set your password" for a new account a week. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->timestamp('expires_at')->nullable();
            $table->string('purpose', 16)->default('reset');
            $table->index('token');
        });
    }

    public function down(): void
    {
        Schema::table('password_reset_tokens', function (Blueprint $table) {
            $table->dropIndex(['token']);
            $table->dropColumn(['expires_at', 'purpose']);
        });
    }
};

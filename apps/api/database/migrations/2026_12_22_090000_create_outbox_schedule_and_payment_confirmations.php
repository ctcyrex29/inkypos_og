<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboard upgrades, phases 0 and 1 (docs/ROADMAP-dashboard-upgrades.md):
 * - outbox_messages: one outbox and log for every email (and later WhatsApp) the system sends;
 * - scheduled_runs: when each background task last ran (Render's free plan has no cron;
 *   an outside pinger calls /internal/run-schedule and due tasks run);
 * - payment_confirmations: a manager's decision that a pending payment (EcoCash, swipe,
 *   transfer) was received or failed. The till's sale_payments row is never changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id')->nullable(); // null for messages from Inkgenius to anyone
            $table->string('channel', 16); // email | whatsapp | in_app
            $table->string('recipient', 200);
            $table->string('template', 64);
            $table->string('subject', 200);
            $table->json('payload');
            $table->string('status', 16)->default('pending'); // pending | sent | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->index(['status', 'created_at']);
            $table->index(['tenant_id', 'created_at']);
        });

        Schema::create('scheduled_runs', function (Blueprint $table) {
            $table->string('task', 64)->primary();
            $table->timestamp('last_started_at')->nullable();
            $table->timestamp('last_finished_at')->nullable();
            $table->string('last_error', 500)->nullable();
        });

        Schema::create('payment_confirmations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('sale_payment_id');
            $table->string('outcome', 16); // confirmed | failed
            $table->string('reference', 128)->nullable(); // e.g. the EcoCash transaction id on the statement
            $table->string('note', 300)->nullable();
            $table->uuid('decided_by_user_id');
            $table->timestamp('decided_at');
            $table->timestamps();
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->unique(['tenant_id', 'sale_payment_id']);
            $table->index(['tenant_id', 'outcome']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_confirmations');
        Schema::dropIfExists('scheduled_runs');
        Schema::dropIfExists('outbox_messages');
    }
};

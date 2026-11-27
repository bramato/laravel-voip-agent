<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_notifications', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('tenant', 128);
            $table->string('recipient', 128);
            $table->string('kind', 24);
            $table->string('profile', 128);
            $table->char('request_key', 64)->unique();
            $table->char('request_hash', 64);
            $table->json('message_ids');
            $table->json('configuration');
            $table->string('status', 24);
            $table->timestamp('scheduled_at');
            $table->timestamp('expires_at');
            $table->timestamps();
            $table->index(['status', 'scheduled_at']);
            $table->index(['tenant', 'recipient', 'status']);
        });

        Schema::create('voice_calls', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('notification_id')->nullable()->constrained('voice_notifications')->nullOnDelete();
            $table->string('tenant', 128);
            $table->string('driver', 24);
            $table->string('account', 128);
            $table->string('line', 128);
            $table->string('direction', 12);
            $table->string('remote_id', 191)->nullable();
            $table->string('sip_id', 191)->nullable();
            $table->string('status', 24);
            $table->string('reason', 48)->nullable();
            $table->json('configuration');
            $table->text('caller')->nullable();
            $table->text('destination')->nullable();
            $table->timestamp('routed_at')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->boolean('routing_closed')->default(false);
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('briefing_read_at')->nullable();
            $table->timestamp('confirmation_expires_at')->nullable();
            $table->timestamp('greeting_requested_at')->nullable();
            $table->unsignedInteger('tool_failures')->default(0);
            $table->string('lease_token', 64)->nullable();
            $table->timestamps();
            $table->unique(['driver', 'account', 'remote_id'], 'voice_calls_remote_unique');
            $table->index(['driver', 'status']);
            $table->index('sip_id');
        });

        Schema::create('voice_dial_attempts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('notification_id')->constrained('voice_notifications')->cascadeOnDelete();
            $table->foreignUlid('call_id')->unique()->constrained('voice_calls')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('token', 64)->unique();
            $table->timestamp('sent_at');
            $table->timestamps();
            $table->unique(['notification_id', 'sequence']);
        });

        Schema::create('voice_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->char('dedupe_key', 64)->unique();
            $table->string('driver', 24);
            $table->string('account', 128);
            $table->string('type', 64);
            $table->text('payload');
            $table->string('outcome', 24)->default('pending');
            $table->timestamp('received_at');
            $table->timestamp('processed_at')->nullable();
            $table->index(['outcome', 'received_at']);
        });

        Schema::create('voice_messages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('call_id')->unique()->constrained('voice_calls')->cascadeOnDelete();
            $table->string('tenant', 128);
            $table->string('owner', 128)->nullable();
            $table->text('content');
            $table->boolean('urgent');
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();
            $table->index(['tenant', 'owner', 'acknowledged_at']);
        });

        Schema::create('voice_tool_runs', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('call_id')->constrained('voice_calls')->cascadeOnDelete();
            $table->char('invocation', 64);
            $table->string('tool', 64);
            $table->text('result');
            $table->timestamp('created_at');
            $table->unique(['call_id', 'invocation']);
        });

        Schema::create('voice_quota_guards', function (Blueprint $table) {
            $table->string('tenant', 128)->primary();
        });

        Schema::create('voice_quota_reservations', function (Blueprint $table) {
            $table->foreignUlid('call_id')->primary()->constrained('voice_calls')->cascadeOnDelete();
            $table->string('tenant', 128);
            $table->date('local_day');
            $table->unsignedInteger('seconds');
            $table->unsignedInteger('actual_seconds')->nullable();
            $table->char('budget_currency', 3)->nullable();
            $table->decimal('reserved_amount', 18, 8)->nullable();
            $table->timestamp('released_at')->nullable();
            $table->index(['tenant', 'local_day']);
        });

        Schema::create('voice_usage', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->char('dedupe_key', 64)->unique();
            $table->ulid('call_id');
            $table->string('tenant', 128);
            $table->string('profile', 128);
            $table->string('component', 24);
            $table->string('provider', 48);
            $table->string('account', 128);
            $table->string('source', 48);
            $table->string('remote_id', 191);
            $table->string('status', 24);
            $table->decimal('quantity', 18, 6)->nullable();
            $table->string('unit', 24);
            $table->char('vendor_currency', 3)->nullable();
            $table->decimal('vendor_cost', 18, 8)->nullable();
            $table->char('customer_currency', 3)->nullable();
            $table->decimal('customer_price', 18, 8)->nullable();
            $table->unsignedInteger('included_seconds')->default(0);
            $table->string('tariff_version', 128)->nullable();
            $table->timestamp('observed_at');
            $table->timestamps();
            $table->index(['tenant', 'observed_at']);
        });

        Schema::create('voice_usage_periods', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('tenant', 128);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->longText('snapshot');
            $table->timestamp('created_at');
            $table->unique(['tenant', 'starts_at', 'ends_at'], 'voice_usage_period_unique');
        });

        Schema::create('voice_charge_events', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('usage_id')->constrained('voice_usage')->cascadeOnDelete();
            $table->string('tenant', 128);
            $table->string('kind', 24);
            $table->char('currency', 3);
            $table->decimal('amount', 18, 8);
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('created_at');
            $table->index('dispatched_at');
        });
    }

    public function down(): void
    {
        foreach ([
            'voice_charge_events', 'voice_usage_periods', 'voice_usage', 'voice_quota_reservations',
            'voice_quota_guards', 'voice_tool_runs', 'voice_messages', 'voice_events',
            'voice_dial_attempts', 'voice_calls', 'voice_notifications',
        ] as $name) {
            Schema::dropIfExists($name);
        }
    }
};

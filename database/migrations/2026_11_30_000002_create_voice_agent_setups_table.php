<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voice_agent_setups', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->string('tenant', 128)->unique();
            $table->unsignedInteger('revision')->default(0);
            $table->string('step', 48);
            $table->string('inbound_did', 16)->nullable()->unique();
            $table->string('inbound_openai_project', 128)->nullable()->unique();
            $table->longText('data');
            $table->string('operation', 64)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->string('issue', 48)->nullable();
            $table->timestamp('published_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voice_agent_setups');
    }
};

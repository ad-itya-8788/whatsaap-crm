<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('automation_flows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users');
            $table->string('name', 120);
            $table->json('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedBigInteger('published_version_id')->nullable();
            $table->boolean('active')->default(false);
            $table->unsignedSmallInteger('priority')->default(100);
            $table->string('trigger_type', 24)->nullable();
            $table->string('trigger_value', 200)->nullable();
            $table->unsignedBigInteger('connection_id')->nullable();
            $table->softDeletes();
            $table->timestamps();
            $table->index(['owner_id', 'active', 'connection_id', 'priority'], 'automation_trigger_lookup');
        });
        Schema::create('automation_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('flow_id')->constrained('automation_flows');
            $table->foreignId('owner_id')->constrained('users');
            $table->unsignedInteger('number');
            $table->json('graph');
            $table->timestamp('created_at');
            $table->unique(['flow_id', 'number']);
        });
        Schema::create('automation_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users');
            $table->foreignId('version_id')->constrained('automation_versions');
            $table->foreignId('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->unsignedBigInteger('connection_id');
            $table->string('phone_number_id', 64);
            $table->string('status', 20);
            $table->unsignedTinyInteger('slot')->nullable();
            $table->string('node', 64)->nullable();
            $table->unsignedBigInteger('last_inbound_id')->nullable();
            $table->longText('variables')->nullable();
            $table->json('state')->nullable();
            $table->unsignedInteger('step')->default(0);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['conversation_id', 'slot']);
            $table->index(['owner_id', 'status', 'updated_at']);
            $table->index(['slot', 'expires_at']);
        });
        Schema::create('automation_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('owner_id')->constrained('users');
            $table->foreignId('session_id')->nullable()->constrained('automation_sessions')->nullOnDelete();
            $table->string('event', 24);
            $table->string('node', 64)->nullable();
            $table->string('reason', 160)->nullable();
            $table->unsignedBigInteger('inbound_id')->nullable();
            $table->unsignedBigInteger('outbound_id')->nullable();
            $table->timestamp('created_at');
            $table->unique(['owner_id', 'inbound_id']);
            $table->index(['owner_id', 'created_at', 'id'], 'automation_event_owner_time');
            $table->index(['session_id', 'id']);
            $table->index(['owner_id', 'event']);
        });

        \App\Services\PermissionCatalog::syncDefinitions();
    }

    public function down(): void
    {
        Schema::dropIfExists('automation_events');
        Schema::dropIfExists('automation_sessions');
        Schema::dropIfExists('automation_versions');
        Schema::dropIfExists('automation_flows');
        \Illuminate\Support\Facades\DB::table('permission_definitions')->where('module_key', 'automations')->update(['is_active' => false]);
        \Illuminate\Support\Facades\Cache::forget('permission_definitions.active.v2');
    }
};

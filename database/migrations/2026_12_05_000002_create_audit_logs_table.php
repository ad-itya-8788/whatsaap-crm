<?php

// Ye file platform audit logs banati hai. Super Admin cross-organization access aur sensitive actions
// record hote hain. Passwords, access tokens ya koi secret yahan store nahi kiya jata.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('audit_logs')) {
            return;
        }

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('action', 100);
            $table->string('target_type', 60)->nullable();
            $table->unsignedBigInteger('target_id')->nullable();
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
            $table->index(['action', 'created_at'], 'audit_logs_action_created_index');
            $table->index(['organization_id', 'created_at'], 'audit_logs_organization_created_index');
            $table->index(['actor_user_id', 'created_at'], 'audit_logs_actor_created_index');
            $table->index(['target_type', 'target_id'], 'audit_logs_target_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
    }
};

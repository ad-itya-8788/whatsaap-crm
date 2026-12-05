<?php

// Ye file platform organizations registry banati hai. Har organization maujooda owner user se 1:1 mapped hai.
// Existing CRM tables already owner_id se scoped hain, isliye unme koi ownership column add nahi kiya jata.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organizations')) {
            Schema::create('organizations', function (Blueprint $table) {
                $table->id();
                $table->foreignId('owner_user_id')->unique('organizations_owner_user_unique');
                $table->string('name');
                $table->string('status', 20)->default('active');
                $table->timestamp('suspended_at')->nullable();
                $table->text('suspended_reason')->nullable();
                $table->unsignedBigInteger('message_quota')->nullable();
                $table->timestamps();
                $table->index('status', 'organizations_status_index');
                $table->index('created_at', 'organizations_created_at_index');
                $table->foreign('owner_user_id')->references('id')->on('users')->cascadeOnDelete();
            });
        }

        $this->backfillFromOwners();
    }

    public function down(): void
    {
        Schema::dropIfExists('organizations');
    }

    private function backfillFromOwners(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasTable('roles')) {
            return;
        }

        $ownerRoleId = DB::table('roles')->where('slug', 'owner')->value('id');
        if (! $ownerRoleId) {
            return;
        }

        DB::table('users')
            ->select(['id', 'name', 'email'])
            ->where('role_id', $ownerRoleId)
            ->orderBy('id')
            ->chunkById(200, function ($users): void {
                $now = now();
                $rows = [];
                foreach ($users as $user) {
                    $rows[] = [
                        'owner_user_id' => $user->id,
                        'name' => trim((string) ($user->name ?: $user->email ?: 'Organization '.$user->id)),
                        'status' => 'active',
                        'message_quota' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($rows !== []) {
                    DB::table('organizations')->insertOrIgnore($rows);
                }
            });
    }
};

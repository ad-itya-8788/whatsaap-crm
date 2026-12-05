<?php

// Ye workspace members ki list, members add ya update karna aur ownership transfer handle karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Role;
use App\Support\AccountContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    private const OWNED_TABLES = [
        'whatsapp_configs', 'contacts', 'tags', 'contact_notes', 'message_templates',
        'conversations', 'messages', 'pending_message_statuses', 'message_reactions',
        'conversation_notes', 'quick_replies', 'broadcasts', 'broadcast_recipients',
        'ai_configs', 'ai_knowledge_documents', 'ai_knowledge_chunks', 'ai_usage_logs',
        'notifications', 'api_keys', 'webhook_endpoints', 'enquiry_template_mappings',
        'enquiry_api_logs', 'account_invitations', 'crm_settings',
    ];

    public function index(Request $request): JsonResponse
    {
        try {
            $ownerId = AccountContext::currentOwnerId();
            abort_unless($ownerId, 403);

            $perPage = min(max($request->integer('per_page', 25), 1), 100);
            $query = $this->accountUsers($ownerId)->with('assignedRole:id,name,slug');

            if ($search = $request->string('search')->toString()) {
                $query->where(function ($q) use ($search) {
                    try {
                        $q->where('name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                    } catch (\Throwable $unexpectedError) {
                        \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
                        throw $unexpectedError;
                    }
                });
            }

            if ($roleId = $request->integer('role_id')) {
                $query->where('role_id', $roleId);
            }

            $summary = [
                'total' => $this->accountUsers($ownerId)->count(),
                'active' => $this->accountUsers($ownerId)->where('is_active', true)->count(),
                'owners' => $this->accountUsers($ownerId)->whereHas('assignedRole', fn ($q) => $q->where('slug', 'owner'))->count(),
                'agents' => $this->accountUsers($ownerId)->whereHas('assignedRole', fn ($q) => $q->where('slug', 'agent'))->count(),
            ];

            $payload = $query->orderBy('id')->paginate($perPage)->toArray();
            $payload['summary'] = $summary;

            return response()->json($payload);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $ownerId = AccountContext::currentOwnerId();
            abort_unless($ownerId, 403);

            $data = $request->validate([
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', 'unique:users,email'],
                'password' => ['required', 'confirmed', PasswordRule::defaults()],
                'role_id' => ['required', 'integer'],
            ]);

            $role = Role::query()->visibleTo($ownerId)
                ->whereKey($data['role_id'])
                ->where('slug', '!=', 'owner')
                ->first();
            if (! $role) {
                throw ValidationException::withMessages(['role_id' => 'Select a role from this account.']);
            }

            $user = User::create([
                'owner_id' => $ownerId,
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'role_id' => $role->id,
                'is_active' => true,
            ]);

            return response()->json($user, 201);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function update(Request $request, User $user): JsonResponse
    {
        try {
            $ownerId = AccountContext::currentOwnerId();
            abort_unless($ownerId, 403);

            $data = $request->validate([
                'name' => ['sometimes', 'required', 'string', 'max:255'],
                'email' => ['sometimes', 'required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
                'role_id' => ['sometimes', 'required', 'integer'],
                'password' => ['sometimes', 'required', 'confirmed', PasswordRule::defaults()],
                'is_active' => ['sometimes', 'boolean'],
            ]);

            $actorId = $request->user()->id;
            $memberId = $user->id;

            return DB::transaction(function () use ($actorId, $memberId, $data, $ownerId) {
                $members = $this->lockMembers($actorId, $memberId, $ownerId);
                $actor = $members->get($actorId);
                $member = $members->get($memberId);
                abort_unless($actor?->is_active && $actor->isOwner(), 403);
                abort_unless($member, 404);

                $nextRole = (int) ($data['role_id'] ?? $member->role_id);
                $role = Role::query()->visibleTo($ownerId)->whereKey($nextRole)->first();
                abort_unless($role, 422, 'Select a role from this account.');
                $ownerRole = (int) Role::where('slug', 'owner')->value('id');
                $deactivating = array_key_exists('is_active', $data) && ! $data['is_active'];
                if ($actorId === $memberId && ($nextRole !== (int) $member->role_id || $deactivating)) {
                    abort(403, 'You cannot change your own role or deactivate your account.');
                }
                if ($actorId !== $memberId && $member->isOwner()) {
                    abort(403, 'The owner can only be changed through ownership transfer.');
                }
                if ((int) $member->role_id !== $nextRole && ($member->isOwner() || $nextRole === $ownerRole)) {
                    abort(403, 'Use ownership transfer to change the owner.');
                }

                $member->fill($data);
                $member->owner_id = $actorId === $memberId ? null : $ownerId;
                if ($deactivating || $member->isDirty('password')) {
                    $member->setRememberToken(Str::random(60));
                    if (config('session.driver') === 'database') {
                        DB::connection(config('session.connection'))->table(config('session.table'))
                            ->where('user_id', $memberId)->delete();
                    }
                    $member->tokens()->delete();
                }
                $member->save();

                return response()->json($member);
            }, 3);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    public function transferOwnership(Request $request, User $user): JsonResponse
    {
        try {
            $ownerId = AccountContext::currentOwnerId();
            abort_unless($ownerId, 403);

            $actorId = $request->user()->id;
            $memberId = $user->id;

            return DB::transaction(function () use ($actorId, $memberId, $ownerId) {
                $members = $this->lockMembers($actorId, $memberId, $ownerId);
                $actor = $members->get($actorId);
                $member = $members->get($memberId);
                abort_unless($actor?->is_active && $actor->isOwner(), 403);
                abort_unless($member, 404);
                abort_if(! $member->is_active || $member->isOwner(), 422, 'Select an active member who is not already an owner.');

                $ownerRoleId = (int) $actor->role_id;
                $agentRoleId = (int) Role::where('slug', 'agent')->value('id');

                foreach (self::OWNED_TABLES as $table) {
                    DB::table($table)->where('owner_id', $ownerId)->update(['owner_id' => $memberId]);
                }
                DB::table('roles')->where('owner_id', $ownerId)->update(['owner_id' => $memberId]);
                DB::table('users')->where('owner_id', $ownerId)->update(['owner_id' => $memberId]);

                // Keep the platform organization registry aligned with ownership changes.
                if (\Illuminate\Support\Facades\Schema::hasTable('organizations')) {
                    $organization = \App\Models\Organization::query()->where('owner_user_id', $ownerId)->first();
                    if ($organization) {
                        $organization->forceFill(['owner_user_id' => $memberId])->save();
                    } else {
                        \App\Models\Organization::create([
                            'owner_user_id' => $memberId,
                            'name' => $member->name,
                            'status' => \App\Models\Organization::STATUS_ACTIVE,
                        ]);
                    }
                }

                $actor->forceFill(['role_id' => $agentRoleId, 'owner_id' => $memberId])->save();
                $member->forceFill(['role_id' => $ownerRoleId, 'owner_id' => null])->save();

                return response()->json(['user' => $member]);
            }, 3);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function accountUsers(int $ownerId): Builder
    {
        try {
            return User::query()->inWorkspace($ownerId);
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function lockMembers(int $actorId, int $memberId, int $ownerId)
    {
        try {
            return $this->accountUsers($ownerId)
                ->whereKey([$actorId, $memberId])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');
        } catch (\Throwable $unexpectedError) {
            \App\Support\BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}

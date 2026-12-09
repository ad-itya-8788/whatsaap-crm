<?php

// Ye Team page ke users, roles aur workspace ownership manage karta hai.

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Mail\TeamMemberWelcomeMail;
use App\Models\User;
use App\Models\Role;
use App\Support\AccountContext;
use App\Support\BackendExceptionLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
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

    // Workspace ke team members fetch karta hai.
    public function index(Request $request): JsonResponse
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId, 403);
        $actor = $request->user();
        abort_unless($actor?->isOwner(), 403);

        $perPage = min(max($request->integer('per_page', 25), 1), 100);
        $query = $this->accountUsers($ownerId)->with('assignedRole:id,name,slug');

        if ($search = $request->string('search')->toString()) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($roleId = $request->integer('role_id')) {
            $query->where('role_id', $roleId);
        }

        $summary = [
            'total' => $this->accountUsers($ownerId)->count(),
            'active' => $this->accountUsers($ownerId)->where('is_active', true)->count(),
            'owners' => $this->accountUsers($ownerId)->whereHas('assignedRole', fn ($q) => $q->where('slug', 'owner'))->count(),
            'agents' => $this->accountUsers($ownerId)->whereHas('assignedRole', fn ($q) => $q->whereNotIn('slug', ['owner', 'super_admin']))->count(),
        ];

        $payload = $query->orderBy('id')->paginate($perPage)->toArray();
        $payload['summary'] = $summary;

        return response()->json($payload);
    }

    // Current workspace mein naya team member banata hai.
    public function store(Request $request): JsonResponse
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId, 403);
        abort_unless($request->user()?->isOwner(), 403);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', PasswordRule::defaults()],
            'role_id' => ['required', 'integer'],
        ]);

        $role = $this->assignableRoleQuery($ownerId)->whereKey($data['role_id'])->first();
        if (! $role) {
            throw ValidationException::withMessages(['role_id' => 'Select a valid role for this workspace.']);
        }

        $user = User::create([
            'owner_id' => $ownerId,
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => Hash::make($data['password']),
            'role_id' => $role->id,
            'is_active' => true,
        ]);

        $emailSent = false;
        if (! in_array(config('mail.default'), ['log', 'array'], true)) {
            try {
                $token = Password::broker()->createToken($user);
                $base = rtrim((string) config('app.url'), '/');
                if (app()->isLocal() && in_array($request->getHost(), ['localhost', '127.0.0.1', '::1'], true)) {
                    $base = $request->root();
                }
                $setupUrl = $base.route('password.reset', ['token' => $token, 'email' => $user->email], absolute: false);
                $emailSent = Mail::to($user->email)->sendNow(new TeamMemberWelcomeMail($user->name, $setupUrl)) !== null;
            } catch (\Throwable $error) {
                BackendExceptionLog::write($error, __METHOD__);
            }
        }

        return response()->json($user->toArray() + ['welcome_email_sent' => $emailSent], 201)
            ->header('Cache-Control', 'private, no-store');
    }

    // Selected member ki details aur role update karta hai.
    public function update(Request $request, User $user): JsonResponse
    {
        $ownerId = AccountContext::currentOwnerId();
        abort_unless($ownerId, 403);
        abort_unless($request->user()?->isOwner(), 403);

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

            $nextRoleId = (int) ($data['role_id'] ?? $member->role_id);
            $role = Role::query()->whereNull('owner_id')->whereKey($nextRoleId)->first();
            abort_unless($role, 422, 'Select a valid role.');
            abort_if($role->slug === 'super_admin', 422, 'Super Admin role cannot be assigned here.');
            if ($role->slug !== 'owner') {
                $assignable = $this->assignableRoleQuery($ownerId)->whereKey($nextRoleId)->exists();
                abort_unless($assignable, 422, 'Select a valid role for this workspace.');
            }

            $ownerRoleId = (int) Role::whereNull('owner_id')->where('slug', 'owner')->value('id');
            $deactivating = array_key_exists('is_active', $data) && ! $data['is_active'];
            if ($actorId === $memberId && ($nextRoleId !== (int) $member->role_id || $deactivating)) {
                abort(403, 'You cannot change your own role or deactivate your account.');
            }
            if ($actorId !== $memberId && $member->isOwner()) {
                abort(403, 'The owner can only be changed through ownership transfer.');
            }
            if ((int) $member->role_id !== $nextRoleId && ($member->isOwner() || $nextRoleId === $ownerRoleId)) {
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
    }

    // Workspace ownership selected member ko transfer karta hai.
    public function transferOwnership(Request $request, User $user): JsonResponse
    {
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
            $agentRoleId = (int) Role::query()->whereNull('owner_id')->where('slug', 'agent')->value('id');

            foreach (self::OWNED_TABLES as $table) {
                DB::table($table)->where('owner_id', $ownerId)->update(['owner_id' => $memberId]);
            }
            DB::table('roles')->where('owner_id', $ownerId)->update(['owner_id' => $memberId]);
            DB::table('users')->where('owner_id', $ownerId)->update(['owner_id' => $memberId]);

            if (\Illuminate\Support\Facades\Schema::hasTable('organizations')) {
                $organization = \App\Models\Organization::query()->where('owner_user_id', $ownerId)->first();
                if ($organization) {
                    $organization->forceFill(['owner_user_id' => $memberId])->save();
                }
            }

            $actor->forceFill(['role_id' => $agentRoleId, 'owner_id' => $memberId])->save();
            $member->forceFill(['role_id' => $ownerRoleId, 'owner_id' => null])->save();

            return response()->json(['user' => $member]);
        }, 3);
    }

    // Current workspace ke users ki query banata hai.
    private function accountUsers(int $ownerId): Builder
    {
        return User::query()->inWorkspace($ownerId);
    }

    // Assign kiye ja sakne wale roles ki query banata hai.
    private function assignableRoleQuery(int $ownerId)
    {
        return Role::query()->visibleTo($ownerId)
            ->whereNotIn('slug', ['owner', 'super_admin']);
    }

    // Member update ke dauran workspace users ki rows lock karta hai.
    private function lockMembers(int $actorId, int $memberId, int $ownerId)
    {
        return $this->accountUsers($ownerId)
            ->whereKey([$actorId, $memberId])
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }
}

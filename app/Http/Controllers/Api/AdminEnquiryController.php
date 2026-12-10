<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\TestEnquiry;
use App\Services\AdminEnquiryForm;
use App\Support\AccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminEnquiryController extends Controller
{
    private const STATUS = 'COALESCE(enquiry_log.status, test_enquiries.status)';
    private const STATUSES = ['queued', 'processing', 'sending', 'pending', 'accepted', 'sent', 'delivered', 'read', 'failed', 'cancelled'];

    public function __construct(private AdminEnquiryForm $forms) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:120'], 'type' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(self::STATUSES)], 'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $owner = AccountContext::currentOwnerId();
        $settings = $this->forms->settings($owner);
        $query = TestEnquiry::query()->leftJoin('enquiry_api_logs as enquiry_log', function ($join): void {
            $join->on('enquiry_log.api_key_id', '=', 'test_enquiries.api_key_id')
                ->on('enquiry_log.owner_id', '=', 'test_enquiries.owner_id')
                ->on('enquiry_log.enquiry_id', '=', 'test_enquiries.enquiry_id')
                ->where('enquiry_log.source', 'enquiry');
        });
        $counts = (clone $query)->toBase()->selectRaw(self::STATUS.' as state, count(*) as total')
            ->groupByRaw(self::STATUS)->pluck('total', 'state');
        if (filled($input['q'] ?? null)) {
            $search = '%'.strtr(trim($input['q']), ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(fn ($inner) => $inner->whereRaw("test_enquiries.name LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("test_enquiries.phone LIKE ? ESCAPE '!'", [$search])
                ->orWhereRaw("test_enquiries.enquiry_id LIKE ? ESCAPE '!'", [$search]));
        }
        if (filled($input['type'] ?? null)) {
            $query->where('test_enquiries.enquiry_type', $input['type']);
        }
        if (filled($input['status'] ?? null)) {
            $query->whereRaw(self::STATUS.' = ?', [$input['status']]);
        }

        $records = $query->select([
            'test_enquiries.id', 'test_enquiries.enquiry_id', 'test_enquiries.name', 'test_enquiries.phone',
            'test_enquiries.enquiry_type', 'test_enquiries.template_name', 'test_enquiries.template_language',
            'test_enquiries.created_at',
        ])->selectRaw(self::STATUS.' as status, COALESCE(enquiry_log.error_reason, test_enquiries.error_message) as error_message')
            ->orderByDesc('test_enquiries.id')->paginate(25);

        return response()->json([
            'form' => $this->formData($owner, $settings),
            'applications' => ApiKey::query()->orderBy('name')->get(['id', 'name', 'scopes', 'is_active', 'revoked_at', 'expires_at'])
                ->filter(fn (ApiKey $key) => $this->forms->usableKey($key))->map->only(['id', 'name'])->values(),
            'types' => TestEnquiry::query()->distinct()->orderBy('enquiry_type')->pluck('enquiry_type'),
            'totals' => [
                'total' => (int) $counts->sum(),
                'successful' => (int) ($counts['sent'] ?? 0) + (int) ($counts['delivered'] ?? 0) + (int) ($counts['read'] ?? 0),
                'failed' => (int) ($counts['failed'] ?? 0),
            ],
            'records' => $records,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $input = $request->validate([
            'enabled' => ['required', 'boolean'],
            'api_key_id' => ['nullable', 'integer', 'min:1', 'required_if:enabled,true'],
        ]);
        $owner = AccountContext::currentOwnerId();
        $enabled = $request->boolean('enabled');
        $keyId = isset($input['api_key_id']) ? (int) $input['api_key_id'] : null;
        if ($enabled || $keyId !== null) {
            if (! $this->forms->usableKey(ApiKey::find($keyId))) {
                throw ValidationException::withMessages(['api_key_id' => ['Select an active enquiry-enabled API application in this workspace.']]);
            }
            if ($enabled && $this->forms->mappings($owner, $keyId)->isEmpty()) {
                throw ValidationException::withMessages(['api_key_id' => ['Configure an approved, ready enquiry mapping before enabling the form.']]);
            }
        }
        $settings = $this->forms->save($owner, $enabled, $keyId);

        return response()->json(['form' => $this->formData($owner, $settings)]);
    }

    private function formData(int $owner, array $settings): array
    {
        return [
            'enabled' => (bool) ($settings['enabled'] ?? false),
            'api_key_id' => $settings['key'] ?? null,
            'url' => isset($settings['t']) ? route('admin-enquiry.public', ['owner' => $owner, 'token' => $settings['t']]) : null,
        ];
    }
}

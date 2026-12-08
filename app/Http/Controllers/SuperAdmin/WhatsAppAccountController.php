<?php

// Ye Super Admin ko organization ke WhatsApp accounts aur diagnostics manage karne deta hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Api\WhatsappController;
use App\Http\Requests\SuperAdmin\SaveOrganizationWhatsAppRequest;
use App\Models\Organization;
use App\Models\WhatsappConfig;
use App\Services\SuperAdmin\OrganizationService;
use App\Services\SuperAdmin\WhatsAppDiagnostics;
use App\Services\MetaCloudApiService;
use App\Support\BackendExceptionLog;
use App\Support\AccountContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class WhatsAppAccountController extends Controller
{
    private const CONNECTED_STATUSES = ['connected', 'active', 'verified', 'ok'];

    // WhatsApp diagnostics ke dependencies leta hai.
    public function __construct(private readonly OrganizationService $organizations)
    {
    }

    // Platform ke WhatsApp accounts ki list dikhata hai.
    public function accounts(Request $request): Response
    {
        return $this->render($request, 'SuperAdmin/WhatsApp/Accounts');
    }

    // Selected organization ki WhatsApp configuration dikhata hai.
    public function workspace(Request $request, Organization $organization, WhatsAppDiagnostics $diagnostics): Response
    {
        $tab = $request->string('tab')->toString();
        $tab = in_array($tab, ['webhook', 'diagnostics'], true) ? $tab : 'configuration';

        return $this->render($request, 'SuperAdmin/WhatsApp/Accounts', $organization)
            ->with('tab', $tab)
            ->with('diagnostics', $diagnostics->snapshot($organization, $diagnostics->configuration($organization)));
    }

    // Meta se selected organization ki account details refresh karta hai.
    public function refreshWorkspace(Request $request, Organization $organization, WhatsAppDiagnostics $diagnostics): JsonResponse
    {
        $config = $diagnostics->configuration($organization);
        abort_unless($config, 409, 'Configure WhatsApp first.');
        $result = $diagnostics->refresh($config, $request->boolean('subscription'));

        return response()->json(['verification' => $result])->header('Cache-Control', 'no-store');
    }

    // Selected organization ki WhatsApp configuration save karta hai.
    public function saveWorkspace(SaveOrganizationWhatsAppRequest $request, Organization $organization, WhatsappController $controller): JsonResponse
    {
        abort_unless($organization->status === Organization::STATUS_ACTIVE, 409, 'Activate the organization before saving a connection.');
        $result = AccountContext::runFor((int) $organization->owner_user_id, fn () => $controller->saveConfig($request));
        $status = $result->getStatusCode();
        $connected = $status < 300 && ($result->getData()->status ?? null) === 'connected';

        return response()->json(['message' => $connected
            ? 'WhatsApp connection saved.'
            : 'WhatsApp could not be connected. Check the account IDs, access token and permissions.'], $connected ? 200 : ($status >= 400 ? $status : 422));
    }

    // Selected organization ka WhatsApp connection disconnect karta hai.
    public function disconnectWorkspace(Organization $organization, WhatsappController $controller): JsonResponse
    {
        $result = AccountContext::runFor((int) $organization->owner_user_id, fn () => $controller->disconnect());
        $success = $result->isSuccessful();

        return response()->json(['message' => $success
            ? 'WhatsApp disconnected and the local configuration was removed.'
            : 'WhatsApp could not be disconnected. Try again.'], $result->getStatusCode());
    }

    // Selected connection ko Meta par verify karta hai.
    public function verify(Organization $organization, int $record, MetaCloudApiService $meta): RedirectResponse
    {
        $config = WhatsappConfig::query()->forOwner($organization->owner_user_id)->findOrFail($record);

        if ($meta->verifyPhoneNumber($config) || $meta->verifyWabaPhoneNumber($config)) {
            return back()->withErrors(['verification' => 'Meta could not verify this phone number and business account. Check the workspace credentials and permissions.']);
        }

        return back()->with('success', 'Meta verified the saved phone number and business account.');
    }

    // WhatsApp settings page ke liye props taiyar karta hai.
    private function render(Request $request, string $page, ?Organization $organization = null): Response
    {
        try {
            $filters = [
                'status' => $request->string('status')->toString(),
                'organization_id' => $organization?->id ?? ($request->integer('organization_id') ?: null),
                'per_page' => min(max($request->integer('per_page', 20), 10), 50),
            ];

            return Inertia::render($page, [
                'organizationContext' => $organization ? $this->organizations->context($organization) : null,
                'workspaceAccount' => $organization ? DB::table('whatsapp_configs')
                    ->where('owner_id', $organization->owner_user_id)->orderByDesc('id')
                    ->first(['id', 'waba_id', 'phone_number_id']) : null,
                'filters' => $filters,
                'listing' => Inertia::defer(fn () => $this->listing($filters)),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    // WhatsApp accounts ki filtered list fetch karta hai.
    private function listing(array $filters): array
    {
        if (! $filters['organization_id']) {
            $this->organizations->syncRegistry();
        }

        $query = DB::table('whatsapp_configs as wc')
            ->join('organizations as o', 'o.owner_user_id', '=', 'wc.owner_id')
            ->leftJoin('users as u', 'u.id', '=', 'wc.owner_id')
            ->select([
                'wc.id',
                'wc.owner_id',
                'wc.phone_number_id',
                'wc.waba_id',
                'wc.status',
                'wc.connected_at',
                'wc.registered_at',
                'wc.subscribed_apps_at',
                DB::raw('CASE WHEN wc.last_registration_error IS NULL THEN 0 ELSE 1 END AS has_error'),
                'wc.mirror_inbound_media',
                'wc.created_at',
                'wc.updated_at',
                'o.id as organization_id',
                'o.name as organization_name',
                'o.status as organization_status',
                'u.name as owner_name',
                'u.email as owner_email',
            ]);

        if ($filters['status'] !== '') {
            $query->where('wc.status', $filters['status']);
        }

        if ($filters['organization_id']) {
            $query->where('o.id', $filters['organization_id']);
        }

        $accounts = $query->orderByDesc('wc.id')->paginate($filters['per_page'])->withQueryString();
        $accounts->getCollection()->each(function ($account): void {
            $status = strtolower((string) $account->status);
            $account->is_connected = in_array($status, self::CONNECTED_STATUSES, true);
            $account->has_error = (bool) $account->has_error;
        });

        $owners = Organization::query()->select('owner_user_id')->when($filters['organization_id'], fn ($query, $id) => $query->whereKey($id));
        $totals = DB::table('whatsapp_configs')->whereIn('owner_id', clone $owners)
            ->selectRaw(
                'COUNT(*) AS total,
                 SUM(CASE WHEN LOWER(status) IN (?, ?, ?, ?) THEN 1 ELSE 0 END) AS connected,
                 SUM(CASE WHEN last_registration_error IS NOT NULL THEN 1 ELSE 0 END) AS errors',
                self::CONNECTED_STATUSES,
            )
            ->first();

        return [
            'accounts' => $accounts,
            'totals' => [
                'total' => (int) ($totals->total ?? 0),
                'connected' => (int) ($totals->connected ?? 0),
                'errors' => (int) ($totals->errors ?? 0),
            ],
            'statuses' => DB::table('whatsapp_configs')->whereIn('owner_id', clone $owners)
                ->select('status')
                ->whereNotNull('status')
                ->distinct()
                ->orderBy('status')
                ->pluck('status')
                ->all(),
            'organizations' => Organization::query()->whereKey($filters['organization_id'])->get(['id', 'name']),
        ];
    }
}

<?php

// Ye Super Admin WhatsApp accounts/numbers ka read-only controller hai.
// Access token aur verify token kabhi select ya expose nahi kiye jate.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Services\SuperAdmin\OrganizationService;
use App\Support\BackendExceptionLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class WhatsAppAccountController extends Controller
{
    private const CONNECTED_STATUSES = ['connected', 'active', 'verified', 'ok'];

    public function __construct(private readonly OrganizationService $organizations)
    {
    }

    public function accounts(Request $request): Response
    {
        return $this->render($request, 'SuperAdmin/WhatsApp/Accounts');
    }

    public function numbers(Request $request): Response
    {
        return $this->render($request, 'SuperAdmin/WhatsApp/Numbers');
    }

    private function render(Request $request, string $page): Response
    {
        try {
            $filters = [
                'search' => $request->string('search')->toString(),
                'status' => $request->string('status')->toString(),
                'organization_id' => $request->integer('organization_id') ?: null,
                'per_page' => min(max($request->integer('per_page', 20), 10), 50),
            ];

            return Inertia::render($page, [
                'filters' => $filters,
                'listing' => Inertia::defer(fn () => $this->listing($filters)),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }

    private function listing(array $filters): array
    {
        $this->organizations->syncRegistry();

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

        if ($filters['search'] !== '') {
            $search = $filters['search'];
            $query->where(function ($inner) use ($search): void {
                $inner->where('wc.phone_number_id', 'like', "%{$search}%")
                    ->orWhere('wc.waba_id', 'like', "%{$search}%")
                    ->orWhere('o.name', 'like', "%{$search}%")
                    ->orWhere('u.name', 'like', "%{$search}%")
                    ->orWhere('u.email', 'like', "%{$search}%");
            });
        }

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

        $totals = DB::table('whatsapp_configs')->whereIn('owner_id', Organization::query()->select('owner_user_id'))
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
            'statuses' => DB::table('whatsapp_configs')->whereIn('owner_id', Organization::query()->select('owner_user_id'))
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

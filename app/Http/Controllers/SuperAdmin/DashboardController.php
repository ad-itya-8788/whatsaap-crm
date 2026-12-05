<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Services\SuperAdmin\DashboardService;
use App\Support\BackendExceptionLog;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(private readonly DashboardService $dashboard)
    {
    }

    public function index(): Response
    {
        // Render shell immediately; data loads async.
        return Inertia::render('SuperAdmin/Dashboard', [
            'widgets' => Inertia::defer(fn () => $this->dashboard->widgets(), 'widgets'),
        ]);
    }

    public function data(): JsonResponse
    {
        try {
            return response()->json([
                'dashboard' => $this->dashboard->overview(),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}

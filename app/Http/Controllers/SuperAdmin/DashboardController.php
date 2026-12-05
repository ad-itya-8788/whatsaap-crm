<?php

// Ye Super Admin platform dashboard ka read-only controller hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Services\SuperAdmin\DashboardService;
use App\Support\BackendExceptionLog;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(private readonly DashboardService $dashboard)
    {
    }

    public function index(): Response
    {
        try {
            return Inertia::render('SuperAdmin/Dashboard', [
                'dashboard' => $this->dashboard->overview(),
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}

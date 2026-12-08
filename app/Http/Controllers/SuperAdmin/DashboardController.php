<?php

// Ye Super Admin Dashboard ko platform metrics aur message activity deta hai.

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Services\SuperAdmin\DashboardService;
use App\Support\BackendExceptionLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    // Platform dashboard service leta hai.
    public function __construct(private readonly DashboardService $dashboard)
    {
    }

    // Super Admin dashboard page dikhata hai.
    public function index(): Response
    {
        // Render shell immediately; data loads async.
        return Inertia::render('SuperAdmin/Dashboard');
    }

    // Selected date range ke platform metrics fetch karta hai.
    public function data(Request $request): JsonResponse
    {
        try {
            $dashboard = array_merge(
                $this->dashboard->overview(),
                $this->dashboard->widgets(in_array($request->integer('days'), [7, 14, 30], true) ? $request->integer('days') : 30),
            );

            return response()->json([
                'dashboard' => $dashboard,
            ]);
        } catch (\Throwable $unexpectedError) {
            BackendExceptionLog::write($unexpectedError, __METHOD__);
            throw $unexpectedError;
        }
    }
}

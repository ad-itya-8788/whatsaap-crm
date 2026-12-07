<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

class SystemHealthController extends Controller
{
    public function index()
    {
        $queue = config('queue.default');
        $database = true;
        $pending = $failed = null;
        try {
            DB::select('select 1');
            if ($queue === 'database' && Schema::hasTable('jobs')) {
                $pending = DB::table('jobs')->count();
            }
            if (Schema::hasTable('failed_jobs')) {
                $failed = DB::table('failed_jobs')->count();
            }
        } catch (\Throwable $error) {
            report($error);
            $database = false;
        }

        return Inertia::render('SuperAdmin/SystemHealth', [
            'database' => $database,
            'queue' => $queue,
            'pending' => $pending,
            'failed' => $failed,
            'checkedAt' => now()->toIso8601String(),
        ]);
    }
}

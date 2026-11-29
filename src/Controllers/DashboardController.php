<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Auth\Auth;
use App\Http\Request;
use App\Services\DashboardService;

final class DashboardController
{
    public function index(Request $request): void
    {
        try {
            $data = (new DashboardService())->data();
        } catch (\Throwable) {
            $data = [
                'clients' => 0,
                'new_clients' => 0,
                'today' => 0,
                'waiting' => 0,
                'confirmed' => 0,
                'done' => 0,
                'cancelled' => 0,
                'finance' => ['sold' => 0, 'received' => 0, 'pending' => 0, 'cash_result' => 0, 'expenses' => 0],
                'upcoming' => [],
                'alerts' => [],
                'origins' => [],
                'experiences' => [],
                'vehicles' => [],
                'sales' => [],
                'activities' => [],
            ];
        }
        view('dashboard/index', ['title' => 'Painel', 'data' => $data, 'showFinance' => Auth::can('finance.view')]);
    }
}

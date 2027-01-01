<?php

namespace App\Modules\Pekan\Http\Controllers;

use App\Core\Applications\AppRegistry;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceBudget;
use App\Modules\Pekan\Models\FinanceSavings;
use App\Modules\Pekan\Models\FinanceTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController
{
    public function index(Request $request): Response
    {
        $tenant = TenantContext::get();
        $user = $request->user();

        $today = now();
        $startOfMonth = $today->copy()->startOfMonth()->toDateString();
        $endOfMonth = $today->copy()->endOfMonth()->toDateString();

        $range = $request->only(['start_date', 'end_date']);
        $rangeError = null;
        if ($range && Validator::make($range, [
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
        ])->fails()) {
            $rangeError = 'Isi kedua tanggal. Tanggal akhir tidak boleh sebelum tanggal awal.';
        }
        $start = $rangeError ? $startOfMonth : ($range['start_date'] ?? $startOfMonth);
        $end = $rangeError ? $endOfMonth : ($range['end_date'] ?? $endOfMonth);

        $cashFlow = static fn (string $from, string $to) => FinanceTransaction::query()
            ->whereIn('type', ['income', 'expense'])
            ->whereBetween('transaction_date', [$from, $to])
            ->groupBy('type')
            ->selectRaw('type, SUM(amount_minor) as total')
            ->pluck('total', 'type');

        $monthTotals = $cashFlow($startOfMonth, $endOfMonth);
        $rangeTotals = $start === $startOfMonth && $end === $endOfMonth ? $monthTotals : $cashFlow($start, $end);

        $perDay = FinanceTransaction::query()
            ->whereIn('type', ['income', 'expense'])
            ->whereBetween('transaction_date', [$start, $end])
            ->groupBy('transaction_date', 'type')
            ->selectRaw('transaction_date, type, SUM(amount_minor) as total')
            ->get()
            ->groupBy(fn ($row) => $row->transaction_date->toDateString());
        $daily = [];
        $lastDay = \Illuminate\Support\Carbon::parse($end);
        for ($day = \Illuminate\Support\Carbon::parse($start); $day->lte($lastDay); $day->addDay()) {
            $date = $day->toDateString();
            $totals = $perDay->get($date, collect())->pluck('total', 'type');
            $daily[] = [
                'date' => $date,
                'income_minor' => (int) ($totals['income'] ?? 0),
                'expense_minor' => (int) ($totals['expense'] ?? 0),
            ];
        }

        $savingsMinor = (int) FinanceSavings::where('status', 'active')->sum('current_amount_minor');

        $recentTransactions = FinanceTransaction::with(['category'])
            ->orderByDesc('transaction_date')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(10)
            ->get()
            ->map(function ($tx) {
                return [
                    'id' => $tx->id,
                    'category_name' => $tx->category?->name ?? 'Umum',
                    'type' => $tx->type,
                    'amount_minor' => $tx->amount_minor,
                    'currency' => $tx->currency ?? 'IDR',
                    'transaction_date' => $tx->transaction_date ? $tx->transaction_date->toDateString() : now()->toDateString(),
                    'description' => $tx->description ?? '-',
                    'created_at' => $tx->created_at ? $tx->created_at->toIso8601String() : now()->toIso8601String(),
                ];
            });

        $activeBudgets = FinanceBudget::with('category')
            ->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('start_date')->orWhere('start_date', '<=', $today->toDateString()))
            ->where(fn ($q) => $q->whereNull('end_date')->orWhere('end_date', '>=', $today->toDateString()))
            ->get();
        foreach ($activeBudgets as $budget) {
            $budget->recalculateSpentAmount();
        }

        $activeSavings = FinanceSavings::where('status', 'active')->get();

        $tenants = $user ? $user->getActiveTenants() : [];

        return Inertia::render('Pekan/Dashboard', [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
                'has_mfa' => (bool) $user->mfaMethods()->where('is_verified', true)->exists(),
            ] : null,
            'tenant' => $tenant,
            'tenants' => $tenants,
            'apps' => AppRegistry::all(),
            'summary' => [
                'incomeMinor' => (int) ($monthTotals['income'] ?? 0),
                'expenseMinor' => (int) ($monthTotals['expense'] ?? 0),
                'budgetSpentMinor' => $activeBudgets->sum('spent_amount_minor'),
                'savingsMinor' => $savingsMinor,
            ],
            'cashFlow' => [
                'startDate' => $start,
                'endDate' => $end,
                'incomeMinor' => (int) ($rangeTotals['income'] ?? 0),
                'expenseMinor' => (int) ($rangeTotals['expense'] ?? 0),
                'daily' => $daily,
                'error' => $rangeError,
            ],
            'recentTransactions' => $recentTransactions,
            'activeBudgets' => $activeBudgets,
            'activeSavings' => $activeSavings,
        ]);
    }
}

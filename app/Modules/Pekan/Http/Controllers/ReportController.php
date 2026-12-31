<?php

namespace App\Modules\Pekan\Http\Controllers;

use App\Core\Applications\AppRegistry;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceCategory;
use App\Modules\Pekan\Models\FinanceTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController
{
    private const PERIODS = [
        'month' => 'Bulan Berjalan',
        'last_month' => 'Bulan Lalu',
        'quarter' => 'Kuartal Berjalan',
        'year' => 'Tahun Kalender',
    ];

    public function index(Request $request): Response
    {
        $tenant = TenantContext::get();
        $user = $request->user();
        $period = $this->resolvePeriod($request->query('period'));
        [$from, $to] = $this->range($period);

        $incomeMinor = (int) FinanceTransaction::where('type', 'income')
            ->whereBetween('transaction_date', [$from, $to])
            ->sum('amount_minor');

        $expenseMinor = (int) FinanceTransaction::where('type', 'expense')
            ->whereBetween('transaction_date', [$from, $to])
            ->sum('amount_minor');

        $byCategory = FinanceTransaction::where('type', 'expense')
            ->whereBetween('transaction_date', [$from, $to])
            ->selectRaw('category_id, SUM(amount_minor) as total_minor')
            ->groupBy('category_id')
            ->orderByDesc('total_minor')
            ->get();

        $names = FinanceCategory::pluck('name', 'id');

        $breakdown = $byCategory->map(fn ($row) => [
            'category' => $row->category_id ? ($names[$row->category_id] ?? 'Tanpa Kategori') : 'Tanpa Kategori',
            'total_minor' => (int) $row->total_minor,
            'percentage' => $expenseMinor > 0 ? round((int) $row->total_minor / $expenseMinor * 100, 1) : 0,
        ])->values();

        return Inertia::render('Pekan/Reports/Index', [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
            ] : null,
            'tenant' => $tenant,
            'tenants' => $user ? $user->getActiveTenants() : [],
            'apps' => AppRegistry::all(),
            'report' => [
                'period' => $period,
                'period_label' => self::PERIODS[$period],
                'from' => $from,
                'to' => $to,
                'income_minor' => $incomeMinor,
                'expense_minor' => $expenseMinor,
                'net_minor' => $incomeMinor - $expenseMinor,
                'savings_ratio' => $incomeMinor > 0 ? round(($incomeMinor - $expenseMinor) / $incomeMinor * 100, 1) : 0,
                'breakdown' => $breakdown,
            ],
            'periods' => self::PERIODS,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $period = $this->resolvePeriod($request->query('period'));
        [$from, $to] = $this->range($period);
        $names = FinanceCategory::pluck('name', 'id');

        $transactions = FinanceTransaction::with('category')
            ->whereBetween('transaction_date', [$from, $to])
            ->orderBy('transaction_date')
            ->get();

        return response()->streamDownload(function () use ($transactions, $names) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Tanggal', 'Jenis', 'Kategori', 'Keterangan', 'Merchant', 'Nominal (IDR)']);
            foreach ($transactions as $trx) {
                fputcsv($out, [
                    $trx->transaction_date,
                    $trx->type === 'income' ? 'Pemasukan' : 'Pengeluaran',
                    $trx->category_id ? ($names[$trx->category_id] ?? '-') : '-',
                    $trx->description,
                    $trx->merchant_name,
                    number_format($trx->amount_minor / 100, 2, ',', ''),
                ]);
            }
            fclose($out);
        }, 'laporan-pekan-' . $from . '-sd-' . $to . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function resolvePeriod(mixed $value): string
    {
        return is_string($value) && isset(self::PERIODS[$value]) ? $value : 'month';
    }

    /** @return array{0: string, 1: string} */
    private function range(string $period): array
    {
        $now = Carbon::now();

        [$start, $end] = match ($period) {
            'last_month' => [$now->copy()->subMonthNoOverflow()->startOfMonth(), $now->copy()->subMonthNoOverflow()->endOfMonth()],
            'quarter' => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter()],
            'year' => [$now->copy()->startOfYear(), $now->copy()->endOfYear()],
            default => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth()],
        };

        return [$start->toDateString(), $end->toDateString()];
    }
}

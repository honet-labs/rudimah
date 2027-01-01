<?php

namespace Tests\Feature;

use App\Core\Identity\Models\User;
use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\Models\TenantMembership;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceAccount;
use App\Modules\Pekan\Models\FinanceBudget;
use App\Modules\Pekan\Models\FinanceCategory;
use App\Modules\Pekan\Models\FinanceTransaction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReportPeriodTest extends TestCase
{
    private Tenant $tenant;
    private FinanceAccount $account;

    public function createApplication()
    {
        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:' . base64_encode(str_repeat('r', 32)),
            'app.env' => 'testing', 'session.driver' => 'array', 'cache.default' => 'array',
            'database.default' => 'platform',
            'database.connections.platform' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'database.connections.pekan' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
        ]);
        DB::purge('platform');
        DB::purge('pekan');
        // Explicitly disposable in-memory databases only; never invoke production migration commands.
        foreach (glob(database_path('migrations/*.php')) as $file) (require $file)->up();
        $user = User::create(['id' => (string) Str::uuid(), 'full_name' => 'Pengguna Uji',
            'email' => 'report@example.test', 'password' => 'test-password', 'is_active' => true]);
        $this->tenant = Tenant::create(['id' => (string) Str::uuid(), 'name' => 'Ruang Uji', 'code' => 'uji', 'slug' => 'uji', 'status' => 'active']);
        TenantMembership::create(['id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'user_id' => $user->id, 'status' => 'active', 'role' => 'owner']);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-11-15 12:00:00'));
        $this->actingAs($user);
        TenantContext::set($this->tenant);

        $this->account = FinanceAccount::create([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id, 'name' => 'Kas',
            'account_type' => 'cash', 'currency' => 'IDR',
        ]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        TenantContext::clear();
        parent::tearDown();
    }

    public function test_period_filter_only_counts_transactions_inside_the_range(): void
    {
        $food = FinanceCategory::create([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id,
            'name' => 'Konsumsi Harian', 'category_type' => 'expense', 'is_active' => true,
        ]);
        $this->transaction('expense', 30000, now()->startOfMonth()->toDateString(), $food->id);
        $this->transaction('income', 100000, now()->startOfMonth()->toDateString());
        // Outside current month but inside current year:
        $this->transaction('expense', 999000, now()->startOfYear()->toDateString());

        $month = $this->reportProps('month');
        $this->assertSame(30000, $month['expense_minor']);
        $this->assertSame(100000, $month['income_minor']);
        $this->assertSame(70000, $month['net_minor']);
        $this->assertSame(70.0, (float) $month['savings_ratio']);
        $this->assertSame('Konsumsi Harian', $month['breakdown'][0]['category']);
        $this->assertSame(100.0, (float) $month['breakdown'][0]['percentage']);

        $year = $this->reportProps('year');
        $this->assertSame(1029000, $year['expense_minor']);
    }

    public function test_unknown_period_falls_back_to_current_month(): void
    {
        $this->assertSame('month', $this->reportProps('../../etc/passwd')['period']);
    }

    public function test_csv_export_contains_only_the_selected_period(): void
    {
        $this->transaction('expense', 30000, now()->startOfMonth()->toDateString());
        $this->transaction('expense', 999000, now()->startOfYear()->toDateString());

        $response = $this->get('/t/uji/apps/pekan/reports/export?period=month');
        $response->assertOk();

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Tanggal,Jenis,Kategori', $csv);
        $this->assertStringContainsString('Pengeluaran', $csv);
        $this->assertStringContainsString('300,00', $csv);
        $this->assertStringNotContainsString('9990,00', $csv);
    }

    public function test_dashboard_range_and_current_budget_usage_are_independent(): void
    {
        $this->transaction('income', 100000, '2026-10-01');
        $this->transaction('expense', 30000, '2026-10-31');
        $this->transaction('expense', 45000, '2026-11-03');
        for ($day = 4; $day <= 13; $day++) {
            $this->transaction('income', 1000, sprintf('2026-11-%02d', $day));
        }

        foreach ([
            ['active', '2026-10-01', '2026-11-15'], // Still active on its end date.
            ['active', '2026-10-01', '2026-10-31'],
            ['active', '2026-11-16', null],
            ['archived', '2026-11-01', null],
        ] as [$status, $start, $end]) {
            FinanceBudget::create([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id,
                'name' => 'Pos', 'amount_limit_minor' => 200000, 'spent_amount_minor' => 999999,
                'status' => $status, 'start_date' => $start, 'end_date' => $end,
            ]);
        }

        $url = '/t/uji/apps/pekan/dashboard';
        $response = $this->get("{$url}?start_date=2026-10-01&end_date=2026-10-31")->assertOk();
        $props = $response->viewData('page')['props'];
        $this->assertSame(100000, $props['cashFlow']['incomeMinor']);
        $this->assertSame(30000, $props['cashFlow']['expenseMinor']);
        $daily = $props['cashFlow']['daily'];
        $this->assertCount(31, $daily);
        $this->assertSame(['date' => '2026-10-01', 'income_minor' => 100000, 'expense_minor' => 0], $daily[0]);
        $this->assertSame(['date' => '2026-10-31', 'income_minor' => 0, 'expense_minor' => 30000], $daily[30]);
        $this->assertSame(45000, $props['summary']['expenseMinor']);
        $this->assertCount(1, $props['activeBudgets']);
        $this->assertSame(75000, $props['summary']['budgetSpentMinor']);
        $this->assertCount(10, $props['recentTransactions']);
        $this->assertSame('2026-11-13', $props['recentTransactions'][0]['transaction_date']);
        $this->assertSame('2026-11-04', $props['recentTransactions'][9]['transaction_date']);

        $invalid = $this->get("{$url}?start_date=2026-11-30&end_date=2026-11-01")->assertOk();
        $flow = $invalid->viewData('page')['props']['cashFlow'];
        $this->assertNotNull($flow['error']);
        $this->assertSame('2026-11-01', $flow['startDate']);
    }

    private function reportProps(string $period): array
    {
        $response = $this->get("/t/uji/apps/pekan/reports?period={$period}");
        $response->assertOk();

        return $response->viewData('page')['props']['report'];
    }

    private function transaction(string $type, int $amountMinor, string $date, ?string $categoryId = null): FinanceTransaction
    {
        return FinanceTransaction::create([
            'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id,
            'account_id' => $this->account->id, 'category_id' => $categoryId,
            'type' => $type, 'amount_minor' => $amountMinor, 'currency' => 'IDR',
            'transaction_date' => $date, 'input_date' => $date,
        ]);
    }
}

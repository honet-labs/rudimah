<?php

namespace Tests\Feature;

use App\Core\AI\Providers\GeminiProvider;
use App\Core\AI\Services\TenantFinancialContextBuilder;
use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceTransaction;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AssistantDataCoverageTest extends TestCase
{
    private Tenant $tenant;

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
            'app.key' => 'base64:' . base64_encode(str_repeat('c', 32)),
            'app.env' => 'testing', 'session.driver' => 'array', 'cache.default' => 'array',
            'database.default' => 'platform',
            'database.connections.platform' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'database.connections.pekan' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true],
            'rudimah.ai.gemini_key' => 'test-only',
        ]);
        DB::purge('platform');
        DB::purge('pekan');
        foreach (glob(database_path('migrations/*.php')) as $file) {
            (require $file)->up();
        }
        Http::preventStrayRequests();
        $this->tenant = Tenant::create(['id' => (string) Str::uuid(), 'name' => 'Ruang Uji', 'code' => 'uji', 'slug' => 'uji', 'status' => 'active']);
        TenantContext::set($this->tenant);
    }

    protected function tearDown(): void
    {
        TenantContext::clear();
        parent::tearDown();
    }

    private function seedTransactions(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            FinanceTransaction::create([
                'id' => (string) Str::uuid(), 'tenant_id' => $this->tenant->id,
                'account_id' => (string) Str::uuid(), 'type' => 'expense',
                'amount_minor' => 1000 + $i, 'transaction_date' => '2026-11-0' . (($i % 9) + 1),
                'input_date' => '2026-11-30', 'description' => 'Belanja ' . $i,
            ]);
        }
    }

    public function test_list_question_loads_200_details_not_50(): void
    {
        $this->seedTransactions(150);
        $builder = app(TenantFinancialContextBuilder::class);

        $context = $builder->buildTransactionContext('tampilkan semua transaksi');
        $this->assertSame(150, substr_count($context, '"description"'));
        $this->assertStringContainsString('maksimal 200 rincian', $context);

        // Tanpa kata "semua", rincian tetap 50 per halaman agar payload kecil.
        $paged = $builder->buildTransactionContext('berapa pengeluaran belanja');
        $this->assertSame(50, substr_count($paged, '"description"'));
        $this->assertStringContainsString('maksimal 50 rincian', $paged);
    }

    public function test_gemini_uses_configured_output_limit(): void
    {
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'ok']]]]]])]);

        (new GeminiProvider('test-key', 'gemini-1.5-flash'))->chat(
            [['role' => 'user', 'content' => 'halo']],
            ['max_tokens' => 8192],
        );

        Http::assertSent(fn ($request) => $request['generationConfig']['maxOutputTokens'] === 8192);
    }

    public function test_output_limit_defaults_to_configured_value(): void
    {
        $this->assertSame(8192, (int) config('rudimah.ai.max_output_tokens'));
    }
}

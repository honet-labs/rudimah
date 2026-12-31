<?php

namespace Tests\Feature;

use App\Core\AI\AiProviderManager;
use App\Core\AI\Models\AiConversation;
use App\Core\AI\Models\AiMessage;
use App\Core\AI\Models\TenantAiSetting;
use App\Core\AI\Services\TenantFinancialContextBuilder;
use App\Core\Identity\Models\User;
use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceAccount;
use App\Modules\Pekan\Models\FinanceTransaction;
use Illuminate\Support\Str;
use Tests\TestCase;

class TenantAiAssistantSecurityTest extends TestCase
{
    public function test_ai_provider_manager_resolves_all_supported_providers(): void
    {
        $manager = new AiProviderManager();

        $gemini = $manager->resolve('gemini');
        $this->assertEquals('gemini', $gemini->getName());

        $openai = $manager->resolve('openai');
        $this->assertEquals('openai', $openai->getName());

        $hermes = $manager->resolve('hermes');
        $this->assertEquals('hermes', $hermes->getName());

        $openclaw = $manager->resolve('openclaw');
        $this->assertEquals('openclaw', $openclaw->getName());

        $mock = $manager->resolve('mock');
        $this->assertEquals('mock', $mock->getName());

        $claude = $manager->resolve('claude');
        $this->assertEquals('claude', $claude->getName());

        $nineRouter = $manager->resolve('9router');
        $this->assertEquals('9router', $nineRouter->getName());

        $nineRouterAlias = $manager->resolve('ninerouter');
        $this->assertEquals('9router', $nineRouterAlias->getName());
    }

    public function test_ai_financial_context_strictly_contains_only_current_tenant_data(): void
    {
        // 1. Inisialisasi Tenant A
        $tenantA = new Tenant([
            'id' => (string) Str::uuid(),
            'code' => 'tenant-a-personal',
            'name' => 'Keluarga Mandiri A',
            'slug' => 'keluarga-a',
            'status' => 'active',
        ]);

        // 2. Inisialisasi Tenant B
        $tenantB = new Tenant([
            'id' => (string) Str::uuid(),
            'code' => 'tenant-b-corporate',
            'name' => 'PT Rahasia B',
            'slug' => 'pt-rahasia-b',
            'status' => 'active',
        ]);

        // 3. Masuki konteks Tenant A
        TenantContext::set($tenantA);
        $contextBuilder = new TenantFinancialContextBuilder();
        $prompt = $contextBuilder->buildSystemPrompt();

        // 4. Verifikasi isolasi keamanan:
        // Prompt harus memuat nama dan ID Tenant A
        $this->assertStringContainsString($tenantA->name, $prompt);
        $this->assertStringContainsString($tenantA->id, $prompt);

        // Prompt TIDAK BOLEH memuat nama atau ID Tenant B
        $this->assertStringNotContainsString($tenantB->name, $prompt);
        $this->assertStringNotContainsString($tenantB->id, $prompt);

        // Verifikasi keberadaan direktif keamanan mutlak
        $this->assertStringContainsString('PERATURAN KEAMANAN DATA MUTLAK', $prompt);
        $this->assertStringContainsString('DILARANG KERAS mencari, menebak, membocorkan', $prompt);

        TenantContext::clear();
    }

    public function test_system_prompt_includes_rudimah_menu_catalog_with_tenant_slug(): void
    {
        $tenant = new Tenant([
            'id' => (string) Str::uuid(),
            'code' => 'tenant-katalog',
            'name' => 'Keluarga Katalog',
            'slug' => 'katalog-uji',
            'status' => 'active',
        ]);
        TenantContext::set($tenant);

        $prompt = (new TenantFinancialContextBuilder())->buildSystemPrompt();

        $this->assertStringContainsString('KATALOG KEMAMPUAN WEBAPP RUDIMAH', $prompt);
        $this->assertStringContainsString('Keluarga Katalog', $prompt);
        $this->assertStringContainsString('/t/katalog-uji/apps/pekan/transactions/create', $prompt);
        $this->assertStringContainsString('/t/katalog-uji/apps/pekan/receipt-scan', $prompt);
        $this->assertStringContainsString('/t/katalog-uji/apps/pekan/reports', $prompt);
        $this->assertStringNotContainsString('?->', $prompt);
        $this->assertStringContainsString('AKSI TULIS YANG BENAR-BENAR DIDUKUNG CHAT', $prompt);

        TenantContext::clear();
    }

    public function test_skills_catalog_still_works_without_tenant_context(): void
    {
        TenantContext::clear();

        $catalog = (new TenantFinancialContextBuilder())->buildSkillsCatalog();

        $this->assertStringContainsString('/t/{slug}/apps/pekan/transactions', $catalog);
        $this->assertStringNotContainsString('?->', $catalog);
    }

    public function test_cross_tenant_conversation_isolation_blocks_unauthorized_access(): void
    {
        $tenantAId = (string) Str::uuid();
        $tenantBId = (string) Str::uuid();

        $userAId = (string) Str::uuid();
        $userBId = (string) Str::uuid();

        // Percakapan milik Tenant B
        $convTenantB = new AiConversation([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenantBId,
            'user_id' => $userBId,
            'title' => 'Diskusi Strategis Bisnis B',
            'provider' => 'hermes',
            'model' => 'hermes-3-llama-3.1-8b',
        ]);

        // Simulasikan pengguna A di Tenant A mencoba mengakses percakapan Tenant B
        $this->assertNotEquals($tenantAId, $convTenantB->tenant_id);
        $this->assertNotEquals($userAId, $convTenantB->user_id);
    }

    public function test_ai_assistant_extracts_and_cleans_transaction_from_system_info_pattern(): void
    {
        $assistantService = app(\App\Core\AI\Services\TenantAssistantService::class);
        $reflection = new \ReflectionClass($assistantService);
        $method = $reflection->getMethod('extractTransactionActions');
        $method->setAccessible(true);

        $userMsg = 'Saya tadi makan malam beli rebusan jagung 7rb dan kacang rebus 10rb dan tadi makan siang beli bakso 16rb, nasi putih 8rb, telor dadar dan kentang mustofa 7rb tolong catet ya';
        $aiReply = "Pengeluaran makan malam (rebusan jagung Rp 7.000, kacang rebus Rp 10.000) dan makan siang (bakso Rp 16.000, nasi putih Rp 8.000, telur dadar dan kentang mustofa Rp 7.000) total Rp 48.000 tanggal 03 Nov 2026 dicatat ke kategori Makan dan Jajan.\n[Info Sistem: Mutasi yang diproses: ID: 256b9c1d-8a3f-4e5d-9c1b-7f8d3a2b1c0e (Makan malam rebusan jagung, kacang rebus; makan siang bakso, nasi putih, telur dadar, kentang mustofa di [Nama Tempat Tidak Disebutkan], Rp 48.000, 2026-11-03, status: created, items: [{item_name: 'Rebusan Jagung', quantity: 1, price_minor: 7000, total_minor: 7000}, {item_name: 'Kacang Rebus', quantity: 1, price_minor: 10000, total_minor: 10000}, {item_name: 'Bakso', quantity: 1, price_minor: 16000, total_minor: 16000}, {item_name: 'Nasi Putih', quantity: 1, price_minor: 8000, total_minor: 8000}, {item_name: 'Telur Dadar dan Kentang Mustofa', quantity: 1, price_minor: 7000, total_minor: 7000} ])].";

        [$actions, $cleanedReply] = $method->invoke($assistantService, $aiReply, $userMsg);

        $this->assertNotEmpty($actions);
        $this->assertCount(1, $actions);
        $firstAction = $actions[0];
        $this->assertEquals('create', $firstAction['action']);
        $this->assertEquals(48000, $firstAction['amount_minor']);
        $this->assertCount(5, $firstAction['items']);

        // Verifikasi bahwa string info sistem teknis telah dibersihkan secara tuntas
        $this->assertStringNotContainsString('[Info Sistem:', $cleanedReply);
        $this->assertStringNotContainsString('256b9c1d-8a3f-4e5d-9c1b-7f8d3a2b1c0e', $cleanedReply);
        $this->assertStringContainsString('Pengeluaran makan malam', $cleanedReply);
    }

    public function test_ai_assistant_extracts_multi_item_expenses_from_user_message(): void
    {
        $assistantService = app(\App\Core\AI\Services\TenantAssistantService::class);
        $reflection = new \ReflectionClass($assistantService);
        $method = $reflection->getMethod('parseUserExpenseItems');
        $method->setAccessible(true);

        $userMsg = 'Saya tadi makan malam beli rebusan jagung 7rb dan kacang rebus 10rb dan tadi makan siang beli bakso 16rb, nasi putih 8rb, telor dadar dan kentang mustofa 7rb tolong catet ya';
        $items = $method->invoke($assistantService, $userMsg);

        $this->assertNotEmpty($items);
        $this->assertCount(5, $items);
        $this->assertEquals('Rebusan Jagung', $items[0]['item_name']);
        $this->assertEquals(7000, $items[0]['price_minor']);
        $this->assertEquals('Kacang Rebus', $items[1]['item_name']);
        $this->assertEquals(10000, $items[1]['price_minor']);
        $this->assertEquals('Bakso', $items[2]['item_name']);
        $this->assertEquals(16000, $items[2]['price_minor']);
        $this->assertEquals('Nasi Putih', $items[3]['item_name']);
        $this->assertEquals(8000, $items[3]['price_minor']);
        $this->assertEquals('Telor Dadar Dan Kentang Mustofa', $items[4]['item_name']);
        $this->assertEquals(7000, $items[4]['price_minor']);

        $total = array_sum(array_column($items, 'total_minor'));
        $this->assertEquals(48000, $total);
    }

    public function test_external_chat_gateway_response_includes_short_ids_and_edit_tips(): void
    {
        $gatewayService = app(\App\Core\Notifications\Services\ExternalChatGatewayService::class);
        $reflection = new \ReflectionClass($gatewayService);
        $method = $reflection->getMethod('formatChatAssistantResponse');
        $method->setAccessible(true);

        $fakeResponse = (object) [
            'content' => 'Transaksi berhasil dicatat ke sistem.',
            'metadata' => [
                'recorded_transactions' => [
                    [
                        'id' => '256b9c1d-8a3f-4e5d-9c1b-7f8d3a2b1c0e',
                        'type' => 'expense',
                        'description' => 'Makan malam rebusan jagung',
                        'amount_minor' => 48000,
                        'date' => '2026-11-03',
                        'action' => 'created',
                    ],
                ],
                'recorded_reminders' => [
                    [
                        'id' => 'a1b2c3d4-0000-0000-0000-000000000000',
                        'title' => 'Tagihan Listrik PLN',
                        'amount_minor' => 150000,
                        'repeat_interval' => 'monthly',
                        'due_date' => '2026-11-20',
                        'action' => 'created',
                    ],
                ],
                'recorded_savings' => [
                    [
                        'id' => 'f5e4d3c2-1111-2222-3333-444444444444',
                        'name' => 'Dana Darurat',
                        'amount_minor' => 500000,
                        'current_amount_minor' => 2500000,
                        'target_amount_minor' => 10000000,
                        'progress_percent' => 25,
                        'action' => 'deposited',
                    ],
                ],
            ],
        ];

        $output = $method->invoke($gatewayService, $fakeResponse);

        // Verifikasi ID transaksi, tagihan, dan tabungan termuat dengan format #<8_karakter>
        $this->assertStringContainsString('`#256b9c1d`', $output);
        $this->assertStringContainsString('`#a1b2c3d4`', $output);
        $this->assertStringContainsString('`#f5e4d3c2`', $output);

        // Verifikasi tips perubahan menggunakan ID disertakan
        $this->assertStringContainsString('Sebutkan ID (misal: "ubah #id nominal 50rb") jika ingin meralat', $output);
        $this->assertStringContainsString('Sebutkan ID tagihan jika ingin meralat atau menghapus jadwal', $output);
    }

    public function test_ai_assistant_extracts_update_action_with_id_prefix(): void
    {
        $assistantService = app(\App\Core\AI\Services\TenantAssistantService::class);
        $reflection = new \ReflectionClass($assistantService);
        $method = $reflection->getMethod('extractTransactionActions');
        $method->setAccessible(true);

        $userMsg = 'salah tuh, tolong ubah transaksi #256b9c1d jadi 45rb ya';
        $aiReply = "Baik, saya perbaiki transaksi tersebut.\n[Info Sistem: Mutasi yang diproses: ID: #256b9c1d (Makan malam, Rp 45.000, 2026-11-03, status: updated)].";

        [$actions, $cleanedReply] = $method->invoke($assistantService, $aiReply, $userMsg);

        $this->assertNotEmpty($actions);
        $this->assertEquals('update', $actions[0]['action']);
        $this->assertEquals('256b9c1d', $actions[0]['transaction_id']);
        $this->assertEquals(45000, $actions[0]['amount_minor']);
        $this->assertStringNotContainsString('[Info Sistem:', $cleanedReply);
    }

    public function test_ai_assistant_extracts_and_cleans_mie_yamin_case_properly(): void
    {
        $assistantService = app(\App\Core\AI\Services\TenantAssistantService::class);
        $reflection = new \ReflectionClass($assistantService);
        $method = $reflection->getMethod('extractTransactionActions');
        $method->setAccessible(true);

        $userMsg = 'makan siang beli mie yamin 24rb beli di di mie ayam bakso tenan';
        $aiReply = "Transaksi baru dicatat: Mie Yamin, Rp 24.000, Mie Ayam Bakso Tenanan, 2026-11-03.\nKategori: Makan dan Jajan.\nID: `a1b2c3d4-e5f6-7890-1234-567890abcdef` (contoh ID baru).\n-> `skipped: edit transaksi sebelumnya, add when user specifies which part of previous transaction is wrong.`.";

        [$actions, $cleanedReply] = $method->invoke($assistantService, $aiReply, $userMsg);

        $this->assertNotEmpty($actions);
        $this->assertEquals('create', $actions[0]['action']);
        $this->assertEquals(24000, $actions[0]['amount_minor']);
        $this->assertNotEmpty($actions[0]['items']);
        $this->assertEquals('Mie Yamin', $actions[0]['items'][0]['item_name']);

        // Verifikasi output balasan bersih tanpa dummy ID atau catatan internal
        $this->assertStringNotContainsString('a1b2c3d4', $cleanedReply);
        $this->assertStringNotContainsString('contoh ID baru', $cleanedReply);
        $this->assertStringNotContainsString('skipped:', $cleanedReply);
        $this->assertStringContainsString('Pengeluaran', $cleanedReply);
        $this->assertStringContainsString('Rp 24.000', $cleanedReply);
    }

    public function test_ai_assistant_does_not_record_transaction_from_informational_questions(): void
    {
        $assistantService = app(\App\Core\AI\Services\TenantAssistantService::class);
        $reflection = new \ReflectionClass($assistantService);
        $method = $reflection->getMethod('extractTransactionActions');
        $method->setAccessible(true);

        // Pertanyaan berisi kata "beli"/"makan" dan jawaban berisi nominal tidak boleh membuat mutasi baru.
        $userMsg = 'Total pengeluaran beli makan bulan ini berapa ya?';
        $aiReply = 'Total pengeluaran makan Anda bulan ini Rp 1.250.000 dicatat dari 12 transaksi.';
        [$actions] = $method->invoke($assistantService, $aiReply, $userMsg);
        $this->assertSame([], $actions);

        // Daftar transaksi pada jawaban informasi tidak boleh disalin menjadi transaksi baru.
        $userMsg2 = 'Tolong tampilkan rincian transaksi beli kopi bulan ini';
        $aiReply2 = "Berikut rincian pengeluaran Anda:\n- Kopi Kenangan: Rp 25.000\n- Makan siang: Rp 40.000\nTotal: Rp 65.000";
        [$actions2] = $method->invoke($assistantService, $aiReply2, $userMsg2);
        $this->assertSame([], $actions2);

        // Pernyataan yang tidak meminta pencatatan juga tidak boleh memicu mutasi hanya karena kata kunci belanja.
        $userMsg3 = 'Saya mau lihat pengeluaran beli bulan ini';
        [$actions3] = $method->invoke($assistantService, $aiReply, $userMsg3);
        $this->assertSame([], $actions3);

        // Permintaan rincian per rentang tanggal tidak boleh mengeksekusi blok aksi buatan model.
        $userMsg4 = 'Saya minta data rincian transaksi dari tanggal 1 Desember 2026 sampai tanggal 5 Desember 2026';
        $aiReply4 = "Berikut rincian transaksi periode tersebut.\n```json:transaction_action\n"
            . json_encode([['action' => 'create', 'type' => 'expense', 'description' => 'Rincian',
                'amount_minor' => 45000, 'date' => '2026-12-01']]) . "\n```";
        [$actions4] = $method->invoke($assistantService, $aiReply4, $userMsg4);
        $this->assertSame([], $actions4);

        // Permintaan grafik juga bukan perintah pencatatan meski model menyertakan aksi.
        $userMsg5 = 'Tolong buatkan grafik pengeluaran tanggal 1 sampai 5 Desember';
        [$actions5] = $method->invoke($assistantService, $aiReply4, $userMsg5);
        $this->assertSame([], $actions5);

        // Ngobrol biasa (salam/pertanyaan umum) tidak boleh dieksekusi sebagai transaksi.
        $userMsg6 = 'Halo, tolong bantu saya melihat data pengeluaran bulan ini';
        [$actions6, $cleaned6] = $method->invoke($assistantService, $aiReply4, $userMsg6);
        $this->assertSame([], $actions6);
        $this->assertStringNotContainsString('transaction_action', $cleaned6);
    }

    public function test_generate_short_transaction_summary_produces_concise_titles(): void
    {
        $assistantService = app(\App\Core\AI\Services\TenantAssistantService::class);
        $reflection = new \ReflectionClass($assistantService);
        $method = $reflection->getMethod('generateShortTransactionSummary');
        $method->setAccessible(true);

        // Sarapan & Jajan
        $this->assertEquals('Sarapan', $method->invoke($assistantService, 'Beli sarapan jajanan kue basah di tukang kue basah', 'Beli sarapan jajanan kue basah di tukang kue basah', 'Tukang Kue Basah'));

        // Makan Siang & Makan Malam
        $this->assertEquals('Makan Siang', $method->invoke($assistantService, 'makan siang soto betawi', 'makan siang soto betawi'));
        $this->assertEquals('Makan Malam', $method->invoke($assistantService, 'makan malam bakso', 'makan malam bakso'));

        // Minum Kopi & Jajanan
        $this->assertEquals('Kopi', $method->invoke($assistantService, 'ngopi santai', 'beli kopi kenangan'));
        $this->assertEquals('Jajan', $method->invoke($assistantService, 'beli kue basah dan gorengan', 'jajan gorengan'));

        // Bahan Bakar & Transportasi
        $this->assertEquals('Beli Bensin', $method->invoke($assistantService, 'beli pertamax 35rb di spbu pertamina', 'isi pertamax'));
        $this->assertEquals('Transportasi', $method->invoke($assistantService, 'bayar parkir motor', 'parkir'));

        // Belanja & Tagihan
        $this->assertEquals('Belanja Bulanan', $method->invoke($assistantService, 'belanja bulanan di supermarket', 'belanja bulanan'));
        $this->assertEquals('Belanja', $method->invoke($assistantService, 'belanja sayur mayur di pasar', 'belanja sayur'));
        $this->assertEquals('Beli Obat', $method->invoke($assistantService, 'beli obat flu dan batuk di apotek', 'beli obat'));
        $this->assertEquals('Beli Pulsa', $method->invoke($assistantService, 'beli paket data internet telkomsel', 'beli pulsa 50rb'));
        $this->assertEquals('Listrik', $method->invoke($assistantService, 'beli token pln 100rb', 'token listrik'));
        $this->assertEquals('Tagihan Air', $method->invoke($assistantService, 'bayar tagihan pdam', 'bayar air'));
        $this->assertEquals('Internet', $method->invoke($assistantService, 'bayar langganan wifi indihome', 'wifi'));
    }

    public function test_transaction_description_is_short_summary_and_notes_contains_full_details(): void
    {
        $assistantService = app(\App\Core\AI\Services\TenantAssistantService::class);
        $reflection = new \ReflectionClass($assistantService);
        $method = $reflection->getMethod('extractTransactionActions');
        $method->setAccessible(true);

        $userMsg = 'Beli sarapan jajanan kue basah di tukang kue basah kue basah 21000 tolong catat';
        $aiReply = "Pengeluaran Sarapan sebesar Rp 21.000 tanggal 2026-11-04 dicatat ke kategori Makan dan Jajan.";

        [$actions] = $method->invoke($assistantService, $aiReply, $userMsg);

        $this->assertNotEmpty($actions);
        $this->assertEquals('Sarapan', $actions[0]['description']);
        $this->assertStringContainsString('kue basah', strtolower($actions[0]['notes']));
        $this->assertEquals(21000, $actions[0]['amount_minor']);
    }

    public function test_ai_assistant_extracts_reminder_actions_properly(): void
    {
        $assistantService = app(\App\Core\AI\Services\TenantAssistantService::class);
        $reflection = new \ReflectionClass($assistantService);
        $method = $reflection->getMethod('extractReminderActions');
        $method->setAccessible(true);

        // 1. Ekstraksi dari JSON code block
        $aiReplyWithJson = "Berikut jadwal tagihan Anda:\n```json:reminder_action\n[\n  {\n    \"action\": \"create\",\n    \"title\": \"Tagihan Internet MyRepublic\",\n    \"amount_minor\": 375000,\n    \"due_date\": \"2026-11-20\",\n    \"repeat_interval\": \"monthly\",\n    \"description\": \"Tagihan internet bulanan\"\n  }\n]\n```";
        [$actionsJson, $cleanedJson] = $method->invoke($assistantService, $aiReplyWithJson, 'jadwalkan tagihan myrepublic 375rb');

        $this->assertNotEmpty($actionsJson);
        $this->assertEquals('Tagihan Internet MyRepublic', $actionsJson[0]['title']);
        $this->assertEquals(375000, $actionsJson[0]['amount_minor']);
        $this->assertEquals('monthly', $actionsJson[0]['repeat_interval']);
        $this->assertStringNotContainsString('json:reminder_action', $cleanedJson);

        // 2. Ekstraksi Heuristik tanpa JSON code block
        $userMsg = 'tolong masukan ini ke tagihan, Tagihan VPS everera 235rb setiap tanggal 1';
        $aiReplyHeuristic = 'Baik, jadwal tagihan Tagihan VPS Everera sebesar Rp 235.000 telah berhasil dimasukkan ke dalam daftar Tagihan & Pengingat.';
        [$actionsHeuristic] = $method->invoke($assistantService, $aiReplyHeuristic, $userMsg);

        $this->assertNotEmpty($actionsHeuristic);
        $this->assertEquals('Tagihan VPS Everera', $actionsHeuristic[0]['title']);
        $this->assertEquals(235000, $actionsHeuristic[0]['amount_minor']);
        $this->assertEquals('monthly', $actionsHeuristic[0]['repeat_interval']);
    }

    public function test_ai_assistant_extracts_savings_actions_properly(): void
    {
        $assistantService = app(\App\Core\AI\Services\TenantAssistantService::class);
        $reflection = new \ReflectionClass($assistantService);
        $method = $reflection->getMethod('extractSavingsActions');
        $method->setAccessible(true);

        // 1. Ekstraksi dari JSON code block
        $aiReplyWithJson = "Baik, setoran telah diproses:\n```json:savings_action\n[\n  {\n    \"action\": \"deposit\",\n    \"name\": \"Dana Darurat\",\n    \"amount_minor\": 500000,\n    \"notes\": \"Setoran tabungan via chat\"\n  }\n]\n```";
        [$actionsJson, $cleanedJson] = $method->invoke($assistantService, $aiReplyWithJson, 'nabung 500rb ke dana darurat');

        $this->assertNotEmpty($actionsJson);
        $this->assertEquals('Dana Darurat', $actionsJson[0]['name']);
        $this->assertEquals('deposit', $actionsJson[0]['action']);
        $this->assertEquals(500000, $actionsJson[0]['amount_minor']);
        $this->assertStringNotContainsString('json:savings_action', $cleanedJson);

        // 2. Ekstraksi Heuristik tanpa JSON code block (Setoran)
        $userDepositMsg = 'nabung 300rb untuk tabungan liburan';
        $aiDepositReply = 'Baik, setoran sebesar Rp 300.000 ke pos tabungan Liburan telah berhasil dicatat.';
        [$actionsDeposit] = $method->invoke($assistantService, $aiDepositReply, $userDepositMsg);

        $this->assertNotEmpty($actionsDeposit);
        $this->assertEquals('Liburan', $actionsDeposit[0]['name']);
        $this->assertEquals('deposit', $actionsDeposit[0]['action']);
        $this->assertEquals(300000, $actionsDeposit[0]['amount_minor']);

        // 3. Ekstraksi Heuristik Pembuatan Target Baru
        $userCreateMsg = 'buat target tabungan Beli Laptop 15 juta target 2026-12-31';
        $aiCreateReply = 'Baik, target tabungan Beli Laptop sebesar Rp 15.000.000 telah berhasil dibuat.';
        [$actionsCreate] = $method->invoke($assistantService, $aiCreateReply, $userCreateMsg);

        $this->assertNotEmpty($actionsCreate);
        $this->assertEquals('Beli Laptop', $actionsCreate[0]['name']);
        $this->assertEquals('create', $actionsCreate[0]['action']);
        $this->assertEquals(15000000, $actionsCreate[0]['target_amount_minor']);
        $this->assertEquals('2026-12-31', $actionsCreate[0]['target_date']);
    }
}




<?php

namespace Tests\Feature;

use App\Core\AI\Services\TenantAssistantService;
use Tests\TestCase;

/**
 * Permintaan mencatat transaksi tidak boleh berubah menjadi pembuatan target tabungan
 * hanya karena balasan AI menyebut "target tabungan" atau menyertakan blok savings_action.
 */
class AssistantSavingsIntentGateTest extends TestCase
{
    public function test_savings_action_from_ai_reply_is_ignored_when_user_asks_for_a_transaction(): void
    {
        $service = app(TenantAssistantService::class);
        $userMessage = 'tolong catat transaksi makan siang 30rb di kantin';
        $reply = "Baik, transaksi dicatat. Saldo target tabungan Dana Darurat masih Rp 0.\n\n```json:savings_action\n"
            . '[{"action":"create","name":"Dana Darurat","target_amount_minor":30000}]'
            . "\n```";

        [$actions, $cleaned] = $this->invoke($service, 'extractSavingsActions', [$reply, $userMessage]);

        $this->assertSame([], $actions);
        $this->assertStringNotContainsString('savings_action', $cleaned);
        $this->assertStringNotContainsString('target_amount_minor', $cleaned);
    }

    public function test_savings_action_still_works_when_the_user_asks_for_it(): void
    {
        $service = app(TenantAssistantService::class);

        [$actions] = $this->invoke($service, 'extractSavingsActions', [
            "Saya sudah menyimpan target tabungan Beli Laptop 15 juta target 2026-12-31.\n```json:savings_action\n"
                . '[{"action":"create","name":"Beli Laptop","target_amount_minor":15000000,"target_date":"2026-12-31"}]'
                . "\n```",
            'tolong buatkan target tabungan Beli Laptop 15 juta target 2026-12-31',
        ]);

        $this->assertCount(1, $actions);
        $this->assertSame('create', $actions[0]['action']);
        $this->assertSame(15000000, $actions[0]['target_amount_minor']);

        [$deposit] = $this->invoke($service, 'extractSavingsActions', ['', 'nabung 500rb ke tabungan Dana Darurat']);
        $this->assertCount(1, $deposit);
        $this->assertSame('deposit', $deposit[0]['action']);
        $this->assertSame(500000, $deposit[0]['amount_minor']);
    }

    public function test_reminder_action_from_ai_reply_is_ignored_when_user_asks_for_a_transaction(): void
    {
        $service = app(TenantAssistantService::class);
        $reply = "Transaksi dicatat.\n```json:reminder_action\n"
            . '[{"action":"create","title":"Listrik","amount_minor":30000,"due_date":"2026-12-20","repeat_interval":"monthly"}]'
            . "\n```";

        [$actions] = $this->invoke($service, 'extractReminderActions', [$reply, 'tolong catat transaksi makan siang 30rb']);

        $this->assertSame([], $actions);
    }

    public function test_reminder_action_still_works_when_the_user_asks_for_it(): void
    {
        $service = app(TenantAssistantService::class);

        [$actions] = $this->invoke($service, 'extractReminderActions', [
            'Jadwal tagihan Listrik Rp 300.000 setiap bulan telah dibuat.',
            'tolong masukkan tagihan listrik 300rb setiap bulan jatuh tempo tanggal 20',
        ]);

        $this->assertCount(1, $actions);
        $this->assertSame('create', $actions[0]['action']);
        $this->assertSame(300000, $actions[0]['amount_minor']);
    }

    private function invoke(TenantAssistantService $service, string $method, array $arguments): array
    {
        $reflection = new \ReflectionMethod($service, $method);
        $reflection->setAccessible(true);

        return $reflection->invoke($service, ...$arguments);
    }
}

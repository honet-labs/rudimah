<?php

namespace Tests\Feature;

use App\Core\Identity\Models\User;
use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\Models\TenantMembership;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceAccount;
use App\Modules\Pekan\Models\FinanceReminder;
use App\Modules\Pekan\Models\FinanceReminderPayment;
use App\Modules\Pekan\Models\FinanceTransaction;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReminderPaymentFromTransactionTest extends TestCase
{
    private Tenant $tenant;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'id' => (string) Str::uuid(),
            'code' => 'tenant-reminder',
            'name' => 'Tenant Reminder',
            'slug' => 'uji',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);

        $this->user = User::create([
            'id' => (string) Str::uuid(),
            'email' => Str::uuid() . '@test.local',
            'full_name' => 'Pemilik Uji',
            'password' => 'rahasia-uji',
            'is_active' => true,
        ]);

        TenantMembership::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
            'status' => 'active',
            'joined_at' => now(),
        ]);
    }

    public function test_existing_transaction_can_settle_a_reminder_without_a_new_transaction(): void
    {
        $reminder = $this->reminder(45000);
        $transaction = $this->transaction(47500);

        $this->actingAs($this->user)->post("/t/uji/apps/pekan/reminders/{$reminder->id}/pay", [
            'payment_mode' => 'existing',
            'transaction_id' => $transaction->id,
            'payment_date' => '2026-12-20',
            'amount_minor' => 1,
        ], ['Accept' => 'application/json'])->assertSuccessful();

        TenantContext::set($this->tenant);

        $this->assertSame(1, FinanceTransaction::count());
        $payment = FinanceReminderPayment::firstOrFail();
        $this->assertSame($transaction->id, $payment->transaction_id);
        $this->assertSame(47500, (int) $payment->amount_minor);
        $this->assertSame('paid', $reminder->fresh()->status);
    }

    public function test_transaction_already_used_by_another_payment_is_rejected(): void
    {
        $reminder = $this->reminder(45000);
        $transaction = $this->transaction(47500);

        $other = $this->reminder(10000);
        FinanceReminderPayment::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'reminder_id' => $other->id,
            'transaction_id' => $transaction->id,
            'amount_minor' => 47500,
            'currency' => 'IDR',
            'payment_date' => '2026-12-19',
        ]);

        $this->actingAs($this->user)->post("/t/uji/apps/pekan/reminders/{$reminder->id}/pay", [
            'payment_mode' => 'existing',
            'transaction_id' => $transaction->id,
            'payment_date' => '2026-12-20',
            'amount_minor' => 45000,
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        TenantContext::set($this->tenant);
        $this->assertSame(1, FinanceReminderPayment::count());
        $this->assertSame('pending', $reminder->fresh()->status);
    }

    public function test_manual_payment_still_creates_a_new_transaction(): void
    {
        $reminder = $this->reminder(45000);

        $this->actingAs($this->user)->post("/t/uji/apps/pekan/reminders/{$reminder->id}/pay", [
            'payment_mode' => 'manual',
            'payment_date' => '2026-12-20',
            'amount_minor' => 45000,
        ], ['Accept' => 'application/json'])->assertSuccessful();

        TenantContext::set($this->tenant);
        $this->assertSame(1, FinanceTransaction::count());
        $this->assertSame('paid', $reminder->fresh()->status);
    }

    public function test_inertia_payment_request_gets_a_redirect_not_plain_json(): void
    {
        $reminder = $this->reminder(45000);

        $response = $this->actingAs($this->user)
            ->withHeaders(['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'])
            ->post("/t/uji/apps/pekan/reminders/{$reminder->id}/pay", [
                'payment_mode' => 'manual',
                'payment_date' => '2026-12-20',
                'amount_minor' => 45000,
            ]);

        $response->assertStatus(302);
        $this->assertStringContainsString('/apps/pekan/reminders', (string) $response->headers->get('Location'));
    }

    private function reminder(int $amountMinor): FinanceReminder
    {
        return FinanceReminder::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'title' => 'Tagihan Listrik',
            'amount_minor' => $amountMinor,
            'currency' => 'IDR',
            'due_date' => '2026-12-20',
            'repeat_interval' => 'once',
            'status' => 'pending',
        ]);
    }

    private function transaction(int $amountMinor): FinanceTransaction
    {
        $account = FinanceAccount::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'name' => 'Kas Uji',
            'account_type' => 'cash',
            'currency' => 'IDR',
            'opening_balance_minor' => 0,
            'current_balance_minor' => 1000000,
            'is_active' => true,
        ]);

        return FinanceTransaction::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $this->tenant->id,
            'account_id' => $account->id,
            'type' => 'expense',
            'amount_minor' => $amountMinor,
            'currency' => 'IDR',
            'transaction_date' => '2026-12-18',
            'input_date' => '2026-12-18',
            'description' => 'Bayar listrik',
        ]);
    }
}

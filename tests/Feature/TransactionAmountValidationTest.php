<?php

namespace Tests\Feature;

use App\Core\Identity\Models\User;
use App\Core\Tenancy\Models\Tenant;
use App\Core\Tenancy\Models\TenantMembership;
use App\Modules\Pekan\Models\FinanceSavings;
use App\Modules\Pekan\Models\FinanceTransaction;
use Illuminate\Support\Str;
use Tests\TestCase;

class TransactionAmountValidationTest extends TestCase
{
    private function owner(): User
    {
        $tenant = Tenant::create([
            'id' => (string) Str::uuid(),
            'code' => 'tenant-amount',
            'name' => 'Tenant Amount',
            'slug' => 'tenant-amount',
            'status' => 'active',
            'timezone' => 'Asia/Jakarta',
        ]);

        $user = User::create([
            'id' => (string) Str::uuid(),
            'email' => Str::uuid() . '@test.local',
            'full_name' => 'Pemilik Uji',
            'password' => 'rahasia-uji',
            'is_active' => true,
        ]);

        TenantMembership::create([
            'id' => (string) Str::uuid(),
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'status' => 'active',
            'joined_at' => now(),
        ]);

        return $user;
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'type' => 'expense',
            'amount_minor' => 115000,
            'transaction_date' => '2026-12-14',
            'description' => 'Belanja pecahan',
        ], $overrides);
    }

    public function test_fractional_amount_minor_is_rejected(): void
    {
        $this->actingAs($this->owner())
            ->post('/t/tenant-amount/apps/pekan/transactions', $this->payload(['amount_minor' => '114999.99999999']))
            ->assertSessionHasErrors('amount_minor');

        $this->assertSame(0, FinanceTransaction::withoutGlobalScopes()->count());
    }

    public function test_integer_amount_minor_is_stored(): void
    {
        $this->actingAs($this->owner())
            ->post('/t/tenant-amount/apps/pekan/transactions', $this->payload())
            ->assertSessionHasNoErrors();

        $this->assertSame(115000, (int) FinanceTransaction::withoutGlobalScopes()->firstOrFail()->amount_minor);
    }

    public function test_decimal_quantity_with_comma_is_rejected_with_item_error(): void
    {
        $this->actingAs($this->owner())
            ->post('/t/tenant-amount/apps/pekan/transactions', $this->payload([
                'items' => [
                    ['item_name' => 'Beras', 'quantity' => '1,5', 'price_minor' => 50000, 'total_minor' => 75000],
                ],
            ]))
            ->assertSessionHasErrors('items.0.quantity');
    }

    public function test_fractional_item_price_is_rejected(): void
    {
        $this->actingAs($this->owner())
            ->post('/t/tenant-amount/apps/pekan/transactions', $this->payload([
                'items' => [
                    ['item_name' => 'Beras', 'quantity' => 1.5, 'price_minor' => '33333.5', 'total_minor' => 50000],
                ],
            ]))
            ->assertSessionHasErrors('items.0.price_minor');
    }

    public function test_decimal_quantity_with_integer_price_is_accepted(): void
    {
        $this->actingAs($this->owner())
            ->post('/t/tenant-amount/apps/pekan/transactions', $this->payload([
                'items' => [
                    ['item_name' => 'Beras', 'quantity' => 1.5, 'price_minor' => 50000, 'total_minor' => 75000],
                ],
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, FinanceTransaction::withoutGlobalScopes()->count());
    }

    public function test_savings_transaction_credits_primary_goal_and_delete_reverts_it(): void
    {
        $user = $this->owner();

        $this->actingAs($user)
            ->post('/t/tenant-amount/apps/pekan/transactions', $this->payload([
                'type' => 'savings',
                'amount_minor' => 250000,
            ]))
            ->assertSessionHasNoErrors();

        $goal = FinanceSavings::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(250000, (int) $goal->current_amount_minor);

        $transaction = FinanceTransaction::withoutGlobalScopes()->firstOrFail();

        $this->actingAs($user)
            ->delete("/t/tenant-amount/apps/pekan/transactions/{$transaction->id}")
            ->assertSessionHasNoErrors();

        $this->assertSame(0, (int) $goal->fresh()->current_amount_minor);
        $this->assertSoftDeleted($transaction);
    }
}

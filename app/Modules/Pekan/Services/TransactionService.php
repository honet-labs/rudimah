<?php

namespace App\Modules\Pekan\Services;

use App\Core\Audit\AuditLogger;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceAccount;
use App\Modules\Pekan\Models\FinanceBudget;
use App\Modules\Pekan\Models\FinanceCategory;
use App\Modules\Pekan\Models\FinanceSavings;
use App\Modules\Pekan\Models\FinanceTransaction;
use App\Modules\Pekan\Models\FinanceTransactionItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TransactionService
{
    public function createTransaction(array $data, array $items = [], ?array $images = null): FinanceTransaction
    {
        // Pastikan commit transaksi keuangan tidak pernah terhenti atau terpotong
        // meskipun browser klien menutup koneksi saat request berlangsung
        ignore_user_abort(true);

        $tenantId = TenantContext::id();
        if (!$tenantId) {
            throw new \RuntimeException('Konteks ruang belum aktif.');
        }

        return DB::connection('pekan')->transaction(function () use ($data, $items, $images, $tenantId) {
            $accountId = $data['account_id'] ?? null;
            $account = $accountId 
                ? FinanceAccount::where('tenant_id', $tenantId)->where('id', $accountId)->first() 
                : FinanceAccount::where('tenant_id', $tenantId)->first();

            // Jika belum ada akun kas di ruang kerja ini, buatkan akun default otomatis
            if (!$account) {
                $account = FinanceAccount::create([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'name' => 'Kas Utama',
                    'account_type' => 'cash',
                    'currency' => 'IDR',
                    'opening_balance_minor' => 0,
                    'current_balance_minor' => 0,
                    'is_active' => true,
                    'created_by' => auth()->id() ?: null,
                ]);
            }
            $resolvedAccountId = $account->id;

            // Resolusi Kategori cerdas (mencocokkan kategori dan pos anggaran aktif yang relevan)
            $categoryId = $this->resolveCategoryId(
                $tenantId,
                $data['category_id'] ?? null,
                $data['category'] ?? null,
                $data['description'] ?? null,
                $data['type'] ?? 'expense'
            );

            $txId = (string) Str::uuid();
            $transaction = FinanceTransaction::create([
                'id' => $txId,
                'tenant_id' => $tenantId,
                'account_id' => $resolvedAccountId,
                'category_id' => $categoryId,
                'type' => $data['type'],
                'amount_minor' => (int) $data['amount_minor'],
                'currency' => $data['currency'] ?? 'IDR',
                'transaction_date' => $data['transaction_date'] ?? now()->toDateString(),
                'input_date' => now()->toDateString(),
                'description' => $data['description'],
                'merchant_name' => $data['merchant_name'] ?? null,
                'receipt_number' => $data['receipt_number'] ?? null,
                'payment_method' => $data['payment_method'] ?? null,
                'subtotal_minor' => (int) ($data['subtotal_minor'] ?? $data['amount_minor']),
                'tax_minor' => (int) ($data['tax_minor'] ?? 0),
                'service_charge_minor' => (int) ($data['service_charge_minor'] ?? 0),
                'receipt_discount_minor' => (int) ($data['receipt_discount_minor'] ?? 0),
                'notes' => $data['notes'] ?? null,
                'images' => $images ?? ($data['images'] ?? null),
                'created_by' => auth()->id() ?: null,
                'updated_by' => auth()->id() ?: null,
            ]);

            // Simpan baris item jika ada
            foreach ($items as $item) {
                FinanceTransactionItem::create([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'transaction_id' => $txId,
                    'item_name' => $item['item_name'],
                    'quantity' => $item['quantity'] ?? 1,
                    'price_minor' => (int) $item['price_minor'],
                    'discount_minor' => (int) ($item['discount_minor'] ?? 0),
                    'total_minor' => (int) $item['total_minor'],
                    'notes' => $item['notes'] ?? null,
                    'created_by' => auth()->id() ?: null,
                    'updated_by' => auth()->id() ?: null,
                ]);
            }

            // Sesuaikan saldo kas jika model account tersedia
            if ($account) {
                if ($data['type'] === 'income') {
                    $account->increment('current_balance_minor', (int) $data['amount_minor']);
                } elseif ($data['type'] === 'expense' || $data['type'] === 'savings') {
                    $account->decrement('current_balance_minor', (int) $data['amount_minor']);
                }
            }

            // Setoran tabungan wajib menambah saldo tujuan simpanan, bukan hanya mengurangi kas.
            if ($transaction->type === 'savings') {
                $this->adjustSavingsGoal($tenantId, (int) $data['amount_minor']);
            }

            AuditLogger::log('create_transaction', 'finance_transactions', $txId, null, $transaction->toArray());

            // Sinkronkan realisasi anggaran aktif otomatis jika pengeluaran
            if ($transaction->type === 'expense') {
                $this->syncActiveBudgets($tenantId);
            }

            return $transaction;
        });
    }

    public function updateTransaction(FinanceTransaction $transaction, array $data, array $items = [], ?array $images = null): FinanceTransaction
    {
        ignore_user_abort(true);
        $tenantId = TenantContext::id();

        return DB::connection('pekan')->transaction(function () use ($transaction, $data, $items, $images, $tenantId) {
            $oldAmount = $transaction->amount_minor;
            $oldType = $transaction->type;
            $account = FinanceAccount::find($transaction->account_id);

            // Batalkan efek saldo lama
            if ($account) {
                if ($oldType === 'income') {
                    $account->decrement('current_balance_minor', (int) $oldAmount);
                } elseif ($oldType === 'expense' || $oldType === 'savings') {
                    $account->increment('current_balance_minor', (int) $oldAmount);
                }
            }

            if ($oldType === 'savings') {
                $this->adjustSavingsGoal($tenantId, -1 * (int) $oldAmount);
            }

            $resolvedCategoryId = $data['category_id'] ?? null;
            if ($resolvedCategoryId && !FinanceCategory::where('tenant_id', $tenantId)->whereKey($resolvedCategoryId)->exists()) {
                $resolvedCategoryId = null;
            }
            if (!$resolvedCategoryId && !empty($data['category'])) {
                $resolvedCategoryId = $this->resolveCategoryId(
                    $tenantId,
                    null,
                    $data['category'],
                    $data['description'] ?? $transaction->description,
                    $data['type'] ?? $transaction->type
                );
            }

            $targetAccountId = ($data['account_id'] ?? null) ?: $transaction->account_id;
            $newAccount = $targetAccountId ? (FinanceAccount::find($targetAccountId) ?: $account) : $account;

            $updatePayload = [
                'account_id' => $newAccount?->id ?: $transaction->account_id,
                'category_id' => $resolvedCategoryId ?? $transaction->category_id,
                'type' => $data['type'] ?? $transaction->type,
                'amount_minor' => (int) ($data['amount_minor'] ?? $transaction->amount_minor),
                'transaction_date' => $data['transaction_date'] ?? $transaction->transaction_date,
                'description' => $data['description'] ?? $transaction->description,
                'merchant_name' => $data['merchant_name'] ?? $transaction->merchant_name,
                'receipt_number' => $data['receipt_number'] ?? $transaction->receipt_number,
                'payment_method' => $data['payment_method'] ?? $transaction->payment_method,
                'notes' => $data['notes'] ?? $transaction->notes,
                'subtotal_minor' => (int) ($data['subtotal_minor'] ?? $transaction->subtotal_minor),
                'tax_minor' => (int) ($data['tax_minor'] ?? $transaction->tax_minor),
                'service_charge_minor' => (int) ($data['service_charge_minor'] ?? $transaction->service_charge_minor),
                'receipt_discount_minor' => (int) ($data['receipt_discount_minor'] ?? $transaction->receipt_discount_minor),
                'updated_by' => auth()->id() ?: null,
            ];

            if ($images !== null || array_key_exists('images', $data)) {
                $updatePayload['images'] = $images ?? ($data['images'] ?? null);
            }

            $transaction->update($updatePayload);

            // Perbarui item jika disertakan
            if (!empty($items)) {
                FinanceTransactionItem::where('transaction_id', $transaction->id)->delete();
                foreach ($items as $item) {
                    FinanceTransactionItem::create([
                        'id' => (string) Str::uuid(),
                        'tenant_id' => $tenantId,
                        'transaction_id' => $transaction->id,
                        'item_name' => $item['item_name'],
                        'quantity' => $item['quantity'] ?? 1,
                        'price_minor' => (int) $item['price_minor'],
                        'discount_minor' => (int) ($item['discount_minor'] ?? 0),
                        'total_minor' => (int) $item['total_minor'],
                        'notes' => $item['notes'] ?? null,
                        'created_by' => auth()->id() ?: null,
                        'updated_by' => auth()->id() ?: null,
                    ]);
                }
            }

            // Terapkan efek saldo baru pada akun target
            if ($newAccount) {
                if ($transaction->type === 'income') {
                    $newAccount->increment('current_balance_minor', (int) $transaction->amount_minor);
                } elseif ($transaction->type === 'expense' || $transaction->type === 'savings') {
                    $newAccount->decrement('current_balance_minor', (int) $transaction->amount_minor);
                }
            }

            if ($transaction->type === 'savings') {
                $this->adjustSavingsGoal($tenantId, (int) $transaction->amount_minor);
            }

            AuditLogger::log('update_transaction', 'finance_transactions', $transaction->id, null, $transaction->toArray());

            // Sinkronkan realisasi anggaran aktif otomatis
            $this->syncActiveBudgets($tenantId);

            return $transaction;
        });
    }

    /**
     * Setor/tarik dana pada pos tabungan utama. Pos "Tabungan Utama" dibuat otomatis
     * saat setoran pertama dan saldo tidak pernah negatif.
     */
    protected function adjustSavingsGoal(string $tenantId, int $deltaMinor): void
    {
        if ($deltaMinor === 0) {
            return;
        }

        $goal = FinanceSavings::where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->orderBy('created_at')
            ->first();

        if (!$goal) {
            if ($deltaMinor < 0) {
                return;
            }

            $goal = FinanceSavings::create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'name' => 'Tabungan Utama',
                'target_amount_minor' => 0,
                'current_amount_minor' => 0,
                'currency' => 'IDR',
                'start_date' => now()->toDateString(),
                'status' => 'active',
                'created_by' => auth()->id() ?: null,
            ]);
        }

        $goal->current_amount_minor = max(0, (int) $goal->current_amount_minor + $deltaMinor);
        $goal->updated_by = auth()->id() ?: null;
        $goal->save();
    }

    /**
     * Hapus transaksi sekaligus membalikkan efek saldo akun dan pos tabungan.
     */
    public function deleteTransaction(FinanceTransaction $transaction): void
    {
        $tenantId = TenantContext::id();
        if (!$tenantId) {
            throw new \RuntimeException('Konteks ruang belum aktif.');
        }

        DB::connection('pekan')->transaction(function () use ($transaction, $tenantId) {
            $amount = (int) $transaction->amount_minor;
            $account = FinanceAccount::find($transaction->account_id);

            if ($account) {
                if ($transaction->type === 'income') {
                    $account->decrement('current_balance_minor', $amount);
                } elseif ($transaction->type === 'expense' || $transaction->type === 'savings') {
                    $account->increment('current_balance_minor', $amount);
                }
            }

            if ($transaction->type === 'savings') {
                $this->adjustSavingsGoal($tenantId, -1 * $amount);
            }

            $transaction->delete();
            $this->syncActiveBudgets($tenantId);

            AuditLogger::log('delete_transaction', 'finance_transactions', $transaction->id, $transaction->toArray(), null);
        });
    }

    /**
     * Resolusi kategori cerdas dengan prioritas menghubungkan ke pos anggaran aktif yang relevan.
     */
    protected function resolveCategoryId(string $tenantId, ?string $categoryId, ?string $categoryName, ?string $description, string $type): ?string
    {
        if ($categoryId && FinanceCategory::where('tenant_id', $tenantId)->where('id', $categoryId)->exists()) {
            return $categoryId;
        }

        $categoryName = trim($categoryName ?? '');
        $description = trim($description ?? '');

        // 1. Cek pencocokan persis atau parsial nama kategori yang sudah ada
        if (!empty($categoryName)) {
            $cat = FinanceCategory::where('tenant_id', $tenantId)->where('name', $categoryName)->first()
                ?: FinanceCategory::where('tenant_id', $tenantId)->where('name', 'like', "%{$categoryName}%")->first();
            if ($cat) {
                return $cat->id;
            }
        }

        // 2. Cek kecocokan dengan pos anggaran aktif (hanya yang sedang berjalan, bukan histori)
        $activeBudgets = FinanceBudget::with('category')
            ->where('tenant_id', $tenantId)
            ->where('status', 'active')
            ->get()
            ->filter(fn($b) => !$b->is_past);

        $textToMatch = strtolower($categoryName . ' ' . $description);
        foreach ($activeBudgets as $b) {
            $bCat = $b->category;
            $words = array_filter(
                explode(' ', strtolower(preg_replace('/[^a-zA-Z0-9\s]/', ' ', $b->name . ' ' . ($bCat?->name ?? '')))),
                fn($w) => strlen($w) >= 3 && !in_array($w, ['dan', 'yang', 'atau', 'pos', 'anggaran'])
            );

            foreach ($words as $kw) {
                if (str_contains($textToMatch, $kw)) {
                    return $b->category_id;
                }
            }
        }

        // 3. Cek kata kunci pada deskripsi terhadap kategori yang sudah ada
        if (!empty($description)) {
            $descWords = array_filter(
                explode(' ', strtolower(preg_replace('/[^a-zA-Z0-9\s]/', ' ', $description))),
                fn($w) => strlen($w) >= 3 && !in_array($w, ['dan', 'yang', 'atau', 'ini', 'hari'])
            );
            foreach ($descWords as $w) {
                $matchedCat = FinanceCategory::where('tenant_id', $tenantId)
                    ->where('name', 'like', "%{$w}%")
                    ->first();
                if ($matchedCat) {
                    return $matchedCat->id;
                }
            }
        }

        // 4. Jika nama kategori spesifik diusulkan namun belum ada di DB, buatkan kategori baru
        if (!empty($categoryName)) {
            $newCat = FinanceCategory::create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'name' => $categoryName,
                'category_type' => in_array($type, ['income', 'expense', 'savings']) ? $type : 'expense',
                'is_active' => true,
                'created_by' => auth()->id() ?: null,
            ]);
            return $newCat->id;
        }

        return null;
    }

    /**
     * Memperbarui kalkulasi spent_amount_minor seluruh pos anggaran aktif di ruang kerja.
     */
    public function syncActiveBudgets(string $tenantId): void
    {
        try {
            $budgets = FinanceBudget::where('tenant_id', $tenantId)
                ->where('status', 'active')
                ->get();

            foreach ($budgets as $b) {
                // Abaikan anggaran yang periodenya sudah selesai / histori
                if (!$b->is_past) {
                    $b->recalculateSpentAmount();
                }
            }
        } catch (\Throwable $e) {
            // fail-safe logging without breaking transaction flow
            \Illuminate\Support\Facades\Log::warning('[TransactionService] Gagal sinkronisasi anggaran: ' . $e->getMessage());
        }
    }
}

<?php

namespace App\Modules\Pekan\Http\Controllers;

use App\Core\Applications\AppRegistry;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceAccount;
use App\Modules\Pekan\Models\FinanceCategory;
use App\Modules\Pekan\Models\FinanceReminder;
use App\Modules\Pekan\Models\FinanceReminderPayment;
use App\Modules\Pekan\Models\FinanceTransaction;
use App\Modules\Pekan\Services\AttachmentUploadService;
use App\Modules\Pekan\Services\TransactionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class ReminderController
{
    protected AttachmentUploadService $uploadService;
    protected TransactionService $transactionService;

    public function __construct(
        ?AttachmentUploadService $uploadService = null,
        ?TransactionService $transactionService = null
    ) {
        $this->uploadService = $uploadService ?: new AttachmentUploadService();
        $this->transactionService = $transactionService ?: new TransactionService();
    }

    public function index(Request $request): Response
    {
        $tenant = TenantContext::get();
        $user = $request->user();

        $reminders = FinanceReminder::with(['category', 'payments'])
            ->orderBy('due_date')
            ->get();

        $categories = FinanceCategory::where('is_active', true)
            ->where('category_type', 'expense')
            ->orderBy('name')
            ->get();

        $accounts = FinanceAccount::where('is_active', true)
            ->orderBy('name')
            ->get();

        $tenants = $user ? $user->getActiveTenants() : [];

        // Transaksi pengeluaran yang belum ditautkan ke pembayaran tagihan mana pun.
        $claimedIds = FinanceReminderPayment::whereNotNull('transaction_id')->pluck('transaction_id');
        $transactions = FinanceTransaction::with(['category', 'account'])
            ->where('type', 'expense')
            ->whereNotIn('id', $claimedIds)
            ->orderByDesc('transaction_date')
            ->orderByDesc('created_at')
            ->limit(200)
            ->get()
            ->map(fn (FinanceTransaction $tx) => [
                'id' => $tx->id,
                'transaction_date' => optional($tx->transaction_date)->toDateString(),
                'merchant_name' => $tx->merchant_name,
                'description' => $tx->description,
                'amount_minor' => (int) $tx->amount_minor,
                'category_id' => $tx->category_id,
                'account_id' => $tx->account_id,
                'category_name' => $tx->category?->name,
                'account_name' => $tx->account?->name,
            ])->values();

        return Inertia::render('Pekan/Reminders/Index', [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
                'has_mfa' => (bool) $user->mfaMethods()->where('is_verified', true)->exists(),
            ] : null,
            'tenant' => $tenant,
            'tenants' => $tenants,
            'apps' => AppRegistry::all(),
            'reminders' => $reminders,
            'categories' => $categories,
            'accounts' => $accounts,
            'transactions' => $transactions,
        ]);
    }

    public function create(Request $request, ?string $tenantSlug = null): Response
    {
        $tenant = TenantContext::get();
        $user = $request->user();

        $categories = FinanceCategory::where('is_active', true)
            ->where('category_type', 'expense')
            ->orderBy('name')
            ->get();

        $tenants = $user ? $user->getActiveTenants() : [];

        return Inertia::render('Pekan/Reminders/Create', [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
                'has_mfa' => (bool) $user->mfaMethods()->where('is_verified', true)->exists(),
            ] : null,
            'tenant' => $tenant,
            'tenants' => $tenants,
            'apps' => AppRegistry::all(),
            'categories' => $categories,
        ]);
    }

    public function store(Request $request, ?string $tenantSlug = null): RedirectResponse
    {
        $tenant = TenantContext::get();

        $validated = $request->validate([
            'is_installment' => 'nullable|boolean',
            'category_id' => 'nullable|string',
            'title' => 'required|string|max:150',
            'amount_minor' => 'required|integer|min:1',
            'due_date' => 'required|date',
            'repeat_interval' => 'required|in:once,daily,weekly,monthly,yearly',
            'total_tenor' => 'nullable|integer|min:1',
            'current_tenor' => 'nullable|integer|min:1',
            'description' => 'nullable|string|max:500',
            'images' => 'nullable|array',
            'images.*' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        $uploadedImages = [];
        if ($request->hasFile('images')) {
            $uploadedImages = $this->uploadService->uploadMultiple($request->file('images'), 'reminders');
        }

        $isInstallment = $request->boolean('is_installment');

        $reminder = new FinanceReminder();
        $reminder->id = (string) Str::uuid();
        $reminder->tenant_id = $tenant->id;
        $reminder->category_id = $validated['category_id'] ?? null;
        $reminder->title = $validated['title'];
        $reminder->amount_minor = $validated['amount_minor'];
        $reminder->currency = 'IDR';
        $reminder->due_date = $validated['due_date'];
        $reminder->repeat_interval = $validated['repeat_interval'];
        $reminder->total_tenor = $isInstallment ? ($validated['total_tenor'] ?? null) : null;
        $reminder->current_tenor = $isInstallment ? ($validated['current_tenor'] ?? 1) : null;
        $reminder->description = $validated['description'] ?? null;
        $reminder->images = $uploadedImages;
        $reminder->status = 'pending';
        $reminder->created_by = auth()->id();
        $reminder->save();

        $slug = $tenant?->slug ?: $tenantSlug;
        return redirect("/t/{$slug}/apps/pekan/reminders")
            ->with('status', 'Pengingat tagihan berhasil dijadwalkan.');
    }

    public function edit(Request $request, string $tenantSlug, string $id): Response
    {
        $tenant = TenantContext::get();
        $user = $request->user();
        $reminderId = $request->route('id') ?: $id;
        $reminder = FinanceReminder::findOrFail($reminderId);

        $categories = FinanceCategory::where('is_active', true)
            ->where('category_type', 'expense')
            ->orderBy('name')
            ->get();

        $tenants = $user ? $user->getActiveTenants() : [];

        return Inertia::render('Pekan/Reminders/Edit', [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
            ] : null,
            'tenant' => $tenant,
            'tenants' => $tenants,
            'apps' => AppRegistry::all(),
            'reminder' => $reminder,
            'categories' => $categories,
        ]);
    }

    public function update(Request $request, string $tenantSlug, string $id): RedirectResponse
    {
        $reminderId = $request->route('id') ?: $id;
        $reminder = FinanceReminder::findOrFail($reminderId);

        $validated = $request->validate([
            'is_installment' => 'nullable|boolean',
            'category_id' => 'nullable|string',
            'title' => 'required|string|max:150',
            'amount_minor' => 'required|integer|min:1',
            'due_date' => 'required|date',
            'repeat_interval' => 'required|in:once,daily,weekly,monthly,yearly',
            'total_tenor' => 'nullable|integer|min:1',
            'current_tenor' => 'nullable|integer|min:1',
            'description' => 'nullable|string|max:500',
            'images' => 'nullable|array',
            'images.*' => 'nullable|image|mimes:jpg,jpeg,png,webp|max:5120',
            'existing_images' => 'nullable|string',
        ]);

        // Hanya pertahankan gambar yang memang sudah terlampir pada catatan ini; URL kiriman klien
        // tidak boleh menghapus berkas lain (path traversal / lampiran tenant lain).
        $existingImages = [];
        if ($request->filled('existing_images')) {
            $decoded = json_decode($request->input('existing_images'), true);
            $ownUrls = is_array($reminder->images) ? array_column($reminder->images, 'url') : [];
            if (is_array($decoded)) {
                $existingImages = array_values(array_filter(
                    $decoded,
                    fn ($img) => is_array($img) && in_array($img['url'] ?? null, $ownUrls, true)
                ));
            }
        }

        $newImages = [];
        if ($request->hasFile('images')) {
            $newImages = $this->uploadService->uploadMultiple($request->file('images'), 'reminders');
        }

        $allImages = array_merge($existingImages, $newImages);

        $isInstallment = $request->boolean('is_installment');

        $reminderData = [
            'category_id' => $validated['category_id'] ?? null,
            'title' => $validated['title'],
            'amount_minor' => $validated['amount_minor'],
            'due_date' => $validated['due_date'],
            'repeat_interval' => $validated['repeat_interval'],
            'total_tenor' => $isInstallment ? ($validated['total_tenor'] ?? null) : null,
            'current_tenor' => $isInstallment ? ($validated['current_tenor'] ?? 1) : null,
            'description' => $validated['description'] ?? null,
            'images' => $allImages,
        ];

        $reminder->update($reminderData);

        $tenant = TenantContext::get();
        $slug = $tenant?->slug ?: $tenantSlug;
        return redirect("/t/{$slug}/apps/pekan/reminders")
            ->with('status', 'Pengingat tagihan berhasil diperbarui.');
    }

    public function destroy(Request $request, string $tenantSlug, string $id): RedirectResponse
    {
        $reminderId = $request->route('id') ?: $id;
        $reminder = FinanceReminder::findOrFail($reminderId);

        if (is_array($reminder->images)) {
            foreach ($reminder->images as $img) {
                if (isset($img['url'])) {
                    $this->uploadService->deleteFile($img['url']);
                }
            }
        }

        $reminder->delete();

        $tenant = TenantContext::get();
        $slug = $tenant?->slug ?: $tenantSlug;
        return redirect("/t/{$slug}/apps/pekan/reminders")
            ->with('status', 'Pengingat tagihan berhasil dihapus.');
    }

    public function pay(Request $request, string $tenantSlug, string $id): JsonResponse|RedirectResponse
    {
        $tenant = TenantContext::get();
        $slug = $tenant?->slug ?: $tenantSlug;
        $tenantId = TenantContext::id() ?: $tenant?->id;
        $reminderId = $request->route('id') ?: $id;
        $reminder = FinanceReminder::findOrFail($reminderId);

        // Inertia mengirim X-Requested-With, tetapi wajib dibalas redirect Inertia, bukan JSON.
        $wantsJson = !$request->header('X-Inertia') && ($request->wantsJson() || $request->ajax());

        $validated = $request->validate([
            'payment_mode' => 'nullable|in:manual,existing',
            'transaction_id' => 'nullable|required_if:payment_mode,existing|string',
            'payment_date' => 'required|date',
            'amount_minor' => 'required|integer|min:1',
            'account_id' => 'nullable|string',
            'category_id' => 'nullable|string',
            'notes' => 'nullable|string|max:500',
            'images' => 'nullable|array',
            'images.*' => 'nullable|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ]);

        $existingTx = null;
        if (($validated['payment_mode'] ?? 'manual') === 'existing') {
            $existingTx = FinanceTransaction::find($validated['transaction_id']);
            $alreadyLinked = $existingTx && FinanceReminderPayment::where('transaction_id', $existingTx->id)->exists();
            if (!$existingTx || $alreadyLinked) {
                $message = $alreadyLinked
                    ? 'Transaksi ini sudah ditautkan ke pembayaran tagihan lain.'
                    : 'Transaksi yang dipilih tidak ditemukan di ruang ini.';

                if ($wantsJson) {
                    return response()->json(['success' => false, 'message' => $message, 'errors' => ['transaction_id' => [$message]]], 422);
                }

                return back()->withErrors(['transaction_id' => $message])->withInput();
            }
        }

        $uploadedImages = [];
        if ($request->hasFile('images')) {
            $uploadedImages = $this->uploadService->uploadMultiple($request->file('images'), 'reminders');
        }

        [$payment, $transaction] = DB::connection('pekan')->transaction(function () use ($reminder, $validated, $uploadedImages, $tenantId, $existingTx) {
            // Resolusi Kategori Pengeluaran
            $categoryId = $validated['category_id'] ?? $reminder->category_id;
            $paymentAmount = (int) $validated['amount_minor'];
            $paymentDate = $validated['payment_date'];

            if ($existingTx !== null) {
                // 1a. Pakai transaksi yang sudah tercatat: tidak ada entri kas baru.
                $transaction = $existingTx;
                $paymentDate = optional($existingTx->transaction_date)->toDateString() ?: $paymentDate;
                $paymentAmount = (int) $existingTx->amount_minor;
                if (empty($reminder->category_id) && !empty($existingTx->category_id)) {
                    $reminder->category_id = $existingTx->category_id;
                }
                $paymentImages = $uploadedImages !== [] ? $uploadedImages : (is_array($existingTx->images) ? $existingTx->images : []);
            } else {
                // Resolusi Akun Kas Sumber Dana
                $accountId = $validated['account_id'] ?? null;
                $account = $accountId ? FinanceAccount::find($accountId) : FinanceAccount::first();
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
                        'created_by' => auth()->id(),
                    ]);
                }

                // 1b. Buat transaksi pengeluaran otomatis di buku kas
                $txDescription = 'Pembayaran Tagihan: ' . $reminder->title;
                if (!empty($reminder->total_tenor)) {
                    $txDescription .= ' (Tenor ' . ($reminder->current_tenor ?: 1) . '/' . $reminder->total_tenor . ')';
                }

                $txData = [
                    'type' => 'expense',
                    'amount_minor' => $paymentAmount,
                    'transaction_date' => $paymentDate,
                    'category_id' => $categoryId,
                    'account_id' => $account->id,
                    'payment_method' => $account->name,
                    'merchant_name' => $reminder->title,
                    'description' => $txDescription,
                    'notes' => $validated['notes'] ?? ('Pembayaran tagihan ' . $reminder->title),
                    'images' => $uploadedImages,
                ];

                // Buat baris rincian item transaksi agar tampil komprehensif di mutasi transaksi
                $txItems = [
                    [
                        'item_name' => $reminder->title,
                        'quantity' => 1,
                        'price_minor' => $paymentAmount,
                        'discount_minor' => 0,
                        'total_minor' => $paymentAmount,
                        'notes' => $validated['notes'] ?? null,
                    ]
                ];

                $transaction = $this->transactionService->createTransaction($txData, $txItems, $uploadedImages);
                $paymentImages = $uploadedImages;

                // Jika tagihan semula belum punya kategori namun saat bayar dipilih kategori, simpan ke tagihan
                if (empty($reminder->category_id) && !empty($categoryId)) {
                    $reminder->category_id = $categoryId;
                }
            }

            // 2. Catat riwayat pembayaran tagihan dengan foreign key ke transaksi
            $payment = FinanceReminderPayment::create([
                'id' => (string) Str::uuid(),
                'tenant_id' => $tenantId,
                'reminder_id' => $reminder->id,
                'transaction_id' => $transaction->id,
                'amount_minor' => $paymentAmount,
                'currency' => 'IDR',
                'payment_date' => $paymentDate,
                'tenor_number' => $reminder->current_tenor,
                'notes' => $validated['notes'] ?? null,
                'images' => $paymentImages,
                'created_by' => auth()->id(),
            ]);

            // 3. Update status tagihan atau kemajuan tenor
            if (!empty($reminder->total_tenor)) {
                if ($reminder->current_tenor >= $reminder->total_tenor) {
                    $reminder->status = 'paid';
                } else {
                    $reminder->current_tenor = $reminder->current_tenor + 1;
                    try {
                        $dueDate = \Carbon\Carbon::parse($reminder->due_date);
                        $reminder->due_date = match ($reminder->repeat_interval) {
                            'weekly' => $dueDate->addWeek()->toDateString(),
                            'yearly' => $dueDate->addYear()->toDateString(),
                            default => $dueDate->addMonth()->toDateString(),
                        };
                    } catch (\Throwable) {
                        // Abaikan jika parsing tanggal terkendala
                    }
                }
            } elseif ($reminder->repeat_interval === 'once') {
                $reminder->status = 'paid';
            } else {
                try {
                    $dueDate = \Carbon\Carbon::parse($reminder->due_date);
                    $reminder->due_date = match ($reminder->repeat_interval) {
                        'daily' => $dueDate->addDay()->toDateString(),
                        'weekly' => $dueDate->addWeek()->toDateString(),
                        'yearly' => $dueDate->addYear()->toDateString(),
                        default => $dueDate->addMonth()->toDateString(),
                    };
                } catch (\Throwable) {
                    // Abaikan
                }
            }

            $reminder->save();

            return [$payment, $transaction];
        });

        if ($wantsJson) {
            return response()->json([
                'success' => true,
                'message' => 'Pembayaran tagihan berhasil dicatat dan otomatis masuk ke daftar transaksi.',
                'payment' => $payment,
                'transaction_id' => $transaction->id,
            ]);
        }

        return redirect("/t/{$slug}/apps/pekan/reminders")
            ->with('status', 'Pembayaran tagihan berhasil dicatat dan otomatis masuk ke daftar transaksi.');
    }
}

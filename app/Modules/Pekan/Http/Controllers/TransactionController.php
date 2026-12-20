<?php

namespace App\Modules\Pekan\Http\Controllers;

use App\Core\Applications\AppRegistry;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceAccount;
use App\Modules\Pekan\Models\FinanceCategory;
use App\Modules\Pekan\Models\FinanceTransaction;
use App\Modules\Pekan\Services\AttachmentUploadService;
use App\Modules\Pekan\Services\TransactionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TransactionController
{
    public function __construct(
        protected TransactionService $transactionService
    ) {}

    /**
     * Lampiran transaksi lama bisa masih tersimpan dengan URL publik /uploads/...; arahkan ke rute privat.
     */
    private function resolveAttachmentUrl(?string $url): ?string
    {
        if (!$url || !preg_match('#^/uploads/([^/]+)/([^/]+)$#', $url, $m)) {
            return $url;
        }

        $tenant = TenantContext::get();
        $isAllowedFolder = in_array($m[1], ['transactions', 'reminders', 'savings', 'receipts', 'attachments'], true);
        $path = storage_path("app/private/tenants/{$tenant?->id}/uploads/{$m[1]}/{$m[2]}");

        return ($tenant && $isAllowedFolder && is_file($path))
            ? "/t/{$tenant->slug}/files/{$m[1]}/{$m[2]}"
            : $url;
    }

    private function resolveImages($images): ?array
    {
        if (!is_array($images)) {
            return $images;
        }

        return array_map(function ($img) {
            if (is_array($img) && isset($img['url'])) {
                $img['url'] = $this->resolveAttachmentUrl($img['url']);
            }
            return $img;
        }, $images);
    }

    public function index(Request $request): Response
    {
        $tenant = TenantContext::get();
        $user = $request->user();

        $query = FinanceTransaction::with(['category', 'items', 'account'])
            ->orderByDesc('transaction_date')
            ->orderByDesc('created_at');

        if ($request->filled('type') && $request->type !== 'all') {
            $query->where('type', $request->type);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', '%' . $search . '%')
                  ->orWhere('merchant_name', 'like', '%' . $search . '%')
                  ->orWhere('id', 'like', '%' . $search . '%');
            });
        }

        $transactions = $query->paginate(20)->withQueryString();
        $transactions->getCollection()->transform(function (FinanceTransaction $tx) {
            $tx->images = $this->resolveImages($tx->images);
            return $tx;
        });

        return Inertia::render('Pekan/Transactions/Index', [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
                'has_mfa' => (bool) $user->mfaMethods()->where('is_verified', true)->exists(),
            ] : null,
            'tenant' => $tenant,
            'tenants' => $user ? $user->getActiveTenants() : [],
            'apps' => AppRegistry::all(),
            'transactions' => $transactions->items(),
            'totalCount' => $transactions->total(),
            'pagination' => [
                'current_page' => $transactions->currentPage(),
                'last_page' => $transactions->lastPage(),
                'per_page' => $transactions->perPage(),
                'total' => $transactions->total(),
                'from' => $transactions->firstItem(),
                'to' => $transactions->lastItem(),
            ],
            'filters' => [
                'search' => $request->input('search', ''),
                'type' => $request->input('type', 'all'),
            ],
        ]);
    }

    public function create(Request $request, ?string $tenantSlug = null): Response
    {
        $tenant = TenantContext::get();
        $user = $request->user();

        $categories = FinanceCategory::where('is_active', true)->get();
        $accounts = FinanceAccount::where('is_active', true)->orderBy('name')->get();

        $tenants = $user ? $user->getActiveTenants() : [];

        return Inertia::render('Pekan/Transactions/Create', [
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
            'accounts' => $accounts,
        ]);
    }

    public function store(Request $request, ?string $tenantSlug = null): RedirectResponse
    {
        $validated = $request->validate([
            'account_id' => 'nullable|string',
            'category_id' => 'nullable|string',
            'type' => 'required|in:income,expense,savings',
            'amount_minor' => 'required|integer|min:1',
            'transaction_date' => 'required|date',
            'description' => 'required|string|max:255',
            'merchant_name' => 'nullable|string|max:200',
            'receipt_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'items' => 'nullable|array',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.price_minor' => 'required|integer|min:0',
            'items.*.discount_minor' => 'nullable|integer|min:0',
            'items.*.total_minor' => 'nullable|integer|min:0',
            'items.*.notes' => 'nullable|string',
            'images' => 'nullable|array|max:8',
            'images.*' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ]);

        if (empty($validated['account_id'])) {
            $defaultAccount = FinanceAccount::first();
            $validated['account_id'] = $defaultAccount?->id;
        }

        $items = $request->input('items', []);
        $images = $request->hasFile('images')
            ? app(AttachmentUploadService::class)->uploadMultiple($request->file('images'), 'transactions')
            : null;

        $this->transactionService->createTransaction($validated, $items, $images);

        $tenant = TenantContext::get();
        $slug = $tenant?->slug ?: $tenantSlug;
        return redirect("/t/{$slug}/apps/pekan/transactions")
            ->with('status', 'Transaksi berhasil disimpan.');
    }

    public function show(Request $request, ?string $tenantSlug = null, ?string $id = null): Response
    {
        $tenant = TenantContext::get();
        $user = $request->user();
        $resolvedId = $id ?: $request->route('id') ?: $tenantSlug;
        $transaction = FinanceTransaction::with(['category', 'items', 'attachments', 'account'])
            ->findOrFail($resolvedId);
        $transaction->images = $this->resolveImages($transaction->images);

        $tenants = $user ? $user->getActiveTenants() : [];

        return Inertia::render('Pekan/Transactions/Detail', [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
            ] : null,
            'tenant' => $tenant,
            'tenants' => $tenants,
            'apps' => AppRegistry::all(),
            'transaction' => $transaction,
        ]);
    }

    public function edit(Request $request, ?string $tenantSlug = null, ?string $id = null): Response
    {
        $tenant = TenantContext::get();
        $user = $request->user();
        $resolvedId = $id ?: $request->route('id') ?: $tenantSlug;
        $transaction = FinanceTransaction::with(['category', 'items'])->findOrFail($resolvedId);

        $categories = FinanceCategory::where('is_active', true)->get();
        $accounts = FinanceAccount::where('is_active', true)->orderBy('name')->get();
        $tenants = $user ? $user->getActiveTenants() : [];

        return Inertia::render('Pekan/Transactions/Edit', [
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
            ] : null,
            'tenant' => $tenant,
            'tenants' => $tenants,
            'apps' => AppRegistry::all(),
            'categories' => $categories,
            'accounts' => $accounts,
            'transaction' => $transaction,
        ]);
    }

    public function update(Request $request, ?string $tenantSlug = null, ?string $id = null): RedirectResponse
    {
        $resolvedId = $id ?: $request->route('id') ?: $tenantSlug;
        $transaction = FinanceTransaction::findOrFail($resolvedId);

        $validated = $request->validate([
            'account_id' => 'nullable|string',
            'category_id' => 'nullable|string',
            'type' => 'required|in:income,expense,savings',
            'amount_minor' => 'required|integer|min:1',
            'transaction_date' => 'required|date',
            'description' => 'required|string|max:255',
            'merchant_name' => 'nullable|string|max:200',
            'receipt_number' => 'nullable|string|max:100',
            'notes' => 'nullable|string',
            'items' => 'nullable|array',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.price_minor' => 'required|integer|min:0',
            'items.*.discount_minor' => 'nullable|integer|min:0',
            'items.*.total_minor' => 'nullable|integer|min:0',
            'items.*.notes' => 'nullable|string',
            'subtotal_minor' => 'nullable|integer|min:0',
            'tax_minor' => 'nullable|integer|min:0',
            'service_charge_minor' => 'nullable|integer|min:0',
            'receipt_discount_minor' => 'nullable|integer|min:0',
            'images' => 'nullable|array|max:8',
            'images.*' => 'file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
            'existing_images' => 'nullable|json',
        ]);

        $items = $request->input('items', []);
        $images = $transaction->images ?? [];
        if ($request->filled('existing_images')) {
            $retainedIds = json_decode($validated['existing_images'], true);
            if (!is_array($retainedIds)) abort(422, 'Daftar lampiran tidak valid.');
            $images = array_values(array_filter($images, fn ($image) => in_array($image['id'], $retainedIds, true)));
        }
        if ($request->hasFile('images')) {
            $images = array_merge($images, app(AttachmentUploadService::class)->uploadMultiple($request->file('images'), 'transactions'));
        }
        $this->transactionService->updateTransaction($transaction, $validated, $items, $images);

        $tenant = TenantContext::get();
        $slug = $tenant?->slug ?: $tenantSlug ?: session('current_tenant_slug');
        return redirect("/t/{$slug}/apps/pekan/transactions/{$transaction->id}")
            ->with('status', 'Transaksi berhasil diperbarui.');
    }

    public function destroy(Request $request, ?string $tenantSlug = null, ?string $id = null): RedirectResponse
    {
        $resolvedId = $id ?: $request->route('id') ?: $tenantSlug;
        $transaction = FinanceTransaction::findOrFail($resolvedId);

        $this->transactionService->deleteTransaction($transaction);

        $tenant = TenantContext::get();
        $slug = $tenant?->slug ?: $tenantSlug ?: session('current_tenant_slug');
        return redirect("/t/{$slug}/apps/pekan/transactions")
            ->with('status', 'Transaksi berhasil dihapus.');
    }
}

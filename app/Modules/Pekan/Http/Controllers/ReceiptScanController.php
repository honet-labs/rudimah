<?php

namespace App\Modules\Pekan\Http\Controllers;

use App\Core\AI\Models\TenantAiSetting;
use App\Core\AI\Services\PlatformAiService;
use App\Core\Applications\AppRegistry;
use App\Core\Audit\AuditLogger;
use App\Core\Tenancy\TenantContext;
use App\Modules\Pekan\Models\FinanceAccount;
use App\Modules\Pekan\Models\FinanceCategory;
use App\Modules\Pekan\Models\FinanceReceiptScan;
use App\Modules\Pekan\Services\ReceiptOcrService;
use App\Modules\Pekan\Services\TransactionService;
use App\Shared\Helpers\MoneyHelper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ReceiptScanController
{
    public function __construct(
        protected ReceiptOcrService $ocrService,
        protected TransactionService $transactionService
    ) {}

    public function index(Request $request, ?string $tenantSlug = null): Response
    {
        $tenant = TenantContext::get();
        $user = $request->user();

        PlatformAiService::applyRuntimeConfig();
        $platformSettings = PlatformAiService::getSettings();
        $activePlatformProvider = $platformSettings['active_provider'] ?? config('rudimah.ai.default_provider', 'gemini');
        $activeProviderDetails = $platformSettings['providers'][$activePlatformProvider] ?? [];

        $tenantSetting = $tenant ? TenantAiSetting::where('tenant_id', $tenant->id)->first() : null;
        $hasCustomKey = !empty($tenantSetting?->api_key_encrypted) && !empty($tenantSetting?->api_key);
        $isUsingCustom = $hasCustomKey && !empty($tenantSetting?->provider);

        // 100% Menggunakan Penyedia dan Model AI yang Sama Persis dengan Chat Asisten
        $effectiveProvider = $isUsingCustom ? $tenantSetting->provider : $activePlatformProvider;
        $effectiveNormalized = (strtolower($effectiveProvider) === 'ninerouter') ? '9router' : strtolower($effectiveProvider);
        $activeDetails = $isUsingCustom ? [] : ($platformSettings['providers'][$effectiveNormalized] ?? []);

        $effectiveModel = $isUsingCustom
            ? ($tenantSetting->model ?: ($activeDetails['model'] ?? ''))
            : ($activeDetails['model'] ?? config("rudimah.ai.{$effectiveNormalized}_model", ''));

        $providerNames = [
            'openai' => 'OpenAI',
            'gemini' => 'Google Gemini',
            'claude' => 'Anthropic Claude',
            '9router' => '9Router AI Gateway',
            'hermes' => 'Hermes Agent',
            'openclaw' => 'OpenClaw Agent',
        ];

        try {
            $categories = FinanceCategory::where('is_active', true)
                ->where('category_type', 'expense')
                ->orderBy('name')
                ->get();
            $accounts = FinanceAccount::where('is_active', true)
                ->orderBy('name')
                ->get();
        } catch (\Throwable) {
            $categories = collect();
            $accounts = collect();
        }

        // Draf struk yang dikirim dari chat (human-in-the-loop: tetap ditinjau sebelum disimpan).
        $initialScan = null;
        $initialScanId = $request->query('scan_id');
        if (is_string($initialScanId) && $initialScanId !== '') {
            $scan = FinanceReceiptScan::whereKey($initialScanId)->first();
            $isOwner = $scan && ($scan->created_by === $user?->id || $user?->is_super_admin);
            if ($isOwner && $scan->status === 'pending_review' && is_array($scan->extracted_json)) {
                $extracted = $scan->extracted_json;
                $images = is_array($scan->images) ? $scan->images : ($extracted['_receipt_images'] ?? []);
                $initialScan = [
                    'id' => $scan->id,
                    'images' => $images,
                    'extracted' => $extracted,
                ];
            }
        }

        return Inertia::render('Pekan/ReceiptScan/Index', [
            'initial_scan' => $initialScan,
            'user' => $user ? [
                'id' => $user->id,
                'name' => $user->full_name,
                'email' => $user->email,
                'has_mfa' => (bool) $user->mfaMethods()->where('is_verified', true)->exists(),
            ] : null,
            'tenant' => $tenant,
            'tenants' => $user ? $user->getActiveTenants() : [],
            'apps' => AppRegistry::all(),
            'categories' => $categories,
            'accounts' => $accounts,
            'ai_engine' => [
                'provider' => $effectiveNormalized,
                'provider_name' => $providerNames[$effectiveNormalized] ?? strtoupper($effectiveNormalized),
                'model' => $effectiveModel,
                'is_configured' => $isUsingCustom ? true : ($activeDetails['is_configured'] ?? false),
                'is_custom' => $isUsingCustom,
            ],
        ]);
    }

    public function upload(Request $request, ?string $tenantSlug = null): JsonResponse
    {
        $request->validate([
            'receipt_file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:10240',
        ]);

        try {
            $scan = $this->ocrService->processUpload($request->file('receipt_file'));

            return response()->json([
                'success' => true,
                'scan_id' => $scan->id,
                'extracted' => $scan->extracted_json,
                'images' => $scan->images ?: ($scan->extracted_json['_receipt_images'] ?? []),
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[ReceiptScanController] Gagal memproses berkas struk: ' . $e->getMessage(), [
                'exception' => $e,
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Gagal memproses struk belanja. Pastikan berkas struk terbaca jelas dan model AI vision aktif.',
            ], 422);
        }
    }

    public function confirm(Request $request, ?string $tenantSlug = null): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'scan_id' => 'required|uuid',
            'description' => 'nullable|string|max:255',
            'merchant_name' => 'required|string|max:200',
            'receipt_number' => 'nullable|string|max:100',
            'transaction_date' => 'required|date_format:Y-m-d',
            'category_id' => 'nullable|string',
            'account_id' => 'nullable|string',
            'subtotal_minor' => 'required|integer|min:0',
            'tax_minor' => 'nullable|integer|min:0',
            'service_charge_minor' => 'nullable|integer|min:0',
            'discount_minor' => 'nullable|integer|min:0',
            'total_minor' => 'required|integer|min:1',
            'notes' => 'nullable|string|max:500',
            'items' => 'nullable|array',
            'items.*.item_name' => 'required|string|max:255',
            'items.*.quantity' => 'nullable|numeric|min:0.01',
            'items.*.price_minor' => 'nullable|integer|min:0',
            'items.*.discount_minor' => 'nullable|integer|min:0',
            'items.*.total_minor' => 'nullable|integer|min:0',
            'images' => 'nullable|array',
        ]);

        return DB::connection('pekan')->transaction(function () use ($request, $validated, $tenantSlug) {
            return $this->persistConfirmation($request, $validated, $tenantSlug);
        });
    }

    private function persistConfirmation(Request $request, array $validated, ?string $tenantSlug): JsonResponse|RedirectResponse
    {
        $scan = FinanceReceiptScan::whereKey($validated['scan_id'])->lockForUpdate()->firstOrFail();
        if ($scan->created_by !== $request->user()?->id && !$request->user()?->is_super_admin) {
            throw ValidationException::withMessages(['scan_id' => 'Draf struk ini bukan milik Anda.']);
        }
        if ($scan->status !== 'pending_review') {
            throw ValidationException::withMessages(['scan_id' => 'Struk sudah disimpan atau tidak siap diverifikasi.']);
        }
        $tenant = TenantContext::get();
        $slug = $tenant?->slug ?: $tenantSlug;

        // 1. Resolve Rekening Akun di latar belakang
        $accountId = $validated['account_id'] ?? null;
        if (empty($accountId)) {
            $defaultAccount = FinanceAccount::where('is_active', true)->first() ?: FinanceAccount::first();
            $accountId = $defaultAccount ? $defaultAccount->id : 'default-account';
        }

        // 2. Resolve Kategori
        $categoryId = $validated['category_id'] ?? null;
        if (empty($categoryId)) {
            $defaultCategory = FinanceCategory::where('is_active', true)
                ->where('category_type', 'expense')
                ->first();
            $categoryId = $defaultCategory?->id;
        }

        $totalMinor = (int) $validated['total_minor'];
        $subtotalMinor = (int) ($validated['subtotal_minor'] ?? $totalMinor);
        $taxMinor = (int) ($validated['tax_minor'] ?? 0);
        $discountMinor = (int) ($validated['discount_minor'] ?? 0);
        $serviceChargeMinor = (int) ($validated['service_charge_minor'] ?? 0);
        // Total tercetak di struk adalah sumber kebenaran: pembulatan/potongan khusus sering
        // membuat subtotal + pajak + layanan - diskon berbeda. Jangan blokir penyimpanan.

        $description = !empty($validated['description'])
            ? trim($validated['description'])
            : trim($validated['merchant_name']);

        $txData = [
            'account_id' => $accountId,
            'category_id' => $categoryId,
            'type' => 'expense',
            'amount_minor' => $totalMinor,
            'currency' => 'IDR',
            'transaction_date' => $validated['transaction_date'],
            'description' => $description,
            'merchant_name' => $validated['merchant_name'],
            'receipt_number' => $validated['receipt_number'] ?? null,
            'subtotal_minor' => $subtotalMinor,
            'tax_minor' => $taxMinor,
            'service_charge_minor' => $serviceChargeMinor,
            'receipt_discount_minor' => $discountMinor,
            'notes' => $validated['notes'] ?? 'Diverifikasi dari pemindaian struk OCR',
        ];

        $items = $validated['items'] ?? [];

        // Lampiran hanya dari scan server yang telah dibatasi tenant aktif.
        $receiptImages = $scan->images ?: ($scan->extracted_json['_receipt_images'] ?? []);

        $transaction = $this->transactionService->createTransaction($txData, $items, $receiptImages);

        // 3. Tandai status scan OCR sebagai confirmed
        $scan->update(['status' => 'confirmed']);

        AuditLogger::log('ocr_receipt_confirmed', 'finance_transactions', $transaction->id, null, [
            'scan_id' => $validated['scan_id'] ?? null,
            'total_minor' => $totalMinor,
            'merchant' => $validated['merchant_name'],
        ]);

        $formattedTotal = MoneyHelper::formatIdr($totalMinor);
        $successMsg = "Transaksi belanja '{$validated['merchant_name']}' ({$formattedTotal}) berhasil diverifikasi dan disimpan.";

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => $successMsg,
                'transaction_id' => $transaction->id,
                'redirect_url' => "/t/{$slug}/apps/pekan/transactions",
            ]);
        }

        return redirect("/t/{$slug}/apps/pekan/transactions")
            ->with('status', $successMsg);
    }
}

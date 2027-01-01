<script setup lang="ts">
import { ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import RudimahAppShell from '../../../layouts/RudimahAppShell.vue';
import RdPageHeader from '../../../design-system/RdPageHeader.vue';
import RdCard from '../../../design-system/RdCard.vue';
import RdButton from '../../../design-system/RdButton.vue';
import RdInput from '../../../design-system/RdInput.vue';
import RdSelect from '../../../design-system/RdSelect.vue';
import RdTable from '../../../design-system/RdTable.vue';
import RdMoney from '../../../design-system/RdMoney.vue';
import RdDateTime from '../../../design-system/RdDateTime.vue';
import RdBadge from '../../../design-system/RdBadge.vue';
import RdModal from '../../../design-system/RdModal.vue';
import RdConfirmDialog from '../../../design-system/RdConfirmDialog.vue';
import RdEmptyState from '../../../design-system/RdEmptyState.vue';
import type { User, Tenant } from '../../../types/core';
import type { Transaction } from '../../../types/pekan';
import { formatQuantity } from '../../../utils/format';

interface PaginationMeta {
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  from: number | null;
  to: number | null;
}

const props = withDefaults(
  defineProps<{
    user: User;
    tenant: Tenant;
    transactions?: Transaction[];
    totalCount?: number;
    pagination?: PaginationMeta;
    filters?: {
      search?: string;
      type?: string;
    };
  }>(),
  {
    totalCount: 0,
    transactions: () => [],
  }
);

const searchQuery = ref(props.filters?.search || '');
const selectedType = ref(props.filters?.type || 'all');
const previewModalOpen = ref(false);
const previewImage = ref<{ url: string; title: string; images?: any[] }>({ url: '', title: '', images: [] });
const isDeleteDialogOpen = ref(false);
const isDeleting = ref(false);
const transactionToDelete = ref<Transaction | null>(null);


function openPreview(url: string, title: string, images?: any[]) {
  previewImage.value = { url, title, images: images || [] };
  previewModalOpen.value = true;
}

function confirmDelete(tx: Transaction) {
  transactionToDelete.value = tx;
  isDeleteDialogOpen.value = true;
}

function handleDelete() {
  if (!transactionToDelete.value) return;
  isDeleting.value = true;
  router.delete(`/t/${tenantSlug.value}/apps/pekan/transactions/${transactionToDelete.value.id}`, {
    preserveScroll: true,
    onSuccess: () => {
      isDeleteDialogOpen.value = false;
      transactionToDelete.value = null;
    },
    onFinish: () => {
      isDeleting.value = false;
    },
  });
}

const tenantSlug = computed(() => props.tenant?.slug || (props.tenant as any)?.code || '');

function applyFilter(page = 1) {
  router.get(
    `/t/${props.tenant.slug}/apps/pekan/transactions`,
    {
      search: searchQuery.value.trim() ? searchQuery.value.trim() : undefined,
      type: selectedType.value !== 'all' ? selectedType.value : undefined,
      page: page > 1 ? page : undefined,
    },
    {
      preserveState: true,
      preserveScroll: true,
    }
  );
}

function goToPage(page: number) {
  if (page < 1 || (props.pagination && page > props.pagination.last_page)) return;
  applyFilter(page);
}

const itemsModalOpen = ref(false);
const selectedTransactionForItems = ref<Transaction | null>(null);

function openItemsModal(tx: Transaction) {
  selectedTransactionForItems.value = tx;
  itemsModalOpen.value = true;
}

const typeOptions = [
  { label: 'Semua Jenis Mutasi', value: 'all' },
  { label: 'Pemasukan (Income)', value: 'income' },
  { label: 'Pengeluaran (Expense)', value: 'expense' },
  { label: 'Tabungan (Savings)', value: 'savings' },
];

const columns = [
  { key: 'id', label: 'ID', width: '95px' },
  { key: 'transaction_date', label: 'Tanggal Transaksi', width: '130px' },
  { key: 'merchant_name', label: 'Nama Merchant', width: '150px' },
  { key: 'description', label: 'Nama Transaksi' },
  { key: 'category_name', label: 'Kategori', width: '120px' },
  { key: 'type', label: 'Jenis Transaksi', width: '120px' },
  { key: 'payment_method', label: 'Metode Pembayaran', width: '150px' },
  { key: 'items', label: 'Item', width: '170px' },
  { key: 'quantity', label: 'Quantity', width: '80px', align: 'center' as const },
  { key: 'amount_minor', label: 'Nominal', width: '130px', align: 'right' as const },
  { key: 'images', label: 'Lampiran', width: '100px', align: 'center' as const },
  { key: 'actions', label: 'Aksi', width: '100px', align: 'center' as const },
];
</script>

<template>
  <RudimahAppShell :user="user" :tenant="tenant" app-key="pekan" app-name="PEKAN">
    <RdPageHeader
      title="Daftar Mutasi Transaksi"
      description="Pencatatan menyeluruh seluruh arus kas masuk, pengeluaran belanja, dan transfer internal"
      :breadcrumbs="[{ label: 'PEKAN', href: `/t/${tenant.slug}/apps/pekan/dashboard` }, { label: 'Transaksi' }]"
    >
      <template #actions>
        <a :href="`/t/${tenant.slug}/apps/pekan/receipt-scan`" data-testid="header-scan-struk">
          <RdButton variant="outline" size="sm" class="inline-flex items-center gap-1.5 !px-2 lg:!px-2.5" title="Pindai Struk" aria-label="Pindai struk">
            <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <rect x="3" y="3" width="7" height="7" rx="1" />
              <rect x="14" y="3" width="7" height="7" rx="1" />
              <rect x="3" y="14" width="7" height="7" rx="1" />
              <path stroke-linecap="round" stroke-linejoin="round" d="M14 14h3v3h-3zM20 14v3h-3M14 20h7" />
            </svg>
            <span class="hidden lg:inline">Pindai Struk</span>
          </RdButton>
        </a>
        <a :href="`/t/${tenant.slug}/apps/pekan/transactions/create`" data-testid="header-add-transaksi">
          <RdButton variant="primary" size="sm" class="inline-flex items-center gap-1.5 !px-2 lg:!px-2.5" title="Tambah Transaksi" aria-label="Tambah transaksi">
            <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
            </svg>
            <span class="hidden lg:inline">Tambah</span>
          </RdButton>
        </a>
      </template>
    </RdPageHeader>

    <!-- Bilah Filter & Pencarian -->
    <RdCard padding class="mb-4">
      <form @submit.prevent="applyFilter(1)" class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        <RdInput
          v-model="searchQuery"
          placeholder="Cari transaksi berdasarkan catatan..."
          @keyup.enter="applyFilter(1)"
        />
        <RdSelect
          v-model="selectedType"
          :options="typeOptions"
          @update:model-value="applyFilter(1)"
        />
        <div class="grid grid-cols-2 gap-2 sm:col-span-2 lg:col-span-1">
          <RdButton type="submit" variant="primary" size="md" class="h-11 whitespace-nowrap justify-center">
            Terapkan Filter
          </RdButton>
          <a :href="`/t/${tenant.slug}/apps/pekan/reports`" class="flex">
            <RdButton type="button" variant="outline" size="md" class="w-full h-11 whitespace-nowrap justify-center">
              Lihat Laporan
            </RdButton>
          </a>
        </div>
      </form>
    </RdCard>

    <!-- Konten Data Mutasi Transaksi -->
    <div v-if="transactions && transactions.length > 0">
      <!-- 1. Tampilan Layar Lebar & Desktop (Tabel Komprehensif 10 Kolom) -->
      <div class="hidden lg:block">
        <RdTable :columns="columns" :items="transactions">

          <template #id="{ value }">
            <code
              class="px-1.5 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 font-mono text-xs whitespace-nowrap select-all cursor-default"
              :title="value"
            >
              #{{ value && value.length > 8 ? value.substring(0, 8) : value }}
            </code>
          </template>

          <template #transaction_date="{ value }">
            <span class="text-xs text-slate-700 dark:text-slate-300">
              <RdDateTime :value="value" format="date" />
            </span>
          </template>

          <template #merchant_name="{ item }">
            <span class="text-slate-700 dark:text-slate-300 text-xs block truncate max-w-[150px]" :title="item.merchant_name || '-'">
              {{ item.merchant_name || '-' }}
            </span>
          </template>

          <template #description="{ item }">
            <span class="font-medium text-slate-800 dark:text-slate-100 text-xs block truncate max-w-[200px]" :title="item.description || '-'">
              {{ item.description ? item.description.replace(/^Struk Belanja:\s*/i, '') : '-' }}
            </span>
          </template>

          <template #category_name="{ value }">
            <span class="text-xs text-slate-700 dark:text-slate-300">
              {{ value || 'Tanpa Kategori' }}
            </span>
          </template>

          <template #type="{ value }">
            <span
              class="text-xs font-medium"
              :class="value === 'income' ? 'text-teal-700 dark:text-teal-400' : (value === 'savings' ? 'text-sky-700 dark:text-sky-400' : 'text-slate-700 dark:text-slate-300')"
            >
              {{ value === 'income' ? 'Pemasukan' : (value === 'savings' ? 'Tabungan' : 'Pengeluaran') }}
            </span>
          </template>

          <template #payment_method="{ item }">
            <span class="text-xs font-medium text-slate-700 dark:text-slate-300 whitespace-nowrap">
              {{ item.account?.name || item.payment_method || 'Kas Utama' }}
            </span>
          </template>

          <template #items="{ item }">
            <div v-if="item.items && item.items.length > 0" class="text-xs space-y-0.5 max-w-[170px]">
              <span class="text-slate-800 dark:text-slate-200 block truncate" :title="item.items[0].item_name">
                {{ item.items[0].item_name }}
              </span>
              <button
                v-if="item.items.length > 1"
                type="button"
                @click.stop="openItemsModal(item)"
                class="text-xs text-teal-700 dark:text-teal-400 hover:text-teal-800 dark:hover:text-teal-300 font-medium inline-flex items-center gap-1 hover:underline cursor-pointer group"
                title="Klik untuk melihat rincian seluruh item belanja"
              >
                <span>+{{ item.items.length - 1 }} item lainnya</span>
                <svg class="w-3 h-3 text-teal-600 group-hover:translate-x-0.5 transition-transform" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7" />
                </svg>
              </button>
            </div>
            <span v-else class="text-xs text-slate-500 dark:text-slate-400 block truncate max-w-[170px]">
              -
            </span>
          </template>

          <template #quantity="{ item }">
            <span v-if="item.items && item.items.length > 0" class="text-xs font-mono font-medium text-slate-700 dark:text-slate-300">
              {{ formatQuantity(item.items.reduce((acc: number, it: any) => acc + (Number(it.quantity) || 1), 0)) }}
            </span>
            <span v-else class="text-xs text-slate-500 dark:text-slate-400 font-mono">1</span>
          </template>

          <template #amount_minor="{ item }">
            <span
              class="text-xs whitespace-nowrap"
              :class="item.type === 'income' ? 'text-teal-800 dark:text-teal-300 font-bold' : 'text-slate-800 dark:text-slate-100 font-semibold'"
            >
              <RdMoney :amount-minor="item.amount_minor" :show-sign="item.type === 'income'" />
            </span>
          </template>

          <template #images="{ item }">
            <div v-if="item.images && item.images.length > 0" class="flex items-center justify-center">
              <button
                type="button"
                @click.stop="openPreview(item.images[0].url, `${item.merchant_name || item.description || 'Transaksi'} - Lampiran Struk`, item.images)"
                class="inline-flex items-center gap-1 px-2 py-1 rounded text-xs font-medium bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-teal-700 dark:text-teal-300 transition-colors border border-slate-200 dark:border-slate-700 hover:border-teal-500 cursor-pointer"
                title="Klik untuk melihat berkas lampiran"
              >
                <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                </svg>
                <span>Lihat{{ item.images.length > 1 ? ` (${item.images.length})` : '' }}</span>
              </button>
            </div>
            <span v-else class="text-xs text-slate-500 dark:text-slate-400">-</span>
          </template>

          <template #actions="{ item }">
            <div class="flex items-center justify-center gap-1">
              <a
                :href="`/t/${tenantSlug}/apps/pekan/transactions/${item.id}`"
                title="Rincian Transaksi"
                aria-label="Rincian transaksi"
                class="relative size-9 before:absolute before:-inset-1 before:content-[''] text-slate-500 hover:text-teal-700 dark:text-slate-400 dark:hover:text-teal-300 hover:bg-slate-100 dark:hover:bg-slate-800 rounded-md transition-colors inline-flex items-center justify-center"
              >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                </svg>
              </a>
              <a
                :href="`/t/${tenantSlug}/apps/pekan/transactions/${item.id}/edit`"
                title="Ubah Transaksi"
                aria-label="Ubah transaksi"
                class="relative size-9 before:absolute before:-inset-1 before:content-[''] text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800 rounded-md transition-colors inline-flex items-center justify-center"
              >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                </svg>
              </a>
              <button
                type="button"
                title="Hapus Transaksi"
                aria-label="Hapus transaksi"
                class="relative size-9 before:absolute before:-inset-1 before:content-[''] text-red-500 hover:text-red-700 dark:text-red-400 dark:hover:text-red-300 hover:bg-red-50 dark:hover:bg-red-950/30 rounded-md transition-colors inline-flex items-center justify-center cursor-pointer"
                @click.stop="confirmDelete(item)"
              >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                </svg>
              </button>
            </div>
          </template>
        </RdTable>
      </div>

      <!-- 2. Tampilan Khusus Mobile & Tablet (Kartu Ringkas Tanpa Scroll Horizontal) -->
      <div class="lg:hidden space-y-3 w-full">
        <article
          v-for="item in transactions"
          :key="item.id"
          class="rounded-lg border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900 overflow-hidden"
        >
          <div class="p-4 space-y-2.5">
            <!-- Judul transaksi & nominal utama -->
            <div class="flex items-start justify-between gap-3">
              <div class="min-w-0">
                <h4 class="text-sm font-semibold text-slate-900 dark:text-slate-100 leading-snug break-words">
                  {{ item.description ? item.description.replace(/^Struk Belanja:\s*/i, '') : (item.merchant_name || 'Transaksi') }}
                </h4>
                <p
                  v-if="item.merchant_name && item.merchant_name !== item.description"
                  class="mt-0.5 text-xs text-slate-500 dark:text-slate-400 truncate"
                >
                  {{ item.merchant_name }}
                </p>
              </div>
              <span
                class="shrink-0 text-base font-bold whitespace-nowrap"
                :class="item.type === 'income' ? 'text-teal-800 dark:text-teal-300' : 'text-slate-900 dark:text-slate-100'"
              >
                <RdMoney :amount-minor="item.amount_minor" :show-sign="item.type === 'income'" />
              </span>
            </div>

            <!-- Meta: jenis, tanggal, sumber dana, kategori -->
            <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-slate-500 dark:text-slate-400">
              <RdBadge :variant="item.type === 'income' ? 'success' : (item.type === 'savings' ? 'info' : 'neutral')">
                {{ item.type === 'income' ? 'Pemasukan' : (item.type === 'savings' ? 'Tabungan' : 'Pengeluaran') }}
              </RdBadge>
              <span><RdDateTime :value="item.transaction_date" format="date" /></span>
              <span class="truncate">{{ item.account?.name || item.payment_method || 'Kas Utama' }}</span>
              <span v-if="item.category_name" class="truncate">· {{ item.category_name }}</span>
            </div>

            <!-- Rincian barang ringkas, maksimal dua baris -->
            <div v-if="item.items && item.items.length > 0" class="text-xs text-slate-600 dark:text-slate-300 space-y-1">
              <div
                v-for="(it, idx) in item.items.slice(0, 2)"
                :key="idx"
                class="flex items-baseline justify-between gap-2"
              >
                <span class="truncate">
                  {{ it.item_name }}
                  <span class="text-slate-400 dark:text-slate-500">×{{ formatQuantity(it.quantity) }}</span>
                </span>
                <span class="shrink-0 font-medium text-slate-700 dark:text-slate-200">
                  <RdMoney :amount-minor="it.total_minor || ((it.price_minor || 0) * (Number(it.quantity) || 1))" />
                </span>
              </div>
              <button
                v-if="item.items.length > 2"
                type="button"
                class="text-xs font-medium text-teal-700 dark:text-teal-400 hover:underline cursor-pointer"
                @click.stop="openItemsModal(item)"
              >
                +{{ item.items.length - 2 }} item lainnya
              </button>
            </div>

            <button
              v-if="item.images && item.images.length > 0"
              type="button"
              class="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-md text-xs font-medium bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-teal-700 dark:text-teal-300 border border-slate-200 dark:border-slate-700 cursor-pointer"
              @click.stop="openPreview(item.images[0].url, `${item.merchant_name || item.description || 'Transaksi'} - Lampiran Struk`, item.images)"
            >
              <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
              </svg>
              Lihat Struk{{ item.images.length > 1 ? ` (${item.images.length})` : '' }}
            </button>
          </div>

          <!-- Aksi: rincian jadi tombol utama, ubah & hapus tetap ikon 40px -->
          <div class="flex items-center gap-2 px-4 py-2.5 border-t border-slate-100 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-800/30 md:justify-end">
            <a
              :href="`/t/${tenantSlug}/apps/pekan/transactions/${item.id}`"
              class="flex-1 md:flex-none md:px-4 inline-flex h-10 items-center justify-center gap-1.5 rounded-md border border-slate-300 dark:border-slate-700 text-xs font-semibold text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
              </svg>
              Rincian
            </a>
            <a
              :href="`/t/${tenantSlug}/apps/pekan/transactions/${item.id}/edit`"
              title="Ubah Transaksi"
              aria-label="Ubah transaksi"
              class="inline-flex h-10 w-10 items-center justify-center rounded-md border border-slate-300 dark:border-slate-700 text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
              </svg>
            </a>
            <button
              type="button"
              title="Hapus Transaksi"
              aria-label="Hapus transaksi"
              class="inline-flex h-10 w-10 items-center justify-center rounded-md border border-red-200 dark:border-red-900/50 text-red-600 dark:text-red-400 hover:bg-red-50 dark:hover:bg-red-950/30 transition-colors cursor-pointer"
              @click.stop="confirmDelete(item)"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
              </svg>
            </button>
          </div>
        </article>
      </div>
    </div>

    <!-- Empty State Jika Tidak Ada Transaksi -->
    <RdEmptyState
      v-else
      title="Belum Ada Transaksi"
      description="Tidak ditemukan riwayat mutasi transaksi sesuai dengan kriteria filter pencarian Anda."
    >
      <template #actions>
        <a :href="`/t/${tenant.slug}/apps/pekan/transactions/create`">
          <RdButton variant="primary" size="sm">
            Tambah Transaksi Baru
          </RdButton>
        </a>
      </template>
    </RdEmptyState>

    <!-- Kontrol Pagination Transaksi (Batas 20 per Halaman) -->
    <div
      v-if="pagination && pagination.total > 0"
      class="mt-4 flex flex-col sm:flex-row items-center justify-between gap-3 px-2 py-3 border-t border-slate-200 dark:border-slate-800 text-xs"
    >
      <div class="text-slate-600 dark:text-slate-400">
        Menampilkan <span class="font-semibold text-slate-800 dark:text-slate-200">{{ pagination.from || 0 }}</span> - <span class="font-semibold text-slate-800 dark:text-slate-200">{{ pagination.to || 0 }}</span> dari <span class="font-semibold text-slate-800 dark:text-slate-200">{{ pagination.total }}</span> transaksi (Batas {{ pagination.per_page }} per halaman)
      </div>

      <div class="flex items-center gap-1.5">
        <RdButton
          variant="outline"
          size="sm"
          :disabled="pagination.current_page <= 1"
          @click="goToPage(pagination.current_page - 1)"
        >
          Sebelumnya
        </RdButton>

        <span class="px-3 py-1 font-semibold text-slate-700 dark:text-slate-300">
          Hal. {{ pagination.current_page }} dari {{ pagination.last_page || 1 }}
        </span>

        <RdButton
          variant="outline"
          size="sm"
          :disabled="pagination.current_page >= pagination.last_page"
          @click="goToPage(pagination.current_page + 1)"
        >
          Selanjutnya
        </RdButton>
      </div>
    </div>

    <!-- Modal Lightbox Pratinjau Foto Struk Transaksi -->
    <RdModal
      v-model="previewModalOpen"
      :title="previewImage.title"
      max-width="lg"
    >
      <div class="space-y-4">
        <div class="rounded-lg overflow-hidden border border-slate-200 dark:border-slate-800 bg-black/5 dark:bg-black/30 flex items-center justify-center min-h-[260px]">
          <img
            :src="previewImage.url"
            :alt="previewImage.title"
            class="max-h-[70vh] w-auto max-w-full object-contain mx-auto rounded"
          />
        </div>
        <!-- Thumbnail galeri jika terdapat lebih dari 1 lampiran gambar -->
        <div v-if="previewImage.images && previewImage.images.length > 1" class="flex items-center gap-2 overflow-x-auto pb-1">
          <button
            v-for="(subImg, sIdx) in previewImage.images"
            :key="sIdx"
            type="button"
            @click="previewImage.url = subImg.url"
            :class="[
              'w-14 h-14 rounded border-2 overflow-hidden shrink-0 transition-all cursor-pointer',
              previewImage.url === subImg.url ? 'border-teal-600 scale-105' : 'border-slate-200 dark:border-slate-700 opacity-60 hover:opacity-100'
            ]"
            :title="subImg.name || `Lampiran ${sIdx + 1}`"
          >
            <img :src="subImg.url" :alt="subImg.name || `Gambar ${sIdx + 1}`" class="w-full h-full object-cover" />
          </button>
        </div>
        <div class="flex items-center justify-between text-xs text-slate-500 dark:text-slate-400 pt-2 border-t border-slate-100 dark:border-slate-800">
          <span>Bukti Foto Struk</span>
          <a
            :href="previewImage.url"
            target="_blank"
            rel="noopener noreferrer"
            class="inline-flex items-center gap-1 text-teal-600 hover:text-teal-700 dark:text-teal-400 font-medium hover:underline"
          >
            <span>Buka Gambar Penuh</span>
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14" />
            </svg>
          </a>
        </div>
      </div>
    </RdModal>

    <!-- Modal Rincian Item Transaksi Multi-Item -->
    <RdModal
      v-model="itemsModalOpen"
      :title="`Rincian Item Transaksi: ${selectedTransactionForItems?.merchant_name || selectedTransactionForItems?.description || 'Transaksi'}`"
      max-width="2xl"
    >
      <div v-if="selectedTransactionForItems" class="space-y-4">
        <!-- Header Ringkasan Transaksi -->
        <div class="p-3 bg-slate-50 dark:bg-slate-800/60 rounded-lg border border-slate-200 dark:border-slate-700 grid grid-cols-2 sm:grid-cols-4 gap-3 text-xs">
          <div>
            <span class="block text-xs text-slate-500 dark:text-slate-400 font-medium">Nama Transaksi</span>
            <span class="font-semibold text-slate-800 dark:text-slate-100 truncate block mt-0.5" :title="selectedTransactionForItems.description">
              {{ selectedTransactionForItems.description || '-' }}
            </span>
          </div>
          <div>
            <span class="block text-xs text-slate-500 dark:text-slate-400 font-medium">Nama Merchant</span>
            <span class="font-semibold text-slate-800 dark:text-slate-100 truncate block mt-0.5" :title="selectedTransactionForItems.merchant_name">
              {{ selectedTransactionForItems.merchant_name || '-' }}
            </span>
          </div>
          <div>
            <span class="block text-xs text-slate-500 dark:text-slate-400 font-medium">Tanggal Transaksi</span>
            <span class="font-semibold text-slate-800 dark:text-slate-100 block mt-0.5">
              <RdDateTime :value="selectedTransactionForItems.transaction_date" format="date" />
            </span>
          </div>
          <div>
            <span class="block text-xs text-slate-500 dark:text-slate-400 font-medium">Total Nilai</span>
            <span class="font-bold text-teal-800 dark:text-teal-300 block mt-0.5">
              <RdMoney :amount-minor="selectedTransactionForItems.amount_minor" />
            </span>
          </div>
        </div>

        <!-- Tabel Rincian Item -->
        <div class="border border-slate-200 dark:border-slate-800 rounded-lg overflow-x-auto">
          <table class="w-full text-xs text-left min-w-[500px]">
            <thead class="bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 font-semibold border-b border-slate-200 dark:border-slate-700">
              <tr>
                <th class="py-2 px-3 text-center w-10">#</th>
                <th class="py-2 px-3">Nama Barang / Item</th>
                <th class="py-2 px-3 text-center w-20">Qty</th>
                <th class="py-2 px-3 text-right w-28">Harga Satuan</th>
                <th class="py-2 px-3 text-right w-24">Diskon</th>
                <th class="py-2 px-3 text-right w-32">Subtotal</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
              <tr
                v-for="(it, idx) in selectedTransactionForItems.items || []"
                :key="idx"
                class="hover:bg-slate-50 dark:hover:bg-slate-800/40 transition-colors"
              >
                <td class="py-2 px-3 text-center text-slate-500 dark:text-slate-400 font-mono">{{ idx + 1 }}</td>
                <td class="py-2 px-3 font-medium text-slate-800 dark:text-slate-200">
                  {{ it.item_name }}
                  <span v-if="it.notes" class="block text-xs text-slate-500 dark:text-slate-400 font-normal">{{ it.notes }}</span>
                </td>
                <td class="py-2 px-3 text-center font-mono font-medium text-slate-700 dark:text-slate-300">
                  {{ formatQuantity(it.quantity) }}
                </td>
                <td class="py-2 px-3 text-right font-mono text-slate-700 dark:text-slate-300">
                  <RdMoney :amount-minor="it.price_minor || 0" />
                </td>
                <td class="py-2 px-3 text-right font-mono text-slate-500 dark:text-slate-400">
                  <RdMoney v-if="it.discount_minor" :amount-minor="it.discount_minor" />
                  <span v-else class="text-slate-500 dark:text-slate-400">-</span>
                </td>
                <td class="py-2 px-3 text-right font-mono font-semibold text-slate-800 dark:text-slate-100">
                  <RdMoney :amount-minor="it.total_minor || ((it.price_minor || 0) * (Number(it.quantity) || 1))" />
                </td>
              </tr>
            </tbody>
            <tfoot class="bg-slate-50 dark:bg-slate-800/70 border-t border-slate-200 dark:border-slate-700 font-semibold text-xs">
              <tr>
                <td colspan="2" class="py-2.5 px-3 text-slate-700 dark:text-slate-300">
                  Total ({{ selectedTransactionForItems.items?.length || 0 }} baris item)
                </td>
                <td class="py-2.5 px-3 text-center font-mono">
                  {{ formatQuantity(selectedTransactionForItems.items?.reduce((acc: number, it: any) => acc + (Number(it.quantity) || 1), 0) || 0) }}
                </td>
                <td colspan="2"></td>
                <td class="py-2.5 px-3 text-right font-mono text-teal-800 dark:text-teal-300 font-bold">
                  <RdMoney :amount-minor="selectedTransactionForItems.amount_minor" />
                </td>
              </tr>
            </tfoot>
          </table>
        </div>

        <!-- Tombol Tutup & Navigasi Rincian Penuh -->
        <div class="flex items-center justify-between pt-2 border-t border-slate-100 dark:border-slate-800">
          <a
            :href="`/t/${tenantSlug}/apps/pekan/transactions/${selectedTransactionForItems.id}`"
            class="text-xs text-teal-700 dark:text-teal-400 font-semibold hover:underline inline-flex items-center gap-1"
          >
            <span>Buka Rincian Lengkap & Faktur</span>
            <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3" />
            </svg>
          </a>
          <RdButton variant="secondary" size="sm" type="button" @click="itemsModalOpen = false">
            Tutup
          </RdButton>
        </div>
      </div>
    </RdModal>

    <!-- Dialog Konfirmasi Hapus Transaksi -->
    <RdConfirmDialog
      v-model="isDeleteDialogOpen"
      title="Hapus Transaksi Ini?"
      :message="`Data mutasi transaksi '${transactionToDelete?.merchant_name || transactionToDelete?.description || 'ini'}' akan dihapus dari buku kas. Tindakan ini tidak dapat dibatalkan.`"
      danger
      confirm-text="Ya, Hapus Transaksi"
      :loading="isDeleting"
      @confirm="handleDelete"
    />
  </RudimahAppShell>
</template>

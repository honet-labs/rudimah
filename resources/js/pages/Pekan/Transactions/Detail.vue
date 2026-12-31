<script setup lang="ts">
import { ref } from 'vue';
import { router } from '@inertiajs/vue3';
import RudimahAppShell from '../../../layouts/RudimahAppShell.vue';
import RdPageHeader from '../../../design-system/RdPageHeader.vue';
import RdCard from '../../../design-system/RdCard.vue';
import RdButton from '../../../design-system/RdButton.vue';
import RdMoney from '../../../design-system/RdMoney.vue';
import RdDateTime from '../../../design-system/RdDateTime.vue';
import RdBadge from '../../../design-system/RdBadge.vue';
import RdTable from '../../../design-system/RdTable.vue';
import RdConfirmDialog from '../../../design-system/RdConfirmDialog.vue';
import RdModal from '../../../design-system/RdModal.vue';
import type { User, Tenant } from '../../../types/core';
import type { Transaction } from '../../../types/pekan';
import { formatQuantity } from '../../../utils/format';

const props = defineProps<{
  user: User;
  tenant: Tenant;
  transaction: Transaction;
}>();

const isDeleteDialogOpen = ref(false);
const previewModalOpen = ref(false);
const previewImage = ref<{ url: string; title: string }>({ url: '', title: '' });

function openPreview(url: string, title: string) {
  previewImage.value = { url, title };
  previewModalOpen.value = true;
}

function handleDelete() {
  router.delete(`/t/${props.tenant.slug}/apps/pekan/transactions/${props.transaction.id}`);
}

const itemColumns = [
  { key: 'item_name', label: 'Nama Barang' },
  { key: 'quantity', label: 'Jumlah', width: '80px', align: 'center' as const },
  { key: 'price_minor', label: 'Harga Satuan', align: 'right' as const },
  { key: 'discount_minor', label: 'Diskon', align: 'right' as const },
  { key: 'total_minor', label: 'Subtotal', align: 'right' as const },
];
</script>

<template>
  <RudimahAppShell :user="user" :tenant="tenant" app-key="pekan" app-name="PEKAN">
    <RdPageHeader
      title="Rincian Transaksi"
      :title-suffix="`: ${transaction.description || 'Mutasi Keuangan'}`"
      description="Informasi kuitansi, rincian barang, dan rekonsiliasi saldo"
      :breadcrumbs="[
        { label: 'PEKAN', href: `/t/${tenant.slug}/apps/pekan/dashboard` },
        { label: 'Transaksi', href: `/t/${tenant.slug}/apps/pekan/transactions` },
        { label: 'Rincian' }
      ]"
    >
      <template #actions>
        <RdButton
          variant="outline"
          size="sm"
          class="!p-2"
          title="Ubah Transaksi"
          aria-label="Ubah Transaksi"
          @click="router.visit(`/t/${tenant.slug}/apps/pekan/transactions/${transaction.id}/edit`)"
        >
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
          </svg>
        </RdButton>
        <RdButton variant="danger" size="sm" class="!p-2" title="Hapus Transaksi" aria-label="Hapus Transaksi" @click="isDeleteDialogOpen = true">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
          </svg>
        </RdButton>
      </template>
    </RdPageHeader>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6 w-full">
      <!-- Rincian Inti & Item Belanja (2 Kolom) -->
      <div class="lg:col-span-2 space-y-6">
        <RdCard title="Informasi Faktur & Pembayaran">
          <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-4 gap-y-3 text-xs">
            <div>
              <dt class="text-slate-500 dark:text-slate-400 font-medium">Nama Transaksi</dt>
              <dd class="text-slate-800 dark:text-slate-100 font-semibold mt-0.5">
                {{ transaction.description || '-' }}
              </dd>
            </div>
            <div>
              <dt class="text-slate-500 dark:text-slate-400 font-medium">Nama Toko / Merchant</dt>
              <dd class="text-slate-800 dark:text-slate-100 font-medium mt-0.5">
                {{ transaction.merchant_name || 'Tidak dicantumkan' }}
              </dd>
            </div>
            <div>
              <dt class="text-slate-500 dark:text-slate-400 font-medium">Tanggal Transaksi</dt>
              <dd class="text-slate-800 dark:text-slate-100 font-semibold mt-0.5">
                <RdDateTime :value="transaction.transaction_date" format="date" />
              </dd>
            </div>
            <div>
              <dt class="text-slate-500 dark:text-slate-400 font-medium">Jenis Mutasi</dt>
              <dd class="mt-0.5">
                <RdBadge :variant="transaction.type === 'income' ? 'success' : (transaction.type === 'savings' ? 'info' : 'neutral')">
                  {{ transaction.type === 'income' ? 'Pemasukan' : (transaction.type === 'savings' ? 'Tabungan' : 'Pengeluaran') }}
                </RdBadge>
              </dd>
            </div>
            <div>
              <dt class="text-slate-500 dark:text-slate-400 font-medium">Kategori</dt>
              <dd class="text-slate-800 dark:text-slate-100 font-medium mt-0.5">
                {{ transaction.category_name || 'Tanpa Kategori' }}
              </dd>
            </div>
            <div>
              <dt class="text-slate-500 dark:text-slate-400 font-medium">Metode Pembayaran</dt>
              <dd class="text-slate-800 dark:text-slate-100 font-semibold mt-0.5">
                {{ transaction.account?.name || transaction.payment_method || 'Kas Utama' }}
              </dd>
            </div>
            <div>
              <dt class="text-slate-500 dark:text-slate-400 font-medium">Nomor Kuitansi</dt>
              <dd class="text-slate-800 dark:text-slate-100 font-medium mt-0.5">
                {{ transaction.receipt_number || 'Tidak dicantumkan' }}
              </dd>
            </div>
          </dl>
        </RdCard>

        <!-- Tabel Rincian Item Barang -->
        <RdCard
          v-if="transaction.items && transaction.items.length > 0"
          title="Rincian Baris Barang"
        >
          <div class="hidden lg:block">
            <RdTable :columns="itemColumns" :items="transaction.items">
              <template #quantity="{ value }">
                <span class="font-mono text-slate-700 dark:text-slate-300">{{ formatQuantity(value) }}</span>
              </template>
              <template #price_minor="{ value }">
                <RdMoney :amount-minor="value" />
              </template>
              <template #discount_minor="{ value }">
                <RdMoney :amount-minor="value" />
              </template>
              <template #total_minor="{ value }">
                <RdMoney :amount-minor="value" />
              </template>
            </RdTable>
          </div>

          <!-- Ponsel & tablet: kartu per item, tanpa geser horizontal -->
          <div class="lg:hidden space-y-2">
            <div
              v-for="(item, idx) in transaction.items"
              :key="idx"
              class="p-3 rounded-md border border-slate-200 dark:border-slate-800 space-y-1.5 text-xs"
            >
              <div class="font-medium text-slate-800 dark:text-slate-100">
                {{ item.item_name }}
              </div>
              <div class="flex items-center justify-between text-slate-600 dark:text-slate-400">
                <span>{{ formatQuantity(item.quantity) }} × <RdMoney :amount-minor="item.price_minor" /></span>
                <span class="font-semibold text-slate-800 dark:text-slate-100"><RdMoney :amount-minor="item.total_minor" /></span>
              </div>
              <div v-if="item.discount_minor" class="text-slate-500 dark:text-slate-400">
                Diskon: <RdMoney :amount-minor="item.discount_minor" />
              </div>
            </div>
          </div>
        </RdCard>

        <!-- Lampiran Berkas Foto Struk / Bukti -->
        <RdCard
          v-if="transaction.images && transaction.images.length > 0"
          title="Lampiran Bukti / Struk Belanja"
        >
          <div class="space-y-3">
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
              <div
                v-for="(img, idx) in transaction.images"
                :key="idx"
                class="group relative cursor-pointer border border-slate-200 dark:border-slate-800 rounded-lg overflow-hidden bg-slate-50 dark:bg-slate-900 hover:border-teal-600 transition-colors"
                @click="openPreview(img.url, `Bukti Foto Struk ${idx + 1} - ${transaction.merchant_name || transaction.description || 'Transaksi'}`)"
              >
                <img
                  :src="img.url"
                  :alt="img.name || `Struk ${idx + 1}`"
                  class="w-full h-32 object-cover rounded"
                />
                <div class="absolute inset-0 bg-black/40 opacity-0 group-hover:opacity-100 flex items-center justify-center transition-opacity text-white text-xs font-medium gap-1">
                  <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                  </svg>
                  <span>Lihat Foto</span>
                </div>
              </div>
            </div>
            <p class="text-[11px] text-slate-500 dark:text-slate-400">
              Klik pada gambar untuk memperbesar pratinjau bukti foto struk transaksi.
            </p>
          </div>
        </RdCard>
      </div>

      <!-- Ringkasan Nominal & Lampiran (1 Kolom) -->
      <div class="space-y-6">
        <RdCard title="Ringkasan Nominal">
          <div class="space-y-2 text-xs">
            <div class="flex justify-between py-1 border-b border-slate-100 dark:border-slate-800">
              <span class="text-slate-500 dark:text-slate-400">Subtotal</span>
              <span class="font-medium"><RdMoney :amount-minor="transaction.subtotal_minor || transaction.amount_minor" /></span>
            </div>
            <div v-if="transaction.tax_minor" class="flex justify-between py-1 border-b border-slate-100 dark:border-slate-800">
              <span class="text-slate-500 dark:text-slate-400">Pajak</span>
              <span class="font-medium"><RdMoney :amount-minor="transaction.tax_minor" /></span>
            </div>
            <div v-if="transaction.service_charge_minor" class="flex justify-between py-1 border-b border-slate-100 dark:border-slate-800">
              <span class="text-slate-500 dark:text-slate-400">Biaya Layanan</span>
              <span class="font-medium"><RdMoney :amount-minor="transaction.service_charge_minor" /></span>
            </div>
            <div v-if="transaction.receipt_discount_minor" class="flex justify-between py-1 border-b border-slate-100 dark:border-slate-800 text-teal-800 dark:text-teal-300">
              <span>Diskon Struk</span>
              <span class="font-medium">- <RdMoney :amount-minor="transaction.receipt_discount_minor" /></span>
            </div>
            <div class="flex justify-between pt-2 text-sm font-bold border-t border-slate-200 dark:border-slate-800">
              <span>Total Akhir</span>
              <span class="text-teal-800 dark:text-teal-300">
                <RdMoney :amount-minor="transaction.amount_minor" />
              </span>
            </div>
          </div>
        </RdCard>

        <RdCard title="Catatan & Riwayat">
          <p class="text-xs text-slate-600 dark:text-slate-300 mb-2">
            {{ transaction.notes || 'Tidak ada catatan tambahan untuk transaksi ini.' }}
          </p>
          <div class="text-[11px] text-slate-500 dark:text-slate-400 border-t border-slate-100 dark:border-slate-800 pt-2">
            Dicatat pada: <RdDateTime :value="transaction.created_at" format="datetime" />
          </div>
        </RdCard>
      </div>
    </div>

    <!-- Dialog Konfirmasi Hapus Transaksi -->
    <RdConfirmDialog
      v-model="isDeleteDialogOpen"
      title="Hapus Transaksi Ini?"
      message="Data mutasi transaksi akan dihapus dari buku kas. Tindakan ini tidak dapat dibatalkan."
      danger
      confirm-text="Ya, Hapus Transaksi"
      @confirm="handleDelete"
    />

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
        <div class="flex items-center justify-between text-xs text-slate-500 dark:text-slate-400 pt-2 border-t border-slate-100 dark:border-slate-800">
          <span>Lampiran Bukti Kuitansi</span>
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
  </RudimahAppShell>
</template>

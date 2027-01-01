<script setup lang="ts">
import { ref, computed, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import RudimahAppShell from '../../../layouts/RudimahAppShell.vue';
import RdPageHeader from '../../../design-system/RdPageHeader.vue';
import RdCard from '../../../design-system/RdCard.vue';
import RdButton from '../../../design-system/RdButton.vue';
import RdInput from '../../../design-system/RdInput.vue';
import RdSelect from '../../../design-system/RdSelect.vue';
import RdTextarea from '../../../design-system/RdTextarea.vue';
import RdImageUploadMultiple from '../../../design-system/RdImageUploadMultiple.vue';
import RdAlert from '../../../design-system/RdAlert.vue';
import { localDate } from '../../../utils/date';
import { toMinorUnit, toQuantity } from '../../../utils/format';
import RdMoney from '../../../design-system/RdMoney.vue';
import type { User, Tenant, AppManifest } from '../../../types/core';
import type { FinanceCategory, TransactionItem } from '../../../types/pekan';

const props = withDefaults(
  defineProps<{
    user: User;
    tenant: Tenant;
    tenants?: Tenant[];
    apps?: AppManifest[];
    categories?: FinanceCategory[];
    accounts?: Array<{ id: string; name: string; account_type: string }>;
  }>(),
  {
    categories: () => [],
    accounts: () => [],
  }
);

const isSubmitting = ref(false);
const transactionType = ref<'income' | 'expense' | 'savings'>('expense');
const categoryId = ref(props.categories.find(c => c.category_type === 'expense')?.id || props.categories[0]?.id || '');
const accountId = ref(props.accounts?.[0]?.id || '');
const transactionDate = ref(localDate());
const images = ref<File[]>([]);
const errors = ref<Record<string, string>>({});
const description = ref('');
const merchantName = ref('');
const receiptNumber = ref('');
const notes = ref('');

const items = ref<TransactionItem[]>([
  { item_name: 'Item Transaksi', quantity: 1, price_minor: 50000, discount_minor: 0, total_minor: 50000 }
]);

const categoryOptions = computed(() =>
  props.categories
    .filter(c => c.category_type === transactionType.value)
    .map(c => ({ label: c.name, value: c.id }))
);

const accountOptions = computed(() =>
  (props.accounts || []).map(a => {
    const typeLabel = a.account_type === 'cash' ? 'Tunai' : (a.account_type === 'bank' ? 'Bank' : (a.account_type === 'ewallet' ? 'E-Wallet' : (a.account_type === 'credit_card' ? 'Kartu Kredit' : 'Lainnya')));
    return {
      label: `${a.name} (${typeLabel})`,
      value: a.id,
    };
  })
);

watch(transactionType, (newType) => {
  const match = props.categories.find(c => c.category_type === newType);
  categoryId.value = match ? match.id : '';
});

function addItem() {
  items.value.push({
    item_name: '',
    quantity: 1,
    price_minor: 0,
    discount_minor: 0,
    total_minor: 0,
  });
}

function removeItem(index: number) {
  if (items.value.length > 1) {
    items.value.splice(index, 1);
  }
}

function updateItemTotal(item: TransactionItem) {
  const line = (toQuantity(item.quantity) * toMinorUnit(item.price_minor)) - toMinorUnit(item.discount_minor);
  item.total_minor = Math.max(0, Math.round(line));
}

const grandTotalMinor = computed(() => {
  return items.value.reduce((acc, it) => acc + toMinorUnit(it.total_minor), 0);
});

function normalizedItems() {
  return items.value.map((it) => ({
    ...it,
    quantity: toQuantity(it.quantity),
    price_minor: toMinorUnit(it.price_minor),
    discount_minor: toMinorUnit(it.discount_minor),
    total_minor: toMinorUnit(it.total_minor),
  }));
}

function handleSubmit() {
  if (isSubmitting.value) return;
  isSubmitting.value = true;

  router.post(`/t/${props.tenant.slug}/apps/pekan/transactions`, {
    account_id: accountId.value || null,
    type: transactionType.value,
    category_id: categoryId.value || null,
    amount_minor: toMinorUnit(grandTotalMinor.value),
    transaction_date: transactionDate.value,
    description: description.value || 'Pencatatan transaksi',
    merchant_name: merchantName.value,
    receipt_number: receiptNumber.value,
    notes: notes.value,
    items: normalizedItems(),
    images: images.value,
  }, {
    forceFormData: true,
    onError: (validationErrors) => { errors.value = validationErrors; },
    onFinish: () => {
      isSubmitting.value = false;
    }
  });
}
</script>

<template>
  <RudimahAppShell
    :user="user"
    :tenant="tenant"
    :tenants="tenants"
    :apps="apps"
    app-key="pekan"
    app-name="PEKAN"
  >
    <RdPageHeader
      title="Tambah Transaksi Baru"
      description="Catat mutasi keuangan tunggal atau kuitansi multi-item ke dalam pembukuan"
      :breadcrumbs="[
        { label: 'PEKAN', href: `/t/${tenant.slug}/apps/pekan/dashboard` },
        { label: 'Transaksi', href: `/t/${tenant.slug}/apps/pekan/transactions` },
        { label: 'Tambah Baru' }
      ]"
    />

    <form @submit.prevent="handleSubmit" class="space-y-6 max-w-4xl">
      <RdAlert v-if="Object.keys(errors).length" variant="error" title="Transaksi belum tersimpan">
        {{ Object.values(errors).join(' ') }}
      </RdAlert>
      <!-- Data Transaksi Utama -->
      <RdCard title="Informasi Transaksi" description="Informasi inti mutasi keuangan, merchant, dan kategori transaksi">
        <div class="mb-4">
          <RdInput
            id="description"
            v-model="description"
            label="Nama Transaksi"
            placeholder="Contoh: Makan Siang, Belanja Mingguan Superindo, Beli Bensin Pertamax"
            required
          />
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mb-4">
          <RdSelect
            v-model="transactionType"
            label="Jenis Mutasi"
            :options="[
              { label: 'Pengeluaran (Belanja)', value: 'expense' },
              { label: 'Pemasukan (Pendapatan)', value: 'income' },
              { label: 'Tabungan (Simpanan)', value: 'savings' },
            ]"
            required
          />

          <RdSelect
            v-model="categoryId"
            label="Kategori"
            :options="categoryOptions"
          />

          <RdSelect
            v-model="accountId"
            label="Metode Pembayaran / Akun"
            :options="accountOptions"
            required
          />
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
          <RdInput
            id="tx_date"
            v-model="transactionDate"
            type="date"
            label="Tanggal Transaksi"
            required
          />

          <RdInput
            id="merchant"
            v-model="merchantName"
            label="Nama Toko / Merchant"
            placeholder="Contoh: Superindo, PLN, Pertamina"
          />

          <RdInput
            id="receipt_no"
            v-model="receiptNumber"
            label="Nomor Kuitansi / Struk"
            placeholder="Contoh: STR-202610-09"
          />
        </div>
      </RdCard>

      <!-- Rincian Item Barang (Multi-item) -->
      <RdCard title="Rincian Item Belanja" description="Tambahkan rincian barang individual jika mencatat struk multi-item">
        <template #actions>
          <RdButton type="button" variant="outline" size="sm" @click="addItem">
            Tambah Baris Item
          </RdButton>
        </template>

        <div class="space-y-3">
          <div
            v-for="(it, idx) in items"
            :key="idx"
            class="p-3 border border-slate-200 dark:border-slate-800 rounded-md grid grid-cols-1 sm:grid-cols-12 gap-3 items-end text-xs"
          >
            <div class="sm:col-span-5">
              <RdInput
                :id="`item_name_${idx}`"
                v-model="it.item_name"
                label="Nama Barang / Layanan"
                placeholder="Nama produk"
                required
              />
            </div>
            <div class="sm:col-span-2">
              <RdInput
                :id="`item_qty_${idx}`"
                v-model="it.quantity"
                type="text"
                inputmode="decimal"
                label="Jumlah"
                required
                @input="updateItemTotal(it)"
              />
            </div>
            <div class="sm:col-span-2">
              <RdInput
                :id="`item_price_${idx}`"
                v-model="it.price_minor"
                type="text"
                inputmode="decimal"
                label="Harga Satuan (Rp)"
                required
                @input="updateItemTotal(it)"
              />
            </div>
            <div class="sm:col-span-2">
              <span class="block text-xs font-semibold text-slate-500 dark:text-slate-400 mb-1">Subtotal</span>
              <div class="p-2 border border-slate-200 dark:border-slate-800 rounded bg-slate-50 dark:bg-slate-800 font-mono font-medium text-right">
                <RdMoney :amount-minor="it.total_minor" />
              </div>
            </div>
            <div class="sm:col-span-1 text-center">
              <button
                type="button"
                class="relative before:absolute before:-inset-1.5 before:content-[''] p-2 text-slate-500 dark:text-slate-400 hover:text-red-600 transition-colors cursor-pointer"
                :disabled="items.length <= 1"
                @click="removeItem(idx)"
                aria-label="Hapus baris"
              >
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                </svg>
              </button>
            </div>
          </div>
        </div>

        <!-- Total Keseluruhan -->
        <div class="mt-4 pt-3 border-t border-slate-200 dark:border-slate-800 flex justify-between items-center text-sm font-semibold">
          <span>Total Nilai Transaksi</span>
          <span class="text-base text-teal-800 dark:text-teal-300 font-bold">
            <RdMoney :amount-minor="grandTotalMinor" />
          </span>
        </div>
      </RdCard>

      <!-- Lampiran Berkas dan Catatan -->
      <RdCard title="Lampiran Bukti dan Catatan">
        <div class="space-y-4">
          <RdImageUploadMultiple v-model="images" />
          <RdTextarea
            id="notes"
            v-model="notes"
            label="Catatan Tambahan"
            placeholder="Catatan internal atau pengingat terkait transaksi ini"
          />
        </div>
      </RdCard>

      <div class="flex items-center justify-end gap-3 pt-2">
        <a :href="`/t/${tenant.slug}/apps/pekan/transactions`">
          <RdButton variant="outline" type="button">
            Batal
          </RdButton>
        </a>
        <RdButton type="submit" variant="primary" :loading="isSubmitting" :disabled="isSubmitting">
          Simpan Transaksi
        </RdButton>
      </div>
    </form>
  </RudimahAppShell>
</template>

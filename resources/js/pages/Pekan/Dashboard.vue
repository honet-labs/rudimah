<script setup lang="ts">
import { computed, ref, watch, onMounted, onBeforeUnmount } from 'vue';
import { router } from '@inertiajs/vue3';
import RdInput from '../../design-system/RdInput.vue';
import RudimahAppShell from '../../layouts/RudimahAppShell.vue';
import RdPageHeader from '../../design-system/RdPageHeader.vue';
import RdCard from '../../design-system/RdCard.vue';
import RdButton from '../../design-system/RdButton.vue';
import RdMoney from '../../design-system/RdMoney.vue';
import RdDateTime from '../../design-system/RdDateTime.vue';
import RdBadge from '../../design-system/RdBadge.vue';
import RdTable from '../../design-system/RdTable.vue';
import RdChart from '../../design-system/RdChart.vue';
import RdInfoTooltip from '../../design-system/RdInfoTooltip.vue';
import type { User, Tenant } from '../../types/core';
import type { Transaction, FinanceBudget, FinanceSavings } from '../../types/pekan';

const props = withDefaults(
  defineProps<{
    user?: User;
    tenant: Tenant;
    tenants?: Tenant[];
    apps?: any[];
    summary?: {
      incomeMinor: number;
      expenseMinor: number;
      budgetSpentMinor: number;
      savingsMinor: number;
    };
    cashFlow: {
      startDate: string;
      endDate: string;
      incomeMinor: number;
      expenseMinor: number;
      daily?: { date: string; income_minor: number; expense_minor: number }[];
      error: string | null;
    };
    recentTransactions?: Transaction[];
    activeBudgets?: FinanceBudget[];
    activeSavings?: FinanceSavings[];
  }>(),
  {
    tenants: () => [],
    apps: () => [],
    summary: () => ({
      incomeMinor: 0,
      expenseMinor: 0,
      budgetSpentMinor: 0,
      savingsMinor: 0,
    }),
    recentTransactions: () => [],
    activeBudgets: () => [],
    activeSavings: () => [],
  }
);

const isNominalHidden = ref(true);
const startDate = ref(props.cashFlow.startDate);
const endDate = ref(props.cashFlow.endDate);
const isUpdating = ref(false);
const requestError = ref('');

watch(() => props.cashFlow, (flow) => {
  if (!flow.error) {
    startDate.value = flow.startDate;
    endDate.value = flow.endDate;
  }
});

const cashFlowEmpty = computed(() => props.cashFlow.incomeMinor === 0 && props.cashFlow.expenseMinor === 0);

// Rentang panjang digabung per minggu agar batang tetap gemuk dan terbaca.
const cashFlowSeries = computed(() => {
  const daily = props.cashFlow.daily ?? [];
  if (daily.length <= 14) {
    return daily.map(d => ({ label: `${d.date.slice(8, 10)}/${d.date.slice(5, 7)}`, income: d.income_minor, expense: d.expense_minor }));
  }
  const buckets: { label: string; income: number; expense: number }[] = [];
  for (let i = 0; i < daily.length; i += 7) {
    const week = daily.slice(i, i + 7);
    buckets.push({
      label: `${week[0].date.slice(8, 10)}/${week[0].date.slice(5, 7)}`,
      income: week.reduce((sum, d) => sum + d.income_minor, 0),
      expense: week.reduce((sum, d) => sum + d.expense_minor, 0),
    });
  }
  return buckets;
});

// Nominal disensor: sumbu Y tetap tampil dengan label titik, tinggi batang tetap terbaca.
const cashFlowOption = computed(() => {
  const series = cashFlowSeries.value;
  const rupiah = (value: number) => 'Rp ' + new Intl.NumberFormat('id-ID').format(value);
  const compact = new Intl.NumberFormat('id-ID', { notation: 'compact', maximumFractionDigits: 1 });
  return {
    grid: { left: 4, right: 12, bottom: 4, top: 16, containLabel: true },
    tooltip: isNominalHidden.value ? { show: false } : {
      trigger: 'axis',
      formatter: (params: { dataIndex: number; marker: string; seriesName: string; value: number }[]) =>
        [series[params[0]?.dataIndex]?.label ?? '', ...params.map(p => `${p.marker}${p.seriesName}: ${rupiah(p.value ?? 0)}`)].join('\n'),
    },
    xAxis: {
      type: 'category',
      data: series.map(d => d.label),
      axisTick: { show: false },
    },
    yAxis: {
      type: 'value',
      axisLabel: { formatter: (value: number) => isNominalHidden.value ? '•••' : compact.format(value) },
    },
    series: [
      { name: 'Pemasukan', type: 'bar', barMaxWidth: 32, barGap: '10%', barCategoryGap: '30%', data: series.map(d => d.income), itemStyle: { color: '#0f766e', borderRadius: [3, 3, 0, 0] } },
      { name: 'Pengeluaran', type: 'bar', barMaxWidth: 32, barGap: '10%', barCategoryGap: '30%', data: series.map(d => d.expense), itemStyle: { color: '#475569', borderRadius: [3, 3, 0, 0] } },
    ],
  };
});

function applyCashFlowRange() {
  if (isUpdating.value) return;

  requestError.value = '';
  isUpdating.value = true;
  let completed = false;
  router.get(`/t/${props.tenant.slug}/apps/pekan/dashboard`, {
    start_date: startDate.value,
    end_date: endDate.value,
  }, {
    only: ['cashFlow'],
    preserveScroll: true,
    preserveState: true,
    onSuccess: () => { completed = true; },
    onFinish: () => {
      isUpdating.value = false;
      if (!completed) requestError.value = 'Grafik gagal diperbarui. Coba terapkan rentang lagi.';
    },
  });
}

const nominalAction = computed(() => isNominalHidden.value ? 'Tampilkan nominal angka' : 'Sembunyikan nominal angka');
const isActionMenuOpen = ref(false);
const actionMenuRef = ref<HTMLElement | null>(null);

function handleDocumentClick(event: MouseEvent) {
  if (isActionMenuOpen.value && actionMenuRef.value && !actionMenuRef.value.contains(event.target as Node)) {
    isActionMenuOpen.value = false;
  }
}

function handleKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape' && isActionMenuOpen.value) {
    isActionMenuOpen.value = false;
    if (actionMenuRef.value?.contains(document.activeElement)) {
      actionMenuRef.value.querySelector('button')?.focus();
    }
  }
}

onMounted(() => {
  const saved = localStorage.getItem('pekan_hide_nominal');
  if (saved !== null) {
    isNominalHidden.value = saved === 'true';
  } else {
    isNominalHidden.value = true;
  }

  document.addEventListener('click', handleDocumentClick);
  document.addEventListener('keydown', handleKeydown);
});

onBeforeUnmount(() => {
  document.removeEventListener('click', handleDocumentClick);
  document.removeEventListener('keydown', handleKeydown);
});

function toggleNominal() {
  isNominalHidden.value = !isNominalHidden.value;
  localStorage.setItem('pekan_hide_nominal', String(isNominalHidden.value));
}

const txColumns = [
  { key: 'transaction_date', label: 'Tanggal', width: '130px' },
  { key: 'description', label: 'Keterangan' },
  { key: 'category_name', label: 'Kategori' },
  { key: 'amount_minor', label: 'Nominal', align: 'right' as const },
];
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
      title="Ringkasan"
      description="Ringkasan arus kas, anggaran belanja, dan capaian tabungan bulan berjalan"
      :breadcrumbs="[{ label: 'Ruang', href: '/workspaces' }, { label: 'PEKAN', href: `/t/${tenant?.slug || ''}/apps/pekan/dashboard` }, { label: 'Ringkasan' }]"
    >
      <template #actions>
        <div ref="actionMenuRef" class="relative">
          <RdButton
            variant="outline"
            size="sm"
            class="relative size-9 px-0! before:absolute before:-inset-1 before:content-['']! lg:hidden!"
            :aria-expanded="isActionMenuOpen"
            aria-controls="dashboard-actions"
            aria-label="Menu aksi cepat"
            title="Menu aksi cepat"
            @click="isActionMenuOpen = !isActionMenuOpen"
          >
            <svg class="w-4 h-4" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true">
              <circle cx="5" cy="12" r="1.8" />
              <circle cx="12" cy="12" r="1.8" />
              <circle cx="19" cy="12" r="1.8" />
            </svg>
          </RdButton>

          <div
            id="dashboard-actions"
            class="items-center gap-2 lg:flex max-lg:absolute max-lg:right-0 max-lg:z-20 max-lg:mt-2 max-lg:rounded-md max-lg:border max-lg:border-slate-200 max-lg:bg-white max-lg:p-2 max-lg:shadow-lg dark:max-lg:border-slate-700 dark:max-lg:bg-slate-900"
            :class="isActionMenuOpen ? 'flex' : 'hidden'"
          >
            <RdButton data-testid="header-nominal" variant="outline" size="sm" class="relative size-9 px-0! before:absolute before:-inset-1 before:content-['']" :aria-label="nominalAction" :title="nominalAction" @click="toggleNominal">
              <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" :d="isNominalHidden
                  ? 'M15 12a3 3 0 11-6 0 3 3 0 016 0z M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z'
                  : 'M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l18 18'" />
              </svg>
            </RdButton>
            <a
              data-testid="header-scan-struk"
              :href="`/t/${tenant?.slug || ''}/apps/pekan/receipt-scan`"
              class="relative inline-flex size-9 items-center justify-center gap-1.5 rounded-md border border-slate-300 before:absolute before:-inset-1 before:content-[''] text-xs font-medium text-slate-700 hover:bg-slate-50 focus-visible:ring-2 focus-visible:ring-teal-600 active:bg-slate-100 lg:h-9 lg:w-auto lg:px-2.5 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800 dark:active:bg-slate-700"
              title="Pindai Struk"
              aria-label="Pindai struk"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <rect x="3" y="3" width="7" height="7" rx="1" />
                <rect x="14" y="3" width="7" height="7" rx="1" />
                <rect x="3" y="14" width="7" height="7" rx="1" />
                <path stroke-linecap="round" stroke-linejoin="round" d="M14 14h3v3h-3zM20 14v3h-3M14 20h7" />
              </svg>
              <span class="hidden lg:inline">Pindai Struk</span>
            </a>
            <a
              data-testid="header-add-transaksi"
              :href="`/t/${tenant?.slug || ''}/apps/pekan/transactions/create`"
              class="relative inline-flex size-9 items-center justify-center gap-1.5 rounded-md bg-teal-700 before:absolute before:-inset-1 before:content-[''] text-xs font-medium text-white hover:bg-teal-800 focus-visible:ring-2 focus-visible:ring-teal-600 focus-visible:ring-offset-1 active:bg-teal-900 lg:h-9 lg:w-auto lg:px-2.5"
              title="Tambah Transaksi"
              aria-label="Tambah transaksi"
            >
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path stroke-linecap="round" stroke-linejoin="round" d="M12 4v16m8-8H4" />
              </svg>
              <span class="hidden lg:inline">Tambah</span>
            </a>
          </div>
        </div>
      </template>
    </RdPageHeader>

    <!-- Kartu Metrik Utama -->
    <div class="mb-6 grid grid-cols-2 gap-3 [&>*]:min-w-0 sm:gap-4 md:grid-cols-4">
      <RdCard :padding="false" class="h-full">
        <div class="flex h-full flex-col justify-between gap-2 p-4 sm:p-5">
          <div class="flex items-start gap-1.5">
            <RdInfoTooltip text="Total seluruh mutasi kas masuk bulan berjalan" size="sm" title="Pemasukan" />
            <span class="text-xs text-slate-500 dark:text-slate-400 font-medium">Pemasukan Bulan Ini</span>
          </div>
          <div class="text-base font-bold text-slate-900 [overflow-wrap:anywhere] xl:text-xl dark:text-white">
            <RdMoney :amount-minor="summary.incomeMinor" :masked="isNominalHidden" />
          </div>
        </div>
      </RdCard>

      <RdCard :padding="false" class="h-full">
        <div class="flex h-full flex-col justify-between gap-2 p-4 sm:p-5">
          <div class="flex items-start gap-1.5">
            <RdInfoTooltip text="Total mutasi belanja dan biaya bulan berjalan" size="sm" title="Pengeluaran" />
            <span class="text-xs text-slate-500 dark:text-slate-400 font-medium">Pengeluaran Bulan Ini</span>
          </div>
          <div class="text-base font-bold text-slate-900 [overflow-wrap:anywhere] xl:text-xl dark:text-white">
            <RdMoney :amount-minor="summary.expenseMinor" :masked="isNominalHidden" />
          </div>
        </div>
      </RdCard>

      <RdCard :padding="false" class="h-full">
        <div class="flex h-full flex-col justify-between gap-2 p-4 sm:p-5">
          <div class="flex items-start gap-1.5">
            <RdInfoTooltip text="Jumlah pengeluaran yang terpakai di semua pos anggaran yang berlaku hari ini" size="sm" title="Anggaran Aktif" />
            <span class="text-xs text-slate-500 dark:text-slate-400 font-medium">Total Penggunaan Anggaran</span>
          </div>
          <div class="text-base font-bold text-slate-900 [overflow-wrap:anywhere] xl:text-xl dark:text-white">
            <RdMoney :amount-minor="summary.budgetSpentMinor" :masked="isNominalHidden" />
          </div>
        </div>
      </RdCard>

      <RdCard :padding="false" class="h-full">
        <div class="flex h-full flex-col justify-between gap-2 p-4 sm:p-5">
          <div class="flex items-start gap-1.5">
            <RdInfoTooltip text="Total akumulasi saldo dari seluruh pos simpanan aktif" size="sm" title="Tabungan" />
            <span class="text-xs text-slate-500 dark:text-slate-400 font-medium">Akumulasi Tabungan</span>
          </div>
          <div class="text-base font-bold text-slate-900 [overflow-wrap:anywhere] xl:text-xl dark:text-white">
            <RdMoney :amount-minor="summary.savingsMinor" :masked="isNominalHidden" />
          </div>
        </div>
      </RdCard>
    </div>

    <RdCard title="Pemasukan dan Pengeluaran" class="mb-6">
      <form class="grid gap-3 sm:grid-cols-2 xl:grid-cols-[1fr_1fr_auto] xl:items-end" @submit.prevent="applyCashFlowRange">
        <RdInput v-model="startDate" type="date" label="Tanggal awal" :max="endDate || undefined" required input-class="min-h-11 min-w-0 dark:scheme-dark" />
        <RdInput v-model="endDate" type="date" label="Tanggal akhir" :min="startDate || undefined" required input-class="min-h-11 min-w-0 dark:scheme-dark" />
        <RdButton type="submit" class="min-h-11 sm:col-span-2 xl:col-span-1" :disabled="isUpdating">
          {{ isUpdating ? 'Memuat grafik...' : 'Terapkan Rentang' }}
        </RdButton>
      </form>
      <p v-if="requestError || cashFlow.error" role="alert" class="mt-3 text-sm text-red-700 dark:text-red-400">
        {{ requestError || cashFlow.error }}
      </p>
      <div class="mt-5 space-y-3" aria-live="polite" :aria-busy="isUpdating">
        <p class="text-xs text-slate-600 dark:text-slate-300">
          <RdDateTime :value="cashFlow.startDate" format="date" /> sampai <RdDateTime :value="cashFlow.endDate" format="date" />
        </p>
        <p v-if="cashFlowEmpty" class="text-sm text-slate-600 dark:text-slate-300">
          Tidak ada pemasukan atau pengeluaran dalam rentang ini. Coba tanggal lain.
        </p>
        <template v-else>
          <dl class="mt-3 flex flex-wrap gap-x-5 gap-y-2 text-sm font-medium">
            <div class="flex items-center gap-2">
              <span aria-hidden="true" class="size-2.5 rounded-sm bg-teal-700"></span>
              <dt>Pemasukan</dt>
              <dd><RdMoney :amount-minor="cashFlow.incomeMinor" :masked="isNominalHidden" /></dd>
            </div>
            <div class="flex items-center gap-2">
              <span aria-hidden="true" class="size-2.5 rounded-sm bg-slate-600 dark:bg-slate-400"></span>
              <dt>Pengeluaran</dt>
              <dd><RdMoney :amount-minor="cashFlow.expenseMinor" :masked="isNominalHidden" /></dd>
            </div>
          </dl>
          <RdChart :option="cashFlowOption" height="260px" class="mt-3" />
        </template>
      </div>
    </RdCard>

    <!-- Grid Tengah: Transaksi Terkini & Status Anggaran -->
    <div class="mb-6 grid grid-cols-1 gap-6 xl:grid-cols-3">
      <!-- Tabel Transaksi Terkini (2 Kolom) -->
      <div class="min-w-0 xl:col-span-2">
        <RdCard title="Transaksi Terkini" description="Maksimal 10 transaksi terbaru di ruang ini">
          <template #actions>
            <a :href="`/t/${tenant?.slug || ''}/apps/pekan/transactions`" class="relative before:absolute before:-inset-x-2 before:-inset-y-3.5 before:content-[''] text-xs text-teal-700 dark:text-teal-400 font-semibold hover:underline">
              Lihat Semua
            </a>
          </template>
          <RdTable :columns="txColumns" :items="recentTransactions">
            <template #transaction_date="{ value }">
              <span class="text-sm text-slate-700 dark:text-slate-300">
                <RdDateTime :value="value" format="date" />
              </span>
            </template>
            <template #category_name="{ value }">
              <span class="text-sm text-slate-600 dark:text-slate-400">{{ value }}</span>
            </template>
            <template #amount_minor="{ item }">
              <span class="text-sm font-semibold" :class="item.type === 'income' ? 'text-teal-800 dark:text-teal-300 !font-bold' : 'text-slate-800 dark:text-slate-100'">
                <RdMoney :amount-minor="item.amount_minor" :show-sign="item.type === 'income'" :masked="isNominalHidden" />
              </span>
            </template>
          </RdTable>
        </RdCard>
      </div>

      <!-- Pemantauan Anggaran (1 Kolom) -->
      <div>
        <RdCard title="Pemantauan Anggaran" description="Alokasi batas pengeluaran kategori aktif">
          <template #actions>
            <a :href="`/t/${tenant?.slug || ''}/apps/pekan/budgets`" class="relative before:absolute before:-inset-x-2 before:-inset-y-3.5 before:content-[''] text-xs text-teal-700 dark:text-teal-400 font-semibold hover:underline">
              Kelola
            </a>
          </template>
          <div class="space-y-4">
            <p v-if="activeBudgets.length === 0" class="text-xs text-slate-500 dark:text-slate-400">
              Belum ada anggaran aktif. Tambahkan anggaran agar pemakaian kategori terpantau.
            </p>
            <div
              v-for="b in activeBudgets"
              :key="b.id"
              class="border-b border-slate-100 dark:border-slate-800 pb-3 last:border-b-0 last:pb-0 text-xs"
            >
              <div class="flex items-center justify-between font-semibold mb-1">
                <span>{{ b.name }}</span>
                <span>{{ Math.round(b.progress_percent || 0) }}%</span>
              </div>
              <div class="w-full bg-slate-100 dark:bg-slate-800 h-2 rounded-full overflow-hidden mb-1.5">
                <div
                  class="h-full bg-teal-700 dark:bg-teal-500"
                  :style="{ width: `${Math.min(b.progress_percent || 0, 100)}%` }"
                ></div>
              </div>
              <div class="flex flex-wrap items-center justify-between gap-x-2 text-xs text-slate-500 dark:text-slate-400">
                <span>Terpakai: <RdMoney :amount-minor="b.spent_amount_minor" :masked="isNominalHidden" /></span>
                <span>Batas: <RdMoney :amount-minor="b.amount_limit_minor" :masked="isNominalHidden" /></span>
              </div>
            </div>
          </div>
        </RdCard>
      </div>
    </div>

    <!-- Baris Bawah: Impian & Tabungan -->
    <RdCard title="Pos Tabungan Aktif" description="Kemajuan akumulasi dana target impian keluarga">
      <template #actions>
        <a :href="`/t/${tenant?.slug || ''}/apps/pekan/savings`" class="relative before:absolute before:-inset-x-2 before:-inset-y-3.5 before:content-[''] text-xs text-teal-700 dark:text-teal-400 font-semibold hover:underline">
          Lihat Rincian
        </a>
      </template>
      <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <p v-if="activeSavings.length === 0" class="text-xs text-slate-500 dark:text-slate-400 md:col-span-2">
          Belum ada pos tabungan aktif. Buat pos baru untuk memantau target impian.
        </p>
        <div
          v-for="s in activeSavings"
          :key="s.id"
          class="p-4 border border-slate-200 dark:border-slate-800 rounded-lg bg-slate-50 dark:bg-slate-800/40"
        >
          <div class="flex items-center justify-between mb-2">
            <h4 class="text-xs font-bold text-slate-800 dark:text-slate-100">{{ s.name }}</h4>
            <RdBadge variant="neutral">{{ Math.round(s.progress_percent || 0) }}%</RdBadge>
          </div>
          <div class="w-full bg-slate-200 dark:bg-slate-700 h-2 rounded-full overflow-hidden mb-2">
            <div class="bg-teal-700 h-full" :style="{ width: `${Math.min(s.progress_percent || 0, 100)}%` }"></div>
          </div>
          <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 text-xs text-slate-600 dark:text-slate-400">
            <span>Terkumpul: <RdMoney :amount-minor="s.current_amount_minor" :masked="isNominalHidden" /></span>
            <span>Target: <RdMoney :amount-minor="s.target_amount_minor" :masked="isNominalHidden" /></span>
          </div>
        </div>
      </div>
    </RdCard>
  </RudimahAppShell>
</template>

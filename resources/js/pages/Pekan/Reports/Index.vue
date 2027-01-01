<script setup lang="ts">
import { ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import RudimahAppShell from '../../../layouts/RudimahAppShell.vue';
import RdPageHeader from '../../../design-system/RdPageHeader.vue';
import RdCard from '../../../design-system/RdCard.vue';
import RdButton from '../../../design-system/RdButton.vue';
import RdMoney from '../../../design-system/RdMoney.vue';
import RdTable from '../../../design-system/RdTable.vue';
import RdDateTime from '../../../design-system/RdDateTime.vue';
import type { User, Tenant } from '../../../types/core';

interface ReportBreakdown {
  category: string;
  total_minor: number;
  percentage: number;
}

interface ReportSummary {
  period: string;
  period_label: string;
  from: string;
  to: string;
  income_minor: number;
  expense_minor: number;
  net_minor: number;
  savings_ratio: number;
  breakdown: ReportBreakdown[];
}

const props = defineProps<{
  user: User;
  tenant: Tenant;
  report: ReportSummary;
  periods: Record<string, string>;
}>();

const period = ref(props.report.period);

const columns = [
  { key: 'category', label: 'Kategori Belanja' },
  { key: 'percentage', label: 'Porsi (%)', width: '120px', align: 'center' as const },
  { key: 'total_minor', label: 'Total Nominal', align: 'right' as const },
];

const statusText = computed(() => {
  const ratio = Number(props.report.savings_ratio || 0);
  const state = ratio >= 20 ? 'sehat' : ratio >= 0 ? 'perlu perhatian' : 'defisit';
  return `Arus kas ${props.report.period_label.toLowerCase()} berada dalam status ${state} dengan rasio tabungan ${ratio}% dari total pendapatan.`;
});

function applyPeriod() {
  router.get(
    `/t/${props.tenant.slug}/apps/pekan/reports`,
    { period: period.value },
    { preserveState: true, preserveScroll: true, replace: true }
  );
}

function exportCsv() {
  window.location.href = `/t/${props.tenant.slug}/apps/pekan/reports/export?period=${period.value}`;
}

function printReport() {
  window.print();
}
</script>

<template>
  <RudimahAppShell :user="user" :tenant="tenant" app-key="pekan" app-name="PEKAN">
    <RdPageHeader
      title="Laporan Arus Kas & Analisis Keuangan"
      description="Evaluasi pergerakan kas masuk, realisasi pos pengeluaran, dan tren bulanan"
      :breadcrumbs="[{ label: 'PEKAN', href: `/t/${tenant.slug}/apps/pekan/dashboard` }, { label: 'Laporan' }]"
    >
      <template #actions>
        <RdButton variant="outline" size="sm" class="inline-flex items-center gap-1.5 !px-2 lg:!px-2.5" title="Unduh Laporan CSV" aria-label="Unduh laporan CSV" @click="exportCsv">
          <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 16.5V19a2 2 0 002 2h14a2 2 0 002-2v-2.5M12 3v13m0 0l-4.5-4.5M12 16l4.5-4.5" />
          </svg>
          <span class="hidden lg:inline">Unduh Laporan CSV</span>
        </RdButton>
        <RdButton variant="primary" size="sm" class="inline-flex items-center gap-1.5 !px-2 lg:!px-2.5" title="Cetak Dokumen PDF" aria-label="Cetak dokumen PDF" @click="printReport">
          <svg class="w-4 h-4 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round" d="M7 8V5a2 2 0 012-2h6a2 2 0 012 2v3M7 16H5a2 2 0 01-2-2v-4a2 2 0 012-2h14a2 2 0 012 2v4a2 2 0 01-2 2h-2M7 14h10v6H7z" />
          </svg>
          <span class="hidden lg:inline">Cetak Dokumen PDF</span>
        </RdButton>
      </template>
    </RdPageHeader>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">
      <div class="lg:col-span-2 space-y-6">
        <RdCard title="Ringkasan Performa Arus Kas">
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 text-xs mb-6">
            <div class="p-3 border rounded-md">
              <span class="text-slate-500 dark:text-slate-400">Total Arus Masuk</span>
              <div class="text-base font-bold text-teal-800 dark:text-teal-300 mt-1">
                <RdMoney :amount-minor="report.income_minor" />
              </div>
            </div>
            <div class="p-3 border rounded-md">
              <span class="text-slate-500 dark:text-slate-400">Total Arus Keluar</span>
              <div class="text-base font-bold text-slate-800 dark:text-slate-200 mt-1">
                <RdMoney :amount-minor="report.expense_minor" />
              </div>
            </div>
            <div class="p-3 border rounded-md">
              <span class="text-slate-500 dark:text-slate-400">Surplus Kas</span>
              <div class="text-base font-bold text-teal-800 dark:text-teal-300 mt-1">
                <RdMoney :amount-minor="report.net_minor" />
              </div>
            </div>
          </div>

          <div class="p-4 bg-slate-50 dark:bg-slate-800/50 rounded-md text-xs text-slate-600 dark:text-slate-300">
            {{ statusText }}
          </div>
        </RdCard>

        <!-- Tabel Distribusi Pengeluaran -->
        <RdCard title="Komposisi Pengeluaran per Kategori">
          <p v-if="report.breakdown.length === 0" class="text-xs text-slate-500 dark:text-slate-400">
            Belum ada pengeluaran tercatat pada periode ini.
          </p>

          <div v-else class="hidden lg:block">
            <RdTable :columns="columns" :items="report.breakdown">
              <template #percentage="{ value }">
                <span class="font-mono text-sm font-medium text-slate-700 dark:text-slate-300">{{ value }}%</span>
              </template>
              <template #total_minor="{ value }">
                <span class="text-sm font-semibold text-slate-800 dark:text-slate-100">
                  <RdMoney :amount-minor="value" />
                </span>
              </template>
            </RdTable>
          </div>

          <!-- Ponsel & tablet: kartu per kategori, tanpa geser horizontal -->
          <div v-if="report.breakdown.length > 0" class="lg:hidden space-y-2">
            <div
              v-for="(row, idx) in report.breakdown"
              :key="idx"
              class="p-3 rounded-md border border-slate-200 dark:border-slate-800 text-xs"
            >
              <div class="flex items-center justify-between gap-2">
                <span class="font-medium text-slate-800 dark:text-slate-100">{{ row.category }}</span>
                <span class="font-mono text-slate-500 dark:text-slate-400">{{ row.percentage }}%</span>
              </div>
              <div class="mt-1 font-semibold text-slate-800 dark:text-slate-100">
                <RdMoney :amount-minor="row.total_minor" />
              </div>
            </div>
          </div>
        </RdCard>
      </div>

      <!-- Parameter Filter Laporan -->
      <div>
        <RdCard title="Filter Rentang Waktu">
          <div class="space-y-4 text-xs">
            <div>
              <label for="report-period" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Periode Laporan</label>
              <select
                id="report-period"
                v-model="period"
                class="w-full min-h-11 px-3 py-2 rounded-md border border-slate-300 dark:border-slate-700 text-xs bg-white dark:bg-slate-800"
                @change="applyPeriod"
              >
                <option v-for="(label, value) in periods" :key="value" :value="value">{{ label }}</option>
              </select>
              <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">
                <RdDateTime :value="report.from" format="date" /> &ndash; <RdDateTime :value="report.to" format="date" />
              </p>
            </div>

            <div class="pt-2">
              <RdButton variant="primary" size="sm" class="w-full min-h-11 justify-center" @click="applyPeriod">
                Perbarui Laporan
              </RdButton>
            </div>
          </div>
        </RdCard>
      </div>
    </div>
  </RudimahAppShell>
</template>

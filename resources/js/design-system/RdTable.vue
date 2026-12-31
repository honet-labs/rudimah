<script setup lang="ts">
interface Column {
  key: string;
  label: string;
  align?: 'left' | 'center' | 'right';
  width?: string;
}

withDefaults(
  defineProps<{
    columns: Column[];
    items?: Record<string, any>[];
    loading?: boolean;
    emptyText?: string;
    maxHeight?: string;
  }>(),
  {
    items: () => [],
    loading: false,
    emptyText: 'Tidak ada data untuk ditampilkan',
  }
);
</script>

<template>
  <div class="w-full overflow-hidden border border-slate-200 dark:border-slate-800 rounded-lg bg-white dark:bg-slate-900 shadow-xs">
    <!-- Ponsel & tablet: satu kartu per baris, tanpa geser horizontal -->
    <div class="lg:hidden divide-y divide-slate-200 dark:divide-slate-800">
      <div v-if="loading" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400 text-xs">
        <div class="flex items-center justify-center gap-2">
          <svg class="animate-spin h-4 w-4 text-teal-700" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
          </svg>
          <span>Sedang memuat data...</span>
        </div>
      </div>
      <div v-else-if="!items || items.length === 0" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400 text-xs">
        {{ emptyText }}
      </div>
      <div v-for="(item, idx) in (items || [])" v-else :key="item.id || idx" class="p-4 space-y-1.5">
        <div v-if="columns.length > 0" class="text-xs font-semibold text-slate-900 dark:text-slate-100">
          <slot :name="columns[0].key" :item="item" :value="item[columns[0].key]">
            {{ item[columns[0].key] }}
          </slot>
        </div>
        <div
          v-for="col in columns.slice(1)"
          :key="col.key"
          class="flex items-start justify-between gap-3 text-xs"
        >
          <span class="shrink-0 text-slate-500 dark:text-slate-400">{{ col.label }}</span>
          <span class="min-w-0 text-right text-slate-800 dark:text-slate-200">
            <slot :name="col.key" :item="item" :value="item[col.key]">
              {{ item[col.key] }}
            </slot>
          </span>
        </div>
      </div>
    </div>

    <div
      class="hidden lg:block overflow-x-auto"
      :style="maxHeight ? { maxHeight, overflowY: 'auto' } : undefined"
    >
      <table class="w-full text-left text-sm text-slate-700 dark:text-slate-300">
        <thead
          :class="[
            'border-b border-slate-200 dark:border-slate-800 text-xs uppercase font-semibold text-slate-600 dark:text-slate-400',
            maxHeight ? 'sticky top-0 z-10' : 'bg-slate-50 dark:bg-slate-800/80'
          ]"
        >
          <tr>
            <th
              v-for="col in columns"
              :key="col.key"
              :style="{ width: col.width }"
              :class="[
                'px-4 py-3',
                maxHeight ? 'sticky top-0 z-10 bg-slate-50 dark:bg-slate-800' : '',
                col.align === 'right' ? 'text-right' : col.align === 'center' ? 'text-center' : 'text-left'
              ]"
            >
              {{ col.label }}
            </th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-200 dark:divide-slate-800">
          <tr v-if="loading">
            <td :colspan="columns.length" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400">
              <div class="flex items-center justify-center gap-2">
                <svg class="animate-spin h-4 w-4 text-teal-700" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                  <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                  <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
                <span>Sedang memuat data...</span>
              </div>
            </td>
          </tr>
          <tr v-else-if="!items || items.length === 0">
            <td :colspan="columns.length" class="px-4 py-8 text-center text-slate-500 dark:text-slate-400 text-xs">
              {{ emptyText }}
            </td>
          </tr>
          <tr
            v-for="(item, idx) in (items || [])"
            v-else
            :key="item.id || idx"
            class="hover:bg-slate-50 dark:hover:bg-slate-800/50 transition-colors"
          >
            <td
              v-for="col in columns"
              :key="col.key"
              :class="[
                'px-4 py-3 text-xs md:text-sm',
                col.align === 'right' ? 'text-right' : col.align === 'center' ? 'text-center' : 'text-left'
              ]"
            >
              <slot :name="col.key" :item="item" :value="item[col.key]">
                {{ item[col.key] }}
              </slot>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </div>
</template>

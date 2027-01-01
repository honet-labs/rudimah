<script setup lang="ts">
import RdInfoTooltip from './RdInfoTooltip.vue';

interface BreadcrumbItem {
  label: string;
  href?: string;
}

withDefaults(
  defineProps<{
    title: string;
    description?: string;
    breadcrumbs?: BreadcrumbItem[];
  }>(),
  {
    breadcrumbs: () => [],
  }
);
</script>

<template>
  <div class="mb-6">
    <nav v-if="breadcrumbs.length > 0" class="mb-1 hidden min-w-0 items-center gap-1.5 overflow-hidden whitespace-nowrap text-xs text-slate-500 sm:flex dark:text-slate-400">
      <template v-for="(item, idx) in breadcrumbs" :key="idx">
        <span v-if="idx > 0" class="text-slate-500 dark:text-slate-400" aria-hidden="true">/</span>
        <a
          v-if="item.href"
          :href="item.href"
          class="hover:text-slate-800 dark:hover:text-slate-200 transition-colors"
        >
          {{ item.label }}
        </a>
        <span v-else class="text-slate-800 dark:text-slate-200 font-medium">
          {{ item.label }}
        </span>
      </template>
    </nav>
    <!-- Judul dan aksi satu baris agar sejajar di semua lebar layar. -->
    <div class="flex items-center justify-between gap-3">
      <div class="flex min-w-0 items-center gap-2">
        <RdInfoTooltip
          v-if="description"
          :text="description"
          title="Informasi Menu"
          class="shrink-0"
        />
        <h1 class="min-w-0 truncate text-xl font-bold tracking-tight text-slate-900 md:text-2xl dark:text-slate-50">
          {{ title }}
        </h1>
      </div>
      <div v-if="$slots.actions" class="flex shrink-0 items-center gap-2 [&>*]:min-h-9 [&>*]:min-w-9">
        <slot name="actions" />
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import RdInfoTooltip from './RdInfoTooltip.vue';

interface BreadcrumbItem {
  label: string;
  href?: string;
}

withDefaults(
  defineProps<{
    title: string;
    titleSuffix?: string;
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
    <div class="flex items-center justify-between gap-3">
      <nav v-if="breadcrumbs.length > 0" class="hidden sm:flex min-w-0 items-center gap-1.5 text-xs text-slate-500 dark:text-slate-400 overflow-hidden whitespace-nowrap">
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
      <div v-if="$slots.actions" class="ml-auto flex shrink-0 items-center gap-2 [&>*]:min-h-10 [&>*]:min-w-10">
        <slot name="actions" />
      </div>
    </div>
    <div class="mt-1 flex items-start gap-2">
      <RdInfoTooltip
        v-if="description"
        :text="description"
        title="Informasi Menu"
        class="shrink-0 mt-0.5"
      />
      <h1 class="min-w-0 text-xl md:text-2xl font-bold tracking-tight text-slate-900 dark:text-slate-50">
        {{ title }}<span v-if="titleSuffix" class="hidden sm:inline">{{ titleSuffix }}</span>
      </h1>
    </div>
  </div>
</template>

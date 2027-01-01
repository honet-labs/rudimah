<script setup lang="ts">
import { computed } from 'vue';

const props = withDefaults(
  defineProps<{
    amountMinor?: number | null;
    currency?: string;
    showSign?: boolean;
    compact?: boolean;
    masked?: boolean;
  }>(),
  {
    amountMinor: 0,
    currency: 'Rp',
    showSign: false,
    compact: false,
    masked: false,
  }
);

const formatted = computed(() => {
  if (props.masked) {
    return `${props.currency} ••••••`;
  }

  const raw = props.amountMinor ?? 0;
  const value = isNaN(raw) ? 0 : Math.round(raw);
  const isNegative = value < 0;
  const absValue = Math.abs(value);

  const formattedNum = new Intl.NumberFormat('id-ID', {
    maximumFractionDigits: 0,
  }).format(absValue);

  let prefix = '';
  if (isNegative) {
    prefix = '- ';
  } else if (props.showSign && value > 0) {
    prefix = '+ ';
  }

  return `${prefix}${props.currency} ${formattedNum}`;
});
</script>

<template>
  <span class="font-mono tracking-tight font-medium whitespace-nowrap">
    {{ formatted }}
  </span>
</template>

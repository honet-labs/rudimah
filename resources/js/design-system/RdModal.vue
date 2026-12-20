<script setup lang="ts">
import { onMounted, onUnmounted, watch } from 'vue';
import RdInfoTooltip from './RdInfoTooltip.vue';

const props = withDefaults(
  defineProps<{
    modelValue: boolean;
    title?: string;
    description?: string;
    maxWidth?: 'sm' | 'md' | 'lg' | 'xl' | '2xl' | '3xl' | '4xl' | '5xl' | '6xl';
  }>(),
  {
    maxWidth: 'md',
  }
);

const emit = defineEmits<{
  (e: 'update:modelValue', value: boolean): void;
  (e: 'close'): void;
}>();

function close() {
  emit('update:modelValue', false);
  emit('close');
}

function handleKeydown(e: KeyboardEvent) {
  if (e.key === 'Escape' && props.modelValue) {
    close();
  }
}

watch(
  () => props.modelValue,
  (val) => {
    if (typeof document !== 'undefined') {
      if (val) {
        document.body.classList.add('overflow-hidden');
      } else {
        document.body.classList.remove('overflow-hidden');
      }
    }
  },
  { immediate: true }
);

onMounted(() => {
  window.addEventListener('keydown', handleKeydown);
});

onUnmounted(() => {
  window.removeEventListener('keydown', handleKeydown);
  if (typeof document !== 'undefined') {
    document.body.classList.remove('overflow-hidden');
  }
});
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200 ease-out"
      enter-from-class="opacity-0"
      enter-to-class="opacity-100"
      leave-active-class="transition duration-150 ease-in"
      leave-from-class="opacity-100"
      leave-to-class="opacity-0"
    >
      <div
        v-if="modelValue"
        class="fixed inset-0 z-50 overflow-y-auto"
        role="dialog"
        aria-modal="true"
        :aria-labelledby="title ? 'rd-modal-title' : undefined"
      >
        <!-- Overlay / Backdrop (ditempatkan di belakang konten dengan z-0) -->
        <div
          class="fixed inset-0 bg-slate-950/60 backdrop-blur-sm transition-opacity"
          aria-hidden="true"
          @click="close"
        ></div>

        <!-- Container Penyelaras Modal (relative z-10 di atas backdrop) -->
        <div class="relative z-10 flex min-h-full items-center justify-center p-4 text-center sm:p-0">
          <!-- Kotak Panel Modal (relative z-20, solid background, elevated shadow) -->
          <div
            :class="[
              'relative z-20 w-full transform overflow-hidden rounded-xl bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-800 p-4 sm:p-6 text-left shadow-2xl transition-all sm:my-8',
              maxWidth === 'sm' ? 'max-w-sm' : maxWidth === 'lg' ? 'max-w-lg' : maxWidth === 'xl' ? 'max-w-xl' : maxWidth === '2xl' ? 'max-w-2xl' : maxWidth === '3xl' ? 'max-w-3xl' : maxWidth === '4xl' ? 'max-w-4xl' : maxWidth === '5xl' ? 'max-w-5xl' : maxWidth === '6xl' ? 'max-w-6xl' : 'max-w-md'
            ]"
            @click.stop
          >
            <div v-if="title || $slots.header" class="mb-4 flex items-start justify-between">
              <div>
                <div class="flex items-center gap-1.5">
                  <RdInfoTooltip
                    v-if="description"
                    :text="description"
                    size="sm"
                    title="Informasi"
                    class="shrink-0"
                  />
                  <h3 v-if="title" id="rd-modal-title" class="min-w-0 text-base font-semibold text-slate-900 dark:text-slate-100">
                    {{ title }}
                  </h3>
                </div>
                <slot name="header" />
              </div>
              <button
                type="button"
                class="text-slate-500 dark:text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 transition-colors p-1.5 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 focus:outline-none focus:ring-2 focus:ring-teal-500"
                @click="close"
                aria-label="Tutup modal"
              >
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                </svg>
              </button>
            </div>

            <div class="mt-2">
              <slot />
            </div>

            <div v-if="$slots.footer" class="mt-6 flex justify-end gap-2 border-t border-slate-100 dark:border-slate-800 pt-4">
              <slot name="footer" />
            </div>
          </div>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>

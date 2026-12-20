<script setup lang="ts">
import { ref, onMounted } from 'vue';
import { useForm } from '@inertiajs/vue3';
import RdButton from '../../design-system/RdButton.vue';
import RdInput from '../../design-system/RdInput.vue';
import RdThemeToggle from '../../design-system/RdThemeToggle.vue';

defineProps<{
  challengeType?: string;
  error?: string;
}>();

const csrfToken = ref('');

function getCsrfToken(): string {
  if (typeof document !== 'undefined') {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
  }
  return '';
}

onMounted(() => {
  csrfToken.value = getCsrfToken();
});

const form = useForm({
  _token: '',
  code: '',
});

function submit() {
  const token = getCsrfToken() || csrfToken.value;
  form.transform((data) => ({
    ...data,
    _token: token,
  })).post('/mfa/verify', {
    headers: {
      'X-CSRF-TOKEN': token,
    },
    preserveScroll: true,
    onError: (errs: any) => {
      if (errs && (errs.message === 'CSRF token mismatch.' || errs.csrf)) {
        window.location.reload();
      }
    },
  });
}
</script>

<template>
  <div class="relative min-h-screen bg-slate-50 dark:bg-slate-950 flex flex-col justify-center py-12 px-4 sm:px-6 lg:px-8">
    <div class="absolute top-4 right-4">
      <RdThemeToggle />
    </div>
    <div class="sm:mx-auto sm:w-full sm:max-w-md text-center">
      <div class="inline-flex items-center justify-center w-10 h-10 rounded-lg bg-teal-800 text-white font-black text-lg mb-2">
        R
      </div>
      <h2 class="text-xl font-bold tracking-tight text-slate-900 dark:text-white uppercase">
        Verifikasi Multi-Faktor (MFA)
      </h2>
      <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
        Masukkan kode 6 digit dari aplikasi autentikator, atau kode pemulihan sekali-pakai
      </p>
    </div>

    <div class="mt-6 sm:mx-auto sm:w-full sm:max-w-md">
      <div class="bg-white dark:bg-slate-900 py-8 px-6 shadow-sm border border-slate-200 dark:border-slate-800 rounded-lg sm:px-10">
        <form @submit.prevent="submit" class="space-y-4">
          <input type="hidden" name="_token" :value="csrfToken" />

          <div v-if="error || form.errors.code" class="p-3 bg-red-50 dark:bg-red-950/40 text-red-800 dark:text-red-200 text-xs rounded-md border border-red-300 dark:border-red-800">
            {{ error || form.errors.code }}
          </div>

          <RdInput
            id="code"
            name="code"
            v-model="form.code"
            label="Kode Autentikasi atau Kode Pemulihan"
            placeholder="123456 atau ABCDE-12345"
            hint="Kode pemulihan hanya dapat dipakai satu kali dan hangus setelah digunakan."
            :error="form.errors.code"
            required
            class="text-center font-mono tracking-widest text-lg"
          />

          <div class="pt-2">
            <RdButton
              type="submit"
              variant="primary"
              class="w-full"
              :loading="form.processing"
            >
              Verifikasi dan Lanjutkan
            </RdButton>
          </div>
        </form>

        <div class="mt-6 border-t border-slate-200 dark:border-slate-800 pt-4 text-center text-xs text-slate-500 dark:text-slate-400">
          Kehilangan akses autentikator dan kode pemulihan? Operator server dapat mereset lewat <span class="font-mono">php artisan admin:reset-password --reset-mfa</span>.
        </div>
      </div>
    </div>
  </div>
</template>

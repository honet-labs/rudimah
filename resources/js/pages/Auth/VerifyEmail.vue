<script setup lang="ts">
import { ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import RdButton from '../../design-system/RdButton.vue';
import RdThemeToggle from '../../design-system/RdThemeToggle.vue';

const props = defineProps<{
  email: string;
  mailConfigured: boolean;
  status?: string | null;
  error?: string | null;
}>();

const form = useForm({});
const resent = ref(false);

function resend() {
  form.post('/email/verification-notification', {
    preserveScroll: true,
    onSuccess: () => {
      resent.value = true;
    },
  });
}

function logout() {
  router.post('/logout');
}

void props;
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
      <h1 class="text-xl font-bold tracking-tight text-slate-900 dark:text-white uppercase">
        Verifikasi Alamat Email
      </h1>
      <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
        Satu langkah lagi sebelum Anda masuk ke ruang kerja
      </p>
    </div>

    <div class="mt-6 sm:mx-auto sm:w-full sm:max-w-md">
      <div class="bg-white dark:bg-slate-900 py-8 px-6 shadow-sm border border-slate-200 dark:border-slate-800 rounded-lg sm:px-8">
        <div v-if="status" class="mb-4 p-3 bg-teal-50 dark:bg-teal-950/40 text-teal-900 dark:text-teal-200 text-xs rounded-md border border-teal-300 dark:border-teal-800">
          {{ status }}
        </div>
        <div v-if="error || form.errors.error" class="mb-4 p-3 bg-red-50 dark:bg-red-950/40 text-red-800 dark:text-red-200 text-xs rounded-md border border-red-300 dark:border-red-800">
          {{ error || form.errors.error }}
        </div>

        <p class="text-sm text-slate-700 dark:text-slate-300">
          Kami telah mengirim tautan verifikasi ke
          <span class="font-semibold break-all">{{ email }}</span>.
          Buka tautan pada email tersebut untuk mengaktifkan akses ruang kerja.
        </p>

        <p v-if="!mailConfigured" class="mt-4 p-3 bg-amber-50 dark:bg-amber-950/40 text-amber-900 dark:text-amber-200 text-xs rounded-md border border-amber-300 dark:border-amber-800">
          Kanal pengiriman email belum dikonfigurasi pada platform. Hubungi administrator untuk mengaktifkan SMTP, atau minta admin memverifikasi akun Anda secara manual.
        </p>

        <div class="mt-6 space-y-2">
          <RdButton
            type="button"
            variant="primary"
            class="w-full"
            :disabled="!mailConfigured || form.processing"
            :loading="form.processing"
            @click="resend"
          >
            {{ resent ? 'Kirim Ulang Tautan' : 'Kirim Ulang Tautan Verifikasi' }}
          </RdButton>
          <RdButton type="button" variant="outline" class="w-full" @click="logout">
            Keluar
          </RdButton>
        </div>
      </div>
    </div>
  </div>
</template>

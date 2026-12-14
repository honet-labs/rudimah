<script setup lang="ts">
import { ref } from 'vue';
import { router, useForm } from '@inertiajs/vue3';
import RdButton from '../../design-system/RdButton.vue';
import RdInput from '../../design-system/RdInput.vue';
import RdThemeToggle from '../../design-system/RdThemeToggle.vue';

interface MfaMethodItem {
  id: string;
  method_type: string;
  is_verified: boolean;
  last_used_at: string | null;
}

const props = defineProps<{
  secret: string;
  otpauthUri: string;
  methods?: MfaMethodItem[];
  status?: string | null;
  error?: string | null;
}>();

const copied = ref(false);

const form = useForm({
  code: '',
});

async function copySecret() {
  try {
    await navigator.clipboard.writeText(props.secret);
    copied.value = true;
  } catch {
    copied.value = false;
  }
}

function submit() {
  form.post('/mfa/setup', {
    preserveScroll: true,
  });
}

function removeMethod(id: string) {
  router.delete(`/mfa/methods/${id}`, { preserveScroll: true });
}
</script>

<template>
  <div class="relative min-h-screen bg-slate-50 dark:bg-slate-950 flex flex-col justify-center py-12 px-4 sm:px-6 lg:px-8">
    <div class="absolute top-4 right-4">
      <RdThemeToggle />
    </div>

    <div class="sm:mx-auto sm:w-full sm:max-w-lg text-center">
      <div class="inline-flex items-center justify-center w-10 h-10 rounded-lg bg-teal-800 text-white font-black text-lg mb-2">
        R
      </div>
      <h1 class="text-xl font-bold tracking-tight text-slate-900 dark:text-white uppercase">
        Aktifkan Autentikasi Dua Faktor
      </h1>
      <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
        Peran administrator wajib memakai TOTP sebelum mengakses ruang kerja
      </p>
    </div>

    <div class="mt-6 sm:mx-auto sm:w-full sm:max-w-lg">
      <div class="bg-white dark:bg-slate-900 py-8 px-6 shadow-sm border border-slate-200 dark:border-slate-800 rounded-lg sm:px-10">
        <div v-if="status" class="mb-4 p-3 bg-teal-50 text-teal-900 text-xs rounded-md border border-teal-300">
          {{ status }}
        </div>
        <div v-if="error || form.errors.code" class="mb-4 p-3 bg-red-50 text-red-800 text-xs rounded-md border border-red-300">
          {{ error || form.errors.code }}
        </div>

        <ol class="space-y-5 text-sm text-slate-700 dark:text-slate-300">
          <li>
            <p class="font-semibold">1. Pasang aplikasi authenticator</p>
            <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
              Google Authenticator, Aegis, 1Password, atau aplikasi TOTP lain.
            </p>
          </li>

          <li>
            <p class="font-semibold">2. Masukkan kunci berikut secara manual</p>
            <div class="mt-2 flex items-center gap-2">
              <code class="flex-1 break-all rounded-md border border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-950 px-3 py-2 font-mono text-xs">
                {{ secret }}
              </code>
              <RdButton type="button" variant="outline" size="sm" @click="copySecret">
                {{ copied ? 'Tersalin' : 'Salin' }}
              </RdButton>
            </div>
            <p class="mt-2 text-[11px] text-slate-400 break-all">
              URI: {{ otpauthUri }}
            </p>
          </li>

          <li>
            <p class="font-semibold">3. Konfirmasi kode 6 digit</p>
            <form class="mt-2 space-y-3" @submit.prevent="submit">
              <RdInput
                id="code"
                v-model="form.code"
                label="Kode TOTP"
                placeholder="Contoh: 123456"
                :error="form.errors.code"
                required
                class="text-center font-mono tracking-widest text-lg"
              />
              <RdButton type="submit" variant="primary" class="w-full" :loading="form.processing">
                Aktifkan MFA
              </RdButton>
            </form>
          </li>
        </ol>

        <div v-if="methods && methods.length" class="mt-6 border-t border-slate-200 dark:border-slate-800 pt-4">
          <p class="text-xs font-semibold text-slate-600 dark:text-slate-300 mb-2">Metode aktif</p>
          <ul class="space-y-2 text-xs">
            <li
              v-for="method in methods"
              :key="method.id"
              class="flex items-center justify-between rounded-md border border-slate-200 dark:border-slate-800 px-3 py-2"
            >
              <span class="uppercase tracking-wide">{{ method.method_type }}</span>
              <RdButton type="button" variant="outline" size="sm" @click="removeMethod(method.id)">
                Hapus
              </RdButton>
            </li>
          </ul>
        </div>
      </div>
    </div>
  </div>
</template>

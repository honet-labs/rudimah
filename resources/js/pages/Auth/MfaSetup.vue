<script setup lang="ts">
import { ref, onUnmounted } from 'vue';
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
  qrSvg: string;
  methods?: MfaMethodItem[];
  recoveryCodes?: string[];
  recoveryCodesRemaining?: number;
  status?: string | null;
  error?: string | null;
}>();

const copied = ref(false);
const copiedRecovery = ref(false);
const deleteCode = ref('');
const deleteError = ref('');
const shownRecoveryCodes = ref<string[]>(props.recoveryCodes || []);

onUnmounted(() => {
  shownRecoveryCodes.value = [];
});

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

async function copyRecoveryCodes() {
  try {
    await navigator.clipboard.writeText(shownRecoveryCodes.value.join('\n'));
    copiedRecovery.value = true;
  } catch {
    copiedRecovery.value = false;
  }
}

function removeMethod(id: string) {
  if (!deleteCode.value.trim()) {
    deleteError.value = 'Masukkan kode TOTP atau kode pemulihan untuk konfirmasi penghapusan.';
    return;
  }

  deleteError.value = '';
  router.delete(`/mfa/methods/${id}`, {
    data: { code: deleteCode.value.trim() },
    preserveScroll: true,
    onError: () => {
      deleteError.value = 'Kode konfirmasi tidak valid. Metode MFA tidak dihapus.';
    },
  });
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
        <div v-if="status" class="mb-4 p-3 bg-teal-50 dark:bg-teal-950/40 text-teal-900 dark:text-teal-200 text-xs rounded-md border border-teal-300 dark:border-teal-800">
          {{ status }}
        </div>
        <div v-if="error || form.errors.code" class="mb-4 p-3 bg-red-50 dark:bg-red-950/40 text-red-800 dark:text-red-200 text-xs rounded-md border border-red-300 dark:border-red-800">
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
            <p class="font-semibold">2. Pindai kode QR</p>
            <div class="mt-2 flex justify-center rounded-md border border-slate-200 dark:border-slate-800 bg-white p-3">
              <div class="w-[200px] h-[200px]" role="img" aria-label="Kode QR pendaftaran autentikator" v-html="qrSvg"></div>
            </div>
            <p class="mt-2 text-xs text-slate-500 dark:text-slate-400">
              Tidak bisa memindai? Masukkan kunci di bawah secara manual.
            </p>
          </li>

          <li>
            <p class="font-semibold">3. Atau masukkan kunci berikut secara manual</p>
            <div class="mt-2 flex items-center gap-2">
              <code class="flex-1 break-all rounded-md border border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-950 px-3 py-2 font-mono text-xs">
                {{ secret }}
              </code>
              <RdButton type="button" variant="outline" size="sm" @click="copySecret">
                {{ copied ? 'Tersalin' : 'Salin' }}
              </RdButton>
            </div>
            <p class="mt-2 text-[11px] text-slate-500 dark:text-slate-400 break-all">
              URI: {{ otpauthUri }}
            </p>
          </li>

          <li>
            <p class="font-semibold">4. Konfirmasi kode 6 digit</p>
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

        <div v-if="shownRecoveryCodes.length" class="mt-6 rounded-md border border-amber-300 bg-amber-50 p-4 dark:border-amber-800 dark:bg-amber-950/30">
          <div class="flex items-start justify-between gap-3">
            <div>
              <p class="text-xs font-semibold text-amber-900 dark:text-amber-200">
                Kode Pemulihan (ditampilkan sekali)
              </p>
              <p class="mt-1 text-[11px] text-amber-800 dark:text-amber-300">
                Setiap kode hanya berlaku satu kali. Simpan di tempat aman; kode tidak dapat ditampilkan ulang.
              </p>
            </div>
            <RdButton type="button" variant="outline" size="sm" @click="copyRecoveryCodes">
              {{ copiedRecovery ? 'Tersalin' : 'Salin Semua' }}
            </RdButton>
          </div>
          <ul class="mt-3 grid grid-cols-1 sm:grid-cols-2 gap-1 font-mono text-xs text-amber-950 dark:text-amber-100">
            <li v-for="code in shownRecoveryCodes" :key="code">{{ code }}</li>
          </ul>
        </div>

        <div v-if="methods && methods.length" class="mt-6 border-t border-slate-200 dark:border-slate-800 pt-4">
          <p class="text-xs font-semibold text-slate-600 dark:text-slate-300 mb-1">Metode aktif</p>
          <p class="text-[11px] text-slate-500 dark:text-slate-400">
            Kode pemulihan tersisa: {{ recoveryCodesRemaining ?? 0 }}. Penghapusan metode wajib dikonfirmasi kode TOTP atau kode pemulihan.
          </p>
          <div v-if="deleteError" class="mt-2 p-2 text-xs rounded-md border border-red-300 dark:border-red-800 bg-red-50 dark:bg-red-950/40 text-red-800 dark:text-red-200">
            {{ deleteError }}
          </div>
          <RdInput
            id="delete-code"
            v-model="deleteCode"
            label="Kode konfirmasi"
            placeholder="123456 atau ABCDE-12345"
            hint="Dipakai sekali untuk setiap aksi hapus metode."
            class="mt-2"
          />
          <ul class="mt-2 space-y-2 text-xs">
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

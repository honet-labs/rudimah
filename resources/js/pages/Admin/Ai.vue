<script setup lang="ts">
import { ref, computed } from 'vue';
import { router } from '@inertiajs/vue3';
import RudimahAppShell from '../../layouts/RudimahAppShell.vue';
import RdPageHeader from '../../design-system/RdPageHeader.vue';
import RdCard from '../../design-system/RdCard.vue';
import RdBadge from '../../design-system/RdBadge.vue';
import RdButton from '../../design-system/RdButton.vue';
import RdInput from '../../design-system/RdInput.vue';
import RdSelect from '../../design-system/RdSelect.vue';
import RdCheckbox from '../../design-system/RdCheckbox.vue';
import RdAlert from '../../design-system/RdAlert.vue';
import RdModal from '../../design-system/RdModal.vue';
import { secureFetch } from '../../utils/csrf';
import type { User, Tenant } from '../../types/core';

interface AiProviderDetail {
  name: string;
  api_key?: string;
  has_api_key: boolean;
  api_endpoint: string;
  model: string;
  is_configured: boolean;
}

interface AiSettingsProp {
  active_provider: string;
  is_enabled: boolean;
  providers: Record<'gemini' | 'openai' | 'claude' | '9router' | 'hermes' | 'openclaw', AiProviderDetail>;
}

const props = defineProps<{
  user: User;
  tenant?: Tenant | null;
  status?: string;
  error?: string;
  aiSettings?: AiSettingsProp;
}>();

type ProviderCode = 'gemini' | 'openai' | 'claude' | '9router' | 'hermes' | 'openclaw';

interface AiProviderTab {
  code: ProviderCode;
  tab: string;
  optionLabel: string;
  title: string;
  description: string;
  endpointLabel: string;
  endpointPlaceholder: string;
  endpointHint: string;
  keyLabel: string;
  keyPlaceholder: string;
  keyHint: string;
  modelLabel: string;
  modelPlaceholder: string;
  modelHint: string;
  requiresKey: boolean;
}

const providerTabs: AiProviderTab[] = [
  {
    code: 'gemini',
    tab: 'Google Gemini',
    optionLabel: 'Google Gemini (Direkomendasikan)',
    title: 'Pengaturan Google Gemini',
    description: 'Integrasi resmi model Gemini Flash & Gemini Pro dari Google AI Studio',
    endpointLabel: 'URL Endpoint API Google Gemini',
    endpointPlaceholder: 'https://generativelanguage.googleapis.com',
    endpointHint: 'Endpoint REST API resmi Google Gemini atau reverse proxy',
    keyLabel: 'API Key Google Gemini',
    keyPlaceholder: 'Contoh: AIzaSy...',
    keyHint: 'Dapatkan token otentikasi dari Google AI Studio (aistudio.google.com)',
    modelLabel: 'Model Default Gemini',
    modelPlaceholder: 'gemini-1.5-flash',
    modelHint: 'Nama model Gemini (contoh: gemini-1.5-flash, gemini-1.5-pro)',
    requiresKey: true,
  },
  {
    code: 'openai',
    tab: 'OpenAI ChatGPT',
    optionLabel: 'OpenAI ChatGPT (GPT-4o / GPT-4o-mini)',
    title: 'Pengaturan OpenAI ChatGPT',
    description: 'Integrasi model OpenAI GPT-4o, GPT-4o-mini, atau gateway kompatibel',
    endpointLabel: 'URL Endpoint API OpenAI',
    endpointPlaceholder: 'https://api.openai.com/v1',
    endpointHint: 'Endpoint REST API OpenAI v1 atau proxy gateway yang kompatibel',
    keyLabel: 'API Key / Token OpenAI',
    keyPlaceholder: 'Contoh: sk-proj-...',
    keyHint: 'Dapatkan API key dari platform.openai.com/api-keys',
    modelLabel: 'Model Default OpenAI',
    modelPlaceholder: 'gpt-4o-mini',
    modelHint: 'Nama model OpenAI (contoh: gpt-4o-mini, gpt-4o, gpt-3.5-turbo)',
    requiresKey: true,
  },
  {
    code: 'claude',
    tab: 'Anthropic Claude',
    optionLabel: 'Anthropic Claude (Claude 3.5 Sonnet / Haiku)',
    title: 'Pengaturan Anthropic Claude',
    description: 'Integrasi model Claude 3.5 Sonnet, Claude 3 Opus, dan Claude 3.5 Haiku',
    endpointLabel: 'URL Endpoint API Claude',
    endpointPlaceholder: 'https://api.anthropic.com/v1',
    endpointHint: 'Endpoint REST API Anthropic Claude v1',
    keyLabel: 'API Key / Token Anthropic',
    keyPlaceholder: 'Contoh: sk-ant-api03-...',
    keyHint: 'Dapatkan token otentikasi dari console.anthropic.com',
    modelLabel: 'Model Default Claude',
    modelPlaceholder: 'claude-3-5-sonnet-20241022',
    modelHint: 'Nama model Claude (contoh: claude-3-5-sonnet-20241022, claude-3-5-haiku-20241022)',
    requiresKey: true,
  },
  {
    code: '9router',
    tab: '9Router AI Gateway',
    optionLabel: '9Router AI Gateway (Multi-Model Gateway)',
    title: 'Pengaturan 9Router AI Gateway',
    description: 'Integrasi gateway terpadu multi-penyedia AI dengan protokol kompatibel OpenAI',
    endpointLabel: 'URL Endpoint API 9Router Gateway',
    endpointPlaceholder: 'https://api.9router.com/v1',
    endpointHint: 'Endpoint REST API server 9Router Gateway (misal: https://api.9router.com/v1 atau server mandiri)',
    keyLabel: 'Token Akses / API Key 9Router',
    keyPlaceholder: 'Masukkan token akses 9Router',
    keyHint: 'Dapatkan token otentikasi dari panel 9Router',
    modelLabel: 'Model Default 9Router',
    modelPlaceholder: 'gpt-4o-mini',
    modelHint: 'Nama model tujuan di 9Router. Untuk pemindaian struk (OCR), pastikan memilih model yang mendukung vision (contoh: gpt-4o-mini, gpt-4o, gemini-1.5-flash, claude-3-5-sonnet)',
    requiresKey: true,
  },
  {
    code: 'hermes',
    tab: 'Hermes Agent',
    optionLabel: 'Hermes Agent (Nous Hermes 3 via Ollama/vLLM)',
    title: 'Pengaturan Hermes Agent',
    description: 'Model penalaran mandiri melalui endpoint kompatibel OpenAI (Ollama/vLLM). Belum mendukung pemindaian struk (OCR).',
    endpointLabel: 'URL Endpoint API Hermes',
    endpointPlaceholder: 'http://localhost:11434/v1',
    endpointHint: 'Endpoint REST API Ollama, vLLM, atau server Hermes yang kompatibel OpenAI',
    keyLabel: 'API Key / Token Hermes (opsional)',
    keyPlaceholder: 'Kosongkan jika server lokal tanpa otentikasi',
    keyHint: 'Opsional untuk server mandiri; isi bila endpoint memerlukan Bearer token',
    modelLabel: 'Model Default Hermes',
    modelPlaceholder: 'hermes-3-llama-3.1-8b',
    modelHint: 'Nama model di server (contoh: hermes-3-llama-3.1-8b, hermes3:8b)',
    requiresKey: false,
  },
  {
    code: 'openclaw',
    tab: 'OpenClaw Agent',
    optionLabel: 'OpenClaw Agent (Otomasi Tugas)',
    title: 'Pengaturan OpenClaw Agent',
    description: 'Agen otomasi tugas melalui endpoint kompatibel OpenAI. Belum mendukung ekstraksi gambar struk.',
    endpointLabel: 'URL Endpoint API OpenClaw',
    endpointPlaceholder: 'http://localhost:8080/v1',
    endpointHint: 'Endpoint REST API server OpenClaw yang kompatibel OpenAI',
    keyLabel: 'API Key / Token OpenClaw (opsional)',
    keyPlaceholder: 'Kosongkan jika server lokal tanpa otentikasi',
    keyHint: 'Opsional untuk server mandiri; isi bila endpoint memerlukan Bearer token',
    modelLabel: 'Model Default OpenClaw',
    modelPlaceholder: 'openclaw-agent-v1',
    modelHint: 'Nama model agen di server OpenClaw',
    requiresKey: false,
  },
];

const aiProviderOptions = providerTabs.map(({ code, optionLabel }) => ({ label: optionLabel, value: code }));

const savedAiTab = typeof window !== 'undefined' ? localStorage.getItem('rudimah_admin_ai_tab') : null;
const activeAiTab = ref<ProviderCode>(
  (savedAiTab as ProviderCode) || (props.aiSettings?.active_provider as ProviderCode) || 'gemini'
);

function switchAiTab(tab: ProviderCode) {
  activeAiTab.value = tab;
  if (typeof window !== 'undefined') {
    localStorage.setItem('rudimah_admin_ai_tab', tab);
  }
}

const isAiSaving = ref(false);
const isAiTesting = ref(false);
const showTestAiModal = ref(false);
const testAiProvider = ref<ProviderCode>(activeAiTab.value);

const aiForm = ref({
  active_provider: props.aiSettings?.active_provider || 'gemini',
  is_enabled: props.aiSettings?.is_enabled ?? true,
  ...(Object.fromEntries(
    providerTabs.map(({ code, endpointPlaceholder, modelPlaceholder }) => [
      code,
      {
        api_endpoint: props.aiSettings?.providers?.[code]?.api_endpoint || endpointPlaceholder,
        api_key: '',
        model: props.aiSettings?.providers?.[code]?.model || modelPlaceholder,
      },
    ])
  ) as Record<ProviderCode, { api_endpoint: string; api_key: string; model: string }>),
});

function saveAiSettings() {
  isAiSaving.value = true;
  if (typeof window !== 'undefined') {
    localStorage.setItem('rudimah_admin_ai_tab', activeAiTab.value);
  }
  router.post('/admin/ai', aiForm.value, {
    preserveScroll: true,
    onFinish: () => {
      isAiSaving.value = false;
    },
  });
}

const aiTestResult = ref<{
  loading: boolean;
  success?: boolean;
  message?: string;
  latency_ms?: number;
} | null>(null);

const aiCardAlert = ref<{ type: 'success' | 'error'; message: string } | null>(null);

function openAiTestModal(provider: ProviderCode) {
  testAiProvider.value = provider;
  aiTestResult.value = null;
  showTestAiModal.value = true;
}

const currentTestingConfig = computed(() => {
  const provider = testAiProvider.value;
  return aiForm.value[provider];
});

async function runAiTest() {
  isAiTesting.value = true;
  const target = testAiProvider.value;
  const cfg = aiForm.value[target];

  aiTestResult.value = { loading: true };

  try {
    const res = await secureFetch('/admin/ai/test', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify({
        provider: target,
        api_endpoint: cfg.api_endpoint,
        api_key: cfg.api_key || undefined,
        model: cfg.model,
      }),
    });

    const data = await res.json();
    if (res.ok && data.success) {
      aiTestResult.value = {
        loading: false,
        success: true,
        message: data.message,
        latency_ms: data.latency_ms,
      };
      aiCardAlert.value = {
        type: 'success',
        message: data.message,
      };
    } else {
      aiTestResult.value = {
        loading: false,
        success: false,
        message: data.message || 'Gagal terhubung ke penyedia AI.',
      };
      aiCardAlert.value = {
        type: 'error',
        message: data.message || 'Gagal terhubung ke penyedia AI.',
      };
    }
  } catch (err: any) {
    const errMsg = 'Gangguan jaringan saat menguji koneksi: ' + (err.message || 'Koneksi gagal');
    aiTestResult.value = {
      loading: false,
      success: false,
      message: errMsg,
    };
    aiCardAlert.value = {
      type: 'error',
      message: errMsg,
    };
  } finally {
    isAiTesting.value = false;
  }
}

interface DetectedModelItem {
  id: string;
  name: string;
  description?: string;
}

const detectingModels = ref<Record<ProviderCode, boolean>>({
  gemini: false,
  openai: false,
  claude: false,
  '9router': false,
  hermes: false,
  openclaw: false,
});

const detectedModels = ref<Record<ProviderCode, DetectedModelItem[]>>({
  gemini: [],
  openai: [],
  claude: [],
  '9router': [],
  hermes: [],
  openclaw: [],
});

const modelDetectionMessages = ref<Record<ProviderCode, { success: boolean; text: string } | null>>({
  gemini: null,
  openai: null,
  claude: null,
  '9router': null,
  hermes: null,
  openclaw: null,
});

async function detectModels(provider: ProviderCode) {
  detectingModels.value[provider] = true;
  modelDetectionMessages.value[provider] = null;
  const cfg = aiForm.value[provider];

  try {
    const res = await secureFetch('/admin/ai/models', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        Accept: 'application/json',
      },
      body: JSON.stringify({
        provider,
        api_endpoint: cfg.api_endpoint || undefined,
        api_key: cfg.api_key || undefined,
      }),
    });

    const data = await res.json().catch(() => ({}));

    if (res.ok && data.success && Array.isArray(data.models)) {
      detectedModels.value[provider] = data.models;
      modelDetectionMessages.value[provider] = {
        success: true,
        text: data.message || `Ditemukan ${data.models.length} model yang tersedia.`,
      };
      if (!cfg.model && data.models.length > 0) {
        cfg.model = data.models[0].id;
      }
    } else {
      modelDetectionMessages.value[provider] = {
        success: false,
        text: data.message || 'Gagal mendeteksi model. Pastikan API key dan URL endpoint valid.',
      };
    }
  } catch (err: any) {
    modelDetectionMessages.value[provider] = {
      success: false,
      text: 'Gangguan jaringan saat mendeteksi model: ' + (err.message || 'Koneksi gagal'),
    };
  } finally {
    detectingModels.value[provider] = false;
  }
}
</script>

<template>
  <RudimahAppShell
    :user="user"
    :tenant="tenant || undefined"
    app-key="admin"
    app-name="Administrasi Sistem"
  >
    <RdPageHeader
      title="Penyedia AI Platform Terpusat"
      description="Atur kecerdasan buatan terpusat untuk Asisten Keuangan, Ekstraksi Struk OCR, dan Analisis Cerdas di seluruh ruang RUDIMAH (Google Gemini, OpenAI, Anthropic Claude, 9Router Gateway, Hermes Agent, OpenClaw Agent)"
      :breadcrumbs="[{ label: 'Administrasi', href: '/admin' }, { label: 'Penyedia AI Platform' }]"
    >
      <template #actions>
        <a href="/workspaces" class="w-full sm:w-auto">
          <RdButton variant="outline" size="sm" class="w-full sm:w-auto">
            Kembali ke Pemilih Ruang
          </RdButton>
        </a>
      </template>
    </RdPageHeader>

    <div v-if="status" class="mb-4 sm:mb-6">
      <RdAlert variant="success" title="Operasi Berhasil">
        {{ status }}
      </RdAlert>
    </div>
    <div v-if="error" class="mb-4 sm:mb-6">
      <RdAlert variant="error" title="Kendala Sistem">
        {{ error }}
      </RdAlert>
    </div>

    <!-- Banner Hasil Pengujian AI Terkini -->
    <div v-if="aiCardAlert" class="mb-4">
      <RdAlert
        :variant="aiCardAlert.type"
        :title="aiCardAlert.type === 'success' ? 'Hasil Pengujian AI Berhasil' : 'Kendala Uji Koneksi AI'"
      >
        {{ aiCardAlert.message }}
      </RdAlert>
    </div>

    <RdCard
      title="Konfigurasi Model & Kunci API"
      description="Konfigurasi di bawah ini berlaku untuk seluruh ruang dan seluruh fitur kecerdasan buatan RUDIMAH."
      class="mb-6"
    >
      <!-- Ringkasan Status Penyedia AI -->
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 sm:gap-4 mb-6">
        <div
          v-for="(prov, provKey) in props.aiSettings?.providers"
          :key="provKey"
          :class="[
            'p-3.5 sm:p-4 rounded-xl border transition-all cursor-pointer',
            aiForm.active_provider === provKey
              ? 'border-teal-600 bg-teal-50/50 dark:bg-teal-950/20 shadow-sm'
              : 'border-slate-200 dark:border-slate-800 bg-slate-50/70 dark:bg-slate-900/60 hover:border-slate-300'
          ]"
          @click="aiForm.active_provider = provKey as any; switchAiTab(provKey as any)"
        >
          <div class="flex items-center justify-between gap-2 mb-1.5">
            <span class="text-xs sm:text-sm font-semibold text-slate-900 dark:text-white truncate">
              {{ prov.name }}
            </span>
            <RdBadge v-if="aiForm.active_provider === provKey" variant="info" class="shrink-0 text-[10px]">
              Aktif
            </RdBadge>
            <button
              v-else
              type="button"
              class="text-[10px] text-teal-600 dark:text-teal-400 hover:underline shrink-0 font-medium"
              @click.stop="aiForm.active_provider = provKey as any; switchAiTab(provKey as any)"
            >
              Aktifkan
            </button>
          </div>
          <p class="text-[11px] text-slate-500 dark:text-slate-400 font-mono truncate mb-2">
            {{ prov.model || '-' }}
          </p>
          <div class="flex items-center justify-between pt-1 border-t border-slate-200/60 dark:border-slate-800">
            <span class="text-[10px] text-slate-500 dark:text-slate-400">Status Kunci:</span>
            <RdBadge :variant="prov.is_configured ? 'success' : 'neutral'" class="text-[10px]">
              {{ prov.is_configured ? 'Tersedia' : 'Belum Ada' }}
            </RdBadge>
          </div>
        </div>
      </div>

      <form @submit.prevent="saveAiSettings">
        <!-- Opsi Global AI Platform -->
        <div class="p-4 rounded-xl border border-slate-200 dark:border-slate-800 bg-slate-50/50 dark:bg-slate-900/40 mb-6 space-y-4">
          <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
            <RdCheckbox
              v-model="aiForm.is_enabled"
              label="Aktifkan Layanan Kecerdasan Buatan (AI) Global"
              description="Izinkan fitur asisten chat cerdas dan ekstraksi bukti transaksi otomatis di seluruh ruang"
            />
            <RdButton
              type="button"
              variant="outline"
              size="sm"
              class="w-full sm:w-auto shrink-0"
              :disabled="isAiTesting"
              @click="openAiTestModal(aiForm.active_provider as any)"
            >
              <span v-if="isAiTesting">Menguji Koneksi...</span>
              <span v-else>Uji Koneksi AI Aktif</span>
            </RdButton>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-4 pt-2 border-t border-slate-200/60 dark:border-slate-800 items-start">
            <RdSelect
              v-model="aiForm.active_provider"
              label="Penyedia AI Aktif Platform"
              :options="aiProviderOptions"
              hint="Penyedia AI terpadu yang digunakan untuk seluruh fitur sistem: Chat Asisten dan Pindai Struk (OCR)"
            />

            <div class="space-y-1.5 p-3 rounded-lg border border-slate-200/60 dark:border-slate-800 bg-slate-100/50 dark:bg-slate-800/40">
              <div class="flex items-center justify-between">
                <span class="text-xs font-medium text-slate-700 dark:text-slate-300">Konfigurasi AI Terpadu</span>
                <RdBadge variant="success" class="text-[10px]">
                  Sinkron Otomatis
                </RdBadge>
              </div>
              <p class="text-[11px] text-slate-500 dark:text-slate-400 leading-relaxed">
                Fitur <strong>Chat Asisten</strong> dan <strong>Pindai Struk (OCR)</strong> otomatis menggunakan penyedia dan model yang sama:
                <span class="font-mono font-medium text-teal-700 dark:text-teal-400">
                  {{ aiForm[aiForm.active_provider]?.model || 'Mengikuti Model Penyedia' }}
                </span>.
              </p>
            </div>
          </div>
        </div>

        <!-- Navigasi Tab Pengaturan Tiap Penyedia AI -->
        <div class="border-b border-slate-200 dark:border-slate-800 mb-6 flex gap-1 sm:gap-2 overflow-x-auto pb-1 -mb-px">
          <button
            v-for="tab in providerTabs"
            :key="tab.code"
            type="button"
            :class="[
              'px-3 sm:px-4 py-2 sm:py-2.5 text-xs font-semibold rounded-t-lg transition-colors border-b-2 flex items-center gap-1.5 sm:gap-2 shrink-0 cursor-pointer',
              activeAiTab === tab.code
                ? 'border-teal-600 text-teal-700 dark:text-teal-400 bg-teal-50/50 dark:bg-teal-950/20'
                : 'border-transparent text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white'
            ]"
            @click="switchAiTab(tab.code)"
          >
            <span>{{ tab.tab }}</span>
            <span v-if="props.aiSettings?.providers?.[tab.code]?.is_configured" class="h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
          </button>
        </div>

        <!-- Panel Konfigurasi Penyedia AI Terpilih -->
        <div
          v-for="tab in providerTabs"
          :key="tab.code"
          v-show="activeAiTab === tab.code"
          class="space-y-4"
        >
          <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3 pb-3 border-b border-slate-100 dark:border-slate-800">
            <div>
              <div class="flex items-center gap-2">
                <h4 class="text-sm font-semibold text-slate-900 dark:text-white">{{ tab.title }}</h4>
                <RdBadge :variant="aiForm.active_provider === tab.code ? 'success' : 'neutral'" class="text-[10px]">
                  {{ aiForm.active_provider === tab.code ? 'Penyedia Utama Aktif' : 'Tidak Aktif' }}
                </RdBadge>
              </div>
              <p class="text-xs text-slate-500 dark:text-slate-400">{{ tab.description }}</p>
            </div>

            <div class="flex flex-wrap items-center gap-2 shrink-0">
              <RdButton
                v-if="aiForm.active_provider !== tab.code"
                type="button"
                variant="primary"
                size="sm"
                class="text-xs shrink-0"
                @click="aiForm.active_provider = tab.code"
              >
                Jadikan Penyedia Aktif
              </RdButton>
              <RdButton
                type="button"
                variant="outline"
                size="sm"
                class="text-xs shrink-0"
                :disabled="detectingModels[tab.code] || (tab.requiresKey && !aiForm[tab.code].api_key && !props.aiSettings?.providers?.[tab.code]?.has_api_key)"
                @click="detectModels(tab.code)"
              >
                <span v-if="detectingModels[tab.code]">Mendeteksi Model...</span>
                <span v-else>Deteksi Model Otomatis</span>
              </RdButton>
              <RdButton
                type="button"
                variant="outline"
                size="sm"
                class="text-xs shrink-0"
                :disabled="isAiTesting || (tab.requiresKey && !aiForm[tab.code].api_key && !props.aiSettings?.providers?.[tab.code]?.has_api_key)"
                @click="openAiTestModal(tab.code)"
              >
                Uji Koneksi {{ tab.tab }}
              </RdButton>
            </div>
          </div>

          <div class="grid grid-cols-1 md:grid-cols-2 gap-3 sm:gap-4">
            <div class="md:col-span-2">
              <RdInput
                v-model="aiForm[tab.code].api_endpoint"
                :label="tab.endpointLabel"
                :placeholder="tab.endpointPlaceholder"
                :hint="tab.endpointHint"
                required
              />
            </div>

            <RdInput
              v-model="aiForm[tab.code].api_key"
              :label="tab.keyLabel"
              type="password"
              :placeholder="props.aiSettings?.providers?.[tab.code]?.has_api_key ? '•••••••• (Tersimpan - isi hanya jika ingin mengganti)' : tab.keyPlaceholder"
              :hint="props.aiSettings?.providers?.[tab.code]?.has_api_key ? 'Kunci tersimpan aman dan terenkripsi di basis data platform.' : tab.keyHint"
            />

            <div class="space-y-2">
              <div v-if="detectedModels[tab.code].length > 0">
                <RdSelect
                  v-model="aiForm[tab.code].model"
                  label="Pilih dari Model Terdeteksi"
                  :options="[
                    { label: '-- Pilih dari ' + detectedModels[tab.code].length + ' Model ' + tab.tab + ' Tersedia --', value: '' },
                    ...detectedModels[tab.code].map(m => ({ label: m.name, value: m.id }))
                  ]"
                  hint="Pilih untuk mengisi kolom model default secara otomatis"
                />
              </div>

              <RdInput
                v-model="aiForm[tab.code].model"
                :label="tab.modelLabel"
                :placeholder="tab.modelPlaceholder"
                :hint="tab.modelHint"
                required
              />

              <p
                v-if="modelDetectionMessages[tab.code]"
                :class="[
                  'text-xs mt-1',
                  modelDetectionMessages[tab.code]?.success
                    ? 'text-teal-600 dark:text-teal-400 font-medium'
                    : 'text-red-600 dark:text-red-400'
                ]"
              >
                {{ modelDetectionMessages[tab.code]?.text }}
              </p>
            </div>
          </div>
        </div>

        <!-- Aksi Simpan AI Platform -->
        <div class="mt-6 pt-4 border-t border-slate-200 dark:border-slate-800 flex flex-col-reverse sm:flex-row sm:items-center sm:justify-between gap-3">
          <p class="text-xs text-slate-500 dark:text-slate-400 text-center sm:text-left">
            Konfigurasi ini berlaku instan ke seluruh modul PEKAN dan asisten AI tanpa perlu restart kontainer.
          </p>
          <RdButton
            type="submit"
            variant="primary"
            :disabled="isAiSaving"
            class="w-full sm:w-auto shrink-0"
          >
            <span v-if="isAiSaving">Menyimpan Konfigurasi AI...</span>
            <span v-else>Simpan Konfigurasi AI Platform</span>
          </RdButton>
        </div>
      </form>
    </RdCard>

    <!-- Modal Uji Konektivitas AI -->
    <RdModal
      v-model="showTestAiModal"
      title="Uji Konektivitas Penyedia AI"
      description="Lakukan permintaan ping verifikasi ke endpoint dan token otentikasi penyedia AI terpilih"
      max-width="md"
    >
      <div class="space-y-3 py-2">
        <div class="p-3 rounded-lg border border-slate-200 dark:border-slate-800 bg-slate-50 dark:bg-slate-900/50 text-xs text-slate-600 dark:text-slate-300">
          <div class="font-semibold text-slate-900 dark:text-white mb-1">
            Penyedia yang Diuji: {{ testAiProvider.toUpperCase() }}
          </div>
          <div>Endpoint: <span class="font-mono text-[11px]">{{ currentTestingConfig?.api_endpoint }}</span></div>
          <div>Model: <span class="font-mono text-[11px]">{{ currentTestingConfig?.model }}</span></div>
        </div>

        <!-- Indikator Loading Saat Pengujian Berlangsung -->
        <div v-if="aiTestResult?.loading" class="p-4 rounded-lg bg-teal-50 dark:bg-teal-950/30 border border-teal-200 dark:border-teal-800 text-xs text-teal-800 dark:text-teal-300 flex items-center gap-2">
          <svg class="animate-spin h-4 w-4 text-teal-700 dark:text-teal-400 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
          </svg>
          <span>Menghubungi endpoint dan melakukan uji respon model...</span>
        </div>

        <!-- Hasil Pengujian Sukses -->
        <div v-else-if="aiTestResult?.success === true" class="space-y-2">
          <RdAlert variant="success" title="Koneksi Berhasil Diverifikasi">
            {{ aiTestResult.message }}
          </RdAlert>
        </div>

        <!-- Hasil Pengujian Gagal -->
        <div v-else-if="aiTestResult?.success === false" class="space-y-2">
          <RdAlert variant="error" title="Koneksi Gagal / Kendala Otentikasi">
            {{ aiTestResult.message }}
          </RdAlert>
        </div>

        <p v-if="!aiTestResult || aiTestResult.loading" class="text-xs text-slate-500 dark:text-slate-400">
          Sistem akan mengirimkan permintaan verifikasi ke endpoint AI di atas untuk memastikan otentikasi kunci API dan keterjangkauan layanan berfungsi dengan baik.
        </p>
      </div>

      <template #footer>
        <div class="flex flex-col-reverse sm:flex-row items-stretch sm:items-center justify-end gap-2 w-full">
          <RdButton
            variant="outline"
            size="sm"
            class="w-full sm:w-auto"
            :disabled="isAiTesting"
            @click="showTestAiModal = false"
          >
            {{ aiTestResult?.success !== undefined ? 'Tutup' : 'Batal' }}
          </RdButton>
          <RdButton
            variant="primary"
            size="sm"
            class="w-full sm:w-auto"
            :disabled="isAiTesting"
            @click="runAiTest"
          >
            <span v-if="isAiTesting">Menguji Koneksi...</span>
            <span v-else-if="aiTestResult?.success !== undefined">Uji Ulang Koneksi</span>
            <span v-else>Jalankan Uji Koneksi</span>
          </RdButton>
        </div>
      </template>
    </RdModal>
  </RudimahAppShell>
</template>

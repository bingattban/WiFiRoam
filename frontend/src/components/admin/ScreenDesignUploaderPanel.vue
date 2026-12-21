<script setup lang="ts">
import { CheckCircle2, FileCode2, RefreshCw, RotateCcw, Send, UploadCloud } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import {
  activateAdminScreenDesign,
  fetchAdminScreenDesigns,
  promoteHotspotScreenDesignRelease,
  resetAdminScreenDesignDefault,
  uploadAdminScreenDesign,
  type ScreenDesignUploadItem,
} from '../../api/client';
import { invalidateScreenDesignCache } from '../../composables/useActiveScreenDesign';
import type { Locale } from '../../i18n/messages';
import BaseCard from '../BaseCard.vue';
import StatusBadge from '../StatusBadge.vue';
import { UiAlert, UiButton } from '../ui';

const props = defineProps<{
  locale: Locale;
  authToken?: string;
  authorized?: boolean;
}>();

const isAr = computed(() => props.locale === 'ar');

const SCREEN_OPTIONS = [
  {
    key: 'landing_website',
    ar: 'الصفحة الرئيسية / صفحة الهبوط (رابط الدومين)',
    en: 'Main Landing Page (Root Domain)',
  },
  { key: 'login_screen', ar: 'شاشة تسجيل الدخول', en: 'Sign-In Screen' },
  {
    key: 'partner_register',
    ar: 'شاشة إنشاء حساب مالك شبكة',
    en: 'Network Owner Registration Screen',
  },
  { key: 'guest_voucher', ar: 'بوابة فحص رصيد الكرت (الزائر)', en: 'Guest Voucher Balance Screen' },
  { key: 'partner_portal', ar: 'بوابة مالك الشبكة (الشريك)', en: 'Partner Portal Screen' },
  {
    key: 'agent_portal',
    ar: 'بوابة الوكيل ونقاط البيع (مؤجّلة في الإصدار الحالي — للتفعيل المستقبلي)',
    en: 'Agent Portal Screen (Deferred in current release — future activation)',
    deferred: true,
  },
  {
    key: 'hotspot_unified_login',
    ar: 'شاشة الدخول الموحد للكرت (MikroTik Hotspot)',
    en: 'Unified Voucher Login Screen (MikroTik Hotspot)',
  },
];

const selectedScreen = ref('hotspot_unified_login');
const isDragging = ref(false);
const busy = ref(false);
const errorMsg = ref<string | null>(null);
const statusMsg = ref<string | null>(null);
const previewHtml = ref<string | null>(null);
const uploads = ref<ScreenDesignUploadItem[]>([]);

async function loadUploads() {
  if (!props.authToken) return;
  busy.value = true;
  errorMsg.value = null;
  try {
    const res = await fetchAdminScreenDesigns(props.authToken, selectedScreen.value);
    uploads.value = res.uploads;
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'LOAD_FAILED';
  } finally {
    busy.value = false;
  }
}

onMounted(() => {
  if (props.authorized) void loadUploads();
});

async function processDroppedFile(file: File) {
  if (!props.authToken) {
    errorMsg.value = isAr.value
      ? 'يرجى تسجيل الدخول بحساب إداري أولاً.'
      : 'Admin authentication required.';
    return;
  }
  errorMsg.value = null;
  statusMsg.value = null;
  busy.value = true;
  try {
    const text = await file.text();
    const res = await uploadAdminScreenDesign(
      props.authToken,
      selectedScreen.value,
      file.name,
      text,
    );
    previewHtml.value = res.preview_html || null;
    statusMsg.value = isAr.value
      ? `تم رفع وفحص ملف التصميم (${res.file_name}) بنجاح كمسودة. يمكنك معاينته وتفعيله أدناه.`
      : `Design file (${res.file_name}) uploaded and validated as DRAFT.`;
    await loadUploads();
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'UPLOAD_FAILED';
  } finally {
    busy.value = false;
  }
}

function handleDrop(event: DragEvent) {
  isDragging.value = false;
  const file = event.dataTransfer?.files?.[0];
  if (file) {
    void processDroppedFile(file);
  }
}

function handleFileSelect(event: Event) {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  if (file) {
    void processDroppedFile(file);
    input.value = '';
  }
}

async function handleActivate(id: number) {
  if (!props.authToken) return;
  busy.value = true;
  errorMsg.value = null;
  statusMsg.value = null;
  try {
    const res = await activateAdminScreenDesign(props.authToken, id);
    invalidateScreenDesignCache(selectedScreen.value);
    statusMsg.value = res.requires_separate_router_deploy
      ? isAr.value
        ? 'تم تفعيل تصميم شاشة الدخول الموحد بنجاح. اضغط «إرسال لاعتماد النشر على الراوترات» لإدراجه في بوابة نشر MikroTik.'
        : 'Unified hotspot login design activated. Click "Promote to Router Release" to stage it in Login Page Management.'
      : isAr.value
        ? 'تم تفعيل تصميم الشاشة بنجاح وسيظهر تلقائياً عند فتحها.'
        : 'Screen design activated and will apply automatically on the live screen.';
    await loadUploads();
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'ACTIVATE_FAILED';
  } finally {
    busy.value = false;
  }
}

async function handlePromoteHotspotRelease(id: number) {
  if (!props.authToken) return;
  busy.value = true;
  errorMsg.value = null;
  statusMsg.value = null;
  try {
    const res = await promoteHotspotScreenDesignRelease(props.authToken, id);
    statusMsg.value = isAr.value
      ? `تم اعتماد الإصدار (${res.release_tag}) وإرساله إلى قسم «إدارة صفحات الدخول» جاهزاً للنشر على راوترات MikroTik دون تعديل أي راوتر تلقائياً.`
      : `Approved release (${res.release_tag}) created in Login Page Management (zero routers mutated).`;
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'PROMOTE_FAILED';
  } finally {
    busy.value = false;
  }
}

async function handleResetDefault() {
  if (!props.authToken) return;
  busy.value = true;
  errorMsg.value = null;
  statusMsg.value = null;
  try {
    await resetAdminScreenDesignDefault(props.authToken, selectedScreen.value);
    invalidateScreenDesignCache(selectedScreen.value);
    previewHtml.value = null;
    statusMsg.value = isAr.value
      ? 'تمت استعادة التصميم الافتراضي لهذه الشاشة.'
      : 'Default built-in design restored for this screen.';
    await loadUploads();
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'RESET_FAILED';
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <BaseCard
    v-if="authorized !== false"
    data-testid="admin-screen-design-uploader"
    :title="
      isAr
        ? 'رفع وتخصيص تصاميم الشاشات (سحب وإفلات ملف جاهز)'
        : 'Screen Design File Uploader (Drag & Drop)'
    "
    :subtitle="
      isAr
        ? 'اختر أي شاشة في التطبيق — بما فيها شاشة الدخول الموحد للكرت على MikroTik — واسحب ملف التصميم الجاهز (.html / .css / .json) لفحصه أمنياً ومعاينته وتفعيله.'
        : 'Select any screen in the app — including the MikroTik unified voucher login page — and drag-and-drop a ready-made design file (.html / .css / .json) for security validation, preview, and activation.'
    "
  >
    <div class="mb-4 flex flex-wrap items-end justify-between gap-3">
      <div class="min-w-[260px] flex-1">
        <label for="screen-design-select" class="mb-1 block text-xs font-semibold text-slate-700">
          {{ isAr ? 'اختر الشاشة المستهدفة' : 'Target Application Screen' }}
        </label>
        <select
          id="screen-design-select"
          v-model="selectedScreen"
          class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-wr-primary focus:outline-none"
          @change="loadUploads"
        >
          <option v-for="opt in SCREEN_OPTIONS" :key="opt.key" :value="opt.key">
            {{ isAr ? opt.ar : opt.en }}
          </option>
        </select>
      </div>
      <div class="flex flex-wrap gap-2">
        <UiButton variant="secondary" size="sm" :disabled="busy || !authToken" @click="loadUploads">
          <RefreshCw class="h-4 w-4" aria-hidden="true" />
          <span>{{ isAr ? 'تحديث الإصدارات' : 'Refresh Versions' }}</span>
        </UiButton>
        <UiButton
          variant="secondary"
          size="sm"
          :disabled="busy || !authToken"
          @click="handleResetDefault"
        >
          <RotateCcw class="h-4 w-4" aria-hidden="true" />
          <span>{{ isAr ? 'استعادة الافتراضي' : 'Reset Default' }}</span>
        </UiButton>
      </div>
    </div>

    <div
      v-if="selectedScreen === 'agent_portal'"
      data-testid="agent-portal-deferred-notice"
      class="mb-3 flex flex-wrap items-center gap-2 rounded-xl border border-amber-200 bg-amber-50/80 px-3 py-2 text-xs text-amber-900"
    >
      <StatusBadge
        tone="warning"
        :label="isAr ? 'مؤجّلة — OD-20261221' : 'Deferred — OD-20261221'"
      />
      <span>
        {{
          isAr
            ? 'بوابة الوكيل معطّلة في الإصدار الحالي؛ يمكنك رفع التصميم ومعاينته وتجهيزه هنا لتفعيله في إصدار مستقبلي معتمد.'
            : 'The Agent Portal is disabled in the current release; designs uploaded here are staged for a future approved release.'
        }}
      </span>
    </div>

    <UiAlert v-if="errorMsg" tone="danger" class="mb-3" :message="errorMsg" />
    <UiAlert v-if="statusMsg" tone="success" class="mb-3" :message="statusMsg" />

    <!-- Drag-and-Drop Zone -->
    <div
      data-testid="screen-design-dropzone"
      class="mb-4 flex flex-col items-center justify-center rounded-xl border-2 border-dashed p-6 text-center transition"
      :class="isDragging ? 'border-wr-primary bg-teal-50/70' : 'border-slate-300 bg-slate-50/60'"
      @dragover.prevent="isDragging = true"
      @dragleave.prevent="isDragging = false"
      @drop.prevent="handleDrop"
    >
      <UploadCloud class="mb-2 h-8 w-8 text-wr-primary" aria-hidden="true" />
      <p class="text-sm font-bold text-slate-900">
        {{
          isAr
            ? 'اسحب وأفلت ملف التصميم الجاهز هنا (.html / .css / .json)'
            : 'Drag and drop your ready-made design file here (.html / .css / .json)'
        }}
      </p>
      <p class="mt-1 text-xs text-slate-500">
        {{
          selectedScreen === 'hotspot_unified_login'
            ? isAr
              ? 'لشاشة الدخول الموحد (MikroTik): يُقبل ملف .html خالٍ تماماً من الروابط الخارجية (صفر CDN) ويحتوي على $(link-login-only).'
              : 'For MikroTik Unified Login: accepts zero-CDN .html containing $(link-login-only).'
            : isAr
              ? 'الحد الأقصى 512 كيلوبايت — يتم فحصه أمنياً تلقائياً قبل الحفظ والمعاينة، ويُطبّق تلقائياً عند تفعيله.'
              : 'Max 512 KB — automatically security-scanned and applied automatically once activated.'
        }}
      </p>
      <label
        class="mt-3 inline-flex cursor-pointer items-center gap-2 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-800 hover:bg-slate-50"
      >
        <FileCode2 class="h-4 w-4 text-wr-primary" aria-hidden="true" />
        <span>{{ isAr ? 'أو اختر ملفاً من جهازك' : 'Or browse file from device' }}</span>
        <input
          type="file"
          class="sr-only"
          accept=".html,.htm,.css,.json"
          :disabled="busy"
          @change="handleFileSelect"
        />
      </label>
    </div>

    <!-- Sandboxed Preview -->
    <div v-if="previewHtml" class="mb-4 space-y-2">
      <p class="text-xs font-bold text-slate-700">
        {{ isAr ? 'معاينة معزولة وآمنة للتصميم المرفوع (sandbox):' : 'Sandboxed Preview:' }}
      </p>
      <iframe
        title="Screen Design Preview"
        sandbox=""
        referrerpolicy="no-referrer"
        :srcdoc="previewHtml"
        class="h-72 w-full rounded-xl border border-slate-200 bg-white"
      />
    </div>

    <!-- Uploaded Versions -->
    <div v-if="uploads.length > 0" class="space-y-2">
      <div
        v-for="item in uploads"
        :key="item.id"
        class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-white p-3 text-xs"
      >
        <div>
          <p class="font-bold text-slate-900">
            {{ item.file_name }}
            <span class="font-normal text-slate-500"
              >({{ item.file_type.toUpperCase() }} • {{ item.size_bytes }} B)</span
            >
          </p>
          <p dir="ltr" class="font-mono text-[11px] text-slate-500">
            SHA-256: {{ item.content_sha256.slice(0, 20) }}…
          </p>
        </div>
        <div class="flex flex-wrap items-center gap-2">
          <StatusBadge
            :tone="
              item.status === 'ACTIVE' ? 'success' : item.status === 'DRAFT' ? 'warning' : 'neutral'
            "
            :label="item.status"
          />
          <UiButton
            v-if="item.status !== 'ACTIVE'"
            variant="primary"
            size="sm"
            :disabled="busy"
            @click="handleActivate(item.id)"
          >
            <CheckCircle2 class="h-3.5 w-3.5" aria-hidden="true" />
            <span>{{ isAr ? 'تفعيل' : 'Activate' }}</span>
          </UiButton>
          <UiButton
            v-if="item.screen_key === 'hotspot_unified_login' && item.file_type === 'html'"
            variant="secondary"
            size="sm"
            :disabled="busy"
            @click="handlePromoteHotspotRelease(item.id)"
          >
            <Send class="h-3.5 w-3.5" aria-hidden="true" />
            <span>{{
              isAr ? 'إرسال لاعتماد النشر على الراوترات' : 'Promote to Router Release'
            }}</span>
          </UiButton>
        </div>
      </div>
    </div>
  </BaseCard>
</template>

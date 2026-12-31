<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  approveLoginPageRelease,
  executeLoginPageOperation,
  fetchLoginPagesOverview,
  previewLoginPageProfile,
  publishLoginPageBatch,
  saveLoginPageDesign,
  type LoginPageDesignItem,
  type LoginPageOverviewResponse,
  type LoginPageProfileItem,
} from '../../../../api/client';
import BaseCard from '../../../../components/BaseCard.vue';
import StatusBadge from '../../../../components/StatusBadge.vue';
import {
  UiAlert,
  UiButton,
  UiConfirmDialog,
  UiInput,
  UiSelect,
  type SelectOption,
} from '../../../../components/ui';
import type { Locale } from '../../../../i18n/messages';

const props = withDefaults(
  defineProps<{
    locale?: Locale;
    authToken?: string;
  }>(),
  {
    locale: 'ar',
    authToken: undefined,
  },
);

const isAr = computed(() => props.locale === 'ar');
const activeTab = ref<'design' | 'publish' | 'versions'>('design');
const previewViewport = ref<'mobile' | 'desktop'>('mobile');
const previewLang = ref<'ar' | 'en'>(props.locale);

const loading = ref(false);
const errorMessage = ref('');
const successMessage = ref('');
const overview = ref<LoginPageOverviewResponse | null>(null);
const previewDiff = ref<string>('');
const previewHtml = ref<string>('');

const designName = ref('Wi-Fi Roam Default Unified Page');
const buttonLabelAr = ref('الدخول بكرت تجوال واي فاي');
const buttonLabelEn = ref('Login with Wi-Fi Roam Card');
const placementSlot = ref<
  'BEFORE_LOCAL_FORM' | 'AFTER_LOCAL_FORM' | 'HEADER_BANNER' | 'FOOTER_LINK'
>('BEFORE_LOCAL_FORM');
const accentColor = ref('#0f766e');
const selectedReleaseId = ref<string>('');
const selectedProfileId = ref<string>('');
const batchCanaryOnly = ref(true);
const pendingBatch = ref<{
  release_id: number;
  profile_ids: number[];
  idempotency_key: string;
} | null>(null);

const pendingConfirm = ref<{
  title: string;
  message: string;
  tone: 'primary' | 'danger';
  action: () => Promise<void>;
} | null>(null);

watch(
  () => props.authToken,
  () => {
    pendingBatch.value = null;
    pendingConfirm.value = null;
  },
);

const placementOptions = computed<SelectOption[]>(() => [
  {
    value: 'BEFORE_LOCAL_FORM',
    label: isAr.value ? 'أعلى نموذج الدخول المحلي' : 'Before local login form',
  },
  {
    value: 'AFTER_LOCAL_FORM',
    label: isAr.value ? 'أسفل نموذج الدخول المحلي' : 'After local login form',
  },
  { value: 'HEADER_BANNER', label: isAr.value ? 'شريط العنوان العلوي' : 'Header banner' },
  { value: 'FOOTER_LINK', label: isAr.value ? 'تذييل الصفحة' : 'Footer link' },
]);

const designs = computed<LoginPageDesignItem[]>(() => overview.value?.designs ?? []);
const profiles = computed<LoginPageProfileItem[]>(() => overview.value?.profiles ?? []);
const approvedReleases = computed(() => {
  if (overview.value?.releases && overview.value.releases.length > 0) {
    const designMap = new Map(designs.value.map((d) => [d.id, d.name]));
    return overview.value.releases.map((rel) => ({
      id: rel.id,
      release_tag: rel.release_tag,
      name: designMap.get(rel.design_id) ?? `Design #${rel.design_id}`,
    }));
  }
  return designs.value
    .filter((d) => d.status === 'APPROVED_RELEASE')
    .map((d) => ({
      id: d.id,
      release_tag: d.release_tag ?? `RELEASE-#${d.id}`,
      name: d.name,
    }));
});

function requestConfirm(
  title: string,
  message: string,
  tone: 'primary' | 'danger',
  action: () => Promise<void>,
): void {
  pendingConfirm.value = { title, message, tone, action };
}

async function confirmPendingAction(): Promise<void> {
  const current = pendingConfirm.value;
  if (!current) return;
  pendingConfirm.value = null;
  await current.action();
}

async function refreshOverview(): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  try {
    overview.value = await fetchLoginPagesOverview(props.authToken);
    if (!selectedReleaseId.value && approvedReleases.value[0]) {
      selectedReleaseId.value = String(approvedReleases.value[0].id);
    }
    if (!selectedProfileId.value && profiles.value[0]) {
      selectedProfileId.value = String(profiles.value[0].id);
    }
  } catch (err) {
    overview.value = null;
    errorMessage.value = err instanceof Error ? err.message : 'LOAD_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleSaveDraft(): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    const saved = await saveLoginPageDesign(props.authToken, {
      name: designName.value,
      button_label_ar: buttonLabelAr.value,
      button_label_en: buttonLabelEn.value,
      placement_slot: placementSlot.value,
      accent_color: accentColor.value,
    });
    successMessage.value = isAr.value
      ? `تم حفظ المسودة #${saved.id} بنجاح.`
      : `Saved draft #${saved.id}.`;
    await refreshOverview();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'SAVE_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleApproveRelease(designId: number): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    const approved = await approveLoginPageRelease(props.authToken, designId);
    successMessage.value = isAr.value
      ? `تم اعتماد الإصدار ${approved.release_tag} كإصدار ثابت.`
      : `Approved immutable release ${approved.release_tag}.`;
    await refreshOverview();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'APPROVE_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handlePreviewProfile(): Promise<void> {
  if (!props.authToken || !selectedProfileId.value || !selectedReleaseId.value) return;
  loading.value = true;
  errorMessage.value = '';
  try {
    const result = await previewLoginPageProfile(
      props.authToken,
      Number(selectedProfileId.value),
      Number(selectedReleaseId.value),
      placementSlot.value,
      true,
    );
    previewDiff.value = result.diff_preview;
    previewHtml.value = result.unified_page_html;
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'PREVIEW_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleProfileOperation(
  profileId: number,
  operation:
    | 'ADD'
    | 'UPDATE'
    | 'MOVE'
    | 'HIDE'
    | 'SHOW'
    | 'REMOVE'
    | 'RESTORE_PREVIOUS'
    | 'RESTORE_ORIGINAL'
    | 'VERIFY',
): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    const profile = profiles.value.find((item) => item.id === profileId);
    const result = await executeLoginPageOperation(props.authToken, profileId, {
      operation_type: operation,
      release_id: selectedReleaseId.value ? Number(selectedReleaseId.value) : undefined,
      placement_anchor: operation === 'MOVE' ? placementSlot.value : undefined,
      idempotency_key: `lp-op-${profileId}-${operation}-${Date.now()}`,
      expected_observed_content_hash: profile?.observed_content_hash || undefined,
      expected_observed_release_id: profile?.observed_release_id || undefined,
    });
    await refreshOverview();
    if (['INSTALLED_AND_VERIFIED', 'RESTORED_AND_VERIFIED'].includes(result.job.status))
      successMessage.value = `${operation}: ${result.job.status}`;
    else errorMessage.value = `${operation}: ${result.job.status}`;
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'OPERATION_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleBatchPublish(): Promise<void> {
  const token = props.authToken;
  if (!token) return;
  if (!pendingBatch.value) {
    if (!selectedReleaseId.value) return;
    const targets = batchCanaryOnly.value ? profiles.value.slice(0, 1) : profiles.value;
    if (targets.length === 0) return;
    if (typeof globalThis.crypto?.randomUUID !== 'function') {
      errorMessage.value = isAr.value
        ? 'يتطلب النشر اتصالاً آمناً (HTTPS) لإنشاء مفتاح المحاولة.'
        : 'Rollout requires a secure connection (HTTPS) to generate a request key.';
      return;
    }
    pendingBatch.value = {
      release_id: Number(selectedReleaseId.value),
      profile_ids: targets.map((p) => p.id),
      idempotency_key: `lp-batch-${crypto.randomUUID()}`,
    };
  }
  const body = pendingBatch.value;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    const res = await publishLoginPageBatch(token, body);
    if (props.authToken !== token) return;
    const summary = isAr.value
      ? `${res.overall_status}: تم التحقق من ${res.counts.verified}، بانتظار التحقق ${res.counts.awaiting_verification}، تعذر أو فشل ${res.counts.skipped_or_failed}.`
      : `${res.overall_status}: ${res.counts.verified} verified, ${res.counts.awaiting_verification} awaiting verification, ${res.counts.skipped_or_failed} skipped or failed.`;
    await refreshOverview();
    if (props.authToken !== token) return;
    if (res.overall_status === 'COMPLETE_VERIFIED') {
      pendingBatch.value = null;
      successMessage.value = summary;
    } else errorMessage.value = summary;
  } catch (err) {
    if (props.authToken === token)
      errorMessage.value = err instanceof Error ? err.message : 'BATCH_FAILED';
  } finally {
    loading.value = false;
  }
}

function requestBatchPublishConfirm(): void {
  const resuming = pendingBatch.value !== null;
  requestConfirm(
    resuming
      ? isAr.value
        ? 'استئناف دفعة النشر'
        : 'Resume rollout'
      : isAr.value
        ? 'تأكيد نشر الإصدار'
        : 'Confirm release rollout',
    resuming
      ? isAr.value
        ? 'سيتم إعادة إرسال الطلب نفسه دون تكرار التعديلات المكتملة، والتحقق مجدداً من الأجهزة.'
        : 'The same request will be retried without repeating completed writes; devices will be checked again.'
      : isAr.value
        ? 'سيتم نشر الإصدار المعتمد بعد التحقق من النسخة الأصلية المحفوظة. هل تريد المتابعة؟'
        : 'The approved release will be published using verified original backups. Continue?',
    'primary',
    handleBatchPublish,
  );
}

function discardLocalBatch(): void {
  requestConfirm(
    isAr.value ? 'نسيان طلب الاستئناف المحلي' : 'Forget local resume request',
    isAr.value
      ? 'هذا لا يلغي أي عملية على الخادم أو الراوتر. راجع سجل النشر قبل إنشاء دفعة جديدة.'
      : 'This does not cancel server or router operations. Review deployment history before starting a new batch.',
    'danger',
    async () => {
      pendingBatch.value = null;
    },
  );
}

function requestRestoreConfirm(
  profileId: number,
  operation: 'RESTORE_PREVIOUS' | 'RESTORE_ORIGINAL',
): void {
  const isOriginal = operation === 'RESTORE_ORIGINAL';
  requestConfirm(
    isOriginal
      ? isAr.value
        ? 'تأكيد استعادة النسخة الأصلية الكاملة'
        : 'Confirm Full Original Baseline Restore'
      : isAr.value
        ? 'تأكيد استعادة الإصدار السابق'
        : 'Confirm Previous Release Restore',
    isOriginal
      ? isAr.value
        ? `سيتم استعادة الملف #${profileId} إلى نسخته الأصلية المحفوظة قبل أي تعديل.`
        : `Profile #${profileId} will be restored to its immutable pre-change original baseline.`
      : isAr.value
        ? `سيتم إرجاع الملف #${profileId} إلى الإصدار السابق المعتمد.`
        : `Profile #${profileId} will be rolled back to its previous release.`,
    isOriginal ? 'danger' : 'primary',
    () => handleProfileOperation(profileId, operation),
  );
}
</script>

<template>
  <BaseCard
    data-testid="login-page-management-panel"
    :title="isAr ? 'إدارة صفحات الدخول (HotSpot)' : 'HotSpot Login Page Management'"
    :subtitle="
      isAr
        ? 'تصميم زر تجوال واي فاي، معاينة آمنة بدون سكربتات خارجية، نشر تدريجي، واستعادة النسخة الأصلية.'
        : 'Design the Wi-Fi Roam button, preview safely with zero external scripts, canary publish, and restore originals.'
    "
  >
    <div class="flex flex-wrap items-center justify-between gap-2 mb-4">
      <div
        class="flex flex-wrap gap-2 rounded-lg border border-slate-200 bg-slate-50 p-1"
        role="tablist"
        :aria-label="isAr ? 'أقسام إدارة صفحات الدخول' : 'Login Page Management Sections'"
      >
        <UiButton
          data-testid="lp-tab-design"
          role="tab"
          :aria-selected="activeTab === 'design'"
          :variant="activeTab === 'design' ? 'primary' : 'secondary'"
          size="sm"
          @click="activeTab = 'design'"
        >
          {{ isAr ? 'التصميم والمعاينة' : 'Design & Preview' }}
        </UiButton>
        <UiButton
          data-testid="lp-tab-publish"
          role="tab"
          :aria-selected="activeTab === 'publish'"
          :variant="activeTab === 'publish' ? 'primary' : 'secondary'"
          size="sm"
          @click="activeTab = 'publish'"
        >
          {{ isAr ? 'النشر على الشبكات' : 'Publish' }}
        </UiButton>
        <UiButton
          data-testid="lp-tab-versions"
          role="tab"
          :aria-selected="activeTab === 'versions'"
          :variant="activeTab === 'versions' ? 'primary' : 'secondary'"
          size="sm"
          @click="activeTab = 'versions'"
        >
          {{ isAr ? 'الإصدارات والاستعادة' : 'Versions & Recovery' }}
        </UiButton>
      </div>
      <UiButton
        v-if="authToken"
        data-testid="lp-refresh-btn"
        variant="secondary"
        size="sm"
        :disabled="loading"
        @click="refreshOverview"
      >
        {{ isAr ? 'تحديث الحالة' : 'Refresh Status' }}
      </UiButton>
    </div>

    <UiAlert v-if="errorMessage" tone="danger" :message="errorMessage" class="mb-3" />
    <UiAlert v-if="successMessage" tone="success" :message="successMessage" class="mb-3" />

    <!-- Tab 1: Design & Preview -->
    <div
      v-if="activeTab === 'design'"
      data-testid="lp-design-view"
      class="grid gap-4 md:grid-cols-2"
    >
      <div class="space-y-3">
        <UiInput
          id="lp-design-name"
          v-model="designName"
          :label="isAr ? 'اسم التصميم' : 'Design Name'"
        />
        <UiInput
          id="lp-button-ar"
          v-model="buttonLabelAr"
          :label="isAr ? 'نص الزر (بالعربية)' : 'Button Label (Arabic)'"
        />
        <UiInput
          id="lp-button-en"
          v-model="buttonLabelEn"
          :label="isAr ? 'نص الزر (بالإنجليزية)' : 'Button Label (English)'"
        />
        <UiSelect
          id="lp-placement-slot"
          v-model="placementSlot"
          :label="isAr ? 'موضع الزر الآمن' : 'Safe Button Placement'"
          :options="placementOptions"
        />
        <UiInput
          id="lp-accent-color"
          v-model="accentColor"
          :label="isAr ? 'لون الهوية (#RRGGBB)' : 'Accent Color (#RRGGBB)'"
        />

        <div class="flex flex-wrap gap-2">
          <UiButton
            data-testid="lp-save-draft-btn"
            variant="primary"
            size="sm"
            :disabled="loading || !authToken"
            @click="handleSaveDraft"
          >
            {{ isAr ? 'حفظ المسودة' : 'Save Draft' }}
          </UiButton>
          <UiButton
            v-if="selectedProfileId && selectedReleaseId"
            data-testid="lp-preview-diff-btn"
            variant="secondary"
            size="sm"
            :disabled="loading"
            @click="handlePreviewProfile"
          >
            {{ isAr ? 'معاينة التعديل والفرق (Diff)' : 'Preview Patch & Diff' }}
          </UiButton>
        </div>
      </div>

      <!-- Live Safe Visual Preview -->
      <div class="rounded-lg border border-slate-200 p-4 bg-slate-50">
        <div class="flex items-center justify-between mb-3">
          <span class="text-xs font-semibold text-slate-600">
            {{
              isAr ? 'معاينة مباشرة (بدون سكربتات خارجية)' : 'Live Preview (Zero External CDN/JS)'
            }}
          </span>
          <div class="flex gap-1">
            <UiButton
              size="sm"
              :variant="previewViewport === 'mobile' ? 'primary' : 'secondary'"
              @click="previewViewport = 'mobile'"
            >
              {{ isAr ? 'جوال' : 'Mobile' }}
            </UiButton>
            <UiButton
              size="sm"
              :variant="previewViewport === 'desktop' ? 'primary' : 'secondary'"
              @click="previewViewport = 'desktop'"
            >
              {{ isAr ? 'سطح مكتب' : 'Desktop' }}
            </UiButton>
            <UiButton
              size="sm"
              variant="secondary"
              @click="previewLang = previewLang === 'ar' ? 'en' : 'ar'"
            >
              {{ previewLang.toUpperCase() }}
            </UiButton>
          </div>
        </div>
        <div
          :dir="previewLang === 'ar' ? 'rtl' : 'ltr'"
          :class="previewViewport === 'mobile' ? 'max-w-xs mx-auto' : 'w-full'"
          class="rounded-xl border border-slate-300 bg-white p-4 shadow-sm"
        >
          <p class="text-xs text-slate-500 mb-2">
            {{
              previewLang === 'ar'
                ? 'صفحة الدخول المحلية للشبكة (محفوظة كما هي)'
                : 'Local Network Login Page (Preserved)'
            }}
          </p>
          <button
            type="button"
            class="w-full rounded-lg px-4 py-2.5 text-sm font-semibold text-white"
            :style="{ backgroundColor: accentColor }"
          >
            {{ previewLang === 'ar' ? buttonLabelAr : buttonLabelEn }}
          </button>
        </div>
        <iframe
          v-if="previewHtml"
          data-testid="lp-sandboxed-preview"
          title="Sandboxed Unified Login Page Preview"
          sandbox=""
          referrerpolicy="no-referrer"
          :srcdoc="previewHtml"
          class="mt-3 h-56 w-full rounded border border-slate-300 bg-white"
        />
        <pre
          v-if="previewDiff"
          data-testid="lp-unified-diff"
          class="mt-3 max-h-40 overflow-auto rounded bg-slate-900 p-2 text-xs text-emerald-300"
          dir="ltr"
          >{{ previewDiff }}</pre>
      </div>
    </div>

    <!-- Tab 2: Publish -->
    <div v-else-if="activeTab === 'publish'" data-testid="lp-publish-view" class="space-y-4">
      <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-[220px]">
          <label for="lp-approved-release" class="block text-xs font-medium text-slate-700 mb-1">
            {{ isAr ? 'الإصدار المعتمد للنشر' : 'Approved Release to Publish' }}
          </label>
          <select
            id="lp-approved-release"
            v-model="selectedReleaseId"
            :disabled="loading || pendingBatch !== null"
            class="w-full rounded border border-slate-300 px-3 py-2 text-sm focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary"
          >
            <option value="">{{ isAr ? 'اختر إصداراً معتمداً' : 'Select approved release' }}</option>
            <option v-for="rel in approvedReleases" :key="rel.id" :value="String(rel.id)">
              {{ rel.release_tag }} — {{ rel.name }}
            </option>
          </select>
        </div>
        <label class="flex items-center gap-2 text-sm">
          <input
            v-model="batchCanaryOnly"
            type="checkbox"
            :disabled="loading || pendingBatch !== null"
          />
          <span>{{ isAr ? 'نشر على الجهاز التجريبي فقط' : 'Canary only' }}</span>
        </label>
        <UiButton
          data-testid="lp-batch-publish-btn"
          variant="primary"
          size="sm"
          :disabled="loading || (!pendingBatch && !selectedReleaseId)"
          @click="requestBatchPublishConfirm"
        >
          {{
            pendingBatch
              ? isAr
                ? 'استئناف الدفعة'
                : 'Resume rollout'
              : isAr
                ? 'نشر الإصدار'
                : 'Publish release'
          }}
        </UiButton>
        <UiButton
          v-if="pendingBatch"
          variant="secondary"
          size="sm"
          :disabled="loading"
          @click="discardLocalBatch"
        >
          {{ isAr ? 'نسيان الطلب المحلي' : 'Forget local request' }}
        </UiButton>
      </div>
      <p v-if="pendingBatch" class="text-xs text-slate-600" data-testid="lp-pending-batch">
        {{
          isAr
            ? `طلب الإصدار ${pendingBatch.release_id} على ${pendingBatch.profile_ids.length} ملف محفوظ للاستئناف في هذه الشاشة فقط؛ لا تُغلقها قبل التحقق أو مراجعة السجل.`
            : `Release ${pendingBatch.release_id} for ${pendingBatch.profile_ids.length} profiles is retained on this screen only; verify or review history before leaving.`
        }}
      </p>

      <div class="overflow-x-auto">
        <table class="w-full text-sm border-collapse">
          <thead>
            <tr class="border-b border-slate-200 text-start text-xs text-slate-600">
              <th class="py-2 px-2">{{ isAr ? 'الشبكة / الراوتر' : 'Network / Router' }}</th>
              <th class="py-2 px-2">{{ isAr ? 'الملف' : 'Profile' }}</th>
              <th class="py-2 px-2">{{ isAr ? 'الإصدار المطلوب' : 'Desired' }}</th>
              <th class="py-2 px-2">{{ isAr ? 'الإصدار المرصود' : 'Observed' }}</th>
              <th class="py-2 px-2">{{ isAr ? 'الحالة' : 'Status' }}</th>
              <th class="py-2 px-2">{{ isAr ? 'إجراءات' : 'Actions' }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="prof in profiles" :key="prof.id" class="border-b border-slate-100">
              <td class="py-2 px-2">{{ prof.network_name }} / {{ prof.router_name }}</td>
              <td class="py-2 px-2 font-mono text-xs" dir="ltr">{{ prof.profile_name }}</td>
              <td class="py-2 px-2 font-mono text-xs" dir="ltr">
                {{ prof.desired_release_tag ?? '-' }}
              </td>
              <td class="py-2 px-2 font-mono text-xs" dir="ltr">
                {{ prof.observed_release_tag ?? '-' }}
              </td>
              <td class="py-2 px-2">
                <StatusBadge
                  :label="prof.deployment_status"
                  :tone="prof.unresolved_deployment_status ? 'warning' : 'info'"
                />
                <p
                  v-if="prof.unresolved_deployment_status"
                  class="mt-1 max-w-64 text-xs text-slate-600"
                >
                  {{
                    prof.unresolved_deployment_status === 'IN_PROGRESS'
                      ? isAr
                        ? 'العملية قيد التنفيذ أو تحتاج مراجعة المشغل.'
                        : 'Execution is in progress or requires operator review.'
                      : isAr
                        ? 'الكتابة محجوبة حتى التحقق المستقل من الملفات.'
                        : 'Writes are blocked pending independent file verification.'
                  }}
                </p>
              </td>
              <td class="py-2 px-2 flex flex-wrap gap-1">
                <UiButton
                  size="sm"
                  variant="primary"
                  :disabled="loading || Boolean(prof.unresolved_deployment_status)"
                  @click="handleProfileOperation(prof.id, 'ADD')"
                >
                  {{ isAr ? 'إضافة/تحديث' : 'Add/Update' }}
                </UiButton>
                <UiButton
                  size="sm"
                  variant="secondary"
                  :disabled="loading || Boolean(prof.unresolved_deployment_status)"
                  @click="handleProfileOperation(prof.id, prof.button_visible ? 'HIDE' : 'SHOW')"
                >
                  {{ prof.button_visible ? (isAr ? 'إخفاء' : 'Hide') : isAr ? 'إظهار' : 'Show' }}
                </UiButton>
                <UiButton
                  size="sm"
                  variant="secondary"
                  :disabled="loading || prof.unresolved_deployment_status === 'IN_PROGRESS'"
                  @click="handleProfileOperation(prof.id, 'VERIFY')"
                >
                  {{ isAr ? 'تحقق' : 'Verify' }}
                </UiButton>
              </td>
            </tr>
            <tr v-if="profiles.length === 0">
              <td colspan="6" class="py-4 text-center text-slate-600">
                {{
                  isAr
                    ? 'لا توجد ملفات صفحات دخول مؤهلة بعد.'
                    : 'No qualified HotSpot profiles yet.'
                }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <!-- Tab 3: Versions & Recovery -->
    <div v-else data-testid="lp-versions-view" class="space-y-4">
      <div>
        <h4 class="text-sm font-semibold mb-2">
          {{ isAr ? 'المسودات والإصدارات المعتمدة' : 'Drafts & Approved Releases' }}
        </h4>
        <div class="space-y-2">
          <div
            v-for="d in designs"
            :key="d.id"
            class="flex flex-wrap items-center justify-between gap-2 rounded border border-slate-200 p-3"
          >
            <div>
              <span class="font-medium">{{ d.name }}</span>
              <span class="ms-2 font-mono text-xs text-slate-600" dir="ltr">{{
                d.release_tag ?? `DRAFT-#${d.id}`
              }}</span>
            </div>
            <div class="flex items-center gap-2">
              <StatusBadge
                :label="d.status"
                :tone="d.status === 'APPROVED_RELEASE' ? 'success' : 'warning'"
              />
              <UiButton
                v-if="d.status === 'DRAFT'"
                size="sm"
                variant="primary"
                :disabled="loading"
                @click="handleApproveRelease(d.id)"
              >
                {{ isAr ? 'اعتماد إصدار ثابت' : 'Approve Release' }}
              </UiButton>
            </div>
          </div>
        </div>
      </div>

      <div>
        <h4 class="text-sm font-semibold mb-2">
          {{ isAr ? 'استعادة النسخة السابقة أو الأصلية' : 'Rollback & Original Restore' }}
        </h4>
        <div class="space-y-2">
          <div
            v-for="prof in profiles"
            :key="`rec-${prof.id}`"
            class="flex flex-wrap items-center justify-between gap-2 rounded border border-slate-200 p-3"
          >
            <span class="text-sm"
              >{{ prof.router_name }} — <code dir="ltr">{{ prof.profile_name }}</code></span
            >
            <div class="flex flex-wrap gap-2">
              <UiButton
                size="sm"
                variant="secondary"
                :disabled="loading"
                @click="requestRestoreConfirm(prof.id, 'RESTORE_PREVIOUS')"
              >
                {{ isAr ? 'استعادة السابق' : 'Restore Previous' }}
              </UiButton>
              <UiButton
                size="sm"
                variant="danger"
                :disabled="loading"
                @click="requestRestoreConfirm(prof.id, 'RESTORE_ORIGINAL')"
              >
                {{ isAr ? 'استعادة الأصلي الكامل' : 'Restore Original Baseline' }}
              </UiButton>
            </div>
          </div>
        </div>
      </div>
    </div>

    <UiConfirmDialog
      :open="pendingConfirm !== null"
      :title="pendingConfirm?.title ?? ''"
      :message="pendingConfirm?.message ?? ''"
      :tone="pendingConfirm?.tone ?? 'primary'"
      :confirm-label="isAr ? 'تأكيد التنفيذ' : 'Confirm'"
      :cancel-label="isAr ? 'إلغاء' : 'Cancel'"
      :loading="loading"
      @confirm="confirmPendingAction"
      @cancel="pendingConfirm = null"
    />
  </BaseCard>
</template>

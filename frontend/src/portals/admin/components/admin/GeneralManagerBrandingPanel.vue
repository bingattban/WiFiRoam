<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
  fetchAdminBrandingOverview,
  fetchBrandingDraftPreviewObjectUrl,
  publishBrandingDraft,
  restoreAllBrandingDefaults,
  restoreBrandingDraftSlot,
  revalidateBrandingCache,
  rollbackBrandingRevision,
  uploadBrandingDraftAsset,
  type AdminBrandingOverview,
  type BrandingSlotContract,
} from '../../../../api/branding';
import { hydrateBrandingManifest, type VisualTier } from '../../../../config/brandingAssets';
import type { Locale } from '../../../../i18n/messages';
import BaseCard from '../../../../components/BaseCard.vue';
import BrandedVoucherCard from '../../../../components/branding/BrandedVoucherCard.vue';
import StatusBadge from '../../../../components/StatusBadge.vue';
import { UiAlert, UiButton, UiInput, UiSelect, type SelectOption } from '../../../../components/ui';

const props = withDefaults(
  defineProps<{
    authToken: string;
    locale?: Locale;
  }>(),
  {
    locale: 'ar',
  },
);

const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);

const overview = ref<AdminBrandingOverview | null>(null);
const loading = ref(false);
const busy = ref(false);
const errorMessage = ref('');
const statusMessage = ref('');

const selectedSlotKey = ref<string>('logo');
const selectedFile = ref<File | null>(null);
const publishReason = ref('BRANDING_UPDATE');
const publishNotes = ref('');
const rollbackTargetRev = ref('');
const previewTheme = ref<'day' | 'night'>('day');
const previewViewport = ref<'desktop' | 'mobile'>('desktop');
const sampleVoucherTier = ref<VisualTier>('standard_weekly');
const draftPreviewObjectUrl = ref<string | null>(null);
const draftPreviewLoading = ref(false);

const slotOptions = computed<SelectOption[]>(() =>
  (overview.value?.slots ?? []).map((slot) => ({
    value: slot.asset_key,
    label:
      props.locale === 'ar'
        ? `${slot.alt_ar} (${slot.canonical_filename})`
        : `${slot.alt_en} (${slot.canonical_filename})`,
  })),
);

const selectedSlot = computed<BrandingSlotContract | null>(
  () => overview.value?.slots.find((s) => s.asset_key === selectedSlotKey.value) ?? null,
);

const activeSlotEntry = computed(
  () => overview.value?.active.assets?.[selectedSlotKey.value] ?? null,
);

const draftSlotEntry = computed(
  () => overview.value?.draft?.changes?.[selectedSlotKey.value] ?? null,
);

const pendingDraftCount = computed(() => Object.keys(overview.value?.draft?.changes ?? {}).length);

const voucherTierOptions = computed<SelectOption[]>(() => [
  { value: 'economy_daily', label: t('اقتصادية يومية', 'Economy Daily') },
  { value: 'economy_weekly', label: t('اقتصادية أسبوعية', 'Economy Weekly') },
  { value: 'economy_monthly', label: t('اقتصادية شهرية', 'Economy Monthly') },
  { value: 'standard_daily', label: t('قياسية يومية', 'Standard Daily') },
  { value: 'standard_weekly', label: t('قياسية أسبوعية', 'Standard Weekly') },
  { value: 'standard_monthly', label: t('قياسية شهرية', 'Standard Monthly') },
  { value: 'generic', label: t('القالب العام الافتراضي', 'Generic Default') },
]);

function revokeDraftPreviewUrl() {
  if (draftPreviewObjectUrl.value) {
    URL.revokeObjectURL(draftPreviewObjectUrl.value);
    draftPreviewObjectUrl.value = null;
  }
}

watch(
  [draftSlotEntry, () => props.authToken],
  async ([entry, token]) => {
    revokeDraftPreviewUrl();
    if (!entry || entry.is_restored_default || !entry.preview_url || !token) {
      return;
    }
    draftPreviewLoading.value = true;
    try {
      const url = await fetchBrandingDraftPreviewObjectUrl(token, entry.preview_url);
      if (draftSlotEntry.value?.preview_url === entry.preview_url) {
        draftPreviewObjectUrl.value = url;
      } else {
        URL.revokeObjectURL(url);
      }
    } catch {
      draftPreviewObjectUrl.value = null;
    } finally {
      draftPreviewLoading.value = false;
    }
  },
  { immediate: true },
);

onBeforeUnmount(() => {
  revokeDraftPreviewUrl();
});

async function loadOverview() {
  loading.value = true;
  errorMessage.value = '';
  try {
    const data = await fetchAdminBrandingOverview(props.authToken);
    overview.value = data;
    hydrateBrandingManifest(data.active);
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : String(err);
  } finally {
    loading.value = false;
  }
}

function onFileSelected(event: Event) {
  const input = event.target as HTMLInputElement;
  selectedFile.value = input.files?.[0] ?? null;
}

async function handleUploadDraft() {
  if (!selectedFile.value || !selectedSlotKey.value) return;
  busy.value = true;
  errorMessage.value = '';
  statusMessage.value = '';
  try {
    await uploadBrandingDraftAsset(props.authToken, selectedSlotKey.value, selectedFile.value);
    selectedFile.value = null;
    statusMessage.value = t(
      'تم حفظ الصورة المحققة أمنياً في المسودة المعزولة بنجاح.',
      'Validated image saved to the isolated branding draft.',
    );
    await loadOverview();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : String(err);
  } finally {
    busy.value = false;
  }
}

async function handleRestoreSingleSlot() {
  if (!selectedSlotKey.value) return;
  busy.value = true;
  errorMessage.value = '';
  statusMessage.value = '';
  try {
    await restoreBrandingDraftSlot(props.authToken, selectedSlotKey.value);
    statusMessage.value = t(
      'تمت جدولة استعادة الأصل الافتراضي لهذا الموضع في المسودة.',
      'Marked this slot to restore its packaged default in the draft.',
    );
    await loadOverview();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : String(err);
  } finally {
    busy.value = false;
  }
}

async function handlePublish() {
  if (!overview.value) return;
  busy.value = true;
  errorMessage.value = '';
  statusMessage.value = '';
  try {
    const res = await publishBrandingDraft(
      props.authToken,
      overview.value.active.revision_number,
      publishReason.value.trim().toUpperCase() || 'BRANDING_UPDATE',
      publishNotes.value.trim() || undefined,
    );
    statusMessage.value = t(
      `تم نشر المراجعة #${res.active_revision_number} ذرياً وتحديث الكاش بنجاح.`,
      `Published revision #${res.active_revision_number} atomically and invalidated cache.`,
    );
    publishNotes.value = '';
    await loadOverview();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : String(err);
  } finally {
    busy.value = false;
  }
}

async function handleRollback() {
  if (!overview.value) return;
  const target = Number(rollbackTargetRev.value);
  if (!Number.isInteger(target) || target < 1) {
    errorMessage.value = t(
      'أدخل رقم مراجعة صحيحاً للتراجع.',
      'Enter a valid target revision number.',
    );
    return;
  }
  busy.value = true;
  errorMessage.value = '';
  statusMessage.value = '';
  try {
    const res = await rollbackBrandingRevision(
      props.authToken,
      target,
      overview.value.active.revision_number,
      'BRANDING_ROLLBACK',
    );
    statusMessage.value = t(
      `تم التراجع بنجاح إلى المراجعة #${target} (المراجعة النشطة الآن #${res.active_revision_number}).`,
      `Rolled back to revision #${target} (active revision is now #${res.active_revision_number}).`,
    );
    rollbackTargetRev.value = '';
    await loadOverview();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : String(err);
  } finally {
    busy.value = false;
  }
}

async function handleRestoreAllDefaults() {
  if (!overview.value) return;
  busy.value = true;
  errorMessage.value = '';
  statusMessage.value = '';
  try {
    const res = await restoreAllBrandingDefaults(
      props.authToken,
      overview.value.active.revision_number,
      'RESTORE_ALL_DEFAULTS',
    );
    statusMessage.value = t(
      `تمت استعادة الهوية البصرية الافتراضية الكاملة (المراجعة #${res.active_revision_number}).`,
      `Restored complete default visual identity (revision #${res.active_revision_number}).`,
    );
    await loadOverview();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : String(err);
  } finally {
    busy.value = false;
  }
}

async function handleRevalidateCache() {
  busy.value = true;
  errorMessage.value = '';
  statusMessage.value = '';
  try {
    const res = await revalidateBrandingCache(props.authToken, 'MANUAL_ASSET_SWAP');
    statusMessage.value = t(
      `تم تحديث دورة الكاش اليدوية إلى #${res.cache_epoch} دون تعديل الكود.`,
      `Incremented manual cache epoch to #${res.cache_epoch} without code changes.`,
    );
    await loadOverview();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : String(err);
  } finally {
    busy.value = false;
  }
}

onMounted(() => {
  void loadOverview();
});
</script>

<template>
  <BaseCard
    data-testid="gm-branding-settings-panel"
    :title="
      t('إدارة الهوية البصرية (المدير العام)', 'Visual Identity & Branding (General Manager)')
    "
    :subtitle="
      t(
        'إدارة الشعارات والخلفيات وقوالب الكروت بمسودات معزولة ونشر ذري وتراجع آمن.',
        'Manage logos, backgrounds, and voucher templates with isolated drafts, atomic publication, and safe rollback.',
      )
    "
  >
    <UiAlert v-if="errorMessage" tone="danger" :message="errorMessage" class="mb-3" />
    <UiAlert v-if="statusMessage" tone="success" :message="statusMessage" class="mb-3" />

    <div v-if="overview" class="space-y-6">
      <!-- Active Revision Summary -->
      <div class="grid gap-3 sm:grid-cols-4">
        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
          <div class="text-xs text-slate-500">{{ t('المراجعة النشطة', 'Active Revision') }}</div>
          <div class="wr-num mt-1 text-lg font-bold text-slate-900">
            #{{ overview.active.revision_number }}
          </div>
        </div>
        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
          <div class="text-xs text-slate-500">
            {{ t('دورة الكاش اليدوي', 'Manual Cache Epoch') }}
          </div>
          <div class="wr-num mt-1 text-lg font-bold text-slate-900">
            #{{ overview.active.cache_epoch }}
          </div>
        </div>
        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
          <div class="text-xs text-slate-500">
            {{ t('تغييرات المسودة المعلقة', 'Pending Draft Changes') }}
          </div>
          <div class="wr-num mt-1 text-lg font-bold text-teal-700">{{ pendingDraftCount }}</div>
        </div>
        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3">
          <div class="text-xs text-slate-500">ETag</div>
          <div class="wr-num mt-1 truncate font-mono text-xs font-semibold text-slate-700">
            {{ overview.active.etag }}
          </div>
        </div>
      </div>

      <!-- Slot Selection & Secure Upload -->
      <div class="grid gap-4 lg:grid-cols-2">
        <div class="space-y-3 rounded-xl border border-slate-200 p-4">
          <h3 class="text-sm font-bold text-slate-900">
            {{ t('استبدال أصل بصري (مسودة معزولة)', 'Replace Visual Asset (Isolated Draft)') }}
          </h3>

          <UiSelect
            id="gm-branding-slot"
            v-model="selectedSlotKey"
            :label="t('الموضع المعتمد للأصل', 'Canonical Asset Slot')"
            :options="slotOptions"
          />

          <div
            v-if="selectedSlot"
            class="rounded-lg bg-slate-50 p-3 text-xs text-slate-600 space-y-1"
          >
            <div>
              <strong>{{ t('اسم الملف القياسي:', 'Canonical filename:') }}</strong>
              <span class="font-mono">{{ selectedSlot.canonical_filename }}</span>
            </div>
            <div>
              <strong>{{ t('الأبعاد الموصى بها:', 'Recommended dimensions:') }}</strong>
              <span class="wr-num"
                >{{ selectedSlot.recommended_width }}×{{ selectedSlot.recommended_height }}</span
              >
              ({{ selectedSlot.aspect_ratio }}) —
              <strong>{{ t('الحد الأقصى:', 'Max size:') }}</strong>
              <span class="wr-num">{{ Math.round(selectedSlot.max_bytes / 1024) }} KB</span>
            </div>
            <div>
              <strong>{{ t('الصيغ المعتمدة:', 'Approved formats:') }}</strong>
              <span class="font-mono uppercase">{{
                selectedSlot.approved_extensions.join(', ')
              }}</span>
            </div>
          </div>

          <div class="space-y-2">
            <label class="block text-xs font-medium text-slate-700">
              {{ t('اختر ملف الصورة البديل', 'Select replacement image file') }}
            </label>
            <input
              type="file"
              data-testid="gm-branding-file-input"
              class="block w-full rounded-lg border border-slate-300 bg-white p-2 text-xs"
              @change="onFileSelected"
            />
          </div>

          <div class="flex flex-wrap gap-2">
            <UiButton :disabled="busy || !selectedFile" :loading="busy" @click="handleUploadDraft">
              {{ t('حفظ في المسودة', 'Save to Draft') }}
            </UiButton>
            <UiButton variant="secondary" :disabled="busy" @click="handleRestoreSingleSlot">
              {{ t('استعادة هذا الأصل للافتراضي', 'Restore Slot to Default') }}
            </UiButton>
          </div>
        </div>

        <!-- Side-by-Side Current vs Proposed Comparison + Theme/Viewport Preview -->
        <div class="space-y-3 rounded-xl border border-slate-200 p-4">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-bold text-slate-900">
              {{ t('مقارنة ومعاينة قبل النشر', 'Compare & Preview Before Publication') }}
            </h3>
            <div class="flex gap-1.5">
              <UiButton
                variant="secondary"
                size="sm"
                @click="previewTheme = previewTheme === 'day' ? 'night' : 'day'"
              >
                {{
                  previewTheme === 'day' ? t('وضع نهاري', 'Light Mode') : t('وضع ليلي', 'Dark Mode')
                }}
              </UiButton>
              <UiButton
                variant="secondary"
                size="sm"
                @click="previewViewport = previewViewport === 'desktop' ? 'mobile' : 'desktop'"
              >
                {{
                  previewViewport === 'desktop' ? t('سطح المكتب', 'Desktop') : t('الجوال', 'Mobile')
                }}
              </UiButton>
            </div>
          </div>

          <div
            class="grid gap-3 rounded-xl border p-3 transition-colors"
            :class="[
              previewTheme === 'night'
                ? 'border-slate-700 bg-slate-950 text-white'
                : 'border-slate-200 bg-slate-50 text-slate-900',
              previewViewport === 'mobile' ? 'mx-auto max-w-xs grid-cols-1' : 'grid-cols-2',
            ]"
          >
            <div class="space-y-1.5">
              <div class="flex items-center justify-between text-xs">
                <span class="font-semibold">{{ t('الحالي النشط', 'Current Active') }}</span>
                <StatusBadge
                  :status="activeSlotEntry?.source === 'override' ? 'ACTIVE' : 'PENDING'"
                />
              </div>
              <div
                class="flex h-32 items-center justify-center overflow-hidden rounded-lg border border-slate-300/40 bg-white/10 p-1"
              >
                <img
                  v-if="activeSlotEntry"
                  :src="activeSlotEntry.url"
                  :alt="t('الأصل النشط الحالي', 'Current active asset')"
                  class="max-h-full max-w-full object-contain"
                />
              </div>
            </div>

            <div class="space-y-1.5">
              <div class="flex items-center justify-between text-xs">
                <span class="font-semibold">{{ t('المقترح في المسودة', 'Proposed Draft') }}</span>
                <StatusBadge :status="draftSlotEntry ? 'ACTIVE' : 'UNKNOWN'" />
              </div>
              <div
                class="flex h-32 items-center justify-center overflow-hidden rounded-lg border border-dashed border-teal-400/60 bg-white/10 p-1"
              >
                <span v-if="!draftSlotEntry" class="text-xs opacity-70">
                  {{ t('لا يوجد تعديل مسودة لهذا الموضع', 'No draft change for this slot') }}
                </span>
                <span
                  v-else-if="draftSlotEntry.is_restored_default"
                  class="text-xs font-medium text-teal-400"
                >
                  {{ t('سيعود إلى الأصل الافتراضي المحزم', 'Will revert to packaged default') }}
                </span>
                <span v-else-if="draftPreviewLoading" class="text-xs opacity-70" role="status">
                  {{ t('جارٍ تحميل المعاينة المحمية…', 'Loading authenticated preview…') }}
                </span>
                <img
                  v-else-if="draftPreviewObjectUrl"
                  :src="draftPreviewObjectUrl"
                  :alt="t('معاينة المسودة', 'Draft preview')"
                  class="max-h-full max-w-full object-contain"
                />
                <span v-else class="text-xs opacity-70">
                  {{ t('تعذر تحميل معاينة المسودة', 'Unable to load draft preview') }}
                </span>
              </div>
            </div>
          </div>
        </div>
      </div>

      <!-- Fictional Sample Voucher Template Preview (NEVER real voucher credentials) -->
      <div class="rounded-xl border border-slate-200 p-4 space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 class="text-sm font-bold text-slate-900">
              {{
                t(
                  'معاينة قوالب الكروت (بيانات تجريبية وهمية فقط)',
                  'Voucher Template Preview (Fictional Sample Data Only)',
                )
              }}
            </h3>
            <p class="text-xs text-slate-500">
              {{
                t(
                  'لا تُعرض أي أكواد كروت حقيقية في المعاينة.',
                  'Real voucher credentials are never exposed in branding previews.',
                )
              }}
            </p>
          </div>
          <div class="w-56">
            <UiSelect
              id="gm-branding-sample-tier"
              v-model="sampleVoucherTier"
              :label="t('فئة الكرت', 'Voucher tier')"
              :options="voucherTierOptions"
            />
          </div>
        </div>
        <div class="max-w-sm">
          <BrandedVoucherCard
            :locale="locale"
            :visual-tier="sampleVoucherTier"
            :pill-text="t('باقة تجريبية — 3 GB', 'Sample Plan — 3 GB')"
            primary-text="SAMPLE-0000-DEMO"
            :secondary-text="t('معاينة بصرية فقط', 'Visual preview only')"
            :badge-text="t('7 أيام', '7 Days')"
            serial-text="SN-DEMO-000001"
            :mono-primary="true"
          />
        </div>
      </div>

      <!-- Atomic Publish, Rollback, Restore Defaults & Cache Revalidation -->
      <div class="grid gap-4 lg:grid-cols-2">
        <div class="space-y-3 rounded-xl border border-teal-200 bg-teal-50/40 p-4">
          <h3 class="text-sm font-bold text-slate-900">
            {{ t('النشر الذري وإبطال الكاش', 'Atomic Publication & Cache Invalidation') }}
          </h3>
          <UiInput
            id="gm-branding-publish-reason"
            v-model="publishReason"
            :label="t('رمز السبب (أحرف كبيرة)', 'Reason Code (UPPER_SNAKE)')"
            placeholder="BRANDING_UPDATE"
          />
          <UiInput
            id="gm-branding-publish-notes"
            v-model="publishNotes"
            :label="t('ملاحظات النشر (اختياري)', 'Publication Notes (Optional)')"
          />
          <div class="flex flex-wrap gap-2">
            <UiButton
              data-testid="gm-branding-publish-btn"
              :disabled="busy || pendingDraftCount === 0"
              :loading="busy"
              @click="handlePublish"
            >
              {{ t('نشر المسودة ذرياً', 'Publish Draft Atomically') }}
            </UiButton>
            <UiButton variant="secondary" :disabled="busy" @click="handleRevalidateCache">
              {{ t('تحديث الكاش اليدوي', 'Revalidate Manual Cache') }}
            </UiButton>
          </div>
        </div>

        <div class="space-y-3 rounded-xl border border-rose-200 bg-rose-50/30 p-4">
          <h3 class="text-sm font-bold text-slate-900">
            {{ t('التراجع واستعادة الافتراضي', 'Rollback & Default Restoration') }}
          </h3>
          <UiInput
            id="gm-branding-rollback-target"
            v-model="rollbackTargetRev"
            :label="t('رقم المراجعة المستهدفة للتراجع', 'Target Revision Number')"
            placeholder="1"
          />
          <div class="flex flex-wrap gap-2">
            <UiButton variant="secondary" :disabled="busy" @click="handleRollback">
              {{ t('تراجع إلى مراجعة سابقة', 'Rollback to Revision') }}
            </UiButton>
            <UiButton variant="danger" :disabled="busy" @click="handleRestoreAllDefaults">
              {{ t('استعادة الهوية الافتراضية الكاملة', 'Restore All Default Assets') }}
            </UiButton>
          </div>
        </div>
      </div>

      <!-- Audit Log History -->
      <div class="space-y-2">
        <h3 class="text-sm font-bold text-slate-900">
          {{ t('سجل تدقيق تغييرات الهوية البصرية', 'Branding Change Audit History') }}
        </h3>
        <div class="overflow-x-auto rounded-xl border border-slate-200">
          <table class="min-w-full divide-y divide-slate-200 text-xs">
            <thead class="bg-slate-50">
              <tr>
                <th class="px-3 py-2 text-start font-semibold text-slate-700">
                  {{ t('الإجراء', 'Action') }}
                </th>
                <th class="px-3 py-2 text-start font-semibold text-slate-700">
                  {{ t('الهدف', 'Target') }}
                </th>
                <th class="px-3 py-2 text-start font-semibold text-slate-700">
                  {{ t('الدور', 'Role') }}
                </th>
                <th class="px-3 py-2 text-start font-semibold text-slate-700">
                  {{ t('السبب', 'Reason') }}
                </th>
                <th class="px-3 py-2 text-start font-semibold text-slate-700">
                  {{ t('الوقت (UTC)', 'Timestamp (UTC)') }}
                </th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100 bg-white">
              <tr v-for="entry in overview.history.slice(0, 10)" :key="entry.id">
                <td class="px-3 py-2 font-mono text-slate-900">{{ entry.action }}</td>
                <td class="px-3 py-2 font-mono text-slate-600">{{ entry.target_id || '—' }}</td>
                <td class="px-3 py-2 text-slate-600">{{ entry.actor_role || '—' }}</td>
                <td class="px-3 py-2 font-mono text-slate-600">{{ entry.reason_code || '—' }}</td>
                <td class="wr-num px-3 py-2 font-mono text-slate-500">
                  {{ entry.created_at_utc }}
                </td>
              </tr>
              <tr v-if="!overview.history.length">
                <td colspan="5" class="px-3 py-4 text-center text-slate-500">
                  {{ t('لا توجد عمليات مسجلة بعد.', 'No branding audit entries recorded yet.') }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <p v-else-if="loading" class="text-sm text-slate-500" role="status">
      {{ t('جارٍ تحميل إعدادات الهوية البصرية…', 'Loading branding settings…') }}
    </p>
  </BaseCard>
</template>

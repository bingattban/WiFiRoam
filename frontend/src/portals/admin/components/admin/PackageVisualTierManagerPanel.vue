<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  createAdminPackage,
  fetchAdminPackages,
  updateAdminPackageVisualTier,
  type AdminPackageItem,
} from '../../../../api/client';
import type { VisualTier } from '../../../../config/brandingAssets';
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

const packages = ref<AdminPackageItem[]>([]);
const loading = ref(false);
const busy = ref(false);
const errorMessage = ref('');
const statusMessage = ref('');

// Create package form state
const newCode = ref('');
const newNameAr = ref('');
const newNameEn = ref('');
const newVisualTier = ref<VisualTier>('generic');
const newDataGb = ref('1');
const newValidityDays = ref('7');
const newUpKbps = ref('2048');
const newDownKbps = ref('4096');
const newPrice = ref('500');
const newCredMode = ref<'CODE_ONLY' | 'EQUAL_CREDENTIALS' | 'DISTINCT_CREDENTIALS'>('CODE_ONLY');

const visualTierOptions = computed<SelectOption[]>(() => [
  { value: 'generic', label: t('القالب العام الافتراضي (generic)', 'Generic Default (generic)') },
  {
    value: 'economy_daily',
    label: t('اقتصادية يومية (economy_daily)', 'Economy Daily (economy_daily)'),
  },
  {
    value: 'economy_weekly',
    label: t('اقتصادية أسبوعية (economy_weekly)', 'Economy Weekly (economy_weekly)'),
  },
  {
    value: 'economy_monthly',
    label: t('اقتصادية شهرية (economy_monthly)', 'Economy Monthly (economy_monthly)'),
  },
  {
    value: 'standard_daily',
    label: t('قياسية يومية (standard_daily)', 'Standard Daily (standard_daily)'),
  },
  {
    value: 'standard_weekly',
    label: t('قياسية أسبوعية (standard_weekly)', 'Standard Weekly (standard_weekly)'),
  },
  {
    value: 'standard_monthly',
    label: t('قياسية شهرية (standard_monthly)', 'Standard Monthly (standard_monthly)'),
  },
]);

const credModeOptions = computed<SelectOption[]>(() => [
  { value: 'CODE_ONLY', label: 'CODE_ONLY' },
  { value: 'EQUAL_CREDENTIALS', label: 'EQUAL_CREDENTIALS' },
  { value: 'DISTINCT_CREDENTIALS', label: 'DISTINCT_CREDENTIALS' },
]);

async function loadPackages() {
  loading.value = true;
  errorMessage.value = '';
  try {
    packages.value = await fetchAdminPackages(props.authToken);
  } catch (err) {
    packages.value = [];
    errorMessage.value =
      err instanceof Error &&
      (err.message === 'INVALID_PACKAGES_RESPONSE' || err.message === 'INVALID_API_RESPONSE')
        ? t('استجابة قائمة الباقات غير صالحة.', 'Invalid package list response.')
        : err instanceof Error
          ? err.message
          : String(err);
  } finally {
    loading.value = false;
  }
}

async function handleCreatePackage() {
  if (!newCode.value.trim() || !newNameAr.value.trim() || !newNameEn.value.trim()) {
    errorMessage.value = t(
      'يرجى تعبئة رمز الباقة والاسمين العربي والإنجليزي.',
      'Enter package code, Arabic name, and English name.',
    );
    return;
  }
  busy.value = true;
  errorMessage.value = '';
  statusMessage.value = '';
  try {
    const dataBytes = Math.max(1, Math.round(Number(newDataGb.value) * 1000000000));
    const validitySec = Math.max(60, Math.round(Number(newValidityDays.value) * 86400));
    await createAdminPackage(props.authToken, {
      code: newCode.value.trim().toUpperCase(),
      name_ar: newNameAr.value.trim(),
      name_en: newNameEn.value.trim(),
      visual_tier: newVisualTier.value,
      data_limit_bytes: dataBytes,
      validity_duration_seconds: validitySec,
      rate_limit_up_kbps: Math.max(64, Number(newUpKbps.value)),
      rate_limit_down_kbps: Math.max(64, Number(newDownKbps.value)),
      credential_mode: newCredMode.value,
      list_price: newPrice.value.trim(),
    });
    statusMessage.value = t(
      'تم إنشاء الباقة بتصنيفها البصري الصريح بنجاح.',
      'Package created with explicit visual tier.',
    );
    newCode.value = '';
    newNameAr.value = '';
    newNameEn.value = '';
    await loadPackages();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : String(err);
  } finally {
    busy.value = false;
  }
}

async function handleUpdateVisualTier(pkgId: number, tier: string) {
  busy.value = true;
  errorMessage.value = '';
  statusMessage.value = '';
  try {
    await updateAdminPackageVisualTier(props.authToken, pkgId, tier);
    statusMessage.value = t(
      'تم تحديث التصنيف البصري للباقة دون تعديل أي قواعد تجارية أو أرصدة كروت.',
      'Updated package visual tier without altering commercial rules or voucher balances.',
    );
    await loadPackages();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : String(err);
  } finally {
    busy.value = false;
  }
}

onMounted(() => {
  void loadPackages();
});
</script>

<template>
  <BaseCard
    data-testid="admin-package-visual-tier-panel"
    :title="t('إدارة الباقات والتصنيف البصري الصريح', 'Package Management & Explicit Visual Tier')"
    :subtitle="
      t(
        'يحدد حقل visual_tier قالب العرض البصري فقط ولا يؤثر على السعر أو الصلاحية أو المحاسبة.',
        'visual_tier controls visual template presentation only and never alters pricing, validity, or accounting.',
      )
    "
  >
    <UiAlert v-if="errorMessage" tone="danger" :message="errorMessage" class="mb-3" />
    <UiAlert v-if="statusMessage" tone="success" :message="statusMessage" class="mb-3" />

    <!-- Create Package Form + Safe Visual Preview -->
    <div class="grid gap-4 lg:grid-cols-3 mb-6">
      <div class="lg:col-span-2 grid gap-3 sm:grid-cols-2 rounded-xl border border-slate-200 p-4">
        <UiInput
          id="pkg-code"
          v-model="newCode"
          :label="t('رمز الباقة', 'Package Code')"
          placeholder="STD_3GB_7D"
          required
        />
        <UiSelect
          id="pkg-visual-tier"
          v-model="newVisualTier"
          :label="t('التصنيف البصري (visual_tier)', 'Visual Tier')"
          :options="visualTierOptions"
        />
        <UiInput
          id="pkg-name-ar"
          v-model="newNameAr"
          :label="t('الاسم بالعربية', 'Arabic Name')"
          placeholder="باقة 3 جيجا أسبوعية"
          required
        />
        <UiInput
          id="pkg-name-en"
          v-model="newNameEn"
          :label="t('الاسم بالإنجليزية', 'English Name')"
          placeholder="3GB Weekly Plan"
          required
        />
        <UiInput
          id="pkg-data-gb"
          v-model="newDataGb"
          type="number"
          :label="t('حجم البيانات (GB)', 'Data Allowance (GB)')"
        />
        <UiInput
          id="pkg-validity-days"
          v-model="newValidityDays"
          type="number"
          :label="t('الصلاحية (أيام)', 'Validity (Days)')"
        />
        <UiInput
          id="pkg-price"
          v-model="newPrice"
          type="number"
          :label="t('السعر (YER)', 'List Price (YER)')"
        />
        <UiSelect
          id="pkg-cred-mode"
          v-model="newCredMode"
          :label="t('نمط بيانات الدخول', 'Credential Mode')"
          :options="credModeOptions"
        />
        <div class="sm:col-span-2">
          <UiButton
            data-testid="create-package-submit"
            :loading="busy"
            @click="handleCreatePackage"
          >
            {{ t('إنشاء الباقة', 'Create Package') }}
          </UiButton>
        </div>
      </div>

      <div class="rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-2">
        <div class="text-xs font-semibold text-slate-700">
          {{ t('معاينة القالب المختار (بيانات وهمية)', 'Selected Template Preview (Sample Data)') }}
        </div>
        <BrandedVoucherCard
          :locale="locale"
          :visual-tier="newVisualTier"
          :pill-text="
            (locale === 'ar' ? newNameAr : newNameEn) || t('باقة تجريبية', 'Sample Package')
          "
          primary-text="SAMPLE-0000-DEMO"
          :secondary-text="`${newPrice || '0'} YER`"
          :badge-text="`${newDataGb || '1'} GB`"
          :mono-primary="true"
        />
      </div>
    </div>

    <!-- Existing Packages Table -->
    <div v-if="packages.length" class="overflow-x-auto rounded-xl border border-slate-200">
      <table class="min-w-full divide-y divide-slate-200 text-xs">
        <thead class="bg-slate-50">
          <tr>
            <th class="px-3 py-2 text-start font-semibold text-slate-700">
              {{ t('الرمز', 'Code') }}
            </th>
            <th class="px-3 py-2 text-start font-semibold text-slate-700">
              {{ t('الباقة', 'Package') }}
            </th>
            <th class="px-3 py-2 text-start font-semibold text-slate-700">
              {{ t('الحالة', 'Status') }}
            </th>
            <th class="px-3 py-2 text-start font-semibold text-slate-700">
              {{ t('التصنيف البصري (visual_tier)', 'Visual Tier') }}
            </th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100 bg-white">
          <tr v-for="pkg in packages" :key="pkg.id">
            <td class="wr-num px-3 py-2 font-mono font-semibold text-slate-900">{{ pkg.code }}</td>
            <td class="px-3 py-2 text-slate-700">
              {{ locale === 'ar' ? pkg.name_ar : pkg.name_en }}
            </td>
            <td class="px-3 py-2"><StatusBadge :status="pkg.status" /></td>
            <td class="px-3 py-2">
              <select
                :aria-label="`visual_tier-${pkg.code}`"
                :value="pkg.visual_tier || 'generic'"
                :disabled="busy"
                class="rounded-lg border border-slate-300 bg-white px-2 py-1 text-xs"
                @change="handleUpdateVisualTier(pkg.id, ($event.target as HTMLSelectElement).value)"
              >
                <option v-for="opt in visualTierOptions" :key="opt.value" :value="opt.value">
                  {{ opt.label }}
                </option>
              </select>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
    <p v-else-if="loading" class="text-xs text-slate-500" role="status">
      {{ t('جارٍ تحميل الباقات…', 'Loading packages…') }}
    </p>
    <p v-else-if="!errorMessage" class="text-xs text-slate-500">
      {{ t('لا توجد باقات متاحة.', 'No packages available.') }}
    </p>
  </BaseCard>
</template>

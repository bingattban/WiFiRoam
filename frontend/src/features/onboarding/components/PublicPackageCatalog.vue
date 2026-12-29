<script setup lang="ts">
import { ref } from 'vue';
import BaseCard from '../../../components/BaseCard.vue';
import BrandedVoucherCard from '../../../components/branding/BrandedVoucherCard.vue';
import { UiAlert, UiButton } from '../../../components/ui';
import type { Locale } from '../../../i18n/messages';
import { formatDecimalGb } from '../../../utils/formatters';

const props = defineProps<{ locale: Locale }>();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
interface Package {
  code: string;
  name_ar: string;
  name_en: string;
  visual_tier?: string;
  version_number: number;
  list_price: string;
  currency_code: string;
  data_limit_bytes: number | null;
  time_limit_seconds: number | null;
  validity_duration_seconds: number;
  package_model: string;
}
const items = ref<Package[]>([]);
const busy = ref(false);
const loaded = ref(false);
const error = ref('');
const page = ref(1);
const last = ref(1);
async function load(next = 1) {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  items.value = [];
  loaded.value = false;
  try {
    const response = await fetch('/api/v1/public/packages?page=' + next, {
      headers: { Accept: 'application/json' },
    });
    if (!response.ok) throw new Error(String(response.status));
    const payload = (await response.json()).data as {
      packages: Package[];
      page: number;
      last_page: number;
    };
    items.value = payload.packages;
    page.value = payload.page;
    last.value = payload.last_page;
    loaded.value = true;
  } catch {
    error.value = t('تعذر تحميل الباقات المنشورة.', 'Unable to load published packages.');
  } finally {
    busy.value = false;
  }
}
</script>
<template>
  <BaseCard :title="t('باقات الكروت المعتمدة', 'Approved card packages')">
    <p class="mb-3 text-sm text-slate-600">
      {{
        t(
          'للاطلاع فقط، دون شراء أو دفع إلكتروني. الأسعار بالعملة المسجلة دون تحويل.',
          'For information only; no purchase or online payment. Prices are shown in their recorded currency.',
        )
      }}
    </p>
    <UiButton :disabled="busy" @click="load()">{{ t('عرض الباقات', 'View packages') }}</UiButton>
    <UiAlert v-if="error" tone="danger" :message="error" />
    <p v-if="busy" role="status">{{ t('جارٍ التحميل…', 'Loading…') }}</p>
    <p v-if="loaded && !items.length">
      {{
        t(
          'لا توجد باقات معتمدة منشورة حالياً.',
          'No approved published packages currently available.',
        )
      }}
    </p>
    <div class="mt-3 grid gap-4 sm:grid-cols-2">
      <article
        v-for="item in items"
        :key="item.code + ':' + item.version_number"
        class="space-y-3 rounded-xl border border-slate-200 bg-white p-3 shadow-xs"
      >
        <BrandedVoucherCard
          :locale="locale"
          :visual-tier="item.visual_tier"
          :code="item.code"
          :name-ar="item.name_ar"
          :name-en="item.name_en"
          :validity-seconds="item.validity_duration_seconds"
          :package-model="item.package_model"
          :pill-text="locale === 'ar' ? item.name_ar : item.name_en"
          :primary-text="`${item.list_price} ${item.currency_code}`"
          :badge-text="
            item.data_limit_bytes !== null
              ? formatDecimalGb(item.data_limit_bytes)
              : t('مفتوحة', 'Flexible')
          "
          :serial-text="`${item.code}-v${item.version_number}`"
        />
        <div class="space-y-1">
          <h3 class="font-semibold text-slate-900">
            {{ locale === 'ar' ? item.name_ar : item.name_en }}
          </h3>
          <p dir="ltr" class="text-lg font-semibold text-wr-primary">
            {{ item.list_price }} {{ item.currency_code }}
          </p>
          <p class="text-sm text-slate-600">
            {{ t('الصلاحية (ثانية)', 'Validity (seconds)') }}:
            <bdi>{{ item.validity_duration_seconds }}</bdi>
          </p>
          <p v-if="item.data_limit_bytes !== null" class="text-sm text-slate-600">
            {{ t('حصة البيانات (بايت)', 'Data quota (bytes)') }}:
            <bdi>{{ item.data_limit_bytes }}</bdi>
          </p>
          <p v-if="item.time_limit_seconds !== null" class="text-sm text-slate-600">
            {{ t('وقت الاستخدام (ثانية)', 'Usage time (seconds)') }}:
            <bdi>{{ item.time_limit_seconds }}</bdi>
          </p>
          <p class="text-xs text-slate-500">{{ item.code }} · v{{ item.version_number }}</p>
        </div>
      </article>
    </div>
    <div v-if="loaded && last > 1" class="mt-4 flex flex-wrap items-center gap-3">
      <UiButton variant="secondary" :disabled="busy || page <= 1" @click="load(page - 1)">{{
        t('السابق', 'Previous')
      }}</UiButton>
      <span>{{ page }} / {{ last }}</span>
      <UiButton variant="secondary" :disabled="busy || page >= last" @click="load(page + 1)">{{
        t('التالي', 'Next')
      }}</UiButton>
    </div>
  </BaseCard>
</template>

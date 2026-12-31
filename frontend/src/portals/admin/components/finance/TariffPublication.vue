<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { UiAlert, UiButton, UiConfirmDialog, UiInput, UiSelect } from '../../../../components/ui';
import { type FinanceTariffItem } from '../../../../api/client';

const props = defineProps<{ authToken: string; locale: 'ar' | 'en' }>();
const emit = defineEmits<{ published: [] }>();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
interface Scope {
  partner_id: number | null;
  network_id: number | null;
  package_id: number | null;
}
interface Publication extends Scope {
  pricing_basis: 'PER_GB';
  rate_per_gb: string;
  currency_code: string;
  effective_from_utc: string;
  approval_status: 'APPROVED';
}
const opened = ref(false);
const busy = ref(false);
const error = ref('');
const notice = ref('');
const partner = ref('');
const network = ref('');
const pkg = ref('');
const rate = ref('');
const currency = ref('YER');
const effective = ref('');
const pending = ref<Publication | null>(null);
const preview = ref<{ tariff: FinanceTariffItem | null; commission_rule: unknown } | null>(null);
const currencies = ['YER', 'SAR', 'USD'].map((value) => ({ value, label: value }));

function parseScopeId(raw: string): number | null {
  if (!raw.trim()) return null;
  const id = Number(raw);
  if (!/^\d+$/.test(raw) || !Number.isSafeInteger(id) || id <= 0)
    throw new Error(t('معرف غير صالح.', 'Invalid scope ID.'));
  return id;
}
function scope(): Scope {
  const result = {
    partner_id: parseScopeId(partner.value),
    network_id: parseScopeId(network.value),
    package_id: parseScopeId(pkg.value),
  };
  if (result.network_id !== null && result.partner_id === null)
    throw new Error(
      t('حدد الشريك الذي تتبعه الشبكة المحددة.', 'Specify the partner of the selected network.'),
    );
  return result;
}
function effectiveUtc(): string {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(effective.value))
    throw new Error(t('حدد وقت UTC صالحًا.', 'Enter a valid UTC time.'));
  const date = new Date(effective.value + ':00Z');
  if (!Number.isFinite(date.getTime()) || date.toISOString().slice(0, 16) !== effective.value)
    throw new Error(t('تاريخ غير صالح.', 'Invalid date.'));
  return date.toISOString();
}
async function request<T>(path: string, payload?: Publication): Promise<T> {
  const token = props.authToken;
  const response = await fetch('/api/v1/admin/billing/' + path, {
    method: payload ? 'POST' : 'GET',
    headers: {
      Accept: 'application/json',
      Authorization: 'Bearer ' + token,
      ...(payload ? { 'Content-Type': 'application/json' } : {}),
    },
    ...(payload ? { body: JSON.stringify(payload) } : {}),
  });
  const result = (await response.json()) as { data?: T; error?: { message?: string } };
  if (token !== props.authToken) throw new Error(t('تغيرت الجلسة.', 'Session changed.'));
  if (!response.ok || !result.data)
    throw new Error(result.error?.message ?? 'HTTP_' + response.status);
  return result.data;
}
function prepare() {
  if (busy.value || !props.authToken) return;
  error.value = '';
  notice.value = '';
  try {
    const s = scope();
    const date = effectiveUtc();
    if (
      !/^\d{1,14}(\.\d{1,4})?$/.test(rate.value) ||
      !/[1-9]/.test(rate.value) ||
      !currencies.some((c) => c.value === currency.value) ||
      Date.parse(date) <= Date.now()
    )
      throw new Error(
        t(
          'يجب إدخال سعر موجب بدقة أربع خانات كحد أقصى، وعملة معتمدة، وتاريخ سريان مستقبلي.',
          'Enter a positive rate with at most four decimals, an approved currency, and a future effective time.',
        ),
      );
    pending.value = {
      ...s,
      pricing_basis: 'PER_GB',
      rate_per_gb: rate.value,
      currency_code: currency.value,
      effective_from_utc: date,
      approval_status: 'APPROVED',
    };
  } catch (e) {
    error.value = (e as Error).message;
  }
}
const confirmation = computed(() =>
  pending.value
    ? [
        t('إصدار تعرفة مستقبلية معتمدة.', 'Publish an approved future tariff.'),
        t('الشريك', 'Partner') + ': ' + (pending.value.partner_id ?? t('الكل', 'All')),
        t('الشبكة', 'Network') + ': ' + (pending.value.network_id ?? t('الكل', 'All')),
        t('الباقة', 'Package') + ': ' + (pending.value.package_id ?? t('الكل', 'All')),
        pending.value.rate_per_gb + ' ' + pending.value.currency_code + '/GB',
        pending.value.effective_from_utc,
      ].join(' — ')
    : '',
);
async function publish() {
  if (busy.value || !pending.value || !props.authToken) return;
  busy.value = true;
  error.value = '';
  try {
    const result = await request<{ tariff_version_id: number }>('tariffs', pending.value);
    notice.value = t('تم نشر التعرفة رقم ', 'Published tariff #') + result.tariff_version_id;
    pending.value = null;
    preview.value = null;
    emit('published');
  } catch (e) {
    error.value = (e as Error).message;
  } finally {
    busy.value = false;
  }
}
async function inspect() {
  if (busy.value || !props.authToken) return;
  busy.value = true;
  error.value = '';
  preview.value = null;
  try {
    const s = scope();
    if (!s.partner_id || !s.network_id || !s.package_id)
      throw new Error(
        t(
          'حدد الشريك والشبكة والباقة للتحقق من التعرفة السارية.',
          'Select partner, network and package to preview the effective tariff.',
        ),
      );
    const q = new URLSearchParams({
      partner_id: String(s.partner_id),
      network_id: String(s.network_id),
      package_id: String(s.package_id),
      observed_at_utc: effectiveUtc(),
    });
    preview.value = await request<typeof preview.value>('effective-rules?' + q);
  } catch (e) {
    error.value = (e as Error).message;
  } finally {
    busy.value = false;
  }
}
watch([partner, network, pkg, effective], () => {
  preview.value = null;
});
watch(
  () => props.authToken,
  () => {
    opened.value = false;
    pending.value = null;
    error.value = '';
    notice.value = '';
    preview.value = null;
    partner.value = '';
    network.value = '';
    pkg.value = '';
    rate.value = '';
    effective.value = '';
    currency.value = 'YER';
  },
);
</script>

<template>
  <section class="space-y-3 border-t pt-4" data-testid="tariff-publication">
    <UiButton data-testid="open-tariff-publication" variant="secondary" @click="opened = !opened">
      {{
        opened
          ? t('إخفاء نموذج التعرفة', 'Hide tariff form')
          : t('إدارة ونشر تعرفة جديدة', 'Manage and publish new tariff')
      }}
    </UiButton>
    <template v-if="opened">
      <UiAlert v-if="error" tone="danger" :message="error" />
      <UiAlert v-if="notice" tone="success" :message="notice" />
      <p class="text-sm">
        {{
          t(
            'القيمة لكل GB من الاستخدام المقبول. ترك أي معرف فارغًا يوسّع نطاق التعرفة؛ يجب تحديد الشريك إذا حُددت الشبكة. جميع الأوقات UTC.',
            'Rate per GB of accepted usage. Leaving an ID blank broadens the scope; specify the partner when selecting a network. All times are UTC.',
          )
        }}
      </p>
      <div class="grid gap-3 sm:grid-cols-3">
        <UiInput
          id="tariff-partner"
          v-model="partner"
          dir="ltr"
          :label="t('معرف الشريك', 'Partner ID')"
        />
        <UiInput
          id="tariff-network"
          v-model="network"
          dir="ltr"
          :label="t('معرف الشبكة', 'Network ID')"
        />
        <UiInput
          id="tariff-package"
          v-model="pkg"
          dir="ltr"
          :label="t('معرف الباقة', 'Package ID')"
        />
        <UiInput
          id="tariff-rate"
          v-model="rate"
          dir="ltr"
          :label="t('سعر GB', 'Rate per GB')"
          required
        />
        <UiSelect
          id="tariff-currency"
          v-model="currency"
          :label="t('العملة', 'Currency')"
          :options="currencies"
        />
        <label class="flex flex-col gap-1 text-sm" for="tariff-effective"
          >{{ t('السريان UTC', 'Effective time UTC') }}
          <input
            id="tariff-effective"
            v-model="effective"
            type="datetime-local"
            dir="ltr"
            class="rounded-lg border p-2"
            required
          />
        </label>
      </div>
      <div class="flex flex-wrap gap-2">
        <UiButton
          data-testid="tariff-preview"
          variant="secondary"
          :disabled="busy"
          @click="inspect"
          >{{
            t(
              'معاينة التعرفة القائمة في التاريخ المحدد',
              'Preview existing tariff at selected time',
            )
          }}</UiButton
        >
        <UiButton data-testid="tariff-prepare" :disabled="busy" @click="prepare">{{
          t('مراجعة ونشر تعرفة جديدة', 'Review and publish new tariff')
        }}</UiButton>
      </div>
      <div v-if="preview" class="rounded-lg border p-3 text-sm">
        {{
          preview.tariff
            ? t('التعرفة الموجودة: ', 'Current tariff: ') +
              '#' +
              preview.tariff.id +
              ' — ' +
              preview.tariff.rate_per_gb +
              ' ' +
              preview.tariff.currency_code
            : t(
                'لا توجد تعرفة معتمدة سارية في هذا النطاق والتاريخ.',
                'No approved tariff active in this scope and at this time.',
              )
        }}
      </div>
    </template>
    <UiConfirmDialog
      :open="!!pending"
      :title="t('تأكيد التعرفة', 'Confirm tariff publication')"
      :message="confirmation"
      :confirm-label="t('نشر', 'Publish')"
      :cancel-label="t('إلغاء', 'Cancel')"
      :loading="busy"
      :error="error || null"
      @confirm="publish"
      @cancel="pending = null"
    />
  </section>
</template>

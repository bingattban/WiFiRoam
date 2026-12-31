<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  UiAlert,
  UiButton,
  UiConfirmDialog,
  UiInput,
  UiTable,
  type TableColumn,
} from '../../../../components/ui';
import { type FinanceTariffItem } from '../../../../api/client';

const props = defineProps<{ authToken: string; locale: 'ar' | 'en' }>();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
interface Rule {
  id: number;
  partner_id: number | null;
  network_id: number | null;
  package_id: number | null;
  rate_percent: string;
  fixed_amount: string;
  currency_code: string;
  effective_from_utc: string;
  effective_to_utc: string | null;
}
interface Publication {
  partner_id: number | null;
  network_id: number | null;
  package_id: number | null;
  rate_percent: string;
  fixed_amount: string;
  currency_code: string;
  effective_from_utc: string;
  reason: string;
}
const rules = ref<Rule[]>([]);
const page = ref(1);
const lastPage = ref(1);
const opened = ref(false);
const busy = ref(false);
const error = ref('');
const notice = ref('');
const partner = ref('');
const network = ref('');
const pkg = ref('');
const rate = ref('');
const fixed = ref('0.0000');
const currency = ref('YER');
const effective = ref('');
const reason = ref('');
const pending = ref<Publication | null>(null);
const preview = ref<{ tariff: FinanceTariffItem | null; commission_rule: Rule | null } | null>(
  null,
);

const columns = computed<TableColumn[]>(() => [
  { key: 'id', label: t('الإصدار', 'Rule ID'), numeric: true },
  { key: 'partner_id', label: t('الشريك', 'Partner'), numeric: true },
  { key: 'network_id', label: t('الشبكة', 'Network'), numeric: true },
  { key: 'package_id', label: t('الباقة', 'Package'), numeric: true },
  { key: 'rate_percent', label: t('النسبة %', 'Rate %'), numeric: true },
  { key: 'fixed_amount', label: t('الثابت', 'Fixed'), numeric: true },
  { key: 'currency_code', label: t('العملة', 'Currency') },
  { key: 'effective_from_utc', label: t('سارية من UTC', 'Effective from UTC') },
  { key: 'effective_to_utc', label: t('سارية حتى UTC', 'Effective until UTC') },
]);

function scopeId(value: string): number | null {
  if (!value.trim()) return null;
  const id = Number(value);
  if (!/^\d+$/.test(value) || !Number.isSafeInteger(id) || id < 1)
    throw new Error(t('معرف غير صالح.', 'Invalid scope ID.'));
  return id;
}
function scope() {
  const value = {
    partner_id: scopeId(partner.value),
    network_id: scopeId(network.value),
    package_id: scopeId(pkg.value),
  };
  if (value.network_id !== null && value.partner_id === null)
    throw new Error(t('حدد شريك الشبكة.', 'Specify the network partner.'));
  return value;
}
function utcDate(): string {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/.test(effective.value))
    throw new Error(t('حدد تاريخ UTC.', 'Specify a UTC date.'));
  const result = new Date(effective.value + ':00Z');
  if (!Number.isFinite(result.getTime()) || result.toISOString().slice(0, 16) !== effective.value)
    throw new Error(t('تاريخ غير صالح.', 'Invalid date.'));
  return result.toISOString();
}
async function request<T>(path: string, method = 'GET', body?: Publication): Promise<T> {
  const token = props.authToken;
  const response = await fetch('/api/v1/admin/billing/' + path, {
    method,
    headers: {
      Accept: 'application/json',
      Authorization: 'Bearer ' + token,
      ...(body ? { 'Content-Type': 'application/json' } : {}),
    },
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  const result = (await response.json()) as { data?: T; error?: { message?: string } };
  if (token !== props.authToken) throw new Error(t('تغيرت الجلسة.', 'Session changed.'));
  if (!response.ok || !result.data)
    throw new Error(result.error?.message ?? 'HTTP_' + response.status);
  return result.data;
}
async function load(target = 1) {
  if (busy.value || !props.authToken) return;
  busy.value = true;
  error.value = '';
  try {
    const result = await request<{
      rules: { data: Rule[]; current_page: number; last_page: number };
    }>('platform-commission-rules?page=' + target);
    rules.value = result.rules.data;
    page.value = result.rules.current_page;
    lastPage.value = result.rules.last_page;
    opened.value = true;
  } catch (e) {
    error.value = e instanceof Error ? e.message : t('تعذر التحميل.', 'Loading failed.');
  } finally {
    busy.value = false;
  }
}
function prepare() {
  error.value = '';
  notice.value = '';
  try {
    const idScope = scope();
    const date = utcDate();
    if (
      Date.parse(date) <= Date.now() ||
      !/^\d{1,3}(\.\d{1,4})?$/.test(rate.value) ||
      Number(rate.value) > 100 ||
      !/^\d{1,14}(\.\d{1,4})?$/.test(fixed.value) ||
      !/^[A-Z]{3}$/.test(currency.value) ||
      !reason.value.trim() ||
      reason.value.length > 500
    )
      throw new Error(
        t(
          'تحقق من المبالغ وتاريخ السريان المستقبلي وسبب التعديل.',
          'Verify amounts, future effective date and reason.',
        ),
      );
    pending.value = {
      ...idScope,
      rate_percent: rate.value,
      fixed_amount: fixed.value,
      currency_code: currency.value,
      effective_from_utc: date,
      reason: reason.value.trim(),
    };
  } catch (e) {
    error.value = (e as Error).message;
  }
}
const confirmText = computed(() =>
  pending.value
    ? t(
        'سيتم نشر إصدار جديد مستقبلي، لا تعديل التاريخ. نطاق: ',
        'Publish a future version without rewriting history. Scope: ',
      ) +
      [pending.value.partner_id, pending.value.network_id, pending.value.package_id]
        .map((id) => id ?? t('الكل', 'All'))
        .join(' / ') +
      ' — ' +
      pending.value.rate_percent +
      '% + ' +
      pending.value.fixed_amount +
      ' ' +
      pending.value.currency_code +
      ' — ' +
      pending.value.effective_from_utc
    : '',
);
async function publish() {
  if (busy.value || !pending.value || !props.authToken) return;
  busy.value = true;
  error.value = '';
  try {
    const result = await request<{ commission_rule_version_id: number }>(
      'platform-commission-rules',
      'POST',
      pending.value,
    );
    pending.value = null;
    notice.value = t('تم نشر الإصدار رقم ', 'Published rule #') + result.commission_rule_version_id;
  } catch (e) {
    error.value = (e as Error).message;
  } finally {
    busy.value = false;
  }
  if (!pending.value) await load(1);
}
async function inspect() {
  if (busy.value || !props.authToken) return;
  error.value = '';
  preview.value = null;
  busy.value = true;
  try {
    const s = scope();
    if (!s.partner_id || !s.network_id || !s.package_id)
      throw new Error(
        t(
          'حدد الشريك والشبكة والباقة للمعاينة.',
          'Choose partner, network and package for preview.',
        ),
      );
    const q = new URLSearchParams({
      partner_id: String(s.partner_id),
      network_id: String(s.network_id),
      package_id: String(s.package_id),
      observed_at_utc: utcDate(),
    });
    preview.value = await request<typeof preview.value>('effective-rules?' + q);
  } catch (e) {
    error.value = (e as Error).message;
  } finally {
    busy.value = false;
  }
}
watch(
  () => props.authToken,
  () => {
    rules.value = [];
    opened.value = false;
    pending.value = null;
    preview.value = null;
    error.value = '';
    notice.value = '';
  },
);
</script>

<template>
  <section class="space-y-3 border-t pt-4" data-testid="platform-commission-rules">
    <h4 class="font-semibold">
      {{ t('عمولة المنصة على الاستخدام المؤكد', 'Platform commission on confirmed usage') }}
    </h4>
    <UiAlert v-if="error" tone="danger" :message="error" />
    <UiAlert v-if="notice" tone="success" :message="notice" />
    <UiButton variant="secondary" :loading="busy" @click="load(1)">{{
      t('تحميل إصدارات العمولة', 'Load commission rules')
    }}</UiButton>
    <template v-if="opened">
      <UiTable
        :columns="columns"
        :rows="rules as unknown as Record<string, unknown>[]"
        row-key="id"
        :loading="busy"
        :empty-title="t('لا توجد قواعد', 'No rules')"
      />
      <div class="flex items-center gap-2">
        <UiButton variant="secondary" :disabled="busy || page <= 1" @click="load(page - 1)">{{
          t('السابق', 'Previous')
        }}</UiButton>
        <span>{{ page }} / {{ lastPage }}</span>
        <UiButton
          variant="secondary"
          :disabled="busy || page >= lastPage"
          @click="load(page + 1)"
          >{{ t('التالي', 'Next') }}</UiButton
        >
      </div>
      <form class="space-y-3" @submit.prevent="prepare">
        <p class="text-sm">
          {{
            t(
              'اترك المعرف فارغًا لتطبيق القاعدة على جميع عناصر ذلك النطاق. حدد الوقت بالتوقيت العالمي UTC.',
              'Leave an ID empty for that scope to apply broadly. Enter the effective time in UTC.',
            )
          }}
        </p>
        <div class="grid gap-3 sm:grid-cols-3">
          <UiInput
            id="commission-partner"
            v-model="partner"
            :label="t('معرف الشريك', 'Partner ID')"
            dir="ltr"
          />
          <UiInput
            id="commission-network"
            v-model="network"
            :label="t('معرف الشبكة', 'Network ID')"
            dir="ltr"
          />
          <UiInput
            id="commission-package"
            v-model="pkg"
            :label="t('معرف الباقة', 'Package ID')"
            dir="ltr"
          />
          <UiInput
            id="commission-rate"
            v-model="rate"
            :label="t('النسبة %', 'Rate %')"
            required
            dir="ltr"
          />
          <UiInput
            id="commission-fixed"
            v-model="fixed"
            :label="t('العمولة الثابتة', 'Fixed commission')"
            required
            dir="ltr"
          />
          <UiInput
            id="commission-currency"
            v-model="currency"
            :label="t('العملة', 'Currency')"
            required
            dir="ltr"
          />
          <label class="flex flex-col gap-1 text-sm" for="commission-effective"
            >{{ t('وقت السريان UTC', 'Effective time UTC') }}
            <input
              id="commission-effective"
              v-model="effective"
              type="datetime-local"
              class="rounded-lg border p-2"
              required
              dir="ltr"
            />
          </label>
          <UiInput
            id="commission-reason"
            v-model="reason"
            :label="t('سبب النشر', 'Publication reason')"
            required
          />
        </div>
        <div class="flex flex-wrap gap-2">
          <UiButton type="submit" :disabled="busy">{{
            t('مراجعة ونشر إصدار جديد', 'Review and publish new rule')
          }}</UiButton>
          <UiButton type="button" variant="secondary" :disabled="busy" @click="inspect">{{
            t('معاينة القواعد السارية', 'Preview effective rules')
          }}</UiButton>
        </div>
      </form>
      <div v-if="preview" class="rounded-lg border p-3 text-sm">
        {{ t('التسعيرة السارية', 'Effective tariff') }}:
        {{
          preview.tariff
            ? '#' +
              preview.tariff.id +
              ' — ' +
              preview.tariff.rate_per_gb +
              ' ' +
              preview.tariff.currency_code
            : t('غير متوفرة', 'Unavailable')
        }}
        <p>
          {{ t('العمولة السارية', 'Effective commission') }}:
          {{
            preview.commission_rule
              ? '#' +
                preview.commission_rule.id +
                ' — ' +
                preview.commission_rule.rate_percent +
                '% + ' +
                preview.commission_rule.fixed_amount +
                ' ' +
                preview.commission_rule.currency_code
              : t('غير متوفرة', 'Unavailable')
          }}
        </p>
      </div>
    </template>
    <UiConfirmDialog
      :open="!!pending"
      :title="t('تأكيد نشر العمولة', 'Confirm commission publication')"
      :message="confirmText"
      :confirm-label="t('نشر', 'Publish')"
      :cancel-label="t('إلغاء', 'Cancel')"
      :loading="busy"
      :error="error || null"
      @confirm="publish"
      @cancel="pending = null"
    />
  </section>
</template>

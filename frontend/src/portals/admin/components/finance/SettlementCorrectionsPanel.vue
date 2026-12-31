<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  UiAlert,
  UiButton,
  UiConfirmDialog,
  UiInput,
  UiSelect,
  UiTable,
  type TableColumn,
} from '../../../../components/ui';
import { formatMoney } from '../../../../utils/formatters';

interface Period {
  id: number;
  period_code: string;
  status: string;
}
interface Statement {
  id: number;
  partner_id: number;
  lifecycle_status: string;
  currency_code: string;
}
interface Adjustment {
  id: number;
  origin_statement_id: number;
  target_open_period_id: number;
  delta_amount: string;
  currency_code: string;
  reason_code: string;
  source_event_type: string;
  source_event_id: string | null;
  journal_entry_id: number | null;
}
interface History {
  originating: Adjustment[];
  applied_in_period: Adjustment[];
}
interface Attribution {
  roaming_session_id: number;
  partner_id: number;
  network_id: number;
  start_period_code: string;
  stop_period_code: string;
  classification: string;
  measurement_basis: string;
  total_accepted_bytes: number;
  total_confirmed_posted_bytes: number;
  total_accepted_records?: number;
  total_confirmed_records?: number;
  reconciled_without_loss_or_duplication: boolean;
  period_allocations: {
    period_code: string;
    measured_accepted_bytes: number;
    confirmed_posted_bytes: number;
    confirmed_amount: string | null;
    confirmed_amounts_by_currency?: { currency_code: string; amount: string }[];
    records_count: number;
  }[];
}
interface Correction {
  statementId: number;
  currency: string;
  targetCode: string;
  body: {
    target_open_period_id: number;
    delta_amount: string;
    reason_code: string;
    source_event_type: 'FINANCIAL_DISCREPANCY';
    source_event_id: string;
    explanation_text: string;
    idempotency_key: string;
  };
}
const props = defineProps<{
  authToken: string;
  locale: 'ar' | 'en';
  periods: Period[];
  originPeriod: string;
  statement: Statement | null;
}>();
const emit = defineEmits<{ changed: [] }>();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const history = ref<History | null>(null),
  busy = ref(false),
  error = ref(''),
  notice = ref('');
const target = ref(''),
  delta = ref(''),
  reason = ref(''),
  reference = ref(''),
  explanation = ref('');
const candidate = ref<Correction | null>(null);
const sessionId = ref(''),
  analysis = ref<Attribution | null>(null),
  analysisBusy = ref(false),
  analysisError = ref('');
let scopeRevision = 0,
  sessionRevision = 0;
const eligible = computed(() =>
  ['RECONCILED', 'ARCHIVED'].includes(props.statement?.lifecycle_status ?? ''),
);
const laterPeriods = computed(() =>
  props.periods.filter((p) => p.status === 'OPEN' && p.period_code > props.originPeriod),
);
const targets = computed(() =>
  laterPeriods.value.map((p) => ({ value: String(p.id), label: p.period_code })),
);
const columns = computed<TableColumn[]>(() => [
  { key: 'id', label: t('التصحيح', 'Adjustment ID') },
  { key: 'origin_statement_id', label: t('الكشف الأصلي', 'Origin statement') },
  { key: 'target_open_period_id', label: t('الفترة المستهدفة', 'Target period') },
  { key: 'delta_amount', label: t('فرق المبلغ', 'Delta'), numeric: true },
  { key: 'reason_code', label: t('السبب', 'Reason') },
  { key: 'source_event_type', label: t('المصدر', 'Source') },
  { key: 'source_event_id', label: t('المرجع', 'Reference') },
  { key: 'journal_entry_id', label: t('القيد', 'Journal entry') },
]);
const allocationColumns = computed<TableColumn[]>(() => [
  { key: 'period_code', label: t('الفترة', 'Period') },
  {
    key: 'measured_accepted_bytes',
    label: t('بايت مقبول بالقياس', 'Measured accepted bytes'),
    numeric: true,
  },
  {
    key: 'confirmed_posted_bytes',
    label: t('بايت مرحّل مؤكد', 'Confirmed posted bytes'),
    numeric: true,
  },
  {
    key: 'confirmed_amount',
    label: t('المبلغ المؤكد حسب العملة', 'Confirmed amount by currency'),
    numeric: true,
  },
  { key: 'records_count', label: t('السجلات', 'Records'), numeric: true },
]);
async function api<T>(path: string, body?: Correction['body']): Promise<T> {
  const response = await fetch('/api/v1/' + path, {
    method: body ? 'POST' : 'GET',
    headers: {
      Authorization: 'Bearer ' + props.authToken,
      Accept: 'application/json',
      ...(body
        ? { 'Content-Type': 'application/json', 'Idempotency-Key': body.idempotency_key }
        : {}),
    },
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  const result = (await response.json()) as {
    data?: T;
    error?: { message?: string };
    message?: string;
  };
  if (!response.ok || result.data === undefined)
    throw new Error(result.error?.message ?? result.message ?? 'HTTP_' + response.status);
  return result.data;
}
function resetForm() {
  target.value = '';
  delta.value = '';
  reason.value = '';
  reference.value = '';
  explanation.value = '';
}
async function readHistory(id: number, revision: number) {
  const result = await api<History>('admin/statements/' + id + '/adjustments');
  if (revision === scopeRevision) history.value = result;
}
async function loadHistory() {
  if (busy.value || !props.statement || !props.authToken) return;
  const revision = scopeRevision,
    id = props.statement.id;
  busy.value = true;
  error.value = '';
  try {
    await readHistory(id, revision);
  } catch (e) {
    if (revision === scopeRevision) error.value = e instanceof Error ? e.message : String(e);
  } finally {
    if (revision === scopeRevision) busy.value = false;
  }
}
function prepare() {
  if (busy.value || !props.statement || !eligible.value || !history.value || candidate.value)
    return;
  error.value = '';
  notice.value = '';
  const chosen = laterPeriods.value.find((p) => String(p.id) === target.value);
  const amount = delta.value.trim(),
    refValue = reference.value.trim().toUpperCase();
  if (
    !chosen ||
    !/^-?\d{1,14}(\.\d{1,4})?$/.test(amount) ||
    !/[1-9]/.test(amount) ||
    !reason.value.trim() ||
    reason.value.trim().length > 64 ||
    !/^[A-Z0-9._:-]{1,80}$/.test(refValue) ||
    !explanation.value.trim() ||
    explanation.value.trim().length > 1000
  ) {
    error.value = t(
      'حدد فترة لاحقة مفتوحة وفرقًا غير صفري بدقة 4 منازل وسببًا ومرجع تصحيح فريدًا وشرحًا.',
      'Select a later open period, a nonzero delta (up to four decimals), reason, unique correction reference and explanation.',
    );
    return;
  }
  candidate.value = {
    statementId: props.statement.id,
    currency: props.statement.currency_code,
    targetCode: chosen.period_code,
    body: {
      target_open_period_id: chosen.id,
      delta_amount: amount,
      reason_code: reason.value.trim(),
      source_event_type: 'FINANCIAL_DISCREPANCY',
      source_event_id: refValue,
      explanation_text: explanation.value.trim(),
      idempotency_key: 'manual-adjustment:' + props.statement.id + ':' + refValue,
    },
  };
}
const confirmation = computed(() => {
  const c = candidate.value;
  if (!c) return '';
  return (
    t(
      'سيُسجل تصحيح مرتبط في الفترة اللاحقة دون تعديل الكشف الأصلي أو إرسال أموال. استخدم المرجع نفسه عند إعادة المحاولة.',
      'Record a linked correction in the later period, without changing the original statement or transferring money. Reuse the same reference on retry.',
    ) +
    ' #' +
    c.statementId +
    ' → ' +
    c.targetCode +
    ' — ' +
    c.body.delta_amount +
    ' ' +
    c.currency +
    ' — ' +
    c.body.source_event_id
  );
});
async function confirm() {
  const c = candidate.value;
  if (!c || busy.value || !props.authToken || props.statement?.id !== c.statementId) return;
  const revision = scopeRevision;
  busy.value = true;
  error.value = '';
  try {
    const result = await api<{ adjustment: { id: number } }>(
      'admin/statements/' + c.statementId + '/adjustments',
      c.body,
    );
    if (revision !== scopeRevision) return;
    notice.value = t('تم تسجيل التصحيح', 'Adjustment recorded') + ' #' + result.adjustment.id;
    candidate.value = null;
    resetForm();
    emit('changed');
    await readHistory(c.statementId, revision);
  } catch (e) {
    if (revision === scopeRevision) error.value = e instanceof Error ? e.message : String(e);
  } finally {
    if (revision === scopeRevision) busy.value = false;
  }
}
async function analyze() {
  if (analysisBusy.value || !props.authToken) return;
  analysis.value = null;
  analysisError.value = '';
  const id = Number(sessionId.value);
  if (!/^[1-9]\d*$/.test(sessionId.value) || !Number.isSafeInteger(id) || id < 1) {
    analysisError.value = t('أدخل معرف جلسة صالحًا.', 'Enter a valid session ID.');
    return;
  }
  const revision = sessionRevision;
  analysisBusy.value = true;
  try {
    const result = await api<{ attribution: Attribution }>(
      'admin/sessions/' + id + '/cross-month-attribution',
    );
    if (revision === sessionRevision && sessionId.value === String(id)) {
      if (result.attribution.roaming_session_id !== id)
        throw new Error('SESSION_ATTRIBUTION_MISMATCH');
      analysis.value = result.attribution;
    }
  } catch (e) {
    if (revision === sessionRevision)
      analysisError.value = e instanceof Error ? e.message : String(e);
  } finally {
    if (revision === sessionRevision) analysisBusy.value = false;
  }
}
watch(
  () => [props.statement?.id, props.originPeriod, props.authToken],
  () => {
    scopeRevision++;
    history.value = null;
    candidate.value = null;
    busy.value = false;
    error.value = '';
    notice.value = '';
    resetForm();
  },
);
watch(
  () => props.authToken,
  () => {
    sessionRevision++;
    sessionId.value = '';
    analysis.value = null;
    analysisError.value = '';
    analysisBusy.value = false;
  },
);
watch(sessionId, () => {
  sessionRevision++;
  analysis.value = null;
  analysisError.value = '';
  analysisBusy.value = false;
});
</script>

<template>
  <section class="space-y-3 border-t pt-3" data-testid="settlement-corrections">
    <template v-if="statement">
      <h5 class="font-semibold">
        {{ t('تصحيحات الكشف', 'Statement corrections') }} #{{ statement.id }}
      </h5>
      <UiButton
        data-testid="load-statement-adjustments"
        variant="secondary"
        :loading="busy"
        @click="loadHistory"
        >{{ t('تحميل التصحيحات', 'Load adjustments') }}</UiButton
      >
      <UiAlert v-if="error" tone="danger" :message="error" />
      <UiAlert v-if="notice" tone="success" :message="notice" />
      <template v-if="history">
        <div
          v-for="group in [
            {
              label: t('تصحيحات نشأت من هذا الكشف', 'Originating adjustments'),
              rows: history.originating,
            },
            {
              label: t('تصحيحات مطبقة في هذه الفترة', 'Applied in this period'),
              rows: history.applied_in_period,
            },
          ]"
          :key="group.label"
          class="space-y-2"
        >
          <h6 class="text-sm font-semibold">{{ group.label }}</h6>
          <UiTable
            :columns="columns"
            :rows="group.rows as unknown as Record<string, unknown>[]"
            row-key="id"
            :empty-title="t('لا تصحيحات', 'No adjustments')"
          >
            <template #cell-delta_amount="{ row }">{{
              formatMoney(String(row.delta_amount), String(row.currency_code))
            }}</template>
          </UiTable>
        </div>
        <div v-if="eligible && targets.length" class="grid gap-2 sm:grid-cols-2">
          <UiSelect
            id="adjustment-target-period"
            v-model="target"
            :label="t('فترة لاحقة مفتوحة', 'Later open period')"
            :options="targets"
            :placeholder="t('حدد الفترة', 'Choose period')"
            :disabled="busy || !!candidate"
          />
          <UiInput
            id="adjustment-delta"
            v-model="delta"
            :label="t('فرق المبلغ بدقة القيد', 'Signed delta (ledger precision)')"
            dir="ltr"
            required
            :disabled="busy || !!candidate"
          />
          <UiInput
            id="adjustment-reason"
            v-model="reason"
            :label="t('رمز السبب', 'Reason code')"
            required
            :disabled="busy || !!candidate"
          />
          <UiInput
            id="adjustment-reference"
            v-model="reference"
            :label="t('مرجع التصحيح الفريد', 'Unique correction reference')"
            :hint="t('احتفظ بالمرجع نفسه عند إعادة المحاولة.', 'Reuse this reference on retry.')"
            dir="ltr"
            required
            :disabled="busy || !!candidate"
          />
          <UiInput
            id="adjustment-explanation"
            v-model="explanation"
            :label="t('شرح التصحيح الموثق', 'Documented correction explanation')"
            required
            :disabled="busy || !!candidate"
          />
          <UiButton
            data-testid="review-statement-adjustment"
            :disabled="busy || !!candidate"
            @click="prepare"
            >{{ t('مراجعة التصحيح', 'Review correction') }}</UiButton
          >
        </div>
        <p v-else class="text-sm">
          {{
            t(
              'التصحيح يتطلب كشفًا مصالحًا أو مؤرشفًا وفترة لاحقة مفتوحة.',
              'A correction requires a reconciled or archived statement and a later open period.',
            )
          }}
        </p>
      </template>
    </template>
    <h5 class="font-semibold">
      {{ t('تحليل إسناد الجلسة عبر الأشهر', 'Cross-month session attribution') }}
    </h5>
    <div class="grid gap-2 sm:grid-cols-2">
      <UiInput
        id="cross-month-session-id"
        v-model="sessionId"
        :label="t('معرف الجلسة', 'Session ID')"
        dir="ltr"
        :disabled="analysisBusy"
      />
      <UiButton
        data-testid="analyze-cross-month"
        variant="secondary"
        :loading="analysisBusy"
        @click="analyze"
        >{{ t('عرض الإسناد المقاس', 'Analyze measured attribution') }}</UiButton
      >
    </div>
    <UiAlert v-if="analysisError" tone="danger" :message="analysisError" />
    <template v-if="analysis">
      <p class="text-sm" dir="ltr">
        #{{ analysis.roaming_session_id }} — {{ analysis.start_period_code }} →
        {{ analysis.stop_period_code }} — {{ analysis.classification }}
      </p>
      <p class="text-sm">{{ analysis.measurement_basis }}</p>
      <UiAlert
        :tone="analysis.reconciled_without_loss_or_duplication ? 'success' : 'warning'"
        :message="
          analysis.reconciled_without_loss_or_duplication
            ? t(
                'تطابق البايت المقبول والمرحل حسب التحليل',
                'Accepted and posted bytes match in this analysis',
              )
            : t('يتطلب مراجعة', 'Review required')
        "
      />
      <p class="text-sm">
        {{ t('المقبول / المرحل المؤكد (بايت)', 'Accepted / confirmed posted (bytes)') }}:
        {{ analysis.total_accepted_bytes }} / {{ analysis.total_confirmed_posted_bytes }}
      </p>
      <p
        v-if="
          analysis.total_accepted_records !== undefined &&
          analysis.total_confirmed_records !== undefined
        "
        class="text-sm"
      >
        {{ t('السجلات المقبولة / المؤكدة', 'Accepted / confirmed records') }}:
        {{ analysis.total_accepted_records }} / {{ analysis.total_confirmed_records }}
      </p>
      <UiTable
        :columns="allocationColumns"
        :rows="analysis.period_allocations as unknown as Record<string, unknown>[]"
        row-key="period_code"
        :empty-title="t('لا قياسات', 'No measurements')"
      >
        <template #cell-confirmed_amount="{ row }">
          <div
            v-if="
              Array.isArray(row.confirmed_amounts_by_currency) &&
              row.confirmed_amounts_by_currency.length
            "
          >
            <div v-for="amount in row.confirmed_amounts_by_currency" :key="amount.currency_code">
              {{ formatMoney(String(amount.amount), String(amount.currency_code)) }}
            </div>
          </div>
          <span v-else>—</span>
        </template>
      </UiTable>
    </template>
    <UiConfirmDialog
      :open="!!candidate"
      :title="t('تأكيد التصحيح المالي', 'Confirm financial correction')"
      :message="confirmation"
      :confirm-label="t('تأكيد', 'Confirm')"
      :cancel-label="t('إلغاء', 'Cancel')"
      :loading="busy"
      :error="error || null"
      tone="danger"
      @confirm="confirm"
      @cancel="candidate = null"
    />
  </section>
</template>

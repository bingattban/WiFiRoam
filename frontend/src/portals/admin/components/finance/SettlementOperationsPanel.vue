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
import SettlementCorrectionsPanel from './SettlementCorrectionsPanel.vue';

const props = defineProps<{
  authToken: string;
  locale: 'ar' | 'en';
  canExecuteSettlementPayments: boolean;
}>();
const emit = defineEmits<{ 'statement-selected': [id: number]; changed: [] }>();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
interface Period {
  id: number;
  period_code: string;
  timezone: string;
  status: string;
  period_start_utc: string;
  period_end_utc: string;
}
interface Statement {
  id: number;
  partner_id: number;
  currency_code: string;
  lifecycle_status: string;
  payment_status: string;
  net_payable_amount: string;
  paid_amount: string;
  outstanding_balance: string;
}
interface Payment {
  id: number;
  monthly_statement_id: number;
  payment_status: string;
  amount: string;
  currency_code: string;
  payment_reference: string;
  payment_source: string;
  evidence_reference?: string | null;
}
type Target = 'EXECUTED' | 'MATCHED' | 'FAILED' | 'CANCELLED' | 'REVERSED';
type Action =
  | { kind: 'open'; period_code: string }
  | {
      kind: 'transition';
      paymentId: number;
      from: string;
      target: Target;
      reason: string;
      evidence_reference: string;
      statementId: number;
      amount: string;
      currency: string;
      reference: string;
    };
const permitted: Record<string, Target[]> = {
  PENDING: ['EXECUTED', 'FAILED', 'CANCELLED'],
  EXECUTED: ['MATCHED', 'REVERSED'],
  MATCHED: ['REVERSED'],
};
const opened = ref(false),
  busy = ref(false);
const periods = ref<Period[]>([]),
  statements = ref<Statement[]>([]),
  payments = ref<Payment[]>([]);
const selectedPeriod = ref(''),
  periodCode = ref(''),
  statementId = ref<number | null>(null),
  paymentId = ref<number | null>(null);
const targetStatus = ref(''),
  reason = ref(''),
  evidence = ref(''),
  attested = ref(false);
const error = ref(''),
  notice = ref(''),
  pending = ref<Action | null>(null);
const correctionStatement = computed(
  () => statements.value.find((s) => s.id === statementId.value) ?? null,
);
const selectedPayment = computed(() => payments.value.find((p) => p.id === paymentId.value));
const targetOptions = computed(() =>
  (permitted[selectedPayment.value?.payment_status ?? ''] ?? []).map((value) => ({
    value,
    label: value,
  })),
);
const periodOptions = computed(() =>
  periods.value.map((p) => ({
    value: p.period_code,
    label: p.period_code + ' — ' + p.status + ' — ' + p.timezone,
  })),
);
const statementColumns = computed<TableColumn[]>(() => [
  { key: 'id', label: t('الكشف', 'Statement ID'), numeric: true },
  { key: 'partner_id', label: t('الشريك', 'Partner'), numeric: true },
  { key: 'lifecycle_status', label: t('الحالة', 'Lifecycle') },
  { key: 'payment_status', label: t('الدفع', 'Payment status') },
  { key: 'outstanding_balance', label: t('المتبقي', 'Outstanding'), numeric: true },
  { key: 'action', label: t('إجراء', 'Action') },
]);
const paymentColumns = computed<TableColumn[]>(() => [
  { key: 'id', label: t('الدفعة', 'Payment ID'), numeric: true },
  { key: 'payment_status', label: t('الحالة', 'Status') },
  { key: 'amount', label: t('المبلغ', 'Amount'), numeric: true },
  { key: 'payment_reference', label: t('المرجع', 'Reference') },
  { key: 'action', label: t('إجراء', 'Action') },
]);

async function api<T>(url: string, body?: object): Promise<T> {
  const token = props.authToken;
  const res = await fetch('/api/v1/' + url, {
    method: body ? 'POST' : 'GET',
    headers: {
      Authorization: 'Bearer ' + token,
      Accept: 'application/json',
      ...(body ? { 'Content-Type': 'application/json' } : {}),
    },
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  const result = (await res.json()) as { data?: T; error?: { message?: string } };
  if (token !== props.authToken) throw new Error(t('تغيرت الجلسة.', 'Session changed.'));
  if (!res.ok || !result.data) throw new Error(result.error?.message ?? 'HTTP_' + res.status);
  return result.data;
}
async function run(work: () => Promise<void>) {
  if (busy.value || !props.authToken) return;
  busy.value = true;
  error.value = '';
  try {
    await work();
  } catch (e) {
    error.value = e instanceof Error ? e.message : String(e);
  } finally {
    busy.value = false;
  }
}
async function reloadPeriods() {
  const result = await api<{ periods: Period[] }>('admin/accounting-periods');
  periods.value = result.periods;
}
async function loadPeriods() {
  await run(async () => {
    await reloadPeriods();
    opened.value = true;
  });
}
function resetPayment() {
  paymentId.value = null;
  targetStatus.value = '';
  reason.value = '';
  evidence.value = '';
  attested.value = false;
}
async function loadStatements() {
  if (!selectedPeriod.value) return;
  await run(async () => {
    const code = selectedPeriod.value;
    const result = await api<{ statements: Statement[] }>(
      'partner/statements?' + new URLSearchParams({ period_code: code }),
    );
    if (code === selectedPeriod.value) statements.value = result.statements;
  });
}
async function loadPayments(id: number) {
  if (!Number.isSafeInteger(id) || id < 1) return;
  await run(async () => {
    statementId.value = id;
    payments.value = [];
    resetPayment();
    emit('statement-selected', id);
    const result = await api<{ statement_id: number; payments: Payment[] }>(
      'partner/statements/' + id + '/payments',
    );
    if (result.statement_id !== id) throw new Error('STATEMENT_PAYMENT_HISTORY_MISMATCH');
    if (statementId.value === id) payments.value = result.payments;
  });
}
function selectPayment(id: number) {
  if (!props.canExecuteSettlementPayments || busy.value) return;
  resetPayment();
  if (payments.value.some((p) => p.id === id && (permitted[p.payment_status]?.length ?? 0) > 0))
    paymentId.value = id;
}
function prepareOpen() {
  error.value = '';
  notice.value = '';
  if (!/^\d{4}-(0[1-9]|1[0-2])$/.test(periodCode.value)) {
    error.value = t('حدد شهرًا صالحًا.', 'Enter a valid month.');
    return;
  }
  pending.value = { kind: 'open', period_code: periodCode.value };
}
function prepareTransition() {
  if (
    !props.canExecuteSettlementPayments ||
    busy.value ||
    !selectedPayment.value ||
    !statementId.value
  )
    return;
  error.value = '';
  notice.value = '';
  const payment = selectedPayment.value,
    target = targetStatus.value as Target;
  if (!(permitted[payment.payment_status] ?? []).includes(target)) {
    error.value = t('انتقال غير صالح.', 'Invalid transition.');
    return;
  }
  if (
    reason.value.length > 500 ||
    evidence.value.length > 191 ||
    (['FAILED', 'CANCELLED', 'REVERSED'].includes(target) && !reason.value.trim()) ||
    (target === 'MATCHED' && !evidence.value.trim()) ||
    (target === 'EXECUTED' && !attested.value)
  ) {
    error.value = t(
      'أكمل السبب أو مرجع الإثبات أو إقرار الدفع الخارجي المطلوب.',
      'Provide the required reason, evidence reference or external payment attestation.',
    );
    return;
  }
  pending.value = {
    kind: 'transition',
    paymentId: payment.id,
    from: payment.payment_status,
    target,
    reason: reason.value.trim(),
    evidence_reference: evidence.value.trim(),
    statementId: statementId.value,
    amount: payment.amount,
    currency: payment.currency_code,
    reference: payment.payment_reference,
  };
}
const confirmation = computed(() => {
  const a = pending.value;
  if (!a) return '';
  if (a.kind === 'open')
    return (
      t(
        'إنشاء الفترة إن لم تكن موجودة؛ لا تُغلق أو تُعاد فتح فترة سابقة.',
        'Create the accounting period if absent; no previous period is closed or reopened.',
      ) +
      ' ' +
      a.period_code
    );
  return (
    t(
      'تسجيل الحالة المحاسبية فقط، لا يُرسل النظام أي دفعة مالية.',
      'Record accounting status only; the system does not transfer money.',
    ) +
    ' #' +
    a.paymentId +
    ': ' +
    a.from +
    ' → ' +
    a.target +
    ' — ' +
    a.amount +
    ' ' +
    a.currency +
    ' — ' +
    a.reference
  );
});
async function confirm() {
  const a = pending.value;
  if (!a || busy.value || (a.kind === 'transition' && !props.canExecuteSettlementPayments)) return;
  await run(async () => {
    if (a.kind === 'open') {
      await api('admin/accounting-periods/open', { period_code: a.period_code });
      pending.value = null;
      notice.value = t(
        'تم التحقق من الفترة دون إعادة فتح فترة مغلقة.',
        'Accounting period resolved without reopening a closed period.',
      );
      await reloadPeriods();
    } else {
      await api('admin/settlement-payments/' + a.paymentId + '/status', {
        target_status: a.target,
        ...(a.reason ? { reason: a.reason } : {}),
        ...(a.evidence_reference ? { evidence_reference: a.evidence_reference } : {}),
      });
      pending.value = null;
      notice.value = t('تم تسجيل انتقال حالة الدفعة.', 'Payment status transition recorded.');
      resetPayment();
      emit('changed');
      const result = await api<{ statement_id: number; payments: Payment[] }>(
        'partner/statements/' + a.statementId + '/payments',
      );
      if (result.statement_id !== a.statementId)
        throw new Error('STATEMENT_PAYMENT_HISTORY_MISMATCH');
      if (statementId.value === a.statementId) payments.value = result.payments;
    }
  });
}
watch(selectedPeriod, () => {
  statements.value = [];
  payments.value = [];
  statementId.value = null;
  resetPayment();
  pending.value = null;
});
watch(
  () => props.canExecuteSettlementPayments,
  (allowed) => {
    if (!allowed) {
      resetPayment();
      if (pending.value?.kind === 'transition') pending.value = null;
    }
  },
);
watch(
  () => props.authToken,
  () => {
    opened.value = false;
    periods.value = [];
    selectedPeriod.value = '';
    periodCode.value = '';
    statements.value = [];
    payments.value = [];
    statementId.value = null;
    resetPayment();
    pending.value = null;
    error.value = '';
    notice.value = '';
  },
);
watch(targetStatus, () => {
  attested.value = false;
});
</script>

<template>
  <section class="mt-4 space-y-3 border-t pt-4" data-testid="settlement-operations">
    <h4 class="font-semibold">
      {{ t('فترات المحاسبة وسجل الدفعات', 'Accounting periods and payment history') }}
    </h4>
    <UiButton
      data-testid="load-settlement-periods"
      variant="secondary"
      :loading="busy"
      @click="loadPeriods"
      >{{ t('تحميل الفترات المحاسبية', 'Load accounting periods') }}</UiButton
    >
    <UiAlert v-if="error" tone="danger" :message="error" />
    <UiAlert v-if="notice" tone="success" :message="notice" />
    <template v-if="opened">
      <div class="grid gap-2 sm:grid-cols-2">
        <label for="open-accounting-period" class="flex flex-col gap-1 text-sm"
          >{{ t('فترة جديدة', 'New accounting period') }}
          <input
            id="open-accounting-period"
            v-model="periodCode"
            type="month"
            dir="ltr"
            class="rounded-lg border p-2"
          />
        </label>
        <UiButton variant="secondary" :disabled="busy || !periodCode" @click="prepareOpen">{{
          t('مراجعة فتح الفترة', 'Review period creation')
        }}</UiButton>
        <UiSelect
          id="settlement-period"
          v-model="selectedPeriod"
          :label="t('الفترة', 'Period')"
          :options="periodOptions"
          :placeholder="t('اختر فترة', 'Select a period')"
        />
        <UiButton variant="secondary" :disabled="busy || !selectedPeriod" @click="loadStatements">{{
          t('عرض كشوف الفترة', 'List period statements')
        }}</UiButton>
      </div>
      <UiTable
        :columns="statementColumns"
        :rows="statements as unknown as Record<string, unknown>[]"
        row-key="id"
        :loading="busy"
        :empty-title="t('لا كشوف معروضة', 'No statements displayed')"
      >
        <template #cell-outstanding_balance="{ row }">{{
          formatMoney(String(row.outstanding_balance), String(row.currency_code))
        }}</template>
        <template #cell-action="{ row }"
          ><UiButton
            variant="secondary"
            :data-testid="'settlement-history-' + row.id"
            :disabled="busy"
            @click="loadPayments(Number(row.id))"
            >{{ t('عرض الدفعات', 'Payment history') }}</UiButton
          ></template
        >
      </UiTable>
      <template v-if="statementId">
        <h5 class="text-sm font-semibold">
          {{ t('دفعات الكشف', 'Payments for statement') }} #{{ statementId }}
        </h5>
        <UiTable
          :columns="paymentColumns"
          :rows="payments as unknown as Record<string, unknown>[]"
          row-key="id"
          :loading="busy"
          :empty-title="t('لا توجد دفعات', 'No recorded payments')"
        >
          <template #cell-amount="{ row }">{{
            formatMoney(String(row.amount), String(row.currency_code))
          }}</template>
          <template #cell-action="{ row }"
            ><UiButton
              v-if="
                canExecuteSettlementPayments &&
                (permitted[String(row.payment_status)]?.length ?? 0) > 0
              "
              :data-testid="'settlement-select-payment-' + row.id"
              variant="secondary"
              :disabled="busy"
              @click="selectPayment(Number(row.id))"
              >{{ t('تغيير الحالة', 'Change status') }}</UiButton
            ></template
          >
        </UiTable>
        <template v-if="canExecuteSettlementPayments && selectedPayment">
          <p>
            {{ t('الدفعة', 'Payment') }} #{{ selectedPayment.id }} —
            {{ selectedPayment.payment_status }}
          </p>
          <UiSelect
            id="settlement-payment-target"
            v-model="targetStatus"
            :label="t('الحالة الجديدة', 'Target status')"
            :options="targetOptions"
            :placeholder="t('اختر انتقالًا', 'Choose transition')"
          />
          <UiInput
            v-if="['FAILED', 'CANCELLED', 'REVERSED'].includes(targetStatus)"
            id="settlement-payment-reason"
            v-model="reason"
            :label="t('السبب', 'Reason')"
            required
          />
          <UiInput
            v-if="targetStatus === 'MATCHED'"
            id="settlement-payment-evidence"
            v-model="evidence"
            :label="t('مرجع الإثبات المصالح', 'Reconciliation evidence reference')"
            required
          />
          <label v-if="targetStatus === 'EXECUTED'" class="flex gap-2 text-sm"
            ><input
              v-model="attested"
              type="checkbox"
              data-testid="external-payout-attestation"
            />{{
              t(
                'أؤكد أن الدفع الخارجي حدث فعليًا.',
                'I confirm the external payment has actually occurred.',
              )
            }}</label
          >
          <UiButton
            data-testid="settlement-review-transition"
            :disabled="busy"
            @click="prepareTransition"
            >{{ t('مراجعة الانتقال', 'Review transition') }}</UiButton
          >
        </template>
      </template>
      <SettlementCorrectionsPanel
        :auth-token="authToken"
        :locale="locale"
        :periods="periods"
        :origin-period="selectedPeriod"
        :statement="correctionStatement"
        @changed="emit('changed')"
      />
    </template>
    <UiConfirmDialog
      :open="!!pending"
      :title="t('تأكيد الإجراء', 'Confirm operation')"
      :message="confirmation"
      :confirm-label="t('تأكيد', 'Confirm')"
      :cancel-label="t('إلغاء', 'Cancel')"
      :loading="busy"
      :error="error || null"
      @confirm="confirm"
      @cancel="pending = null"
    />
  </section>
</template>

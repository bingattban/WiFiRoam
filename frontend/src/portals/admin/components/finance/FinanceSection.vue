<script setup lang="ts">
import ConsumptionAccountingDashboard from './ConsumptionAccountingDashboard.vue';
import PlatformCommissionRules from './PlatformCommissionRules.vue';
import TariffPublication from './TariffPublication.vue';
import SettlementOperationsPanel from './SettlementOperationsPanel.vue';
import { computed, ref, watch } from 'vue';
import {
  BookOpenCheck,
  ChartNoAxesCombined,
  FileLock2,
  FileText,
  RefreshCw,
  WalletCards,
} from 'lucide-vue-next';
import {
  fetchFinanceAccounts,
  fetchFinanceJournalEntries,
  fetchFinanceTariffs,
  fetchFinanceTrialBalance,
  fetchStatementPayable,
  recordStatementPayment,
  reverseFinanceJournalEntry,
  transitionStatementLifecycle,
  verifyFinanceArchive,
  type FinanceAccountItem,
  type FinanceJournalEntryItem,
  type FinanceTariffItem,
  type FinanceTrialBalance,
  type StatementPayable,
} from '../../../../api/client';
import BaseCard from '../../../../components/BaseCard.vue';
import MetricTile from '../../../../components/MetricTile.vue';
import StatusBadge from '../../../../components/StatusBadge.vue';
import {
  UiAlert,
  UiButton,
  UiConfirmDialog,
  UiForm,
  UiInput,
  UiSelect,
  UiTable,
  type SelectOption,
  type TableColumn,
} from '../../../../components/ui';
import { formatDateTime, formatMoney } from '../../../../utils/formatters';

const props = withDefaults(
  defineProps<{
    authToken?: string;
    canAccessFinance?: boolean;
    canExecuteSettlementPayments?: boolean;
    locale?: 'ar' | 'en';
  }>(),
  {
    authToken: undefined,
    canAccessFinance: true,
    canExecuteSettlementPayments: false,
    locale: 'en',
  },
);

const accounts = ref<FinanceAccountItem[]>([]);
const trialBalance = ref<FinanceTrialBalance | null>(null);
const entries = ref<FinanceJournalEntryItem[]>([]);
const tariffs = ref<FinanceTariffItem[]>([]);
const busy = ref(false);
const feedback = ref<string | null>(null);
const error = ref<string | null>(null);

// Statement lifecycle transition & payment inputs
const statementIdInput = ref('');
const targetLifecycle = ref<'UNDER_REVIEW' | 'RECONCILED' | 'ARCHIVED'>('RECONCILED');
const paymentAmount = ref('');
const paymentReference = ref('');
const paymentSource = ref('BANK_TRANSFER');
const paymentSources: SelectOption[] = [
  'BANK_TRANSFER',
  'CASH',
  'EXCHANGE_OFFICE',
  'MANUAL_SETTLEMENT',
  'APPROVED_OFFSET',
].map((value) => ({ value, label: value }));
const payable = ref<StatementPayable | null>(null);
const networkAmounts = ref<Record<number, string>>({});
const emit = defineEmits<{ 'payment-recorded': [] }>();
const refreshWarning = ref<string | null>(null);
const externalPaymentConfirmed = ref(false);
const moneyScale4 = (amount: string): bigint | null => {
  if (!/^\d{1,14}(?:\.\d{1,4})?$/.test(amount)) return null;
  const [whole, fraction = ''] = amount.split('.');
  return BigInt(whole) * 10000n + BigInt(fraction.padEnd(4, '0'));
};
const selectedStatementId = computed(() => {
  const value = Number(statementIdInput.value);
  return Number.isSafeInteger(value) && value > 0 ? value : null;
});
const paymentAllowed = computed(() => {
  if (
    !props.canExecuteSettlementPayments ||
    !payable.value ||
    payable.value.statement_id !== selectedStatementId.value ||
    payable.value.statement_is_stale ||
    payable.value.network_allocation_review_required ||
    !['RECONCILED', 'ARCHIVED'].includes(payable.value.lifecycle_status)
  )
    return false;
  const amount = moneyScale4(paymentAmount.value.trim());
  const balance = moneyScale4(payable.value.remaining_payable_balance);
  if (
    amount === null ||
    balance === null ||
    amount <= 0n ||
    amount > balance ||
    !externalPaymentConfirmed.value ||
    paymentReference.value.trim().length === 0 ||
    paymentReference.value.trim().length > 128
  )
    return false;
  let allocated = 0n;
  for (const network of payable.value.network_allocations) {
    const raw = (networkAmounts.value[network.network_id] ?? '').trim();
    if (raw === '') continue;
    const split = moneyScale4(raw);
    const available =
      network.remaining_payable_balance === null
        ? null
        : moneyScale4(network.remaining_payable_balance);
    if (
      network.allocation_status !== 'EXACT' ||
      available === null ||
      split === null ||
      split <= 0n ||
      split > available
    )
      return false;
    allocated += split;
  }
  return allocated === amount;
});
watch(statementIdInput, () => {
  payable.value = null;
  networkAmounts.value = {};
  externalPaymentConfirmed.value = false;
});
const localize = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const financeNavigation = computed(() => [
  {
    id: 'finance-overview',
    label: localize('نظرة عامة', 'Finance overview'),
    icon: ChartNoAxesCombined,
  },
  {
    id: 'finance-consumption',
    label: localize('المحاسبة الاستهلاكية', 'Consumption Accounting'),
    icon: ChartNoAxesCombined,
  },
  { id: 'finance-ledger', label: localize('دفتر الأستاذ', 'Ledger'), icon: BookOpenCheck },
  {
    id: 'finance-settlement',
    label: localize('الكشوف والسداد الخارجي', 'Statements & external payments'),
    icon: WalletCards,
  },
  { id: 'finance-tariffs', label: localize('التسعيرات', 'Tariff versions'), icon: FileText },
  { id: 'finance-archives', label: localize('الأرشيف', 'Archive verification'), icon: FileLock2 },
]);
const financeSection = ref('finance-overview');
function jumpToFinanceSection(id: string) {
  financeSection.value = id;
  document.getElementById(id)?.scrollIntoView?.({ block: 'start', behavior: 'instant' });
}
const allocationTotal = computed(() => {
  if (!payable.value) return null;
  let total = 0n;
  for (const network of payable.value.network_allocations) {
    const amount = (networkAmounts.value[network.network_id] ?? '').trim();
    if (!amount) continue;
    const scaled = moneyScale4(amount);
    if (scaled === null) return null;
    total += scaled;
  }
  return total;
});
const allocationProgress = computed(() => {
  const total = allocationTotal.value;
  if (total === null || !payable.value) return null;
  const whole = total / 10000n;
  const fraction = (total % 10000n).toString().padStart(4, '0');
  return `${whole}.${fraction}`;
});
const allocationMatches = computed(
  () =>
    allocationTotal.value !== null &&
    allocationTotal.value === moneyScale4(paymentAmount.value.trim()),
);
const lastSynced = ref<Date | null>(null);
const dataLoaded = ref(false);

const archiveIdInput = ref('');
const archiveVerificationResult = ref<string | null>(null);

// Confirmation state for sensitive financial operations (zero direct edit of posted records)
const pendingAction = ref<
  | { type: 'reverse'; entryId: number; key: string }
  | { type: 'transition'; statementId: number; status: 'UNDER_REVIEW' | 'RECONCILED' | 'ARCHIVED' }
  | {
      type: 'payment';
      statementId: number;
      amount: string;
      reference: string;
      source: string;
      key: string;
      snapshotHash?: string;
      currency: string;
      networkAllocations: { network_id: number; amount: string }[];
    }
  | null
>(null);

function prepareReversal(entryId: number) {
  if (!busy.value) pendingAction.value = { type: 'reverse', entryId, key: crypto.randomUUID() };
}

const lifecycleOptions: SelectOption[] = [
  { value: 'UNDER_REVIEW', label: 'UNDER_REVIEW' },
  { value: 'RECONCILED', label: 'RECONCILED' },
  { value: 'ARCHIVED', label: 'ARCHIVED (SHA-256)' },
];

const accountColumns = computed<TableColumn[]>(() => [
  { key: 'code', label: localize('الرمز', 'Code'), numeric: true },
  { key: 'name', label: localize('الحساب', 'Account') },
  { key: 'account_type', label: localize('النوع', 'Type'), hideOnMobile: true },
  { key: 'currency_code', label: localize('العملة', 'Currency'), align: 'end' },
]);

const journalColumns = computed<TableColumn[]>(() => [
  { key: 'id', label: localize('القيد', 'Entry #'), numeric: true },
  { key: 'event_type', label: localize('الحدث', 'Event') },
  { key: 'reference_id', label: localize('المرجع', 'Ref'), numeric: true, hideOnMobile: true },
  { key: 'action', label: localize('الإجراء', 'Action'), align: 'end' },
]);

const tariffColumns = computed<TableColumn[]>(() => [
  { key: 'version_number', label: localize('الإصدار', 'Version'), numeric: true },
  { key: 'rate_per_gb', label: localize('السعر لكل GB', 'Rate / GB'), numeric: true },
  { key: 'network_id', label: localize('رقم الشبكة', 'Network ID'), numeric: true },
  {
    key: 'partner_id',
    label: localize('رقم الشريك', 'Partner ID'),
    numeric: true,
    hideOnMobile: true,
  },
  {
    key: 'package_id',
    label: localize('رقم الباقة', 'Package ID'),
    numeric: true,
    hideOnMobile: true,
  },
  { key: 'approval_status', label: localize('حالة الاعتماد', 'Approval status'), align: 'end' },
]);

async function reloadTariffs() {
  const token = props.authToken;
  if (!token || !props.canAccessFinance) return;
  try {
    const rows = await fetchFinanceTariffs(token);
    if (token === props.authToken) tariffs.value = rows;
  } catch {
    if (token === props.authToken)
      error.value = localize(
        'تم نشر التعرفة، لكن تعذر تحديث القائمة. استخدم زر التحديث.',
        'Tariff published, but the list could not be refreshed. Use Refresh.',
      );
  }
}

async function loadFinanceData(token: string) {
  const [accts, tb, jEntries, tfs] = await Promise.all([
    fetchFinanceAccounts(token),
    fetchFinanceTrialBalance(token),
    fetchFinanceJournalEntries(token),
    fetchFinanceTariffs(token),
  ]);
  accounts.value = accts;
  trialBalance.value = tb;
  entries.value = jEntries;
  tariffs.value = tfs;
  dataLoaded.value = true;
  lastSynced.value = new Date();
}

function clearFinanceData() {
  accounts.value = [];
  trialBalance.value = null;
  entries.value = [];
  tariffs.value = [];
  dataLoaded.value = false;
  lastSynced.value = null;
}

async function refreshFinanceData() {
  if (busy.value) return;
  if (!props.authToken || !props.canAccessFinance) {
    error.value = localize('تتطلب هذه العملية صلاحية مالية.', 'Finance authorization required.');
    return;
  }
  busy.value = true;
  error.value = null;
  refreshWarning.value = null;
  try {
    await loadFinanceData(props.authToken);
  } catch {
    clearFinanceData();
    error.value = localize(
      'تعذر تحميل الدفتر المالي المركزي. تحقق من الصلاحيات.',
      'Unable to load central finance ledger. Verify Finance Admin permissions.',
    );
  } finally {
    busy.value = false;
  }
}

async function inspectPayable() {
  if (busy.value || !props.authToken || !props.canAccessFinance || !selectedStatementId.value)
    return;
  const id = selectedStatementId.value;
  busy.value = true;
  payable.value = null;
  networkAmounts.value = {};
  error.value = null;
  try {
    const result = await fetchStatementPayable(props.authToken, id);
    if (selectedStatementId.value === id) payable.value = result;
  } catch {
    error.value = localize(
      'تعذر التحقق من المستحق. حاول تحديث بيانات الكشف.',
      'Unable to verify the payable balance. Refresh the statement.',
    );
  } finally {
    busy.value = false;
  }
}

function preparePayment() {
  if (busy.value || !paymentAllowed.value || !payable.value) return;
  pendingAction.value = {
    type: 'payment',
    statementId: payable.value.statement_id,
    amount: paymentAmount.value.trim(),
    reference: paymentReference.value.trim(),
    currency: payable.value.currency_code,
    source: paymentSource.value,
    key: crypto.randomUUID(),
    snapshotHash: payable.value.reconciled_snapshot_hash ?? undefined,
    networkAllocations: payable.value.network_allocations
      .filter((n) => (networkAmounts.value[n.network_id] ?? '').trim() !== '')
      .map((n) => ({
        network_id: n.network_id,
        amount: networkAmounts.value[n.network_id].trim(),
      })),
  };
}

async function executeConfirmedAction() {
  if (busy.value || !props.authToken || !props.canAccessFinance || !pendingAction.value) return;
  const action = pendingAction.value;
  if (action.type === 'payment' && !props.canExecuteSettlementPayments) {
    pendingAction.value = null;
    return;
  }
  const token = props.authToken;
  busy.value = true;
  error.value = null;
  feedback.value = null;
  refreshWarning.value = null;
  let committed = false;
  try {
    if (action.type === 'reverse') {
      await reverseFinanceJournalEntry(
        token,
        action.entryId,
        'FINANCE_AUTHORIZED_REVERSAL',
        action.key,
      );
      feedback.value = localize(
        `تم ترحيل قيد العكس للقيد رقم ${action.entryId}.`,
        `Reversal journal entry posted for Entry #${action.entryId}.`,
      );
    } else if (action.type === 'transition') {
      const res = await transitionStatementLifecycle(token, action.statementId, action.status);
      feedback.value = localize(
        `تم تحديث حالة الكشف رقم ${action.statementId} إلى ${res.lifecycle_status}.`,
        `Statement #${action.statementId} transitioned to ${res.lifecycle_status}.`,
      );
      payable.value = null;
    } else {
      const res = await recordStatementPayment(token, action.statementId, {
        amount: action.amount,
        payment_reference: action.reference,
        payment_source: action.source,
        idempotency_key: action.key,
        network_allocations: action.networkAllocations,
        ...(action.snapshotHash ? { expected_snapshot_hash: action.snapshotHash } : {}),
      });
      if (selectedStatementId.value === action.statementId) payable.value = res.payable;
      feedback.value = localize(
        `تم تسجيل الدفع للكشف رقم ${action.statementId} (${res.payable.derived_payment_status}).`,
        `Payment recorded for Statement #${action.statementId} (${res.payable.derived_payment_status}).`,
      );
      paymentAmount.value = '';
      paymentReference.value = '';
      networkAmounts.value = {};
      externalPaymentConfirmed.value = false;
      emit('payment-recorded');
    }
    committed = true;
    pendingAction.value = null;
    try {
      await loadFinanceData(token);
    } catch {
      clearFinanceData();
      refreshWarning.value = localize(
        'تم تسجيل العملية، لكن تعذر تحديث بيانات الدفتر. أعد المزامنة فقط، ولا تعِد تسجيل العملية.',
        'Operation recorded, but ledger refresh failed. Sync only; do not submit the operation again.',
      );
    }
  } catch {
    // Preserve the same idempotency key for uncertain payment/reversal outcomes.
    error.value = localize(
      'تعذر تأكيد العملية. تحقق من السجل قبل المحاولة مجدداً؛ لا تُنشئ عملية مكررة.',
      'Financial operation could not be confirmed. Check the ledger before retrying; never create a duplicate operation.',
    );
    if (action.type === 'transition') pendingAction.value = null;
  } finally {
    if (committed) pendingAction.value = null;
    busy.value = false;
  }
}

async function verifyArchiveChecksum() {
  if (
    busy.value ||
    !props.authToken ||
    !props.canAccessFinance ||
    !/^\d+$/.test(archiveIdInput.value.trim())
  ) {
    return;
  }
  busy.value = true;
  error.value = null;
  archiveVerificationResult.value = null;
  try {
    const res = await verifyFinanceArchive(
      props.authToken,
      Number.parseInt(archiveIdInput.value, 10),
    );
    archiveVerificationResult.value = res.verified
      ? `SHA-256 VERIFIED (${res.stored_sha256.slice(0, 16)}…)`
      : 'CHECKSUM MISMATCH';
  } catch {
    error.value = localize('تعذر التحقق من سلامة الأرشيف.', 'Unable to verify archive integrity.');
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <BaseCard
    data-testid="central-finance-card"
    data-stitch-screen="UI-060"
    :dir="locale === 'ar' ? 'rtl' : 'ltr'"
    :title="localize('الإدارة المالية المركزية', 'Wi-Fi Roam Finance')"
    :subtitle="
      localize(
        'دفتر الأستاذ والتسعيرات والتسويات وتسجيل السداد الخارجي والتحقق من الأرشيف.',
        'Chart of accounts, immutable double-entry journals, tariffs, manual 4-state reconciliation, payments, and SHA-256 archive verification.',
      )
    "
    class="finance-shell"
  >
    <UiAlert
      v-if="!canAccessFinance"
      tone="warning"
      :message="
        localize(
          'الوصول المالي مرفوض: يتطلب دور مسؤول مالية أو مدير عام.',
          'Finance access denied: Finance Admin or Super Admin role is required.',
        )
      "
    />

    <template v-else>
      <ConsumptionAccountingDashboard
        v-if="authToken && financeSection === 'finance-consumption'"
        :auth-token="authToken"
        :locale="locale"
        class="mb-5"
      />
      <nav class="finance-tabs" :aria-label="localize('أقسام الإدارة المالية', 'Finance sections')">
        <button
          v-for="item in financeNavigation"
          :key="item.id"
          type="button"
          :aria-current="financeSection === item.id ? 'location' : undefined"
          :class="{ 'finance-tab-active': financeSection === item.id }"
          class="finance-tab"
          @click="jumpToFinanceSection(item.id)"
        >
          <component :is="item.icon" class="h-4 w-4 shrink-0" aria-hidden="true" />
          <span>{{ item.label }}</span>
        </button>
      </nav>
      <div
        id="finance-overview"
        class="finance-anchor mb-4 flex flex-wrap items-center justify-between gap-2"
      >
        <UiAlert
          tone="info"
          :message="
            localize(
              'قاعدة الدفتر غير القابل للتعديل: لا يجوز تعديل القيود المرحلة مباشرة. يلزم قيد عكس أو تسوية معتمدة.',
              'Immutable ledger rule: posted journal entries can NEVER be edited directly; corrections require an authorized reversal or adjustment entry.',
            )
          "
          class="flex-1"
        />
        <UiButton
          v-if="authToken"
          data-testid="finance-refresh-btn"
          variant="secondary"
          size="sm"
          :loading="busy"
          @click="refreshFinanceData"
        >
          <RefreshCw class="h-4 w-4" aria-hidden="true" />
          {{ localize('مزامنة البيانات المالية', 'Sync Finance') }}
        </UiButton>
      </div>

      <p v-if="lastSynced" class="mb-3 text-xs text-slate-600" role="status">
        {{ localize('آخر مزامنة ناجحة', 'Last successful sync') }}:
        <bdi>{{ formatDateTime(lastSynced, locale) }} Asia/Aden</bdi>
      </p>
      <UiAlert
        v-else-if="!busy && !error"
        tone="neutral"
        :message="
          localize(
            'زامن الدفتر لعرض الأرقام المؤكدة. لا تعرض قيم صفرية افتراضية.',
            'Sync the ledger to display verified figures; no placeholder zero balances are shown.',
          )
        "
        class="mb-3"
      />
      <UiAlert v-if="feedback" tone="success" :message="feedback" class="mb-4" />
      <UiAlert v-if="error" tone="danger" :message="error" class="mb-4" />
      <UiAlert v-if="refreshWarning" tone="warning" :message="refreshWarning" class="mb-4" />

      <div
        v-if="trialBalance"
        data-testid="finance-trial-balance"
        class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3"
      >
        <MetricTile
          :label="localize('إجمالي المدين', 'Total Debits')"
          :value="formatMoney(trialBalance.total_debits, trialBalance.currency_code)"
        />
        <MetricTile
          :label="localize('إجمالي الدائن', 'Total Credits')"
          :value="formatMoney(trialBalance.total_credits, trialBalance.currency_code)"
        />
        <MetricTile
          :label="localize('ميزان المراجعة', 'Trial Balance')"
          :value="
            trialBalance.is_balanced
              ? localize('متوازن', 'BALANCED')
              : localize('غير متوازن', 'UNBALANCED')
          "
        />
      </div>

      <div
        id="finance-ledger"
        class="finance-anchor grid min-w-0 grid-cols-1 gap-4 xl:grid-cols-2"
        data-stitch-screen="ledger"
      >
        <section class="finance-panel min-w-0 space-y-3">
          <h3 class="finance-heading">{{ localize('دليل الحسابات', 'Chart of Accounts') }}</h3>
          <UiTable
            :columns="accountColumns"
            :rows="accounts as unknown as Record<string, unknown>[]"
            row-key="id"
            :loading="busy"
            :empty-title="
              dataLoaded
                ? localize('لا توجد حسابات.', 'No ledger accounts.')
                : localize('لم يتم تحميل الحسابات.', 'No ledger accounts loaded.')
            "
          />
        </section>

        <section class="finance-panel min-w-0 space-y-3">
          <h3 class="finance-heading">
            {{
              localize(
                'قيود الدفتر غير القابلة للتعديل (العكس فقط)',
                'Immutable Journal Entries (Reversal Only)',
              )
            }}
          </h3>
          <UiTable
            data-testid="finance-journal-table"
            :columns="journalColumns"
            :rows="entries as unknown as Record<string, unknown>[]"
            row-key="id"
            :loading="busy"
            :empty-title="localize('لا توجد قيود مرحلة معروضة.', 'No journal entries loaded.')"
          >
            <template #cell-action="{ row }">
              <UiButton
                :data-testid="`reverse-entry-${row.id}`"
                variant="danger"
                size="sm"
                :disabled="busy"
                @click="prepareReversal(Number(row.id))"
              >
                {{ localize('عكس القيد', 'Reverse') }}
              </UiButton>
            </template>
          </UiTable>
        </section>
      </div>

      <div class="mt-5 grid min-w-0 grid-cols-1 gap-4 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <section
          id="finance-settlement"
          class="finance-anchor finance-panel min-w-0"
          data-stitch-screen="UI-073"
        >
          <h3 class="finance-heading mb-1">
            {{
              localize(
                'التسوية وتسجيل السداد الخارجي',
                'Statement Reconciliation & Payment Recording',
              )
            }}
          </h3>
          <p class="mb-3 text-xs text-slate-600">
            {{
              localize(
                'تحقق من الكشف والمبالغ المخصصة قبل تأكيد التسجيل. لا تنفذ المنصة تحويلات مالية.',
                'Verify the statement and allocated amounts before confirmation. The platform does not transfer funds.',
              )
            }}
          </p>
          <UiForm
            data-testid="finance-statement-form"
            @submit="
              pendingAction = {
                type: 'transition',
                statementId: selectedStatementId ?? 0,
                status: targetLifecycle,
              }
            "
          >
            <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
              <UiInput
                id="finance-stmt-id"
                v-model="statementIdInput"
                type="number"
                dir="ltr"
                :label="localize('رقم الكشف', 'Statement ID')"
                required
              />
              <UiSelect
                id="finance-stmt-status"
                :model-value="targetLifecycle"
                :label="localize('حالة دورة الحياة المستهدفة', 'Target Lifecycle')"
                :options="lifecycleOptions"
                @update:model-value="
                  targetLifecycle = $event as 'UNDER_REVIEW' | 'RECONCILED' | 'ARCHIVED'
                "
              />
            </div>
            <UiButton
              type="submit"
              variant="primary"
              size="sm"
              :loading="busy"
              :disabled="!selectedStatementId"
            >
              {{ localize('تحديث حالة الكشف', 'Transition Statement') }}
            </UiButton>
          </UiForm>

          <div class="mt-4 border-t border-slate-100 pt-4">
            <UiButton
              data-testid="finance-payable-preview"
              variant="secondary"
              size="sm"
              :loading="busy"
              :disabled="!selectedStatementId"
              @click="inspectPayable"
            >
              {{
                localize(
                  'تحقق من المستحق قبل تسجيل الدفع',
                  'Check payable balance before recording payout',
                )
              }}
            </UiButton>
            <div
              v-if="payable"
              data-testid="finance-payable-summary"
              class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2"
            >
              <MetricTile
                :label="localize('الصافي المستحق', 'Net payable')"
                :value="formatMoney(payable.net_payable_amount, payable.currency_code)"
              />
              <MetricTile
                :label="localize('المبلغ المسدد', 'Recorded paid')"
                :value="formatMoney(payable.allocated_paid_amount, payable.currency_code)"
              />
              <MetricTile
                :label="localize('المبلغ المتبقي', 'Remaining payable')"
                :value="formatMoney(payable.remaining_payable_balance, payable.currency_code)"
              />
              <MetricTile
                :label="localize('المبالغ المعلقة', 'Held amount')"
                :value="formatMoney(payable.total_held_amount, payable.currency_code)"
              />
              <UiAlert
                v-if="payable.statement_is_stale"
                tone="warning"
                class="sm:col-span-2"
                :message="
                  localize(
                    'الكشف قديم ويجب التحقق منه أولاً.',
                    'Statement is stale; reconcile first.',
                  )
                "
              />
            </div>
            <UiAlert
              v-if="payable?.network_allocation_review_required"
              tone="warning"
              :message="
                localize(
                  'بيانات توزيع الدفع غير مكتملة. الأرصدة غير المؤكدة تحتاج المراجعة، ولا يجوز تخمينها.',
                  'Payment allocation requires review. Do not infer or guess unknown network balances.',
                )
              "
            />
            <p v-if="payable" class="text-xs">
              {{
                localize('مدفوعات قديمة غير موزعة', 'Legacy payments without network allocation')
              }}:
              {{ formatMoney(payable.unallocated_legacy_paid_amount, payable.currency_code) }}
            </p>
            <div v-if="payable && !canExecuteSettlementPayments" class="space-y-2">
              <h4 class="text-sm font-semibold">
                {{ localize('توزيع المستحقات حسب الشبكة', 'Payable by network') }}
              </h4>
              <div
                v-for="network in payable.network_allocations"
                :key="network.network_id"
                class="rounded-lg border p-3"
              >
                <p class="font-semibold">
                  {{ network.network_name }} (<bdi>{{ network.network_code }}</bdi
                  >)
                </p>
                <p>
                  {{ localize('المسدد الموثق', 'Allocated paid') }}:
                  {{ formatMoney(network.allocated_paid_amount, network.currency_code) }}
                </p>
                <p>
                  {{ localize('المتبقي', 'Remaining') }}:
                  {{
                    network.remaining_payable_balance === null
                      ? localize('تحتاج مراجعة', 'Review required')
                      : formatMoney(network.remaining_payable_balance, network.currency_code)
                  }}
                </p>
              </div>
            </div>
            <UiForm
              v-if="canExecuteSettlementPayments"
              data-testid="finance-payment-form"
              class="mt-3"
              @submit="preparePayment"
            >
              <div
                v-if="payable"
                data-testid="finance-network-allocations"
                class="space-y-2"
                data-stitch-screen="payment-preview"
              >
                <h4 class="text-sm font-semibold">
                  {{
                    localize(
                      'توزيع الدفع الفعلي على الشبكات',
                      'Allocate actual payment to networks',
                    )
                  }}
                </h4>
                <p class="text-xs">
                  {{
                    localize(
                      'حدد مبلغ كل شبكة صراحة. يجب أن يساوي مجموع التوزيع مبلغ الدفع.',
                      'Specify each network amount explicitly. The allocations must exactly equal the payment amount.',
                    )
                  }}
                </p>
                <div
                  v-for="network in payable.network_allocations"
                  :key="network.network_id"
                  class="grid gap-2 rounded-lg border border-slate-200 bg-slate-50 p-3 sm:grid-cols-2"
                >
                  <div>
                    <p class="font-semibold text-slate-900">
                      {{ network.network_name }} (<bdi>{{ network.network_code }}</bdi
                      >)
                    </p>
                    <p class="text-xs">
                      {{ localize('المسدد الموثق', 'Allocated paid') }}:
                      {{ formatMoney(network.allocated_paid_amount, network.currency_code) }}
                    </p>
                    <p class="text-xs">
                      {{ localize('المتبقي', 'Remaining') }}:
                      {{
                        network.remaining_payable_balance === null
                          ? localize('تحتاج مراجعة', 'Review required')
                          : formatMoney(network.remaining_payable_balance, network.currency_code)
                      }}
                    </p>
                  </div>
                  <UiInput
                    :id="`finance-network-allocation-${network.network_id}`"
                    :model-value="networkAmounts[network.network_id] ?? ''"
                    :disabled="
                      busy ||
                      network.allocation_status !== 'EXACT' ||
                      payable.network_allocation_review_required
                    "
                    dir="ltr"
                    :label="localize('المبلغ المخصص', 'Allocation amount')"
                    @update:model-value="networkAmounts[network.network_id] = $event"
                  />
                </div>
              </div>
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <UiInput
                  id="finance-pay-amount"
                  v-model="paymentAmount"
                  dir="ltr"
                  :label="
                    localize('مبلغ الدفع', 'Payment Amount') +
                    (payable ? ' (' + payable.currency_code + ')' : '')
                  "
                  required
                />
                <UiInput
                  id="finance-pay-ref"
                  v-model="paymentReference"
                  dir="ltr"
                  :label="localize('مرجع الدفع الخارجي', 'External payment reference')"
                  required
                />
                <UiSelect
                  id="finance-payment-source"
                  v-model="paymentSource"
                  :options="paymentSources"
                  :label="localize('مصدر الدفع', 'Payment source')"
                />
                <label class="flex items-center gap-2 text-sm">
                  <input
                    v-model="externalPaymentConfirmed"
                    type="checkbox"
                    data-testid="finance-payment-attestation"
                  />
                  {{
                    localize(
                      'أؤكد أن الدفع تم خارج المنصة.',
                      'I confirm payment occurred outside the platform.',
                    )
                  }}
                </label>
              </div>
              <div
                v-if="payable && allocationProgress !== null"
                data-testid="finance-allocation-preview"
                class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-sm"
              >
                <div>
                  <div class="text-xs text-slate-600">
                    {{
                      localize(
                        'إجمالي المبلغ المخصص (دقة التحقق: 4 منازل)',
                        'Allocated total (verification precision: 4 places)',
                      )
                    }}
                  </div>
                  <bdi class="font-semibold text-slate-900"
                    >{{ allocationProgress }} {{ payable.currency_code }}</bdi
                  >
                </div>
                <StatusBadge
                  :tone="allocationMatches && paymentAllowed ? 'success' : 'warning'"
                  :label="
                    allocationMatches
                      ? localize('المجموع مطابق', 'Total matches')
                      : localize('تحقق من التوزيع', 'Check allocations')
                  "
                />
              </div>
              <UiButton
                type="submit"
                variant="primary"
                size="sm"
                :loading="busy"
                :disabled="!paymentAllowed"
              >
                {{ localize('تسجيل الدفع الفعلي', 'Record Payout') }}
              </UiButton>
            </UiForm>
          </div>
          <SettlementOperationsPanel
            v-if="authToken && canAccessFinance"
            :auth-token="authToken"
            :locale="locale"
            :can-execute-settlement-payments="canExecuteSettlementPayments"
            @statement-selected="statementIdInput = String($event)"
            @changed="inspectPayable"
          />
        </section>

        <div class="min-w-0 space-y-4">
          <section
            id="finance-tariffs"
            class="finance-anchor finance-panel min-w-0 space-y-3"
            data-stitch-screen="UI-061"
          >
            <h3 class="finance-heading">{{ localize('إصدارات التسعيرة', 'Tariff Versions') }}</h3>
            <UiTable
              :columns="tariffColumns"
              :rows="tariffs as unknown as Record<string, unknown>[]"
              row-key="id"
              :loading="busy"
              :empty-title="localize('لا توجد إصدارات تسعيرة معروضة.', 'No tariffs loaded.')"
            >
              <template #cell-approval_status="{ row }">
                <StatusBadge
                  :tone="row.approval_status === 'APPROVED' ? 'success' : 'neutral'"
                  :label="String(row.approval_status)"
                />
              </template>
            </UiTable>
            <TariffPublication
              v-if="authToken && canAccessFinance"
              :auth-token="authToken"
              :locale="locale"
              @published="reloadTariffs"
            />
            <PlatformCommissionRules
              v-if="authToken && canAccessFinance"
              :auth-token="authToken"
              :locale="locale"
            />
          </section>

          <section id="finance-archives" class="finance-anchor finance-panel min-w-0">
            <h3 class="finance-heading mb-2">
              {{ localize('التحقق من الأرشيف SHA-256', 'Verify Archive SHA-256') }}
            </h3>
            <div class="flex flex-wrap items-end gap-2">
              <UiInput
                id="finance-archive-id"
                v-model="archiveIdInput"
                type="number"
                dir="ltr"
                :label="localize('رقم الأرشيف', 'Archive ID')"
                class="flex-1"
              />
              <UiButton
                data-testid="verify-archive-btn"
                variant="secondary"
                size="sm"
                :loading="busy"
                @click="verifyArchiveChecksum"
              >
                {{ localize('تحقق من SHA-256', 'Verify SHA-256') }}
              </UiButton>
            </div>
            <p
              v-if="archiveVerificationResult"
              data-testid="archive-verify-result"
              class="wr-num mt-2 font-mono text-xs font-semibold text-emerald-700"
            >
              {{ archiveVerificationResult }}
            </p>
          </section>
        </div>
      </div>

      <UiConfirmDialog
        :open="pendingAction !== null"
        :title="localize('تأكيد العملية المالية المعتمدة', 'Confirm Authorized Financial Action')"
        :message="
          pendingAction?.type === 'payment'
            ? localize('تسجيل دفع خارجي: ', 'Record external payout: ') +
              pendingAction.amount +
              ' ' +
              pendingAction.currency +
              ' / #' +
              pendingAction.statementId +
              ' / ' +
              pendingAction.reference +
              ' | ' +
              pendingAction.networkAllocations
                .map((n) => '#' + n.network_id + ': ' + n.amount)
                .join(', ')
            : localize(
                'هذه العملية المالية دائمة وستسجل في سجل التدقيق غير القابل للتعديل.',
                'This financial operation is permanent and will be recorded in the immutable audit trail.',
              )
        "
        :loading="busy"
        :error="error"
        :confirm-label="localize('تأكيد', 'Confirm')"
        :cancel-label="localize('إلغاء', 'Cancel')"
        tone="danger"
        @cancel="pendingAction = null"
        @confirm="executeConfirmedAction"
      />
    </template>
  </BaseCard>
</template>

<style scoped>
.finance-anchor {
  scroll-margin-block-start: 5rem;
}
.finance-tabs {
  display: flex;
  gap: 0.5rem;
  flex-wrap: wrap;
  margin-block-end: 1.25rem;
  padding-block-end: 1rem;
  border-bottom: 1px solid var(--wr-border);
}
.finance-tab {
  min-height: 44px;
  display: flex;
  align-items: center;
  padding: 0.625rem 0.875rem;
  gap: 0.5rem;
  border: 1px solid var(--wr-border);
  border-radius: 0.5rem;
  font-size: 0.875rem;
  font-weight: 500;
  color: var(--wr-text-muted);
  background: var(--wr-surface);
  text-align: start;
}
.finance-tab:hover,
.finance-tab-active {
  background: var(--wr-brand-primary-soft);
  color: var(--wr-brand-primary);
  border-color: var(--wr-accent-border);
}
.finance-tab:focus-visible {
  outline: 2px solid var(--wr-brand-primary);
  outline-offset: 2px;
}
.finance-panel {
  background: var(--wr-surface);
  border: 1px solid var(--wr-border);
  border-radius: 12px;
  padding: clamp(0.75rem, 2vw, 1.25rem);
}
.finance-heading {
  color: var(--wr-brand-ink);
  font-weight: 600;
  font-size: 1rem;
  line-height: 1.5;
}
</style>

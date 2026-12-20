<script setup lang="ts">
import { ref } from 'vue';
import {
  fetchFinanceAccounts,
  fetchFinanceJournalEntries,
  fetchFinanceTariffs,
  fetchFinanceTrialBalance,
  recordStatementPayment,
  reverseFinanceJournalEntry,
  transitionStatementLifecycle,
  verifyFinanceArchive,
  type FinanceAccountItem,
  type FinanceJournalEntryItem,
  type FinanceTariffItem,
  type FinanceTrialBalance,
} from '../../api/client';
import BaseCard from '../BaseCard.vue';
import MetricTile from '../MetricTile.vue';
import StatusBadge from '../StatusBadge.vue';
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
} from '../ui';
import { formatMoney } from '../../utils/formatters';

const props = withDefaults(
  defineProps<{
    authToken?: string;
    canAccessFinance?: boolean;
  }>(),
  {
    authToken: undefined,
    canAccessFinance: true,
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
const archiveIdInput = ref('');
const archiveVerificationResult = ref<string | null>(null);

// Confirmation state for sensitive financial operations (zero direct edit of posted records)
const pendingAction = ref<
  | { type: 'reverse'; entryId: number }
  | { type: 'transition'; statementId: number; status: 'UNDER_REVIEW' | 'RECONCILED' | 'ARCHIVED' }
  | { type: 'payment'; statementId: number; amount: string; reference: string }
  | null
>(null);

const lifecycleOptions: SelectOption[] = [
  { value: 'UNDER_REVIEW', label: 'UNDER_REVIEW' },
  { value: 'RECONCILED', label: 'RECONCILED' },
  { value: 'ARCHIVED', label: 'ARCHIVED (SHA-256)' },
];

const accountColumns: TableColumn[] = [
  { key: 'code', label: 'Code', numeric: true },
  { key: 'name', label: 'Account' },
  { key: 'account_type', label: 'Type', hideOnMobile: true },
  { key: 'currency_code', label: 'Currency', align: 'end' },
];

const journalColumns: TableColumn[] = [
  { key: 'id', label: 'Entry #', numeric: true },
  { key: 'event_type', label: 'Event' },
  { key: 'reference_id', label: 'Ref', numeric: true, hideOnMobile: true },
  { key: 'action', label: '', align: 'end' },
];

const tariffColumns: TableColumn[] = [
  { key: 'code', label: 'Tariff', numeric: true },
  { key: 'rate_per_gb', label: 'Rate / GB', numeric: true },
  { key: 'status', label: 'Status', align: 'end' },
];

async function refreshFinanceData() {
  if (!props.authToken || !props.canAccessFinance) {
    error.value = 'Finance authorization required.';
    return;
  }
  busy.value = true;
  error.value = null;
  feedback.value = null;
  try {
    const [accts, tb, jEntries, tfs] = await Promise.all([
      fetchFinanceAccounts(props.authToken),
      fetchFinanceTrialBalance(props.authToken),
      fetchFinanceJournalEntries(props.authToken),
      fetchFinanceTariffs(props.authToken),
    ]);
    accounts.value = accts;
    trialBalance.value = tb;
    entries.value = jEntries;
    tariffs.value = tfs;
  } catch {
    error.value = 'Unable to load central finance ledger. Verify Finance Admin permissions.';
  } finally {
    busy.value = false;
  }
}

async function executeConfirmedAction() {
  if (!props.authToken || !pendingAction.value) {
    return;
  }
  const action = pendingAction.value;
  busy.value = true;
  error.value = null;
  feedback.value = null;
  try {
    if (action.type === 'reverse') {
      await reverseFinanceJournalEntry(
        props.authToken,
        action.entryId,
        'FINANCE_AUTHORIZED_REVERSAL',
      );
      feedback.value = `Reversal journal entry posted for Entry #${action.entryId}.`;
    } else if (action.type === 'transition') {
      const res = await transitionStatementLifecycle(
        props.authToken,
        action.statementId,
        action.status,
        'FINANCE_LIFECYCLE_TRANSITION',
      );
      feedback.value = `Statement #${action.statementId} transitioned to ${res.lifecycle_status}.`;
    } else if (action.type === 'payment') {
      const res = await recordStatementPayment(props.authToken, action.statementId, {
        amount: action.amount,
        currency_code: 'YER',
        payment_reference: action.reference,
        payment_method: 'BANK_TRANSFER',
      });
      feedback.value = `Payment recorded for Statement #${action.statementId} (${res.payment_status}).`;
      paymentAmount.value = '';
      paymentReference.value = '';
    }
  } catch {
    error.value =
      'Financial operation denied or failed. Posted ledger entries cannot be edited directly.';
  } finally {
    pendingAction.value = null;
    busy.value = false;
  }
}

async function verifyArchiveChecksum() {
  if (!props.authToken || !archiveIdInput.value.trim()) {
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
      ? `SHA-256 VERIFIED (${res.checksum_sha256.slice(0, 16)}…)`
      : 'CHECKSUM MISMATCH';
  } catch {
    error.value = 'Unable to verify archive integrity.';
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <BaseCard
    data-testid="central-finance-card"
    title="Wi-Fi Roam Finance | الإدارة المالية المركزية"
    subtitle="Chart of accounts, immutable double-entry journals, tariffs, manual 4-state reconciliation, payments, and SHA-256 archive verification."
  >
    <UiAlert
      v-if="!canAccessFinance"
      tone="warning"
      message="Finance access denied: Finance Admin or Super Admin role is required."
    />

    <template v-else>
      <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <UiAlert
          tone="info"
          message="Immutable ledger rule: posted journal entries can NEVER be edited directly; corrections require an authorized reversal or adjustment entry."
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
          Sync Finance
        </UiButton>
      </div>

      <UiAlert v-if="feedback" tone="success" :message="feedback" class="mb-4" />
      <UiAlert v-if="error" tone="danger" :message="error" class="mb-4" />

      <div
        v-if="trialBalance"
        data-testid="finance-trial-balance"
        class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3"
      >
        <MetricTile
          label="Total Debits"
          :value="formatMoney(trialBalance.total_debits, trialBalance.currency_code)"
        />
        <MetricTile
          label="Total Credits"
          :value="formatMoney(trialBalance.total_credits, trialBalance.currency_code)"
        />
        <MetricTile
          label="Trial Balance"
          :value="trialBalance.is_balanced ? 'BALANCED' : 'UNBALANCED'"
        />
      </div>

      <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="space-y-2">
          <h3 class="text-sm font-semibold text-slate-900">Chart of Accounts</h3>
          <UiTable
            :columns="accountColumns"
            :rows="accounts as unknown as Record<string, unknown>[]"
            row-key="id"
            :loading="busy"
            empty-title="No ledger accounts loaded."
          />
        </div>

        <div class="space-y-2">
          <h3 class="text-sm font-semibold text-slate-900">
            Immutable Journal Entries (Reversal Only)
          </h3>
          <UiTable
            data-testid="finance-journal-table"
            :columns="journalColumns"
            :rows="entries as unknown as Record<string, unknown>[]"
            row-key="id"
            :loading="busy"
            empty-title="No journal entries loaded."
          >
            <template #cell-action="{ row }">
              <UiButton
                :data-testid="`reverse-entry-${row.id}`"
                variant="danger"
                size="sm"
                @click="pendingAction = { type: 'reverse', entryId: Number(row.id) }"
              >
                Reverse
              </UiButton>
            </template>
          </UiTable>
        </div>
      </div>

      <div class="mt-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="rounded-xl border border-slate-200 p-4">
          <h3 class="mb-3 text-sm font-semibold text-slate-900">
            Statement Reconciliation & Payment Recording
          </h3>
          <UiForm
            data-testid="finance-statement-form"
            @submit="
              pendingAction = {
                type: 'transition',
                statementId: Number.parseInt(statementIdInput, 10),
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
                label="Statement ID"
                required
              />
              <UiSelect
                id="finance-stmt-status"
                :model-value="targetLifecycle"
                label="Target Lifecycle"
                :options="lifecycleOptions"
                @update:model-value="
                  targetLifecycle = $event as 'UNDER_REVIEW' | 'RECONCILED' | 'ARCHIVED'
                "
              />
            </div>
            <UiButton type="submit" variant="primary" size="sm" :loading="busy">
              Transition Statement
            </UiButton>
          </UiForm>

          <div class="mt-4 border-t border-slate-100 pt-4">
            <UiForm
              data-testid="finance-payment-form"
              @submit="
                pendingAction = {
                  type: 'payment',
                  statementId: Number.parseInt(statementIdInput, 10),
                  amount: paymentAmount,
                  reference: paymentReference,
                }
              "
            >
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <UiInput
                  id="finance-pay-amount"
                  v-model="paymentAmount"
                  dir="ltr"
                  label="Payment Amount (YER)"
                  required
                />
                <UiInput
                  id="finance-pay-ref"
                  v-model="paymentReference"
                  dir="ltr"
                  label="Bank / Transfer Reference"
                  required
                />
              </div>
              <UiButton type="submit" variant="secondary" size="sm" :loading="busy">
                Record Payout
              </UiButton>
            </UiForm>
          </div>
        </div>

        <div class="space-y-4">
          <div class="space-y-2">
            <h3 class="text-sm font-semibold text-slate-900">Active Tariffs</h3>
            <UiTable
              :columns="tariffColumns"
              :rows="tariffs as unknown as Record<string, unknown>[]"
              row-key="id"
              :loading="busy"
              empty-title="No tariffs loaded."
            >
              <template #cell-status="{ row }">
                <StatusBadge
                  :tone="row.status === 'ACTIVE' ? 'success' : 'neutral'"
                  :label="String(row.status)"
                />
              </template>
            </UiTable>
          </div>

          <div class="rounded-xl border border-slate-200 p-4">
            <h3 class="mb-2 text-sm font-semibold text-slate-900">Verify Archive SHA-256</h3>
            <div class="flex flex-wrap items-end gap-2">
              <UiInput
                id="finance-archive-id"
                v-model="archiveIdInput"
                type="number"
                dir="ltr"
                label="Archive ID"
                class="flex-1"
              />
              <UiButton
                data-testid="verify-archive-btn"
                variant="secondary"
                size="sm"
                :loading="busy"
                @click="verifyArchiveChecksum"
              >
                Verify SHA-256
              </UiButton>
            </div>
            <p
              v-if="archiveVerificationResult"
              data-testid="archive-verify-result"
              class="wr-num mt-2 font-mono text-xs font-semibold text-emerald-700"
            >
              {{ archiveVerificationResult }}
            </p>
          </div>
        </div>
      </div>

      <UiConfirmDialog
        :open="pendingAction !== null"
        title="Confirm Authorized Financial Action"
        message="This financial operation is permanent and will be recorded in the immutable audit trail."
        confirm-label="Confirm"
        cancel-label="Cancel"
        tone="danger"
        @cancel="pendingAction = null"
        @confirm="executeConfirmedAction"
      />
    </template>
  </BaseCard>
</template>

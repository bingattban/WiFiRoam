<script setup lang="ts">
import { ref } from 'vue';
import {
  disconnectAdminSession,
  fetchAdminAccountingDiagnostics,
  fetchAdminRouterDiagnostics,
  fetchAdminSessions,
  fetchAdminVouchers,
  reconcileAdminSession,
  type AccountingDiagnosticsResponse,
  type AdminVoucherItem,
  type RoamingSessionItem,
  type RouterDiagnosticsResponse,
} from '../../api/client';
import BaseCard from '../BaseCard.vue';
import MetricTile from '../MetricTile.vue';
import StatusBadge from '../StatusBadge.vue';
import { UiAlert, UiButton, UiConfirmDialog, UiInput, UiTable, type TableColumn } from '../ui';
import { formatNumber } from '../../utils/formatters';

const props = withDefaults(
  defineProps<{
    authToken?: string;
    canAccessSupport?: boolean;
    canMutateSession?: boolean;
  }>(),
  {
    authToken: undefined,
    canAccessSupport: true,
    canMutateSession: false,
  },
);

const vouchers = ref<AdminVoucherItem[]>([]);
const sessions = ref<RoamingSessionItem[]>([]);
const accountingDiag = ref<AccountingDiagnosticsResponse | null>(null);
const routerDiag = ref<RouterDiagnosticsResponse | null>(null);
const routerIdLookup = ref('');
const busy = ref(false);
const feedback = ref<string | null>(null);
const error = ref<string | null>(null);

const pendingAction = ref<
  { type: 'disconnect'; sessionId: number } | { type: 'reconcile'; sessionId: number } | null
>(null);

const voucherColumns: TableColumn[] = [
  { key: 'uuid', label: 'Voucher UUID', numeric: true },
  { key: 'credential_mode', label: 'Mode', hideOnMobile: true },
  { key: 'status', label: 'Status', align: 'end' },
];

const sessionColumns: TableColumn[] = [
  { key: 'id', label: 'Session #', numeric: true },
  { key: 'voucher_id', label: 'Voucher ID', numeric: true, hideOnMobile: true },
  { key: 'state', label: 'State' },
  { key: 'action', label: '', align: 'end' },
];

async function refreshDiagnostics() {
  if (!props.authToken || !props.canAccessSupport) {
    error.value = 'Support authorization required.';
    return;
  }
  busy.value = true;
  error.value = null;
  feedback.value = null;
  try {
    const [vList, sList, aDiag] = await Promise.all([
      fetchAdminVouchers(props.authToken),
      fetchAdminSessions(props.authToken),
      fetchAdminAccountingDiagnostics(props.authToken),
    ]);
    vouchers.value = vList;
    sessions.value = sList;
    accountingDiag.value = aDiag;
  } catch {
    error.value = 'Unable to load support diagnostics. Verify Support Agent permissions.';
  } finally {
    busy.value = false;
  }
}

async function inspectRouter() {
  if (!props.authToken || !props.canAccessSupport || !routerIdLookup.value.trim()) {
    return;
  }
  busy.value = true;
  error.value = null;
  routerDiag.value = null;
  try {
    routerDiag.value = await fetchAdminRouterDiagnostics(
      props.authToken,
      Number.parseInt(routerIdLookup.value, 10),
    );
  } catch {
    error.value = 'Router diagnostics unavailable or unauthorized.';
  } finally {
    busy.value = false;
  }
}

async function executeConfirmedSupportAction() {
  if (!props.authToken || !props.canMutateSession || !pendingAction.value) {
    pendingAction.value = null;
    return;
  }
  const action = pendingAction.value;
  busy.value = true;
  error.value = null;
  feedback.value = null;
  try {
    if (action.type === 'disconnect') {
      await disconnectAdminSession(props.authToken, action.sessionId, 'SUPPORT_DIAGNOSTIC_ACTION');
      feedback.value = `Authorized disconnect requested for Session #${action.sessionId}.`;
    } else {
      await reconcileAdminSession(props.authToken, action.sessionId, 'SUPPORT_RECONCILE_ACTION');
      feedback.value = `Session #${action.sessionId} reconciled.`;
    }
  } catch {
    error.value = 'Authorized session action failed or was denied by server.';
  } finally {
    pendingAction.value = null;
    busy.value = false;
  }
}
</script>

<template>
  <BaseCard
    data-testid="support-section-card"
    title="Wi-Fi Roam Support | الدعم الفني والتشخيص"
    subtitle="Privacy-scoped voucher, connectivity, NAS availability, and missing accounting diagnostics. Voucher secrets are never disclosed."
  >
    <UiAlert
      v-if="!canAccessSupport"
      tone="warning"
      message="Support access denied: Support Agent or authorized operations role required."
    />

    <template v-else>
      <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <UiAlert
          tone="info"
          message="Privacy guardrail: support diagnostics expose redacted voucher UUIDs and session states only — plaintext secrets and unrelated customer accounts are never displayed."
          class="flex-1"
        />
        <UiButton
          v-if="authToken"
          data-testid="support-refresh-btn"
          variant="secondary"
          size="sm"
          :loading="busy"
          @click="refreshDiagnostics"
        >
          Load Diagnostics
        </UiButton>
      </div>

      <UiAlert v-if="feedback" tone="success" :message="feedback" class="mb-4" />
      <UiAlert v-if="error" tone="danger" :message="error" class="mb-4" />

      <div
        v-if="accountingDiag"
        data-testid="support-accounting-diag"
        class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-3"
      >
        <MetricTile
          label="Uncertain Sessions"
          :value="formatNumber(accountingDiag.uncertain_sessions_count ?? 0)"
        />
        <MetricTile
          label="Missing Stop Reports"
          :value="formatNumber(accountingDiag.missing_stop_count ?? 0)"
        />
        <MetricTile
          label="Stale Interim Updates"
          :value="formatNumber(accountingDiag.stale_interim_count ?? 0)"
        />
      </div>

      <div class="mb-4 rounded-xl border border-slate-200 p-4">
        <h3 class="mb-2 text-sm font-semibold text-slate-900">NAS / Router Diagnostics</h3>
        <div class="flex flex-wrap items-end gap-2">
          <UiInput
            id="support-router-id"
            v-model="routerIdLookup"
            type="number"
            dir="ltr"
            label="Router ID"
            class="flex-1"
          />
          <UiButton
            data-testid="support-router-check-btn"
            variant="secondary"
            size="sm"
            :loading="busy"
            @click="inspectRouter"
          >
            Inspect NAS
          </UiButton>
        </div>
        <div
          v-if="routerDiag"
          data-testid="support-router-result"
          class="mt-3 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-slate-50 px-3 py-2 text-xs"
        >
          <span class="font-mono font-medium text-slate-800">{{ routerDiag.nas_identifier }}</span>
          <StatusBadge
            :tone="routerDiag.availability_state === 'ONLINE' ? 'success' : 'danger'"
            :label="routerDiag.availability_state"
          />
        </div>
      </div>

      <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
        <div class="space-y-2">
          <h3 class="text-sm font-semibold text-slate-900">Redacted Voucher Records</h3>
          <UiTable
            data-testid="support-vouchers-table"
            :columns="voucherColumns"
            :rows="vouchers as unknown as Record<string, unknown>[]"
            row-key="id"
            :loading="busy"
            empty-title="No voucher diagnostics loaded."
          >
            <template #cell-status="{ row }">
              <StatusBadge
                :tone="row.status === 'ACTIVE' ? 'success' : 'neutral'"
                :label="String(row.status)"
              />
            </template>
          </UiTable>
        </div>

        <div class="space-y-2">
          <h3 class="text-sm font-semibold text-slate-900">Session Investigation</h3>
          <UiTable
            data-testid="support-sessions-table"
            :columns="sessionColumns"
            :rows="sessions as unknown as Record<string, unknown>[]"
            row-key="id"
            :loading="busy"
            empty-title="No sessions loaded."
          >
            <template #cell-state="{ row }">
              <StatusBadge
                :tone="row.state === 'ACTIVE' ? 'success' : 'warning'"
                :label="String(row.state)"
              />
            </template>
            <template #cell-action="{ row }">
              <div v-if="canMutateSession" class="flex justify-end gap-1">
                <UiButton
                  v-if="row.state === 'ACTIVE'"
                  :data-testid="`support-disconnect-${row.id}`"
                  variant="danger"
                  size="sm"
                  @click="pendingAction = { type: 'disconnect', sessionId: Number(row.id) }"
                >
                  Disconnect
                </UiButton>
                <UiButton
                  v-else-if="row.state === 'UNCERTAIN'"
                  :data-testid="`support-reconcile-${row.id}`"
                  variant="secondary"
                  size="sm"
                  @click="pendingAction = { type: 'reconcile', sessionId: Number(row.id) }"
                >
                  Reconcile
                </UiButton>
              </div>
            </template>
          </UiTable>
        </div>
      </div>

      <UiConfirmDialog
        :open="pendingAction !== null"
        title="Confirm Authorized Support Action"
        message="This support action will be executed on the server and recorded in the audit log."
        confirm-label="Confirm"
        cancel-label="Cancel"
        tone="danger"
        @cancel="pendingAction = null"
        @confirm="executeConfirmedSupportAction"
      />
    </template>
  </BaseCard>
</template>

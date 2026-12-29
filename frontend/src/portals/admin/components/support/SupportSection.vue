<script setup lang="ts">
import { computed, ref } from 'vue';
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
  type SessionReconciliationInput,
} from '../../../../api/client';
import BaseCard from '../../../../components/BaseCard.vue';
import MetricTile from '../../../../components/MetricTile.vue';
import StatusBadge from '../../../../components/StatusBadge.vue';
import {
  UiAlert,
  UiButton,
  UiConfirmDialog,
  UiInput,
  UiSelect,
  UiTable,
  type TableColumn,
} from '../../../../components/ui';
import { formatNumber } from '../../../../utils/formatters';

const props = withDefaults(
  defineProps<{
    authToken?: string;
    canAccessSupport?: boolean;
    canMutateSession?: boolean;
    canReconcileSession?: boolean;
    locale?: 'ar' | 'en';
  }>(),
  {
    authToken: undefined,
    canAccessSupport: true,
    canMutateSession: false,
    canReconcileSession: false,
    locale: 'en',
  },
);

const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const vouchers = ref<AdminVoucherItem[]>([]);
const sessions = ref<RoamingSessionItem[]>([]);
const voucherSearch = ref('');
const sessionSearch = ref('');
const filteredVouchers = computed(() =>
  vouchers.value.filter((v) =>
    String(v.uuid).toLocaleLowerCase().includes(voucherSearch.value.trim().toLocaleLowerCase()),
  ),
);
const filteredSessions = computed(() =>
  sessions.value.filter((session) =>
    [session.id, session.voucher_uuid, session.voucher_id, session.nas_identifier].some((v) =>
      String(v ?? '')
        .toLocaleLowerCase()
        .includes(sessionSearch.value.trim().toLocaleLowerCase()),
    ),
  ),
);
const accountingDiag = ref<AccountingDiagnosticsResponse | null>(null);
const routerDiag = ref<RouterDiagnosticsResponse | null>(null);
const routerIdLookup = ref('');
const busy = ref(false);
const feedback = ref<string | null>(null);
const error = ref<string | null>(null);

const pendingAction = ref<
  | { type: 'disconnect'; sessionId: number }
  | { type: 'reconcile'; sessionId: number; evidence: SessionReconciliationInput }
  | null
>(null);

const reconcileTarget = ref<number | null>(null);
const confirmedBytes = ref('');
const confirmedSeconds = ref('');
const evidenceReference = ref('');
const evidenceType = ref<SessionReconciliationInput['evidence_type']>('VERIFIED_STOP_OBSERVATION');
const evidenceOptions = [
  'COA_DISCONNECT_ACK',
  'VERIFIED_STOP_OBSERVATION',
  'DEVICE_RETURN_ABSENCE',
].map((value) => ({ value, label: value }));
function beginReconcile(id: number) {
  reconcileTarget.value = id;
  confirmedBytes.value = '';
  confirmedSeconds.value = '';
  evidenceReference.value = '';
}
function prepareReconcile() {
  if (
    !props.canReconcileSession ||
    !reconcileTarget.value ||
    !/^\d+$/.test(confirmedBytes.value) ||
    !/^\d+$/.test(confirmedSeconds.value) ||
    !Number.isSafeInteger(Number(confirmedBytes.value)) ||
    !Number.isSafeInteger(Number(confirmedSeconds.value)) ||
    !evidenceReference.value.trim() ||
    evidenceReference.value.trim().length > 128
  ) {
    error.value =
      'Enter verified additional counters and termination evidence; no quota release without server verification.';
    return;
  }
  pendingAction.value = {
    type: 'reconcile',
    sessionId: reconcileTarget.value,
    evidence: {
      confirmed_additional_bytes: Number(confirmedBytes.value),
      confirmed_additional_seconds: Number(confirmedSeconds.value),
      reason_code: 'SUPPORT_RECONCILE_ACTION',
      evidence_type: evidenceType.value,
      evidence_reference: evidenceReference.value.trim(),
    },
  };
}

const voucherColumns = computed<TableColumn[]>(() => [
  { key: 'uuid', label: t('مرجع الكرت', 'Voucher UUID'), numeric: true },
  { key: 'credential_mode', label: t('الوضع', 'Mode'), hideOnMobile: true },
  { key: 'status', label: t('الحالة', 'Status'), align: 'end' },
]);

const sessionColumns = computed<TableColumn[]>(() => [
  { key: 'id', label: t('الجلسة #', 'Session #'), numeric: true },
  { key: 'voucher_uuid', label: t('مرجع الكرت', 'Voucher reference'), hideOnMobile: true },
  { key: 'state', label: t('الحالة', 'State') },
  { key: 'action', label: '', align: 'end' },
]);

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
    vouchers.value = [];
    sessions.value = [];
    accountingDiag.value = null;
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
  if (
    busy.value ||
    !props.authToken ||
    !pendingAction.value ||
    (pendingAction.value.type === 'disconnect'
      ? !props.canMutateSession
      : !props.canReconcileSession)
  ) {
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
      await reconcileAdminSession(props.authToken, action.sessionId, action.evidence);
      reconcileTarget.value = null;
      feedback.value = `Session #${action.sessionId} reconciled.`;
    }
    try {
      sessions.value = await fetchAdminSessions(props.authToken);
    } catch {
      sessions.value = [];
      error.value = 'Operation recorded, but session refresh failed; sync before another action.';
    }
  } catch {
    error.value = 'Authorized session action failed or could not be confirmed by server.';
  } finally {
    pendingAction.value = null;
    busy.value = false;
  }
}
</script>

<template>
  <BaseCard
    data-testid="support-section-card"
    :title="t('الدعم الفني والتشخيص', 'Support & diagnostics')"
    :subtitle="
      t(
        'تشخيص الكروت والاتصال والمحاسبة باحترام الخصوصية ودون كشف أسرار الكروت.',
        'Privacy-scoped voucher, connectivity, NAS availability, and missing accounting diagnostics. Voucher secrets are never disclosed.',
      )
    "
  >
    <UiAlert
      v-if="!canAccessSupport"
      tone="warning"
      :message="
        t(
          'الوصول إلى الدعم مرفوض: يلزم دور دعم أو تشغيل مفوض.',
          'Support access denied: Support Agent or authorized operations role required.',
        )
      "
    />

    <template v-else>
      <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <UiAlert
          tone="info"
          :message="
            t(
              'التشخيص يعرض مراجع الكروت وحالات الجلسات فقط، دون إظهار أسرار.',
              'Support diagnostics expose redacted voucher UUIDs and session states only — plaintext secrets and unrelated customer accounts are never displayed.',
            )
          "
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
          {{ t('تحميل التشخيص', 'Load Diagnostics') }}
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
          label="Uncertain records (latest 100)"
          :value="
            formatNumber(
              accountingDiag.unresolved_sessions.filter((s) => s.state === 'UNCERTAIN').length,
            )
          "
        />
        <MetricTile
          label="Unresolved accounting records (latest 100)"
          :value="formatNumber(accountingDiag.unresolved_sessions.length)"
        />
        <MetricTile
          label="Stale records (latest 100)"
          :value="
            formatNumber(
              accountingDiag.unresolved_sessions.filter((s) => s.state === 'STALE').length,
            )
          "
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
          <h3 class="text-sm font-semibold text-slate-900">
            {{ t('سجل الكروت المحمية', 'Redacted Voucher Records') }}
          </h3>
          <UiInput
            id="support-voucher-search"
            v-model="voucherSearch"
            type="search"
            :label="t('بحث بالمرجع', 'Search by reference')"
          />
          <UiTable
            data-testid="support-vouchers-table"
            :columns="voucherColumns"
            :rows="filteredVouchers as unknown as Record<string, unknown>[]"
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
          <h3 class="text-sm font-semibold text-slate-900">
            {{ t('تشخيص الجلسات', 'Session Investigation') }}
          </h3>
          <UiInput
            id="support-session-search"
            v-model="sessionSearch"
            type="search"
            :label="t('بحث بالجلسة أو المرجع', 'Search session or reference')"
          />
          <UiTable
            data-testid="support-sessions-table"
            :columns="sessionColumns"
            :rows="filteredSessions as unknown as Record<string, unknown>[]"
            row-key="id"
            :loading="busy"
            empty-title="No sessions loaded."
          >
            <template #cell-voucher_uuid="{ row }"
              ><bdi>{{ row.voucher_uuid ?? row.voucher_id ?? '—' }}</bdi></template
            >
            <template #cell-state="{ row }">
              <StatusBadge
                :tone="row.state === 'ACTIVE' ? 'success' : 'warning'"
                :label="String(row.state)"
              />
            </template>
            <template #cell-action="{ row }">
              <div v-if="canMutateSession || canReconcileSession" class="flex justify-end gap-1">
                <UiButton
                  v-if="canMutateSession && ['ACTIVE', 'STALE'].includes(String(row.state))"
                  :data-testid="`support-disconnect-${row.id}`"
                  variant="danger"
                  size="sm"
                  @click="pendingAction = { type: 'disconnect', sessionId: Number(row.id) }"
                >
                  Disconnect
                </UiButton>
                <UiButton
                  v-else-if="canReconcileSession && row.state === 'UNCERTAIN'"
                  :data-testid="`support-reconcile-${row.id}`"
                  variant="secondary"
                  size="sm"
                  @click="beginReconcile(Number(row.id))"
                >
                  Reconcile
                </UiButton>
              </div>
            </template>
          </UiTable>
        </div>
      </div>

      <div
        v-if="reconcileTarget !== null && canReconcileSession"
        class="space-y-3 rounded-lg border p-3"
      >
        <h3 class="text-sm font-semibold">
          Reconcile #{{ reconcileTarget }} with verified evidence
        </h3>
        <div class="grid gap-2 sm:grid-cols-2">
          <UiInput
            id="support-confirmed-bytes"
            v-model="confirmedBytes"
            label="Verified additional bytes"
            dir="ltr"
            required
          />
          <UiInput
            id="support-confirmed-seconds"
            v-model="confirmedSeconds"
            label="Verified additional seconds"
            dir="ltr"
            required
          />
          <UiSelect
            id="support-evidence-type"
            :model-value="evidenceType"
            label="Termination evidence type"
            :options="evidenceOptions"
            @update:model-value="
              evidenceType = $event as SessionReconciliationInput['evidence_type']
            "
          />
          <UiInput
            id="support-evidence-reference"
            v-model="evidenceReference"
            label="Verified evidence reference"
            dir="ltr"
            required
          />
        </div>
        <UiButton variant="secondary" :loading="busy" @click="prepareReconcile"
          >Review reconciliation</UiButton
        >
        <UiButton variant="ghost" @click="reconcileTarget = null">Cancel</UiButton>
      </div>
      <UiConfirmDialog
        :open="pendingAction !== null"
        title="Confirm Authorized Support Action"
        message="This support action will be executed on the server and recorded in the audit log."
        confirm-label="Confirm"
        cancel-label="Cancel"
        tone="danger"
        :loading="busy"
        @cancel="pendingAction = null"
        @confirm="executeConfirmedSupportAction"
      />
    </template>
  </BaseCard>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue';
import {
  fetchPartnerArchives,
  fetchPartnerHolds,
  fetchPartnerLoginPagesStatus,
  fetchPartnerNetworks,
  fetchPartnerRouters,
  fetchPartnerSessionStats,
  fetchPartnerStatements,
  type ArchiveRecordItem,
  type PartnerHoldItem,
  type PartnerLoginPageStatusItem,
  type PartnerNetworkItem,
  type PartnerRouterItem,
  type PartnerStatementItem,
  type SessionStats,
} from '../api/client';
import BaseCard from '../components/BaseCard.vue';
import UsageBreakdownChart from '../components/charts/UsageBreakdownChart.vue';
import MetricTile from '../components/MetricTile.vue';
import StatusBadge from '../components/StatusBadge.vue';
import {
  UiAlert,
  UiButton,
  UiPagination,
  UiSelect,
  UiStatePanel,
  UiTable,
  type SelectOption,
  type TableColumn,
} from '../components/ui';
import { MESSAGES, type Messages } from '../i18n/messages';
import { formatMoney, formatNumber } from '../utils/formatters';

const props = withDefaults(
  defineProps<{
    messages: Messages['partner'];
    common?: Messages['common'];
    authToken?: string;
  }>(),
  {
    common: () => MESSAGES.en.common,
    authToken: undefined,
  },
);

const networks = ref<PartnerNetworkItem[]>([]);
const routers = ref<PartnerRouterItem[]>([]);
const loginPageStatuses = ref<PartnerLoginPageStatusItem[]>([]);
const sessionStats = ref<SessionStats | null>(null);
const statements = ref<PartnerStatementItem[]>([]);
const archives = ref<ArchiveRecordItem[]>([]);
const holds = ref<PartnerHoldItem[]>([]);
const loading = ref(false);
const error = ref<string | null>(null);
const statusFilter = ref('');
const currentPage = ref(1);
const pageSize = 5;

const statusOptions = computed<SelectOption[]>(() => [
  { value: 'ACTIVE', label: props.common.active },
  { value: 'SUSPENDED', label: props.common.suspended },
]);

const networkColumns = computed<TableColumn[]>(() => [
  { key: 'name', label: props.common.networkName },
  { key: 'code', label: props.common.networkCode, numeric: true, hideOnMobile: true },
  { key: 'status', label: props.common.status, align: 'end' },
]);

const statementColumns = computed<TableColumn[]>(() => [
  { key: 'period_code', label: props.messages.periodLabel, numeric: true },
  { key: 'lifecycle_status', label: props.messages.lifecycle },
  { key: 'payment_status', label: props.messages.paymentStatus, hideOnMobile: true },
  { key: 'net_payable_amount', label: props.messages.netPayable, numeric: true, align: 'end' },
]);

const archiveColumns = computed<TableColumn[]>(() => [
  { key: 'period_code', label: props.messages.periodLabel, numeric: true },
  { key: 'checksum_sha256', label: props.messages.checksumLabel, numeric: true, align: 'end' },
]);

const filteredNetworks = computed(() => {
  if (!statusFilter.value) {
    return networks.value;
  }
  return networks.value.filter((net) => net.status === statusFilter.value);
});

const pagedNetworks = computed(() => {
  const start = (currentPage.value - 1) * pageSize;
  return filteredNetworks.value.slice(start, start + pageSize);
});

const chartLabels = computed(() => [
  props.common.activeNetworksLabel,
  props.common.suspendedNetworksLabel,
  props.common.onlineRoutersLabel,
  props.common.offlineRoutersLabel,
]);

const chartValues = computed(() => {
  const activeCount = filteredNetworks.value.filter((n) => n.status === 'ACTIVE').length;
  const suspendedCount = filteredNetworks.value.filter((n) => n.status !== 'ACTIVE').length;
  const onlineRouters = routers.value.filter((r) => r.availability_state === 'ONLINE').length;
  const offlineRouters = routers.value.filter((r) => r.availability_state !== 'ONLINE').length;
  return [activeCount, suspendedCount, onlineRouters, offlineRouters];
});

function onStatusFilterChange(val: string) {
  statusFilter.value = val;
  currentPage.value = 1;
}

async function refreshPartnerInventory() {
  if (!props.authToken) {
    return;
  }
  loading.value = true;
  error.value = null;
  try {
    const [nets, rtrs] = await Promise.all([
      fetchPartnerNetworks(props.authToken),
      fetchPartnerRouters(props.authToken),
    ]);
    networks.value = nets;
    routers.value = rtrs;
    currentPage.value = 1;

    // Fetch scoped read-only sessions stats, monthly statements, holds, and immutable archives
    const [statsResult, statementsResult, archivesResult, loginPagesResult, holdsResult] =
      await Promise.allSettled([
        fetchPartnerSessionStats(props.authToken),
        fetchPartnerStatements(props.authToken),
        fetchPartnerArchives(props.authToken),
        fetchPartnerLoginPagesStatus(props.authToken),
        fetchPartnerHolds(props.authToken),
      ]);

    if (statsResult.status === 'fulfilled' && statsResult.value) {
      sessionStats.value = statsResult.value;
    }
    if (statementsResult.status === 'fulfilled' && Array.isArray(statementsResult.value)) {
      statements.value = statementsResult.value;
    }
    if (loginPagesResult.status === 'fulfilled') {
      loginPageStatuses.value = loginPagesResult.value;
    }
    if (archivesResult.status === 'fulfilled' && Array.isArray(archivesResult.value)) {
      archives.value = archivesResult.value;
    }
    if (holdsResult.status === 'fulfilled' && Array.isArray(holdsResult.value)) {
      holds.value = holdsResult.value;
    }
  } catch {
    error.value = props.messages.emptyState;
  } finally {
    loading.value = false;
  }
}
</script>

<template>
  <BaseCard :title="messages.title" :subtitle="messages.subtitle">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
      <UiAlert tone="info" :message="messages.coexistenceNote" class="flex-1" />
      <StatusBadge tone="info" label="A06 / A07 / A11 / A41" />
    </div>

    <div v-if="sessionStats" data-testid="partner-session-stats" class="mb-4 space-y-2">
      <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
        <MetricTile
          :label="messages.activeSessionsLabel"
          :value="formatNumber(sessionStats.active_sessions_count)"
        />
        <MetricTile
          :label="messages.distinctVouchersLabel"
          :value="formatNumber(sessionStats.distinct_unified_vouchers_count)"
        />
        <MetricTile
          :label="messages.knownAccountsLabel"
          :value="formatNumber(sessionStats.verified_optional_account_customers_count)"
        />
      </div>
      <UiAlert tone="neutral" :message="messages.guestCountDisclaimer" />
    </div>

    <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
      <div class="space-y-3 rounded-xl border border-slate-200 p-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 class="text-sm font-semibold text-slate-900">{{ messages.networksHeading }}</h3>
          <div class="flex items-center gap-2">
            <UiSelect
              v-if="networks.length > 0"
              id="partner-network-status-filter"
              :model-value="statusFilter"
              :label="common.status"
              :placeholder="common.all"
              :options="statusOptions"
              hide-label
              @update:model-value="onStatusFilterChange"
            />
            <UiButton
              v-if="authToken"
              data-testid="partner-sync-btn"
              variant="secondary"
              size="sm"
              :loading="loading"
              @click="refreshPartnerInventory"
            >
              {{ loading ? '...' : common.sync }}
            </UiButton>
          </div>
        </div>

        <UiStatePanel
          v-if="error"
          state="error"
          :title="error"
          :action-label="authToken ? common.retry : ''"
          @action="refreshPartnerInventory"
        />

        <template v-else>
          <UiTable
            :columns="networkColumns"
            :rows="pagedNetworks as unknown as Record<string, unknown>[]"
            row-key="id"
            :loading="loading"
            :loading-label="common.loading"
            :empty-title="messages.emptyState"
          >
            <template #cell-status="{ row }">
              <StatusBadge
                :tone="row.status === 'ACTIVE' ? 'success' : 'warning'"
                :label="String(row.status)"
              />
            </template>
          </UiTable>

          <UiPagination
            v-if="filteredNetworks.length > pageSize"
            :page="currentPage"
            :page-size="pageSize"
            :total-items="filteredNetworks.length"
            @update:page="currentPage = $event"
          />
        </template>

        <ul v-if="routers.length > 0" class="space-y-2 border-t border-slate-100 pt-3 text-xs">
          <li
            v-for="r in routers"
            :key="r.id"
            class="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2"
          >
            <span class="font-mono text-slate-700">
              {{ r.nas_identifier }} ({{ r.routeros_generation }})
            </span>
            <StatusBadge
              :tone="r.availability_state === 'ONLINE' ? 'success' : 'neutral'"
              :label="r.availability_state"
            />
          </li>
        </ul>
      </div>

      <div class="space-y-4">
        <UsageBreakdownChart
          v-if="networks.length > 0 || routers.length > 0"
          :title="common.chartTitle"
          :subtitle="common.chartSubtitle"
          :labels="chartLabels"
          :values="chartValues"
        />

        <div class="space-y-3 rounded-xl border border-slate-200 p-4">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-semibold text-slate-900">{{ messages.statementsHeading }}</h3>
            <StatusBadge tone="neutral" :label="messages.exportCsv" />
          </div>
          <UiTable
            data-testid="partner-statements-table"
            :columns="statementColumns"
            :rows="statements as unknown as Record<string, unknown>[]"
            row-key="id"
            :loading="loading"
            :loading-label="common.loading"
            :empty-title="messages.emptyState"
          >
            <template #cell-lifecycle_status="{ row }">
              <StatusBadge tone="info" :label="String(row.lifecycle_status)" />
            </template>
            <template #cell-payment_status="{ row }">
              <StatusBadge
                :tone="row.payment_status === 'PAID' ? 'success' : 'warning'"
                :label="String(row.payment_status)"
              />
            </template>
            <template #cell-net_payable_amount="{ row }">
              {{ formatMoney(String(row.net_payable_amount), String(row.currency ?? 'YER')) }}
            </template>
          </UiTable>
        </div>

        <div
          v-if="holds.length > 0"
          data-testid="partner-active-holds"
          class="space-y-3 rounded-xl border border-amber-300 bg-amber-50/70 p-4"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="text-sm font-semibold text-amber-900">
              المبالغ المعلّقة وأسباب المراجعة / Active Settlement Holds (Read-Only)
            </h3>
            <StatusBadge tone="warning" :label="String(holds.length)" />
          </div>
          <ul class="space-y-2 text-xs">
            <li
              v-for="hold in holds"
              :key="hold.id"
              class="rounded-lg border border-amber-200 bg-white p-3"
            >
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-mono font-semibold text-amber-900" dir="ltr">
                  {{ hold.reason_code }}
                </span>
                <span class="font-semibold text-slate-900" dir="ltr">
                  {{ formatMoney(hold.held_amount, hold.currency_code) }}
                </span>
              </div>
              <p class="mt-1 text-slate-700">{{ hold.summary }}</p>
            </li>
          </ul>
        </div>

        <div class="space-y-3 rounded-xl border border-slate-200 p-4">
          <h3 class="text-sm font-semibold text-slate-900">{{ messages.archivesHeading }}</h3>
          <UiTable
            data-testid="partner-archives-table"
            :columns="archiveColumns"
            :rows="archives as unknown as Record<string, unknown>[]"
            row-key="id"
            :loading="loading"
            :loading-label="common.loading"
            :empty-title="messages.emptyArchives"
          >
            <template #cell-checksum_sha256="{ row }">
              <span class="font-mono text-[11px] text-slate-700">
                {{ String(row.checksum_sha256).slice(0, 16) }}…
              </span>
            </template>
          </UiTable>
        </div>

        <div
          v-if="loginPageStatuses.length > 0"
          class="space-y-3 rounded-xl border border-slate-200 p-4"
          data-testid="partner-login-pages-status"
        >
          <h3 class="text-sm font-semibold text-slate-900">
            HotSpot Login Page Status (Read-Only)
          </h3>
          <div class="grid gap-2 sm:grid-cols-2">
            <div
              v-for="lp in loginPageStatuses"
              :key="lp.profile_id"
              class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs"
            >
              <div class="flex items-center justify-between gap-2">
                <span class="font-semibold text-slate-900" dir="ltr">
                  {{ lp.router_name }} / {{ lp.profile_name }}
                </span>
                <StatusBadge :label="lp.deployment_status" tone="neutral" />
              </div>
              <p class="mt-1 text-slate-600">
                {{ lp.network_name }} · {{ lp.observed_release_tag ?? 'UNVERIFIED' }}
              </p>
            </div>
          </div>
        </div>
      </div>
    </div>
  </BaseCard>
</template>

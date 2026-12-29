<script setup lang="ts">
import PartnerFinancialDashboard from './components/PartnerFinancialDashboard.vue';
import { computed, ref, watch } from 'vue';
import {
  LayoutDashboard,
  Network,
  Router,
  FileText,
  FileLock2,
  ListChecks,
  BarChart3,
  WalletCards,
  RefreshCw,
  Bell,
  CircleHelp,
  Contact,
  ReceiptText,
} from 'lucide-vue-next';
import {
  fetchPartnerArchives,
  fetchPartnerLoginPagesStatus,
  fetchPartnerNetworks,
  fetchPartnerRouters,
  fetchPartnerSessionStats,
  fetchPartnerStatements,
  fetchPartnerStatementDetail,
  type ArchiveRecordItem,
  type PartnerLoginPageStatusItem,
  type PartnerNetworkItem,
  type PartnerRouterItem,
  type PartnerStatementItem,
  type PartnerStatementDetail,
  type SessionStats,
} from '../../api/client';
import PartnerReadSections from './components/PartnerReadSections.vue';
import PartnerServiceSections from './components/PartnerServiceSections.vue';
import PartnerChangeRequestsPanel from '../../features/onboarding/components/PartnerChangeRequestsPanel.vue';
import UsageBreakdownChart from '../../components/charts/UsageBreakdownChart.vue';
import MetricTile from '../../components/MetricTile.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import PortalBrandBanner from '../../components/branding/PortalBrandBanner.vue';
import {
  UiAlert,
  UiButton,
  UiPagination,
  UiSelect,
  UiStatePanel,
  UiTable,
  type SelectOption,
  type TableColumn,
} from '../../components/ui';
import { MESSAGES, type Messages } from '../../i18n/messages';
import { formatDateTime, formatDecimalGb, formatMoney, formatNumber } from '../../utils/formatters';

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

const locale = computed(() => (props.messages.title === MESSAGES.ar.partner.title ? 'ar' : 'en'));
const t = (ar: string, en: string) => (locale.value === 'ar' ? ar : en);
function displayUtc(value: string) {
  const explicit = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?$/.test(value)
    ? value.replace(' ', 'T') + 'Z'
    : value;
  return formatDateTime(explicit, locale.value);
}
const nav = computed(() => [
  { id: 'partner-overview', label: t('لوحة الشريك', 'Overview'), icon: LayoutDashboard },
  { id: 'partner-networks', label: t('الشبكات', 'Networks'), icon: Network },
  { id: 'partner-routers', label: t('الأجهزة', 'Routers'), icon: Router },
  { id: 'partner-sessions', label: t('الجلسات', 'Sessions'), icon: ListChecks },
  { id: 'partner-usage', label: t('الاستهلاك', 'Usage'), icon: BarChart3 },
  { id: 'partner-entitlements', label: t('الاستحقاقات', 'Entitlements'), icon: WalletCards },
  { id: 'partner-statements', label: t('الكشوف والسداد', 'Statements & payments'), icon: FileText },
  { id: 'partner-archives', label: t('الأرشيف', 'Archives'), icon: FileLock2 },
  {
    id: 'partner-tariffs',
    label: t('الأسعار والعمولات', 'Tariffs & commissions'),
    icon: ReceiptText,
  },
  { id: 'partner-notifications', label: t('الإشعارات', 'Notifications'), icon: Bell },
  { id: 'partner-support', label: t('الدعم', 'Support'), icon: CircleHelp },
  { id: 'partner-profile', label: t('ملف الشريك', 'Profile'), icon: Contact },
]);
const currentSection = ref('partner-overview');
function navigateSection(id: string) {
  currentSection.value = id;
  document.getElementById(id)?.scrollIntoView?.({ block: 'start', behavior: 'instant' });
}
const networks = ref<PartnerNetworkItem[]>([]);
const routers = ref<PartnerRouterItem[]>([]);
const loginPageStatuses = ref<PartnerLoginPageStatusItem[]>([]);
const sessionStats = ref<SessionStats | null>(null);
const statements = ref<PartnerStatementItem[]>([]);
const selectedStatementId = ref<number | null>(null);
const statementDetail = ref<PartnerStatementDetail | null>(null);
const statementDetailLoading = ref(false);
const statementDetailError = ref(false);
const archives = ref<ArchiveRecordItem[]>([]);
const loading = ref(false);
const error = ref<string | null>(null);
const statusFilter = ref('');
const currentPage = ref(1);
const pageSize = 5;
const loaded = ref(false);
const lastSynced = ref<Date | null>(null);
const childGeneration = ref(0);
const selectedNetworkId = ref<number | null>(null);
const selectedRouterId = ref<number | null>(null);
const selectedNetwork = computed(
  () => networks.value.find((n) => n.id === selectedNetworkId.value) ?? null,
);
const selectedRouter = computed(
  () => routers.value.find((r) => r.id === selectedRouterId.value) ?? null,
);
const networkRouters = computed(() =>
  routers.value.filter((r) => r.network_id === selectedNetworkId.value),
);
const networkSearch = ref('');
const routerNetwork = ref('');
const routerColumns = computed<TableColumn[]>(() => [
  { key: 'nas_identifier', label: t('الجهاز', 'Router') },
  { key: 'network_id', label: t('شبكة الخدمة', 'Serving network') },
  { key: 'routeros_generation', label: 'RouterOS', hideOnMobile: true },
  { key: 'availability_state', label: t('حالة التوفر', 'Availability') },
  {
    key: 'last_verified_contact_utc',
    label: t('آخر رصد موثق', 'Last verified contact'),
    hideOnMobile: true,
  },
  { key: 'detail', label: t('التفاصيل', 'Details'), align: 'end' },
]);
const filteredRouters = computed(() =>
  routerNetwork.value
    ? routers.value.filter((r) => r.network_id === Number(routerNetwork.value))
    : routers.value,
);
const networkLabel = (id: number) => networks.value.find((n) => n.id === id)?.name ?? '—';
const networkOptions = computed<SelectOption[]>(() =>
  networks.value.map((n) => ({ value: String(n.id), label: n.name })),
);
const maskedNas = (value: string) => (value.length <= 4 ? '••••' : `••••${value.slice(-4)}`);
interface PaymentLine {
  id: number;
  monthly_statement_id: number;
  partner_id: number;
  currency_code: string;
  amount: string;
  payment_source: string;
  payment_reference: string;
  paid_at_utc: string;
}
const paymentRows = ref<PaymentLine[]>([]);
const paymentState = ref<'idle' | 'loading' | 'loaded' | 'error'>('idle');
const paymentColumns = computed<TableColumn[]>(() => [
  { key: 'id', label: t('رقم التسجيل', 'Record #'), numeric: true },
  { key: 'payment_source', label: t('وسيلة الدفع', 'External method') },
  { key: 'payment_reference', label: t('المرجع المقنّع', 'Masked reference') },
  { key: 'amount', label: t('المبلغ الفعلي', 'Recorded amount'), numeric: true },
  { key: 'paid_at_utc', label: t('تاريخ السداد', 'Paid at'), hideOnMobile: true },
]);
let statementRequest = 0;
let inventoryRequest = 0;
let paymentRequest = 0;
function clearPaymentHistory() {
  paymentRequest += 1;
  paymentRows.value = [];
  paymentState.value = 'idle';
}
async function loadPaymentHistory() {
  const detail = statementDetail.value;
  const token = props.authToken;
  if (!detail || !token || paymentState.value === 'loading') return;
  const request = ++paymentRequest;
  paymentRows.value = [];
  paymentState.value = 'loading';
  try {
    const response = await fetch(`/api/v1/partner/statements/${detail.statement.id}/payments`, {
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
    });
    if (!response.ok) throw new Error('Payment history unavailable');
    const data = (await response.json()).data;
    if (request !== paymentRequest || props.authToken !== token) return;
    if (data?.statement_id !== detail.statement.id || !Array.isArray(data.payments))
      throw new Error('Invalid payment history');
    const rows = data.payments as PaymentLine[];
    if (
      rows.some(
        (row) =>
          row.monthly_statement_id !== detail.statement.id ||
          row.partner_id !== detail.statement.partner_id ||
          row.currency_code !== detail.statement.currency_code ||
          typeof row.amount !== 'string' ||
          !/^\d{1,14}(?:\.\d{1,4})?$/.test(row.amount) ||
          typeof row.payment_reference !== 'string',
      )
    )
      throw new Error('Invalid payment record');
    // Keep only fields intentionally rendered; never render internal keys from the response.
    paymentRows.value = rows.map((row) => ({
      id: row.id,
      monthly_statement_id: row.monthly_statement_id,
      partner_id: row.partner_id,
      currency_code: row.currency_code,
      amount: row.amount,
      payment_source: row.payment_source,
      payment_reference: maskedNas(row.payment_reference),
      paid_at_utc: row.paid_at_utc,
    }));
    paymentState.value = 'loaded';
  } catch {
    if (request === paymentRequest && props.authToken === token) paymentState.value = 'error';
  }
}
watch(
  () => props.authToken,
  () => {
    inventoryRequest += 1;
    statementRequest += 1;
    networks.value = [];
    routers.value = [];
    loginPageStatuses.value = [];
    sessionStats.value = null;
    statements.value = [];
    selectedStatementId.value = null;
    statementDetail.value = null;
    statementDetailLoading.value = false;
    statementDetailError.value = false;
    archives.value = [];
    loaded.value = false;
    lastSynced.value = null;
    loading.value = false;
    error.value = null;
    selectedNetworkId.value = null;
    selectedRouterId.value = null;
    routerNetwork.value = '';
    clearPaymentHistory();
    childGeneration.value += 1;
  },
);
watch(networkSearch, () => {
  currentPage.value = 1;
});

const statusOptions = computed<SelectOption[]>(() => [
  { value: 'ACTIVE', label: props.common.active },
  { value: 'SUSPENDED', label: props.common.suspended },
]);

const networkColumns = computed<TableColumn[]>(() => [
  { key: 'name', label: props.common.networkName },
  { key: 'code', label: props.common.networkCode, numeric: true, hideOnMobile: true },
  { key: 'location_label', label: t('التغطية', 'Coverage'), hideOnMobile: true },
  { key: 'status', label: props.common.status, align: 'end' },
  { key: 'detail', label: t('التفاصيل', 'Details'), align: 'end' },
]);

const statementColumns = computed<TableColumn[]>(() => [
  { key: 'period_code', label: props.messages.periodLabel, numeric: true },
  { key: 'lifecycle_status', label: props.messages.lifecycle },
  { key: 'payment_status', label: props.messages.paymentStatus, hideOnMobile: true },
  { key: 'net_payable_amount', label: props.messages.netPayable, numeric: true, align: 'end' },
  { key: 'paid_amount', label: props.messages.paid, numeric: true, align: 'end' },
  { key: 'outstanding_balance', label: props.messages.outstanding, numeric: true, align: 'end' },
  { key: 'detail', label: props.messages.networkBreakdown, align: 'end' },
]);

const archiveColumns = computed<TableColumn[]>(() => [
  { key: 'period_code', label: props.messages.periodLabel, numeric: true },
  { key: 'snapshot_sha256', label: props.messages.checksumLabel, numeric: true, align: 'end' },
]);

const filteredNetworks = computed(() => {
  const search = networkSearch.value.trim().toLocaleLowerCase();
  return networks.value.filter(
    (n) =>
      (!statusFilter.value || n.status === statusFilter.value) &&
      (!search ||
        [n.name, n.code, n.location_label].some((v) => v?.toLocaleLowerCase().includes(search))),
  );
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
  props.common.unknownRoutersLabel,
]);

const chartValues = computed(() => {
  const activeCount = filteredNetworks.value.filter((n) => n.status === 'ACTIVE').length;
  const suspendedCount = filteredNetworks.value.filter((n) => n.status === 'SUSPENDED').length;
  const onlineRouters = routers.value.filter((r) => r.availability_state === 'ONLINE').length;
  const offlineRouters = routers.value.filter((r) => r.availability_state === 'OFFLINE').length;
  const unknownRouters = routers.value.length - onlineRouters - offlineRouters;
  return [activeCount, suspendedCount, onlineRouters, offlineRouters, unknownRouters];
});

function onStatusFilterChange(val: string) {
  statusFilter.value = val;
  currentPage.value = 1;
}

async function inspectStatement(id: number) {
  if (!props.authToken || !statements.value.some((s) => s.id === id)) return;
  const token = props.authToken;
  const request = ++statementRequest;
  clearPaymentHistory();
  selectedStatementId.value = id;
  statementDetail.value = null;
  statementDetailLoading.value = true;
  statementDetailError.value = false;
  try {
    const result = await fetchPartnerStatementDetail(token, id);
    if (
      request === statementRequest &&
      props.authToken === token &&
      selectedStatementId.value === id
    )
      statementDetail.value = result;
  } catch {
    if (
      request === statementRequest &&
      props.authToken === token &&
      selectedStatementId.value === id
    )
      statementDetailError.value = true;
  } finally {
    if (
      request === statementRequest &&
      props.authToken === token &&
      selectedStatementId.value === id
    )
      statementDetailLoading.value = false;
  }
}

async function refreshPartnerInventory() {
  if (loading.value || !props.authToken) {
    return;
  }
  const token = props.authToken;
  const request = ++inventoryRequest;
  childGeneration.value += 1;
  statementRequest += 1;
  clearPaymentHistory();
  statementDetail.value = null;
  statementDetailLoading.value = false;
  loading.value = true;
  loaded.value = false;
  lastSynced.value = null;
  error.value = null;
  try {
    const [nets, rtrs] = await Promise.all([
      fetchPartnerNetworks(token),
      fetchPartnerRouters(token),
    ]);
    if (request !== inventoryRequest || token !== props.authToken) return;
    if (!Array.isArray(nets) || !Array.isArray(rtrs)) throw new Error('Missing scoped inventory');
    networks.value = nets;
    routers.value = rtrs.filter((router) =>
      nets.some((network) => network.id === router.network_id),
    );
    if (!nets.some((n) => n.id === selectedNetworkId.value)) selectedNetworkId.value = null;
    if (!routers.value.some((r) => r.id === selectedRouterId.value)) selectedRouterId.value = null;
    if (!nets.some((n) => String(n.id) === routerNetwork.value)) routerNetwork.value = '';
    currentPage.value = 1;

    // Fetch scoped read-only sessions stats, monthly statements, and immutable archives
    const [statsResult, statementsResult, archivesResult, loginPagesResult] =
      await Promise.allSettled([
        fetchPartnerSessionStats(token),
        fetchPartnerStatements(token),
        fetchPartnerArchives(token),
        fetchPartnerLoginPagesStatus(token),
      ]);

    if (request !== inventoryRequest || token !== props.authToken) return;
    const stats = statsResult.status === 'fulfilled' ? statsResult.value : null;
    sessionStats.value =
      stats &&
      [
        stats.active_sessions_count,
        stats.distinct_unified_vouchers_count,
        stats.verified_optional_account_customers_count,
      ].every((n) => Number.isSafeInteger(n) && n >= 0)
        ? stats
        : null;
    statements.value = statementsResult.status === 'fulfilled' ? statementsResult.value : [];
    loginPageStatuses.value = loginPagesResult.status === 'fulfilled' ? loginPagesResult.value : [];
    archives.value = archivesResult.status === 'fulfilled' ? archivesResult.value : [];
    if (selectedStatementId.value !== null) {
      if (statements.value.some((s) => s.id === selectedStatementId.value)) {
        await inspectStatement(selectedStatementId.value);
      } else {
        selectedStatementId.value = null;
        statementDetail.value = null;
      }
    }
    if (request !== inventoryRequest || token !== props.authToken) return;
    loaded.value = true;
    if (
      [statsResult, statementsResult, archivesResult, loginPagesResult].some(
        (result) => result.status === 'rejected',
      ) ||
      !sessionStats.value
    ) {
      error.value = props.messages.syncError;
    } else {
      lastSynced.value = new Date();
    }
  } catch {
    if (request !== inventoryRequest || token !== props.authToken) return;
    networks.value = [];
    routers.value = [];
    statementDetail.value = null;
    selectedStatementId.value = null;
    sessionStats.value = null;
    statements.value = [];
    loginPageStatuses.value = [];
    archives.value = [];
    error.value = props.messages.syncError;
  } finally {
    if (request === inventoryRequest && token === props.authToken) loading.value = false;
  }
}
</script>

<template>
  <div class="partner-layout" :dir="locale === 'ar' ? 'rtl' : 'ltr'" data-stitch-screen="UI-110">
    <PortalBrandBanner
      screen="partner_dashboard"
      class="partner-page-header"
      test-id="partner-brand-banner"
      :locale="locale"
      :eyebrow="t('عرض للقراءة فقط', 'Read-only view')"
      :title="messages.title"
      :subtitle="messages.subtitle"
    >
      <template v-if="authToken" #actions>
        <UiButton
          data-testid="partner-sync-btn"
          variant="secondary"
          size="sm"
          :loading="loading"
          @click="refreshPartnerInventory"
        >
          <RefreshCw class="h-4 w-4" aria-hidden="true" />
          {{ common.sync }}
        </UiButton>
      </template>
    </PortalBrandBanner>
    <nav
      class="partner-navigation"
      :aria-label="t('أقسام بوابة الشريك', 'Partner portal sections')"
    >
      <p class="partner-navigation-title">{{ t('بوابة الشريك', 'Partner portal') }}</p>
      <button
        v-for="item in nav"
        :key="item.id"
        type="button"
        class="partner-navigation-item"
        :aria-current="currentSection === item.id ? 'location' : undefined"
        :class="{ 'partner-navigation-current': currentSection === item.id }"
        @click="navigateSection(item.id)"
      >
        <component :is="item.icon" class="h-5 w-5 shrink-0" aria-hidden="true" />
        <span>{{ item.label }}</span>
      </button>
    </nav>

    <div class="partner-main min-w-0 space-y-5">
      <header id="partner-overview" class="partner-anchor partner-panel space-y-3">
        <p v-if="lastSynced" class="text-xs text-slate-600" role="status">
          {{ t('آخر مزامنة ناجحة', 'Last successful sync') }}:
          <bdi>{{ formatDateTime(lastSynced, locale) }} Asia/Aden</bdi>
        </p>
        <UiAlert tone="info" :message="messages.coexistenceNote" />
        <UiAlert
          v-if="!loaded && !loading && !error"
          tone="neutral"
          :message="
            authToken
              ? t(
                  'زامن البيانات لعرض السجلات المؤكدة ضمن نطاقك.',
                  'Sync to display verified records within your authorized scope.',
                )
              : messages.emptyState
          "
        />
        <UiStatePanel
          v-if="error"
          state="error"
          :title="error"
          :action-label="authToken ? common.retry : ''"
          @action="refreshPartnerInventory"
        />

        <div v-if="sessionStats" data-testid="partner-session-stats" class="space-y-2">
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
        <div v-if="loaded && !loading" class="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <MetricTile
            :label="common.activeNetworksLabel"
            :value="formatNumber(networks.filter((n) => n.status === 'ACTIVE').length)"
          />
          <MetricTile
            :label="common.onlineRoutersLabel"
            :value="formatNumber(routers.filter((r) => r.availability_state === 'ONLINE').length)"
          />
          <MetricTile
            :label="common.unknownRoutersLabel"
            :value="
              formatNumber(
                routers.filter((r) => !['ONLINE', 'OFFLINE'].includes(r.availability_state)).length,
              )
            "
          />
        </div>
        <UsageBreakdownChart
          v-if="networks.length > 0 || routers.length > 0"
          :title="common.chartTitle"
          :subtitle="common.chartSubtitle"
          :labels="chartLabels"
          :values="chartValues"
        />
      </header>

      <section
        v-if="authToken"
        id="partner-financial-dashboard"
        class="partner-anchor partner-panel space-y-3"
      >
        <PartnerFinancialDashboard :auth-token="authToken" :locale="locale" />
      </section>

      <section
        id="partner-networks"
        class="partner-anchor partner-panel space-y-3"
        data-stitch-screen="UI-111"
      >
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div class="min-w-0">
            <h2 class="partner-heading">{{ messages.networksHeading }}</h2>
            <p class="text-xs text-slate-600">
              {{ t('الشبكات المملوكة والمصرح بها', 'Authorized owned networks') }}
            </p>
          </div>
          <div v-if="networks.length > 0" class="flex flex-wrap items-center gap-2">
            <label class="sr-only" for="partner-network-search">{{
              t('بحث في الشبكات', 'Search networks')
            }}</label>
            <input
              id="partner-network-search"
              v-model="networkSearch"
              type="search"
              class="partner-search"
              :placeholder="t('بحث في الشبكات', 'Search networks')"
            />
            <UiSelect
              id="partner-network-status-filter"
              :model-value="statusFilter"
              :label="common.status"
              :placeholder="common.all"
              :options="statusOptions"
              hide-label
              @update:model-value="onStatusFilterChange"
            />
          </div>
        </div>
        <UiTable
          v-if="!error || networks.length > 0"
          :columns="networkColumns"
          :rows="pagedNetworks as unknown as Record<string, unknown>[]"
          row-key="id"
          :loading="loading"
          :loading-label="common.loading"
          :empty-title="
            loaded ? t('لا توجد شبكات مطابقة.', 'No matching networks.') : messages.emptyState
          "
        >
          <template #cell-status="{ row }">
            <StatusBadge
              :tone="row.status === 'ACTIVE' ? 'success' : 'warning'"
              :label="String(row.status)"
            />
          </template>
          <template #cell-detail="{ row }">
            <UiButton
              variant="secondary"
              size="sm"
              :data-testid="`partner-network-detail-${row.id}`"
              @click="selectedNetworkId = Number(row.id)"
            >
              {{ t('عرض', 'View') }}
            </UiButton>
          </template>
        </UiTable>

        <UiPagination
          v-if="filteredNetworks.length > pageSize"
          :page="currentPage"
          :page-size="pageSize"
          :total-items="filteredNetworks.length"
          @update:page="currentPage = $event"
        />

        <div
          v-if="selectedNetwork"
          class="partner-detail space-y-3"
          data-testid="partner-network-detail"
          data-stitch-screen="UI-112"
        >
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
              <h3 class="partner-heading">{{ selectedNetwork.name }}</h3>
              <p class="text-sm text-slate-600">
                <bdi>{{ selectedNetwork.code }}</bdi> · {{ selectedNetwork.location_label || '—' }}
              </p>
            </div>
            <UiButton variant="secondary" size="sm" @click="selectedNetworkId = null">{{
              t('إغلاق', 'Close')
            }}</UiButton>
          </div>
          <div class="grid gap-2 sm:grid-cols-2">
            <MetricTile :label="common.status" :value="selectedNetwork.status" />
            <MetricTile
              :label="t('الأجهزة المرتبطة', 'Linked routers')"
              :value="formatNumber(networkRouters.length)"
            />
          </div>
          <p class="text-xs text-slate-600">
            {{ t('وضع التعايش', 'Coexistence mode') }}:
            <bdi>{{ selectedNetwork.coexistence_mode }}</bdi>
          </p>
          <ul v-if="networkRouters.length" class="space-y-2">
            <li
              v-for="routerItem in networkRouters"
              :key="routerItem.id"
              class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 bg-white p-3"
            >
              <bdi class="text-sm font-medium"
                >{{ maskedNas(routerItem.nas_identifier) }} ·
                {{ routerItem.routeros_generation }}</bdi
              >
              <StatusBadge
                :tone="routerItem.availability_state === 'ONLINE' ? 'success' : 'neutral'"
                :label="routerItem.availability_state"
              />
            </li>
          </ul>
          <UiButton
            variant="secondary"
            size="sm"
            @click="
              routerNetwork = String(selectedNetwork.id);
              navigateSection('partner-routers');
            "
            >{{ t('عرض أجهزة الشبكة', 'View network routers') }}</UiButton
          >
        </div>
      </section>

      <section
        id="partner-routers"
        class="partner-anchor partner-panel space-y-3"
        data-stitch-screen="UI-113"
      >
        <div class="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 class="partner-heading">{{ t('أجهزة الشريك', 'Partner routers') }}</h2>
            <p class="text-xs text-slate-600">
              {{
                t(
                  'الحالة التشغيلية الموثقة دون أسرار أو إعدادات قابلة للتعديل.',
                  'Verified operational status without secrets or editable configuration.',
                )
              }}
            </p>
          </div>
          <UiSelect
            v-if="networks.length"
            id="partner-router-network"
            v-model="routerNetwork"
            :label="t('الشبكة', 'Network')"
            :placeholder="common.all"
            :options="networkOptions"
            hide-label
          />
        </div>
        <UiTable
          :columns="routerColumns"
          :rows="filteredRouters as unknown as Record<string, unknown>[]"
          row-key="id"
          :loading="loading"
          :loading-label="common.loading"
          :empty-title="
            loaded ? t('لا توجد أجهزة مطابقة.', 'No matching routers.') : messages.emptyState
          "
        >
          <template #cell-nas_identifier="{ row }"
            ><bdi>{{ maskedNas(String(row.nas_identifier)) }}</bdi></template
          >
          <template #cell-network_id="{ row }">{{ networkLabel(Number(row.network_id)) }}</template>
          <template #cell-availability_state="{ row }"
            ><StatusBadge
              :tone="
                row.availability_state === 'ONLINE'
                  ? 'success'
                  : row.availability_state === 'OFFLINE'
                    ? 'danger'
                    : 'neutral'
              "
              :label="String(row.availability_state)"
          /></template>
          <template #cell-last_verified_contact_utc="{ row }">{{
            row.last_verified_contact_utc ? displayUtc(String(row.last_verified_contact_utc)) : '—'
          }}</template>
          <template #cell-detail="{ row }"
            ><UiButton
              variant="secondary"
              size="sm"
              :data-testid="`partner-router-detail-${row.id}`"
              @click="selectedRouterId = Number(row.id)"
              >{{ t('عرض', 'View') }}</UiButton
            ></template
          >
        </UiTable>
        <div
          v-if="selectedRouter"
          class="partner-detail space-y-3"
          data-testid="partner-router-detail"
          data-stitch-screen="UI-114"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="partner-heading">
              {{ t('تفاصيل جهاز الشريك', 'Partner router detail') }} —
              <bdi>{{ maskedNas(selectedRouter.nas_identifier) }}</bdi>
            </h3>
            <UiButton variant="secondary" size="sm" @click="selectedRouterId = null">{{
              t('إغلاق', 'Close')
            }}</UiButton>
          </div>
          <dl class="grid gap-3 sm:grid-cols-2">
            <div>
              <dt class="text-xs text-slate-500">{{ t('الشبكة', 'Network') }}</dt>
              <dd>{{ networkLabel(selectedRouter.network_id) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-slate-500">RouterOS</dt>
              <dd>
                <bdi>{{ selectedRouter.routeros_generation }}</bdi>
              </dd>
            </div>
            <div>
              <dt class="text-xs text-slate-500">
                {{ t('نوع الاتصال الآمن', 'VPN transport type') }}
              </dt>
              <dd>
                <bdi>{{ selectedRouter.vpn_transport_type }}</bdi>
              </dd>
            </div>
            <div>
              <dt class="text-xs text-slate-500">
                {{ t('آخر رصد موثق', 'Last verified contact') }}
              </dt>
              <dd>
                {{
                  selectedRouter.last_verified_contact_utc
                    ? displayUtc(selectedRouter.last_verified_contact_utc)
                    : '—'
                }}
              </dd>
            </div>
          </dl>
          <UiAlert
            tone="neutral"
            :message="
              t(
                'يقتصر العرض على حالة التوفر الموثقة؛ نوع النقل ليس إثباتاً لنجاح الاتصال أو التأهيل.',
                'Only verified availability is shown. The transport type is not proof of connection success or qualification.',
              )
            "
          />
        </div>
      </section>

      <PartnerReadSections
        :key="childGeneration"
        :token="loaded ? authToken : undefined"
        :locale="locale"
        :networks="networks"
      />

      <section
        id="partner-statements"
        class="partner-anchor partner-panel space-y-3"
        data-stitch-screen="UI-118"
      >
        <h2 class="partner-heading">{{ messages.statementsHeading }}</h2>
        <p class="text-xs text-slate-600">
          {{
            t(
              'المدفوعات المسجلة تمت خارج المنصة؛ حالة السداد مستقلة عن دورة حياة الكشف.',
              'Recorded payouts occurred outside the platform; payment status is independent of statement lifecycle.',
            )
          }}
        </p>
        <UiTable
          data-testid="partner-statements-table"
          :columns="statementColumns"
          :rows="statements as unknown as Record<string, unknown>[]"
          row-key="id"
          :loading="loading"
          :loading-label="common.loading"
          :empty-title="
            loaded ? t('لا توجد كشوف مطابقة.', 'No matching statements.') : messages.emptyState
          "
        >
          <template #cell-lifecycle_status="{ row }"
            ><StatusBadge tone="info" :label="String(row.lifecycle_status)"
          /></template>
          <template #cell-payment_status="{ row }"
            ><StatusBadge
              :tone="row.payment_status === 'PAID' ? 'success' : 'warning'"
              :label="String(row.payment_status)"
          /></template>
          <template #cell-net_payable_amount="{ row }">{{
            formatMoney(String(row.net_payable_amount), String(row.currency_code))
          }}</template>
          <template #cell-paid_amount="{ row }">{{
            row.paid_amount == null
              ? '—'
              : formatMoney(String(row.paid_amount), String(row.currency_code))
          }}</template>
          <template #cell-outstanding_balance="{ row }">{{
            row.outstanding_balance == null
              ? '—'
              : formatMoney(String(row.outstanding_balance), String(row.currency_code))
          }}</template>
          <template #cell-detail="{ row }">
            <UiButton
              :disabled="statementDetailLoading"
              size="sm"
              variant="secondary"
              :data-testid="`partner-statement-detail-${row.id}`"
              @click="inspectStatement(Number(row.id))"
              >{{ messages.networkBreakdown }}</UiButton
            >
          </template>
        </UiTable>
        <UiStatePanel v-if="statementDetailLoading" state="loading" :title="common.loading" />
        <UiAlert v-if="statementDetailError" tone="danger" :message="messages.syncError" />

        <div
          v-if="statementDetail"
          data-testid="partner-statement-network-detail"
          data-stitch-screen="UI-119"
          class="partner-detail space-y-3"
        >
          <div class="flex flex-wrap items-start justify-between gap-2">
            <div>
              <h3 class="partner-heading">
                {{ messages.networkBreakdown }} (<bdi>{{
                  statementDetail.statement.period_code
                }}</bdi
                >)
              </h3>
              <p class="text-xs text-slate-600">
                {{
                  t(
                    'تفاصيل كشف الحساب والبيانات المخصصة لكل شبكة.',
                    'Statement detail and network allocations.',
                  )
                }}
              </p>
            </div>
            <UiButton
              variant="secondary"
              size="sm"
              @click="
                statementDetail = null;
                selectedStatementId = null;
                clearPaymentHistory();
              "
              >{{ t('إغلاق', 'Close') }}</UiButton
            >
          </div>
          <div class="grid gap-3 sm:grid-cols-3">
            <MetricTile
              :label="messages.netPayable"
              :value="
                formatMoney(
                  statementDetail.statement.net_payable_amount,
                  statementDetail.statement.currency_code,
                )
              "
            />
            <MetricTile
              :label="messages.paid"
              :value="
                statementDetail.statement.paid_amount == null
                  ? '—'
                  : formatMoney(
                      statementDetail.statement.paid_amount,
                      statementDetail.statement.currency_code,
                    )
              "
            />
            <MetricTile
              :label="messages.outstanding"
              :value="
                formatMoney(
                  statementDetail.outstanding_balance,
                  statementDetail.statement.currency_code,
                )
              "
            />
          </div>
          <UiAlert
            v-if="statementDetail.network_allocation_review_required"
            tone="warning"
            :message="messages.allocationReview"
          />
          <p class="text-xs">
            {{ messages.unallocatedLegacy }}:
            <bdi>{{
              formatMoney(
                statementDetail.unallocated_legacy_paid_amount,
                statementDetail.statement.currency_code,
              )
            }}</bdi>
          </p>
          <div
            v-for="network in statementDetail.networks"
            :key="network.network_id"
            class="space-y-2 rounded-lg border border-slate-200 bg-white p-4 text-sm"
          >
            <h4 class="font-semibold">
              {{ network.network_name }} (<bdi>{{ network.network_code }}</bdi
              >)
            </h4>
            <p v-if="network.accepted_bytes != null">
              {{ messages.acceptedUsage }}: <bdi>{{ formatDecimalGb(network.accepted_bytes) }}</bdi>
            </p>
            <dl class="grid gap-3 sm:grid-cols-3">
              <div>
                <dt class="text-xs text-slate-600">{{ messages.netPayable }}</dt>
                <dd class="font-semibold">
                  <bdi>{{
                    formatMoney(network.confirmed_entitlement_amount, network.currency_code)
                  }}</bdi>
                </dd>
              </div>
              <div>
                <dt class="text-xs text-slate-600">{{ messages.paid }}</dt>
                <dd class="font-semibold">
                  <bdi>{{ formatMoney(network.allocated_paid_amount, network.currency_code) }}</bdi>
                </dd>
              </div>
              <div>
                <dt class="text-xs text-slate-600">{{ messages.outstanding }}</dt>
                <dd class="font-semibold">
                  <bdi>{{
                    network.remaining_payable_balance === null
                      ? messages.allocationReview
                      : formatMoney(network.remaining_payable_balance, network.currency_code)
                  }}</bdi>
                </dd>
              </div>
            </dl>
          </div>
          <div class="space-y-3 border-t border-slate-200 pt-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h4 class="partner-heading">
                {{ t('سجل السداد الخارجي', 'External payment history') }}
              </h4>
              <UiButton
                variant="secondary"
                size="sm"
                data-testid="partner-load-payment-history"
                :loading="paymentState === 'loading'"
                @click="loadPaymentHistory"
                >{{ t('عرض السجل', 'Load history') }}</UiButton
              >
            </div>
            <UiAlert
              tone="neutral"
              :message="
                t(
                  'السجل على مستوى الكشف. لا يمثل كل سجل توزيعاً على الشبكات وقد يحتاج لمراجعة تخصيص.',
                  'Payment history is statement-level; each record is not presumed to be allocated to a network and may require allocation review.',
                )
              "
            />
            <UiAlert v-if="paymentState === 'error'" tone="warning" :message="messages.syncError" />
            <UiTable
              v-else-if="paymentState !== 'idle'"
              :columns="paymentColumns"
              :rows="paymentRows as unknown as Record<string, unknown>[]"
              row-key="id"
              :loading="paymentState === 'loading'"
              :loading-label="common.loading"
              :empty-title="t('لا توجد مدفوعات مسجلة.', 'No recorded payments.')"
            >
              <template #cell-amount="{ row }">{{
                formatMoney(String(row.amount), String(row.currency_code))
              }}</template>
              <template #cell-paid_at_utc="{ row }">{{
                row.paid_at_utc ? displayUtc(String(row.paid_at_utc)) : '—'
              }}</template>
            </UiTable>
          </div>
        </div>
      </section>

      <section id="partner-archives" class="partner-anchor partner-panel space-y-3">
        <h2 class="partner-heading">{{ messages.archivesHeading }}</h2>
        <UiTable
          data-testid="partner-archives-table"
          :columns="archiveColumns"
          :rows="archives as unknown as Record<string, unknown>[]"
          row-key="id"
          :loading="loading"
          :loading-label="common.loading"
          :empty-title="messages.emptyArchives"
        >
          <template #cell-snapshot_sha256="{ row }"
            ><span class="font-mono text-[11px] text-slate-700" dir="ltr"
              >{{ String(row.snapshot_sha256).slice(0, 16) }}…</span
            ></template
          >
        </UiTable>
      </section>

      <PartnerServiceSections :token="authToken" :locale="locale" :networks="networks" />
      <PartnerChangeRequestsPanel
        v-if="loaded && authToken"
        :auth-token="authToken"
        :locale="locale"
      />

      <section
        v-if="loginPageStatuses.length > 0"
        class="partner-panel space-y-3"
        data-testid="partner-login-pages-status"
      >
        <h2 class="partner-heading">
          {{ t('حالة صفحات دخول HotSpot (للقراءة فقط)', 'HotSpot Login Page Status (Read-Only)') }}
        </h2>
        <div class="grid gap-2 sm:grid-cols-2">
          <div
            v-for="lp in loginPageStatuses"
            :key="lp.profile_id"
            class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs"
          >
            <div class="flex flex-wrap items-center justify-between gap-2">
              <span class="font-semibold text-slate-900" dir="ltr"
                >{{ lp.router_name }} / {{ lp.profile_name }}</span
              ><StatusBadge :label="lp.deployment_status" tone="neutral" />
            </div>
            <p class="mt-1 text-slate-600">
              {{ lp.network_name }} · {{ lp.observed_release_tag ?? 'UNVERIFIED' }}
            </p>
          </div>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped>
.partner-layout {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  grid-template-areas: 'title' 'nav' 'main';
  gap: 1.25rem;
  align-items: start;
}
.partner-page-header {
  grid-area: title;
}
.partner-main {
  grid-area: main;
}
.partner-navigation {
  grid-area: nav;
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
  padding: 0.75rem;
  border: 1px solid var(--wr-border);
  border-radius: 12px;
  background: var(--wr-surface);
}
.partner-navigation-title {
  width: 100%;
  font-weight: 600;
  font-size: 0.875rem;
  color: var(--wr-brand-ink);
  padding: 0.5rem;
}
.partner-navigation-item {
  display: flex;
  flex: 1 1 auto;
  gap: 0.625rem;
  align-items: center;
  min-height: 44px;
  padding: 0.5rem 0.75rem;
  border: 1px solid transparent;
  border-radius: 8px;
  color: var(--wr-text-muted);
  text-align: start;
  font-size: 0.875rem;
  font-weight: 500;
}
.partner-navigation-item:hover {
  background: var(--wr-surface-muted);
}
.partner-navigation-current {
  color: var(--wr-brand-primary);
  background: var(--wr-brand-primary-soft);
  border-color: var(--wr-accent-border);
}
.partner-navigation-item:focus-visible {
  outline: 2px solid var(--wr-brand-primary);
  outline-offset: 2px;
}
.partner-panel {
  border: 1px solid var(--wr-border);
  border-radius: 12px;
  background: var(--wr-surface);
  padding: clamp(0.75rem, 2vw, 1.25rem);
}
.partner-heading {
  font-size: 1rem;
  font-weight: 600;
  color: var(--wr-brand-ink);
}
.partner-anchor {
  scroll-margin-block-start: 5rem;
}
.partner-detail {
  border: 1px solid var(--wr-border-strong);
  border-radius: 8px;
  background: var(--wr-surface-muted);
  padding: clamp(0.75rem, 2vw, 1.25rem);
}
.partner-search {
  width: min(100%, 14rem);
  min-height: 44px;
  padding: 0.5rem 0.75rem;
  border: 1px solid var(--wr-border-strong);
  border-radius: 8px;
  background: var(--wr-surface);
  color: var(--wr-brand-ink);
  font-size: 0.875rem;
}
.partner-search:focus-visible {
  outline: 2px solid var(--wr-brand-primary);
  outline-offset: 2px;
}
@media (min-width: 1024px) {
  .partner-layout {
    grid-template-columns: 14rem minmax(0, 1fr);
    grid-template-areas: 'title title' 'nav main';
  }
  .partner-navigation {
    display: flex;
    flex-direction: column;
    position: sticky;
    top: 5rem;
  }
  .partner-navigation-item {
    flex: none;
    width: 100%;
  }
}
</style>

<script setup lang="ts">
import { meetsAccountPasswordPolicy } from '../../utils/accountPassword';
import { computed, ref } from 'vue';
import {
  Activity,
  DatabaseBackup,
  LayoutDashboard,
  LifeBuoy,
  PanelsTopLeft,
  RefreshCw,
  Users,
  Wallet,
} from 'lucide-vue-next';
import {
  createAdminNetwork,
  updateAdminNetwork,
  fetchPartnerNetworks,
  fetchAdminRouters,
  fetchAdminOperationsMetrics,
  type PartnerNetworkItem,
  type PartnerRouterItem,
  type OperationsMetricsResponse,
  createAdminUser,
  createAdminVoucherBatch,
  disconnectAdminSession,
  fetchAdminArchives,
  fetchAdminEntitlements,
  fetchPartnerStatements,
  fetchAdminPartners,
  fetchAdminRoles,
  fetchAdminSessions,
  fetchAdminSessionStats,
  fetchAdminUsersPage,
  updateAdminUser,
  fetchServiceHealth,
  type AdminPartnerItem,
  type AdminRole,
  type AdminUser,
  type ArchiveRecordItem,
  type EntitlementItem,
  type HealthStatus,
  type RoamingSessionItem,
  type SessionStats,
  type PartnerStatementItem,
} from '../../api/client';
import BaseCard from '../../components/BaseCard.vue';
import RouterReviewPanel from './components/admin/RouterReviewPanel.vue';
import SettingsAuditPanel from './components/admin/SettingsAuditPanel.vue';
import GeneralManagerBrandingPanel from './components/admin/GeneralManagerBrandingPanel.vue';
import OnboardingAdminPanel from '../../features/onboarding/components/OnboardingAdminPanel.vue';
import PartnerSupportReviewPanel from './components/admin/PartnerSupportReviewPanel.vue';
import RouterProvisioningPanel from './components/admin/RouterProvisioningPanel.vue';
import VoucherStockPanel from './components/admin/VoucherStockPanel.vue';
import SystemUpdaterPanel from './components/admin/SystemUpdaterPanel.vue';
import LoginPageManagementPanel from './components/admin/LoginPageManagementPanel.vue';
import BackupAndRecoveryPanel from './components/admin/BackupAndRecoveryPanel.vue';
import Phase22ServicesPanel from './components/operations/Phase22ServicesPanel.vue';
import CustomerManagementPanel from './components/admin/CustomerManagementPanel.vue';
import AdministrativeRecoveryPanel from './components/admin/AdministrativeRecoveryPanel.vue';
import FinanceSection from './components/finance/FinanceSection.vue';
import PackageVisualTierManagerPanel from './components/admin/PackageVisualTierManagerPanel.vue';
import MonitorSection from './components/monitor/MonitorSection.vue';
import SupportSection from './components/support/SupportSection.vue';
import MetricTile from '../../components/MetricTile.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import PortalBrandBanner from '../../components/branding/PortalBrandBanner.vue';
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
} from '../../components/ui';
import { MESSAGES, type Locale, type Messages } from '../../i18n/messages';
import type { AdminSectionId } from '../../router';
import {
  formatDateTime,
  formatDecimalGb,
  formatDuration,
  formatMoney,
  formatNumber,
} from '../../utils/formatters';

const props = withDefaults(
  defineProps<{
    messages: Messages['admin'];
    common?: Messages['common'];
    services?: Messages['services'];
    locale?: Locale;
    authToken?: string;
    activeSection?: AdminSectionId;
    canAccessAdminPortal?: boolean;
    canManageIdentity?: boolean;
    canManageNetworks?: boolean;
    canAccessFinance?: boolean;
    canExecuteSettlementPayments?: boolean;
    canAccessCustomerAdministration?: boolean;
    canManageBranding?: boolean;
    canManagePackageTiers?: boolean;
    canAccessSupport?: boolean;
    canAccessMonitor?: boolean;
    canReadMonitorMetrics?: boolean;
    canReadMonitorBackups?: boolean;
  }>(),
  {
    common: () => MESSAGES.en.common,
    services: () => MESSAGES.en.services,
    locale: 'ar',
    authToken: undefined,
    activeSection: undefined,
    canAccessAdminPortal: true,
    canManageIdentity: undefined,
    canManageNetworks: true,
    canAccessFinance: true,
    canExecuteSettlementPayments: false,
    canAccessCustomerAdministration: false,
    canManageBranding: false,
    canManagePackageTiers: false,
    canAccessSupport: true,
    canAccessMonitor: true,
    canReadMonitorMetrics: true,
    canReadMonitorBackups: true,
  },
);

const emit = defineEmits<{
  (e: 'select-section', section: AdminSectionId): void;
  (e: 'locale-change', locale: Locale): void;
}>();

const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const sectionIcon = {
  operations: LayoutDashboard,
  finance: Wallet,
  customers: Users,
  support: LifeBuoy,
  monitor: Activity,
  identity: Users,
  'login-pages': PanelsTopLeft,
  backups: DatabaseBackup,
  requests: Users,
  settings: PanelsTopLeft,
  'router-reviews': Activity,
};
const adminSections = computed<Array<{ id: AdminSectionId; label: string }>>(() =>
  (
    [
      { id: 'operations', label: props.messages.tabOperations },
      { id: 'finance', label: props.messages.tabFinance },
      { id: 'customers', label: t('العملاء والمحافظ', 'Customers & Wallets') },
      { id: 'support', label: props.messages.tabSupport },
      { id: 'monitor', label: props.messages.tabMonitor },
      { id: 'identity', label: props.messages.tabIdentity },
      { id: 'login-pages', label: props.messages.tabLoginPages },
      { id: 'backups', label: props.messages.tabBackups },
      { id: 'requests', label: t('طلبات الانضمام والتعديل', 'Join & change requests') },
      { id: 'settings', label: t('الإعدادات والتدقيق', 'Settings & audit') },
      {
        id: 'router-reviews',
        label: t('إصدارات الراوتر والاستعادة', 'Router revisions & recovery'),
      },
    ] as Array<{ id: AdminSectionId; label: string }>
  ).filter(
    ({ id }) =>
      id === 'operations' ||
      id === 'settings' ||
      ((id === 'requests' || id === 'router-reviews') && props.canManageNetworks) ||
      (id === 'finance' && props.canAccessFinance) ||
      (id === 'customers' && props.canAccessCustomerAdministration) ||
      (id === 'support' && props.canAccessSupport) ||
      (id === 'monitor' && props.canAccessMonitor) ||
      (id === 'identity' && props.canManageIdentity !== false) ||
      ((id === 'login-pages' || id === 'backups') && props.canManageNetworks),
  ),
);

const showSection = (id: AdminSectionId): boolean => {
  if (!props.activeSection) {
    return true;
  }
  if (props.activeSection === 'operations' && id === 'identity') {
    return true;
  }
  return props.activeSection === id;
};

// Live authoritative operational state (zero fabricated dashboard figures)
const health = ref<HealthStatus | null>(null);
const sessionStats = ref<SessionStats | null>(null);
const partners = ref<AdminPartnerItem[]>([]);
const sessions = ref<RoamingSessionItem[]>([]);
const entitlements = ref<EntitlementItem[]>([]);
const archives = ref<ArchiveRecordItem[]>([]);
const settlementStatements = ref<PartnerStatementItem[]>([]);
const settlementRefreshError = ref(false);
const opsBusy = ref(false);
const opsFeedback = ref<string | null>(null);
const opsError = ref<string | null>(null);
const networks = ref<PartnerNetworkItem[] | null>(null);
const routers = ref<PartnerRouterItem[] | null>(null);
const metrics = ref<OperationsMetricsResponse | null>(null);
const networkWarning = ref(false);
const lastSync = ref<string | null>(null);
const networkSearch = ref('');
const networkStatus = ref('');
const selectedNetworkId = ref<number | null>(null);
const sessionSearch = ref('');
const sessionState = ref('');
const displayPartner = (id: number) => {
  const owner = partners.value.find((item) => item.id === id);
  return (
    (props.locale === 'ar' ? owner?.display_name_ar : owner?.display_name_en) ||
    owner?.legal_name ||
    owner?.name ||
    `#${id}`
  );
};
const partnerOptions = computed<SelectOption[]>(() =>
  partners.value.map((p) => ({ value: String(p.id), label: displayPartner(p.id) })),
);
const filteredNetworks = computed(() =>
  (networks.value ?? []).filter(
    (n) =>
      (!networkStatus.value || n.status === networkStatus.value) &&
      [n.code, n.name, n.location_label, displayPartner(n.partner_id)].some((v) =>
        String(v ?? '')
          .toLocaleLowerCase()
          .includes(networkSearch.value.trim().toLocaleLowerCase()),
      ),
  ),
);
const filteredSessions = computed(() =>
  sessions.value.filter(
    (session) =>
      (!sessionState.value || session.state === sessionState.value) &&
      [
        session.id,
        session.voucher_uuid,
        session.voucher_id,
        session.network_id,
        session.nas_identifier,
        session.network_name,
      ].some((v) =>
        String(v ?? '')
          .toLocaleLowerCase()
          .includes(sessionSearch.value.trim().toLocaleLowerCase()),
      ),
  ),
);
const selectedNetwork = computed(() =>
  networks.value?.find((n) => n.id === selectedNetworkId.value),
);
const networkColumns = computed<TableColumn[]>(() => [
  { key: 'name', label: t('الشبكة / الرمز', 'Network / code') },
  { key: 'partner_id', label: t('المالك / الموقع', 'Owner / location') },
  {
    key: 'router_count',
    label: t('الأجهزة المسجلة', 'Registered routers'),
    numeric: true,
    hideOnMobile: true,
  },
  { key: 'status', label: props.common.status },
  { key: 'actions', label: '', align: 'end' },
]);
const partnerColumns = computed<TableColumn[]>(() => [
  { key: 'id', label: 'ID', numeric: true },
  { key: 'name', label: t('المالك', 'Partner') },
  { key: 'default_currency', label: props.messages.currencyLabel, hideOnMobile: true },
  { key: 'status', label: props.common.status },
]);
const selectedNetworkRouters = computed(
  () => routers.value?.filter((r) => r.network_id === selectedNetworkId.value) ?? [],
);
const newNetworkLocation = ref('');
const newNetworkMode = ref('LOCAL_HOTSPOT_USERS');
const editingNetworkId = ref<number | null>(null);
const coexistenceOptions = [
  { value: 'LOCAL_HOTSPOT_USERS', label: 'LOCAL_HOTSPOT_USERS' },
  { value: 'LOCAL_USER_MANAGER', label: 'LOCAL_USER_MANAGER' },
  { value: 'LOCAL_FREERADIUS', label: 'LOCAL_FREERADIUS' },
  { value: 'HYBRID', label: 'HYBRID' },
];
function chooseForEdit(network: PartnerNetworkItem) {
  if (!props.canManageNetworks || opsBusy.value) return;
  editingNetworkId.value = network.id;
  newNetworkPartnerId.value = String(network.partner_id);
  newNetworkCode.value = network.code;
  newNetworkName.value = network.name;
  newNetworkLocation.value = network.location_label ?? '';
  newNetworkMode.value = network.coexistence_mode;
}
function resetNetworkForm() {
  editingNetworkId.value = null;
  newNetworkCode.value = '';
  newNetworkName.value = '';
  newNetworkLocation.value = '';
  newNetworkMode.value = 'LOCAL_HOTSPOT_USERS';
}
async function refreshNetworkInventory() {
  if (!props.authToken || !props.canManageNetworks) return;
  const token = props.authToken;
  const [networkResult, routerResult] = await Promise.allSettled([
    fetchPartnerNetworks(token),
    fetchAdminRouters(token),
  ]);
  if (token !== props.authToken) return;
  networks.value =
    networkResult.status === 'fulfilled' && Array.isArray(networkResult.value)
      ? networkResult.value
      : null;
  routers.value =
    routerResult.status === 'fulfilled' && Array.isArray(routerResult.value)
      ? routerResult.value
      : null;
  if (!networks.value?.some((n) => n.id === selectedNetworkId.value))
    selectedNetworkId.value = null;
  networkWarning.value = networks.value === null || routers.value === null;
}

// Network creation form
const newNetworkPartnerId = ref('');
const newNetworkCode = ref('');
const newNetworkName = ref('');

// Voucher batch issuance form
const newBatchPackageVersionId = ref('');
const newBatchQuantity = ref('10');
const stockRefresh = ref(0);

// Authorized session disconnect confirmation
const disconnectTargetSessionId = ref<number | null>(null);

// Identity administration state
const roles = ref<AdminRole[]>([
  {
    id: 1,
    slug: 'super_admin',
    name_en: 'Super Admin',
    name_ar: 'المدير الأعلى',
    requires_mfa: true,
  },
  {
    id: 2,
    slug: 'finance_admin',
    name_en: 'Finance Admin',
    name_ar: 'مدير المالية',
    requires_mfa: true,
  },
  {
    id: 3,
    slug: 'network_ops',
    name_en: 'Network Operations',
    name_ar: 'عمليات الشبكات',
    requires_mfa: true,
  },
  {
    id: 4,
    slug: 'support_agent',
    name_en: 'Support Agent',
    name_ar: 'الدعم الفني',
    requires_mfa: false,
  },
  {
    id: 5,
    slug: 'partner_owner',
    name_en: 'Partner Owner',
    name_ar: 'مالك الشبكة الشريكة',
    requires_mfa: false,
  },
  {
    id: 6,
    slug: 'partner_operator',
    name_en: 'Partner Operator',
    name_ar: 'مشغل الشبكة الشريكة',
    requires_mfa: false,
  },
]);
const users = ref<AdminUser[]>([]);
const userPageCursors = ref<(number | undefined)[]>([undefined]);
const nextUserPageCursor = ref<number | null>(null);
const name = ref('');
const accountUsername = ref('');
const accountPhone = ref('');
const email = ref('');
const password = ref('');
const roleSlug = ref('support_agent');
const accountPartnerId = ref('');
const isPartnerAccount = computed(() =>
  ['partner_owner', 'partner_operator'].includes(roleSlug.value),
);
const feedback = ref<string | null>(null);
const error = ref<string | null>(null);
const busy = ref(false);

const roleOptions = computed<SelectOption[]>(() =>
  roles.value.map((r) => ({
    value: r.slug,
    label: `${r.name_ar} / ${r.name_en}`,
  })),
);

const sessionColumns = computed<TableColumn[]>(() => [
  { key: 'id', label: 'ID', numeric: true },
  { key: 'voucher_uuid', label: t('مرجع الكرت', 'Voucher reference'), hideOnMobile: true },
  { key: 'network_id', label: t('الشبكة', 'Network'), numeric: true },
  { key: 'started_at_utc', label: t('البداية', 'Started'), hideOnMobile: true },
  {
    key: 'last_accepted_seconds',
    label: t('المدة المقبولة', 'Accepted duration'),
    hideOnMobile: true,
  },
  { key: 'last_accepted_octets', label: t('الاستهلاك المقبول', 'Accepted usage') },
  { key: 'state', label: props.common.status },
  { key: 'action', label: '', align: 'end' },
]);

const entitlementColumns = computed<TableColumn[]>(() => [
  { key: 'id', label: 'ID', numeric: true },
  { key: 'partner_id', label: props.messages.partnerIdLabel, numeric: true },
  { key: 'net_partner_amount', label: props.messages.currencyLabel, numeric: true, align: 'end' },
]);

const accountColumns = computed<TableColumn[]>(() => [
  { key: 'name', label: props.messages.nameLabel },
  { key: 'username', label: t('اسم المستخدم', 'Username') },
  { key: 'email', label: props.messages.emailLabel, hideOnMobile: true },
  { key: 'status', label: props.common.status, align: 'end' },
]);

async function refreshSettlementStatements() {
  if (!props.authToken || !props.canAccessFinance) return;
  settlementRefreshError.value = false;
  try {
    settlementStatements.value = await fetchPartnerStatements(props.authToken);
  } catch {
    settlementStatements.value = [];
    settlementRefreshError.value = true;
  }
}

async function refreshAdminOperations() {
  if (opsBusy.value) return;
  if (!props.authToken) {
    opsError.value = props.messages.unauthorizedNotice;
    return;
  }
  opsBusy.value = true;
  opsError.value = null;
  opsFeedback.value = null;

  try {
    const [h, stats, prts, sess, ents, archs] = await Promise.all([
      fetchServiceHealth().catch(() => null),
      props.canAccessMonitor ? fetchAdminSessionStats(props.authToken) : Promise.resolve(null),
      fetchAdminPartners(props.authToken),
      props.canAccessMonitor ? fetchAdminSessions(props.authToken) : Promise.resolve([]),
      props.canAccessFinance ? fetchAdminEntitlements(props.authToken) : Promise.resolve([]),
      props.canAccessFinance ? fetchAdminArchives(props.authToken) : Promise.resolve([]),
    ]);
    health.value = h;
    sessionStats.value = stats;
    partners.value = prts;
    sessions.value = sess;
    entitlements.value = ents;
    archives.value = archs;
    await Promise.all([
      refreshSettlementStatements(),
      refreshNetworkInventory(),
      props.canReadMonitorMetrics
        ? fetchAdminOperationsMetrics(props.authToken)
            .then((value) => {
              metrics.value = value;
            })
            .catch(() => {
              metrics.value = null;
            })
        : Promise.resolve(),
    ]);
    lastSync.value = new Date().toISOString();
  } catch {
    health.value = null;
    sessionStats.value = null;
    partners.value = [];
    sessions.value = [];
    entitlements.value = [];
    archives.value = [];
    settlementStatements.value = [];
    networks.value = null;
    routers.value = null;
    metrics.value = null;
    selectedNetworkId.value = null;
    lastSync.value = null;
    opsError.value = props.messages.accountActionError;
  } finally {
    opsBusy.value = false;
  }
}

async function submitCreateNetwork() {
  if (opsBusy.value) return;
  if (!props.authToken || !props.canManageNetworks) {
    opsError.value = props.messages.unauthorizedNotice;
    return;
  }
  opsBusy.value = true;
  opsError.value = null;
  opsFeedback.value = null;

  try {
    const partnerId = Number(newNetworkPartnerId.value);
    const networkId = editingNetworkId.value;
    if (
      !newNetworkName.value.trim() ||
      (!networkId &&
        (!Number.isSafeInteger(partnerId) || partnerId <= 0 || !newNetworkCode.value.trim())) ||
      !coexistenceOptions.some((option) => option.value === newNetworkMode.value)
    ) {
      opsError.value = t('تحقق من حقول الشبكة.', 'Check the network fields.');
      return;
    }
    if (networkId !== null) {
      await updateAdminNetwork(props.authToken, networkId, {
        name: newNetworkName.value.trim(),
        location_label: newNetworkLocation.value.trim() || null,
        coexistence_mode: newNetworkMode.value,
      });
      opsFeedback.value = t('تم حفظ تعديلات الشبكة.', 'Network changes saved.');
    } else {
      await createAdminNetwork(props.authToken, {
        partner_id: partnerId,
        code: newNetworkCode.value.trim(),
        name: newNetworkName.value.trim(),
        ...(newNetworkLocation.value.trim()
          ? { location_label: newNetworkLocation.value.trim() }
          : {}),
        coexistence_mode: newNetworkMode.value,
      });
      opsFeedback.value = props.messages.networkCreatedSuccess;
    }
    resetNetworkForm();
    await refreshNetworkInventory();
  } catch {
    opsError.value = props.messages.accountActionError;
  } finally {
    opsBusy.value = false;
  }
}

async function submitCreateBatch() {
  if (opsBusy.value) return;
  if (!props.authToken || !props.canAccessFinance) {
    opsError.value = props.messages.unauthorizedNotice;
    return;
  }
  opsBusy.value = true;
  opsError.value = null;
  opsFeedback.value = null;

  try {
    await createAdminVoucherBatch(props.authToken, {
      package_version_id: Number.parseInt(newBatchPackageVersionId.value, 10),
      quantity: Number.parseInt(newBatchQuantity.value, 10),
    });
    opsFeedback.value = props.messages.batchCreatedSuccess;
    stockRefresh.value += 1;
  } catch {
    opsError.value = props.messages.accountActionError;
  } finally {
    opsBusy.value = false;
  }
}

async function confirmDisconnectSession() {
  if (
    opsBusy.value ||
    !props.authToken ||
    !props.canAccessSupport ||
    disconnectTargetSessionId.value === null
  ) {
    return;
  }
  const targetId = disconnectTargetSessionId.value;
  opsBusy.value = true;
  opsError.value = null;
  opsFeedback.value = null;

  try {
    const result = await disconnectAdminSession(
      props.authToken,
      targetId,
      'ADMIN_AUTHORIZED_DISCONNECT',
    );
    sessions.value = sessions.value.map((s) =>
      s.id === targetId ? { ...s, state: result.session_state } : s,
    );
    opsFeedback.value = props.messages.disconnectSuccess;
  } catch {
    opsError.value = props.messages.accountActionError;
  } finally {
    disconnectTargetSessionId.value = null;
    opsBusy.value = false;
  }
}

async function loadIdentityData(direction: 'first' | 'next' | 'previous' = 'first') {
  if (!props.authToken || props.canManageIdentity === false || busy.value) {
    return;
  }
  const cursors = [...userPageCursors.value];
  if (direction === 'first') cursors.splice(1);
  if (direction === 'next') {
    if (nextUserPageCursor.value === null) return;
    cursors.push(nextUserPageCursor.value);
  }
  if (direction === 'previous') {
    if (cursors.length < 2) return;
    cursors.pop();
  }
  busy.value = true;
  error.value = null;
  try {
    const [fetchedRoles, fetchedUsers] = await Promise.all([
      fetchAdminRoles(props.authToken),
      fetchAdminUsersPage(props.authToken, cursors[cursors.length - 1]),
    ]);
    roles.value = fetchedRoles;
    users.value = fetchedUsers.users;
    nextUserPageCursor.value = fetchedUsers.next_after_id ?? null;
    userPageCursors.value = cursors;
  } catch {
    error.value = props.messages.accountActionError;
  } finally {
    busy.value = false;
  }
}

async function submitCreateAccount() {
  if (!props.authToken) {
    error.value = props.messages.unauthorizedNotice;
    return;
  }
  if (!/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/.test(accountUsername.value.trim())) {
    error.value = t('أدخل اسم مستخدم صالحًا.', 'Enter a valid username.');
    return;
  }
  if (!meetsAccountPasswordPolicy(password.value, 10)) {
    error.value = t(
      'كلمة المرور من 10 إلى 128 حرفًا وتشمل رقمًا ورمزًا خاصًا.',
      'Use 10–128 characters, including a number and a symbol.',
    );
    return;
  }
  busy.value = true;
  error.value = null;
  feedback.value = null;
  try {
    const created = await createAdminUser(props.authToken, {
      name: name.value.trim(),
      username: accountUsername.value.trim(),
      email: email.value.trim(),
      password: password.value,
      role_slug: roleSlug.value,
      ...(accountPhone.value.trim() ? { phone: accountPhone.value.trim() } : {}),
      ...(isPartnerAccount.value ? { partner_id: Number(accountPartnerId.value) } : {}),
    });
    // Preserve the cursor's page boundary when further pages exist.
    if (nextUserPageCursor.value === null) users.value = [...users.value, created];
    name.value = '';
    accountUsername.value = '';
    accountPhone.value = '';
    email.value = '';
    password.value = '';
    accountPartnerId.value = '';
    feedback.value = props.messages.accountCreatedSuccess;
  } catch {
    error.value = props.messages.accountActionError;
  } finally {
    busy.value = false;
  }
}

async function toggleAccountStatus(row: Record<string, unknown>) {
  if (!props.authToken) {
    error.value = props.messages.unauthorizedNotice;
    return;
  }
  const userId = Number(row.id);
  const nextStatus: 'ACTIVE' | 'SUSPENDED' = row.status === 'ACTIVE' ? 'SUSPENDED' : 'ACTIVE';
  busy.value = true;
  error.value = null;
  feedback.value = null;
  try {
    const updated = await updateAdminUser(props.authToken, userId, { status: nextStatus });
    users.value = users.value.map((u) => (u.id === updated.id ? updated : u));
    feedback.value =
      props.locale === 'ar'
        ? nextStatus === 'SUSPENDED'
          ? 'تم تعليق الحساب بنجاح.'
          : 'تم تفعيل الحساب بنجاح.'
        : nextStatus === 'SUSPENDED'
          ? 'Account suspended successfully.'
          : 'Account activated successfully.';
  } catch {
    error.value = props.messages.accountActionError;
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <div
    :class="
      activeSection && canAccessAdminPortal
        ? 'lg:grid lg:grid-cols-[240px_minmax(0,1fr)] lg:gap-6'
        : 'space-y-6'
    "
  >
    <BaseCard
      v-if="!canAccessAdminPortal"
      data-testid="admin-access-denied"
      :title="messages.title"
      :subtitle="messages.subtitle"
    >
      <UiAlert
        tone="danger"
        message="Access denied: Central Administration is restricted to authorized platform roles. Partner and sales agent accounts cannot enter central administration."
      />
    </BaseCard>

    <template v-else>
      <nav
        v-if="activeSection"
        :aria-label="t('أقسام الإدارة', 'Administration sections')"
        data-testid="admin-section-nav"
        class="wr-no-print mb-4 flex flex-wrap gap-1 self-start rounded-lg border border-slate-200 bg-white p-2 lg:sticky lg:top-20 lg:mb-0 lg:flex-col lg:p-3"
      >
        <button
          v-for="sec in adminSections"
          :key="sec.id"
          type="button"
          :data-admin-section="sec.id"
          :aria-current="activeSection === sec.id ? 'page' : undefined"
          class="flex min-h-[44px] items-center gap-2 rounded-md px-3 py-2 text-start text-sm font-medium transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary"
          :class="
            activeSection === sec.id
              ? 'bg-teal-50 font-semibold text-teal-800 ring-1 ring-inset ring-teal-200'
              : 'text-slate-700 hover:bg-slate-50'
          "
          @click="emit('select-section', sec.id)"
        >
          <component :is="sectionIcon[sec.id]" :size="18" aria-hidden="true" />
          {{ sec.label }}
        </button>
      </nav>

      <div class="min-w-0 space-y-6" data-testid="admin-main-content">
        <PortalBrandBanner
          test-id="admin-brand-banner"
          screen="admin_dashboard"
          :locale="locale"
          :eyebrow="t('منصة الإدارة المركزية', 'Central Administration')"
          :title="messages.title"
          :subtitle="messages.subtitle"
        />
        <UiAlert
          v-if="activeSection && !adminSections.some((section) => section.id === activeSection)"
          tone="warning"
          :message="messages.unauthorizedNotice"
        />
        <BaseCard
          v-if="showSection('operations')"
          :title="t('لوحة التحكم الرئيسية', 'Administration dashboard')"
          :subtitle="messages.subtitle"
        >
          <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <p class="text-xs text-slate-500" role="status">
              {{
                lastSync
                  ? t('آخر تحديث: ', 'Last synced: ') + formatDateTime(lastSync, locale)
                  : t('لم تُحمّل البيانات الحية بعد.', 'Live data has not been loaded.')
              }}
            </p>
            <UiButton
              v-if="authToken"
              data-testid="admin-refresh-ops"
              variant="secondary"
              :loading="opsBusy"
              @click="refreshAdminOperations"
            >
              <RefreshCw :size="16" aria-hidden="true" /> {{ messages.refreshOpsButton }}
            </UiButton>
          </div>
          <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <div class="grid flex-1 grid-cols-1 gap-3 sm:grid-cols-3">
              <MetricTile
                :label="messages.healthTitle"
                :value="
                  health
                    ? `${health.status.toUpperCase()} (${health.database})`
                    : t('غير محدد', 'Unknown')
                "
              />
              <MetricTile
                :label="messages.currencyLabel"
                :value="health ? health.default_currency : 'YER'"
              />
              <MetricTile
                :label="messages.timezoneLabel"
                :value="health ? health.accounting_timezone : 'Asia/Aden (UTC+3)'"
              />
            </div>
          </div>

          <div
            v-if="sessionStats"
            data-testid="admin-live-stats"
            class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4"
          >
            <MetricTile
              :label="messages.activeSessionsMetric"
              :value="formatNumber(sessionStats.active_sessions_count)"
            />
            <MetricTile
              :label="messages.distinctVouchersMetric"
              :value="formatNumber(sessionStats.distinct_unified_vouchers_count)"
            />
            <MetricTile :label="messages.partnersMetric" :value="formatNumber(partners.length)" />
            <MetricTile
              v-if="canManageNetworks"
              :label="t('الشبكات المسجلة', 'Registered networks')"
              :value="networks ? formatNumber(networks.length) : '—'"
            />
            <MetricTile
              v-if="canManageNetworks"
              :label="t('أجهزة MikroTik المسجلة', 'Registered MikroTik routers')"
              :value="routers ? formatNumber(routers.length) : '—'"
            />
            <MetricTile
              v-if="canReadMonitorMetrics"
              :label="t('التنبيهات النشطة', 'Active alerts')"
              :value="metrics?.alerts ? formatNumber(metrics.alerts.length) : '—'"
            />
            <MetricTile
              v-if="canReadMonitorMetrics"
              :label="t('النسخ الاحتياطي الخارجي', 'External backup')"
              :value="metrics?.backup?.external_status ?? '—'"
            />

            <MetricTile
              v-if="canAccessFinance"
              :label="messages.archivesMetric"
              :value="formatNumber(archives.length)"
            />
          </div>

          <div class="flex flex-wrap items-center justify-between gap-2">
            <UiAlert tone="info" :message="messages.lifecycleRule" class="flex-1" />
          </div>
          <p class="mt-2 text-xs text-slate-600">{{ messages.auditNotice }}</p>
        </BaseCard>

        <BaseCard
          v-if="authToken && showSection('operations')"
          data-testid="admin-operations-card"
          :title="messages.operationsTitle"
        >
          <UiAlert v-if="opsFeedback" tone="success" :message="opsFeedback" class="mb-4" />
          <UiAlert v-if="opsError" tone="danger" :message="opsError" class="mb-4" />

          <section
            v-if="canManageNetworks"
            class="mb-5 space-y-3"
            data-testid="admin-network-inventory"
          >
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div>
                <h3 class="text-base font-semibold text-slate-900">
                  {{ t('إدارة الشبكات', 'Network management') }}
                </h3>
                <p class="text-xs text-slate-500">
                  {{
                    t(
                      'السجلات المعتمدة من الخادم. لا تعني حالة التسجيل أن الموجه متصل.',
                      'Server registry. Registration does not confirm live router connectivity.',
                    )
                  }}
                </p>
              </div>
              <UiButton
                variant="secondary"
                size="sm"
                :disabled="opsBusy"
                @click="refreshAdminOperations"
                >{{ common.status }} · {{ messages.refreshOpsButton }}</UiButton
              >
            </div>
            <UiAlert
              v-if="networkWarning"
              tone="warning"
              :message="
                t(
                  'تعذر تحميل بعض بيانات السجل، أعد التحديث.',
                  'Some registry data is unavailable. Refresh again.',
                )
              "
            />
            <div class="grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_180px_auto]">
              <UiInput
                id="admin-network-search"
                v-model="networkSearch"
                type="search"
                :label="t('بحث في الشبكات', 'Search networks')"
                :placeholder="t('الاسم أو الرمز أو المالك', 'Name, code or owner')"
              />
              <UiSelect
                id="admin-network-status-filter"
                v-model="networkStatus"
                :label="common.status"
                :options="[
                  { value: '', label: t('الكل', 'All') },
                  { value: 'ACTIVE', label: t('نشطة', 'Active') },
                  { value: 'SUSPENDED', label: t('موقوفة', 'Suspended') },
                ]"
              />
              <UiButton
                variant="secondary"
                @click="
                  networkSearch = '';
                  networkStatus = '';
                "
                >{{ t('إعادة ضبط', 'Reset') }}</UiButton
              >
            </div>
            <UiTable
              :columns="networkColumns"
              :rows="filteredNetworks as unknown as Record<string, unknown>[]"
              row-key="id"
              :loading="opsBusy"
              :loading-label="common.loading"
              :empty-title="
                networks === null
                  ? t('لم تُحمّل الشبكات بعد.', 'Networks not loaded.')
                  : t('لا توجد نتائج.', 'No results.')
              "
            >
              <template #cell-name="{ row }">
                <p class="font-semibold">{{ row.name }}</p>
                <p class="mt-1 font-mono text-slate-500" dir="ltr">{{ row.code }}</p>
              </template>
              <template #cell-partner_id="{ row }">
                <p>{{ displayPartner(Number(row.partner_id)) }}</p>
                <p class="mt-1 text-slate-500">{{ row.location_label ?? '—' }}</p>
              </template>
              <template #cell-router_count="{ row }">{{
                routers
                  ? formatNumber(routers.filter((router) => router.network_id === row.id).length)
                  : '—'
              }}</template>
              <template #cell-status="{ row }"
                ><StatusBadge
                  :label="String(row.status)"
                  :tone="row.status === 'ACTIVE' ? 'success' : 'warning'"
              /></template>
              <template #cell-actions="{ row }">
                <div class="flex flex-wrap justify-end gap-1">
                  <UiButton
                    :data-testid="`admin-network-details-${row.id}`"
                    variant="secondary"
                    size="sm"
                    @click="selectedNetworkId = Number(row.id)"
                    >{{ t('التفاصيل', 'Details') }}</UiButton
                  >
                  <UiButton
                    :data-testid="`admin-network-edit-${row.id}`"
                    variant="secondary"
                    size="sm"
                    @click="chooseForEdit(row as unknown as PartnerNetworkItem)"
                    >{{ t('تعديل', 'Edit') }}</UiButton
                  >
                </div>
              </template>
            </UiTable>
            <div
              v-if="selectedNetwork"
              class="rounded-lg border border-teal-200 bg-teal-50/40 p-4"
              data-testid="admin-network-detail"
            >
              <div class="flex flex-wrap items-center justify-between gap-2">
                <h4 class="font-semibold">{{ selectedNetwork.name }}</h4>
                <UiButton variant="secondary" size="sm" @click="selectedNetworkId = null">{{
                  t('إغلاق', 'Close')
                }}</UiButton>
              </div>
              <dl class="mt-3 grid gap-3 text-sm sm:grid-cols-2">
                <div>
                  <dt class="text-xs text-slate-500">{{ t('المالك', 'Owner') }}</dt>
                  <dd>{{ displayPartner(selectedNetwork.partner_id) }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-slate-500">{{ t('وضع التعايش', 'Coexistence mode') }}</dt>
                  <dd dir="ltr">{{ selectedNetwork.coexistence_mode }}</dd>
                </div>
              </dl>
              <h5 class="mb-2 mt-4 text-sm font-semibold">
                {{ t('الأجهزة التابعة', 'Registered routers') }}
              </h5>
              <p v-if="routers === null" class="text-xs text-slate-500">
                {{ t('بيانات الأجهزة غير متاحة.', 'Router inventory is unavailable.') }}
              </p>
              <p v-else-if="selectedNetworkRouters.length === 0" class="text-xs text-slate-500">
                {{ t('لا أجهزة مسجلة.', 'No registered routers.') }}
              </p>
              <ul v-else class="space-y-1 text-sm">
                <li
                  v-for="router in selectedNetworkRouters"
                  :key="router.id"
                  class="flex flex-wrap justify-between gap-2 rounded-md bg-white p-2"
                >
                  <bdi>{{ router.nas_identifier }}</bdi><span dir="ltr"
                    >{{ router.routeros_generation }} · {{ router.vpn_transport_type }}</span
                  ><StatusBadge :label="router.status" tone="neutral" />
                </li>
              </ul>
            </div>
            <details class="rounded-md border border-slate-200 p-3">
              <summary class="min-h-[36px] cursor-pointer text-sm font-semibold">
                {{ t('ملاك الشبكات', 'Network owners') }}
              </summary>
              <UiTable
                :columns="partnerColumns"
                :rows="partners as unknown as Record<string, unknown>[]"
                row-key="id"
                :loading="opsBusy"
                :empty-title="t('لم تُحمّل بيانات الملاك.', 'No owner data loaded.')"
              >
                <template #cell-name="{ row }">{{ displayPartner(Number(row.id)) }}</template>
                <template #cell-status="{ row }"
                  ><StatusBadge
                    :label="String(row.status)"
                    :tone="row.status === 'ACTIVE' ? 'success' : 'warning'"
                /></template>
              </UiTable>
            </details>
          </section>
          <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
            <div v-if="canManageNetworks" class="rounded-xl border border-slate-200 p-4">
              <h3 class="mb-3 text-sm font-semibold text-slate-900">
                {{
                  editingNetworkId !== null
                    ? t('تعديل شبكة', 'Edit network')
                    : messages.createNetworkHeading
                }}
              </h3>
              <UiForm data-testid="admin-create-network-form" @submit="submitCreateNetwork">
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                  <UiSelect
                    v-if="partners.length > 0"
                    id="admin-net-partner-id"
                    v-model="newNetworkPartnerId"
                    :label="messages.partnerIdLabel"
                    :options="partnerOptions"
                    :disabled="editingNetworkId !== null || opsBusy"
                  />
                  <UiInput
                    v-else
                    id="admin-net-partner-id"
                    v-model="newNetworkPartnerId"
                    type="number"
                    dir="ltr"
                    :label="messages.partnerIdLabel"
                    :disabled="editingNetworkId !== null || opsBusy"
                    required
                  />
                  <UiInput
                    id="admin-net-code"
                    v-model="newNetworkCode"
                    dir="ltr"
                    :label="messages.networkCodeLabel"
                    :disabled="editingNetworkId !== null || opsBusy"
                    required
                  />
                  <UiInput
                    id="admin-net-name"
                    v-model="newNetworkName"
                    :label="messages.networkNameLabel"
                    required
                  />
                  <UiInput
                    id="admin-net-location"
                    v-model="newNetworkLocation"
                    :label="t('الموقع الجغرافي', 'Location')"
                  />
                  <UiSelect
                    id="admin-net-mode"
                    v-model="newNetworkMode"
                    :label="t('وضع التعايش', 'Coexistence mode')"
                    :options="coexistenceOptions"
                  />
                </div>
                <div class="flex flex-wrap gap-2">
                  <UiButton type="submit" variant="primary" size="sm" :loading="opsBusy">
                    {{
                      editingNetworkId === null
                        ? messages.createNetworkButton
                        : t('حفظ التعديل', 'Save changes')
                    }}
                  </UiButton>
                  <UiButton
                    v-if="editingNetworkId !== null"
                    variant="secondary"
                    @click="resetNetworkForm"
                    >{{ t('إلغاء', 'Cancel') }}</UiButton
                  >
                </div>
              </UiForm>
            </div>

            <div v-if="canAccessFinance" class="rounded-xl border border-slate-200 p-4">
              <h3 class="mb-3 text-sm font-semibold text-slate-900">
                {{ messages.createBatchHeading }}
              </h3>
              <UiForm data-testid="admin-create-batch-form" @submit="submitCreateBatch">
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <UiInput
                    id="admin-batch-pkg-version"
                    v-model="newBatchPackageVersionId"
                    type="number"
                    dir="ltr"
                    :label="messages.packageVersionIdLabel"
                    required
                  />
                  <UiInput
                    id="admin-batch-qty"
                    v-model="newBatchQuantity"
                    type="number"
                    dir="ltr"
                    :label="messages.quantityLabel"
                    required
                  />
                </div>
                <UiButton type="submit" variant="primary" size="sm" :loading="opsBusy">
                  {{ messages.createBatchButton }}
                </UiButton>
              </UiForm>
            </div>
          </div>

          <div class="mt-5 grid grid-cols-1 gap-4">
            <div class="space-y-2">
              <h3 class="text-sm font-semibold text-slate-900">{{ messages.sessionsHeading }}</h3>
              <p class="text-xs text-slate-500">
                {{ t('أحدث 100 جلسة كحد أقصى من الخادم.', 'Latest 100 server sessions at most.') }}
              </p>
              <div class="grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_180px_auto]">
                <UiInput
                  id="admin-session-search"
                  v-model="sessionSearch"
                  :label="t('بحث بالمعرف', 'Search by ID')"
                  type="search"
                />
                <UiSelect
                  id="admin-session-state"
                  v-model="sessionState"
                  :label="common.status"
                  :options="[
                    { value: '', label: t('الكل', 'All') },
                    ...Array.from(new Set(sessions.map((s) => s.state))).map((state) => ({
                      value: state,
                      label: state,
                    })),
                  ]"
                />
                <UiButton
                  variant="secondary"
                  @click="
                    sessionSearch = '';
                    sessionState = '';
                  "
                  >{{ t('إعادة ضبط', 'Reset') }}</UiButton
                >
              </div>
              <UiTable
                :columns="sessionColumns"
                :rows="filteredSessions as unknown as Record<string, unknown>[]"
                row-key="id"
                :loading="opsBusy"
                :loading-label="common.loading"
                :empty-title="messages.emptySessions"
              >
                <template #cell-voucher_uuid="{ row }"
                  ><bdi>{{ row.voucher_uuid ?? row.voucher_id ?? '—' }}</bdi></template
                >
                <template #cell-network_id="{ row }">
                  <p>
                    {{
                      row.network_name ??
                      networks?.find((network) => network.id === row.network_id)?.name ??
                      `#${row.network_id}`
                    }}
                  </p>
                  <bdi v-if="row.nas_identifier" class="text-xs text-slate-500">{{
                    row.nas_identifier
                  }}</bdi>
                </template>
                <template #cell-started_at_utc="{ row }">{{
                  typeof row.started_at_utc === 'string'
                    ? formatDateTime(
                        /^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test(row.started_at_utc)
                          ? row.started_at_utc.replace(' ', 'T') + 'Z'
                          : row.started_at_utc,
                        locale,
                      )
                    : '—'
                }}</template>
                <template #cell-last_accepted_seconds="{ row }">{{
                  typeof row.last_accepted_seconds === 'number' &&
                  Number.isSafeInteger(row.last_accepted_seconds)
                    ? formatDuration(row.last_accepted_seconds, locale)
                    : '—'
                }}</template>
                <template #cell-last_accepted_octets="{ row }">{{
                  typeof row.last_accepted_octets === 'number' &&
                  Number.isSafeInteger(row.last_accepted_octets)
                    ? formatDecimalGb(row.last_accepted_octets)
                    : '—'
                }}</template>
                <template #cell-state="{ row }">
                  <StatusBadge
                    :tone="row.state === 'ACTIVE' ? 'success' : 'warning'"
                    :label="String(row.state)"
                  />
                  <p v-if="row.terminate_cause" class="mt-1 text-xs text-slate-500">
                    <bdi>{{ row.terminate_cause }}</bdi>
                  </p>
                </template>
                <template #cell-action="{ row }">
                  <UiButton
                    v-if="canAccessSupport && ['ACTIVE', 'STALE'].includes(String(row.state))"
                    :data-testid="`disconnect-session-${row.id}`"
                    variant="danger"
                    size="sm"
                    @click="disconnectTargetSessionId = Number(row.id)"
                  >
                    {{ messages.disconnectButton }}
                  </UiButton>
                </template>
              </UiTable>
            </div>

            <div v-if="canAccessFinance" class="space-y-2">
              <h3 class="text-sm font-semibold text-slate-900">
                {{ messages.entitlementsHeading }}
              </h3>
              <UiTable
                :columns="entitlementColumns"
                :rows="entitlements as unknown as Record<string, unknown>[]"
                row-key="id"
                :loading="opsBusy"
                :loading-label="common.loading"
                :empty-title="messages.emptyEntitlements"
              >
                <template #cell-net_partner_amount="{ row }">
                  {{ formatMoney(String(row.net_partner_amount), String(row.currency_code)) }}
                </template>
              </UiTable>
            </div>
          </div>

          <div v-if="canAccessFinance" class="mt-4 space-y-2">
            <h3 class="text-sm font-semibold">
              {{
                services
                  ? locale === 'ar'
                    ? 'كشوف التسوية (بيانات الخادم)'
                    : 'Settlement statements (server data)'
                  : ''
              }}
            </h3>
            <UiAlert
              v-if="settlementRefreshError"
              tone="warning"
              :message="
                locale === 'ar'
                  ? 'تعذر تحديث كشوف التسوية، أعد المزامنة.'
                  : 'Settlement data could not be refreshed. Sync again.'
              "
            />
            <div
              v-for="statement in settlementStatements"
              :key="statement.id"
              class="grid gap-2 rounded-lg border p-3 text-sm sm:grid-cols-4"
            >
              <p>{{ statement.period_code }} / #{{ statement.partner_id }}</p>
              <p>
                {{ locale === 'ar' ? 'الصافي المستحق' : 'Net payable' }}:
                {{ formatMoney(statement.net_payable_amount, statement.currency_code) }}
              </p>
              <p>
                {{ locale === 'ar' ? 'المسدد' : 'Paid' }}:
                {{
                  statement.paid_amount === undefined
                    ? '—'
                    : formatMoney(statement.paid_amount, statement.currency_code)
                }}
              </p>
              <p>
                {{ locale === 'ar' ? 'المتبقي' : 'Outstanding' }}:
                {{
                  statement.outstanding_balance === undefined
                    ? '—'
                    : formatMoney(statement.outstanding_balance, statement.currency_code)
                }}
              </p>
            </div>
          </div>
          <UiConfirmDialog
            :open="disconnectTargetSessionId !== null"
            :title="messages.disconnectConfirmTitle"
            :message="messages.disconnectConfirmDescription"
            :confirm-label="messages.disconnectButton"
            :cancel-label="common.closeMenu"
            tone="danger"
            :loading="opsBusy"
            @cancel="disconnectTargetSessionId = null"
            @confirm="confirmDisconnectSession"
          />
        </BaseCard>

        <PackageVisualTierManagerPanel
          v-if="authToken && showSection('finance') && canManagePackageTiers"
          :auth-token="authToken"
          :locale="locale"
        />
        <FinanceSection
          v-if="(authToken || activeSection === 'finance') && showSection('finance')"
          :auth-token="authToken"
          :can-access-finance="canAccessFinance"
          :can-execute-settlement-payments="canExecuteSettlementPayments"
          :locale="locale"
          @payment-recorded="refreshSettlementStatements"
        />

        <CustomerManagementPanel
          v-if="authToken && activeSection === 'customers' && canAccessCustomerAdministration"
          :auth-token="authToken"
          :locale="locale"
        />

        <SupportSection
          v-if="(authToken || activeSection === 'support') && showSection('support')"
          :auth-token="authToken"
          :can-access-support="canAccessSupport"
          :can-mutate-session="canAccessSupport"
          :can-reconcile-session="canManageNetworks"
          :locale="locale"
        />

        <PartnerSupportReviewPanel
          v-if="authToken && canAccessSupport && activeSection === 'support'"
          :token="authToken"
          :locale="locale"
        />

        <OnboardingAdminPanel
          v-if="authToken && canManageNetworks && activeSection === 'requests'"
          :auth-token="authToken"
          :locale="locale"
          :can-publish-legal="canManageIdentity !== false"
        />

        <GeneralManagerBrandingPanel
          v-if="authToken && activeSection === 'settings' && canManageBranding"
          :auth-token="authToken"
          :locale="locale"
        />
        <SettingsAuditPanel
          v-if="authToken && activeSection === 'settings'"
          :auth-token="authToken"
          :locale="locale"
          :can-manage-system="canManageIdentity !== false"
          @locale-change="emit('locale-change', $event)"
        />

        <RouterReviewPanel
          v-if="authToken && canManageNetworks && activeSection === 'router-reviews'"
          :auth-token="authToken"
          :locale="locale"
        />

        <MonitorSection
          v-if="
            (authToken || activeSection === 'monitor') && showSection('monitor') && canAccessMonitor
          "
          :auth-token="authToken"
          :can-manage-login-pages="canManageNetworks"
          :can-read-metrics="canReadMonitorMetrics"
          :can-read-backup-status="canReadMonitorBackups"
          :locale="locale"
        />

        <BaseCard
          v-if="showSection('identity')"
          data-testid="identity-admin-card"
          :title="messages.identityTitle"
          :subtitle="messages.identitySubtitle"
        >
          <UiAlert
            v-if="canManageIdentity === false"
            tone="warning"
            :message="messages.unauthorizedNotice"
          />

          <template v-else>
            <UiForm @submit="submitCreateAccount">
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <UiInput
                  id="admin-account-name"
                  v-model="name"
                  :label="messages.nameLabel"
                  :placeholder="messages.nameLabel"
                  required
                />
                <UiInput
                  id="admin-account-username"
                  v-model="accountUsername"
                  :label="t('اسم المستخدم', 'Username')"
                  :hint="t('3–64 حرفًا إنجليزيًا أو رقمًا.', '3–64 English letters or digits.')"
                  :minlength="3"
                  dir="ltr"
                  required
                />
                <UiInput
                  id="admin-account-email"
                  v-model="email"
                  type="email"
                  dir="ltr"
                  :label="messages.emailLabel"
                  :placeholder="messages.emailLabel"
                  required
                />
                <UiInput
                  id="admin-account-password"
                  v-model="password"
                  type="password"
                  dir="ltr"
                  :minlength="10"
                  :label="messages.passwordLabel"
                  :placeholder="messages.passwordLabel"
                  required
                />
                <UiSelect
                  id="admin-account-role"
                  v-model="roleSlug"
                  :label="messages.roleLabel"
                  :options="roleOptions"
                />
                <UiInput
                  id="admin-account-phone"
                  v-model="accountPhone"
                  type="tel"
                  autocomplete="tel"
                  :label="t('رقم الهاتف', 'Phone number')"
                  :hint="
                    t(
                      'رقم يمني محلي أو دولي مع رمز الدولة',
                      'Yemeni mobile or international country code',
                    )
                  "
                  dir="ltr"
                  :required="roleSlug === 'customer_account'"
                />
                <UiInput
                  v-if="isPartnerAccount"
                  id="admin-account-partner-id"
                  v-model="accountPartnerId"
                  type="number"
                  :label="locale === 'ar' ? 'معرف الشبكة الشريكة' : 'Partner ID'"
                  required
                />
              </div>

              <div class="flex flex-wrap gap-2">
                <UiButton type="submit" variant="primary" :loading="busy">
                  {{ messages.createAccountButton }}
                </UiButton>
                <UiButton
                  type="button"
                  variant="secondary"
                  :disabled="busy"
                  @click="loadIdentityData('first')"
                >
                  {{ messages.loadAccountsButton }}
                </UiButton>
              </div>
            </UiForm>

            <UiAlert v-if="feedback" tone="success" :message="feedback" class="mt-4" />
            <UiAlert v-if="error" tone="danger" :message="error" class="mt-4" />

            <div class="mt-4">
              <UiTable
                :columns="accountColumns"
                :rows="users as unknown as Record<string, unknown>[]"
                row-key="id"
                :loading="busy"
                :loading-label="common.loading"
                :empty-title="messages.emptyAccounts"
              >
                <template #cell-status="{ row }">
                  <div class="flex flex-wrap items-center justify-end gap-2">
                    <StatusBadge
                      :tone="row.status === 'ACTIVE' ? 'success' : 'warning'"
                      :label="`${Array.isArray(row.roles) ? row.roles.join(', ') : ''} (${String(row.status)})`"
                    />
                    <UiButton
                      v-if="
                        !Array.isArray(row.roles) ||
                        !row.roles.some((role) =>
                          ['customer', 'customer_account'].includes(String(role)),
                        )
                      "
                      type="button"
                      size="sm"
                      variant="secondary"
                      data-testid="toggle-account-status"
                      :disabled="busy"
                      @click="toggleAccountStatus(row)"
                    >
                      {{
                        row.status === 'ACTIVE'
                          ? locale === 'ar'
                            ? 'تعليق'
                            : 'Suspend'
                          : locale === 'ar'
                            ? 'تفعيل'
                            : 'Activate'
                      }}
                    </UiButton>
                  </div>
                </template>
              </UiTable>
              <div
                v-if="userPageCursors.length > 1 || nextUserPageCursor !== null"
                class="mt-3 flex flex-wrap items-center gap-2"
              >
                <UiButton
                  type="button"
                  variant="secondary"
                  :disabled="busy || userPageCursors.length < 2"
                  @click="loadIdentityData('previous')"
                >
                  {{ t('السابق', 'Previous') }}
                </UiButton>
                <span role="status">{{ t('الصفحة', 'Page') }} {{ userPageCursors.length }}</span>
                <UiButton
                  type="button"
                  variant="secondary"
                  :disabled="busy || nextUserPageCursor === null"
                  @click="loadIdentityData('next')"
                >
                  {{ t('التالي', 'Next') }}
                </UiButton>
              </div>
            </div>
            <AdministrativeRecoveryPanel
              v-if="authToken"
              :auth-token="authToken"
              :locale="locale"
            />
          </template>
        </BaseCard>

        <RouterProvisioningPanel
          v-if="authToken && canManageNetworks && showSection('operations')"
          :auth-token="authToken"
          :locale="locale"
        />

        <VoucherStockPanel
          v-if="authToken && showSection('operations') && canAccessFinance"
          :auth-token="authToken"
          :locale="locale"
          :can-approve="canAccessFinance"
          :refresh-version="stockRefresh"
        />

        <Phase22ServicesPanel
          v-if="showSection('operations')"
          :auth-token="authToken"
          :locale="locale"
          :can-access-finance="canAccessFinance"
          :services="services"
          :common="common"
        />

        <LoginPageManagementPanel
          v-if="showSection('login-pages') && canManageNetworks"
          :locale="locale"
          :auth-token="authToken"
        />

        <BackupAndRecoveryPanel
          v-if="showSection('backups') && canManageNetworks"
          :locale="locale"
          :auth-token="authToken"
        />

        <SystemUpdaterPanel
          v-if="showSection('monitor') && canManageIdentity !== false"
          :auth-token="authToken"
          :authorized="true"
        />
      </div>
    </template>
  </div>
</template>

<script setup lang="ts">
import { computed, ref } from 'vue';
import {
  createAdminNetwork,
  createAdminUser,
  createAdminVoucherBatch,
  disconnectAdminSession,
  fetchAdminArchives,
  fetchAdminEntitlements,
  fetchAdminPartners,
  fetchAdminRoles,
  fetchAdminSessions,
  fetchAdminSessionStats,
  fetchAdminUsers,
  fetchServiceHealth,
  type AdminPartnerItem,
  type AdminRole,
  type AdminUser,
  type ArchiveRecordItem,
  type EntitlementItem,
  type HealthStatus,
  type RoamingSessionItem,
  type SessionStats,
} from '../api/client';
import BaseCard from '../components/BaseCard.vue';
import LaunchReadinessCard from '../components/admin/LaunchReadinessCard.vue';
import VoucherStockPanel from '../components/admin/VoucherStockPanel.vue';
import ScreenDesignUploaderPanel from '../components/admin/ScreenDesignUploaderPanel.vue';
import PortalSettingsAndTermsPanel from '../components/admin/PortalSettingsAndTermsPanel.vue';
import PartnerRegistrationsPanel from '../components/admin/PartnerRegistrationsPanel.vue';
import SystemUpdaterPanel from '../components/admin/SystemUpdaterPanel.vue';
import LoginPageManagementPanel from '../components/admin/LoginPageManagementPanel.vue';
import BackupAndRecoveryPanel from '../components/admin/BackupAndRecoveryPanel.vue';
import Phase22ServicesPanel from '../components/operations/Phase22ServicesPanel.vue';
import FinanceSection from '../components/finance/FinanceSection.vue';
import MonitorSection from '../components/monitor/MonitorSection.vue';
import SupportSection from '../components/support/SupportSection.vue';
import MetricTile from '../components/MetricTile.vue';
import StatusBadge from '../components/StatusBadge.vue';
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
} from '../components/ui';
import { MESSAGES, type Locale, type Messages } from '../i18n/messages';
import type { AdminSectionId } from '../router';
import { formatMoney, formatNumber } from '../utils/formatters';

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
    canAccessFinance?: boolean;
    canAccessSupport?: boolean;
    canAccessMonitor?: boolean;
  }>(),
  {
    common: () => MESSAGES.en.common,
    services: () => MESSAGES.en.services,
    locale: 'ar',
    authToken: undefined,
    activeSection: undefined,
    canAccessAdminPortal: true,
    canManageIdentity: undefined,
    canAccessFinance: true,
    canAccessSupport: true,
    canAccessMonitor: true,
  },
);

const emit = defineEmits<{
  (e: 'select-section', section: AdminSectionId): void;
}>();

const adminSections = computed<Array<{ id: AdminSectionId; label: string }>>(() => [
  { id: 'operations', label: props.messages.tabOperations },
  { id: 'finance', label: props.messages.tabFinance },
  { id: 'support', label: props.messages.tabSupport },
  { id: 'monitor', label: props.messages.tabMonitor },
  { id: 'identity', label: props.messages.tabIdentity },
  { id: 'login-pages', label: props.messages.tabLoginPages },
  { id: 'backups', label: props.messages.tabBackups },
]);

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
const opsBusy = ref(false);
const opsFeedback = ref<string | null>(null);
const opsError = ref<string | null>(null);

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
const name = ref('');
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
  { key: 'voucher_id', label: 'Voucher', numeric: true, hideOnMobile: true },
  { key: 'state', label: props.common.status },
  { key: 'action', label: '', align: 'end' },
]);

const entitlementColumns = computed<TableColumn[]>(() => [
  { key: 'id', label: 'ID', numeric: true },
  { key: 'partner_id', label: props.messages.partnerIdLabel, numeric: true },
  { key: 'net_payable_amount', label: props.messages.currencyLabel, numeric: true, align: 'end' },
]);

const accountColumns = computed<TableColumn[]>(() => [
  { key: 'name', label: props.messages.nameLabel },
  { key: 'email', label: props.messages.emailLabel, hideOnMobile: true },
  { key: 'status', label: props.common.status, align: 'end' },
]);

async function refreshAdminOperations() {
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
      fetchAdminSessionStats(props.authToken),
      fetchAdminPartners(props.authToken),
      fetchAdminSessions(props.authToken),
      fetchAdminEntitlements(props.authToken),
      fetchAdminArchives(props.authToken),
    ]);
    health.value = h;
    sessionStats.value = stats;
    partners.value = prts;
    sessions.value = sess;
    entitlements.value = ents;
    archives.value = archs;
  } catch {
    opsError.value = props.messages.accountActionError;
  } finally {
    opsBusy.value = false;
  }
}

async function submitCreateNetwork() {
  if (!props.authToken) {
    opsError.value = props.messages.unauthorizedNotice;
    return;
  }
  opsBusy.value = true;
  opsError.value = null;
  opsFeedback.value = null;

  try {
    await createAdminNetwork(props.authToken, {
      partner_id: Number.parseInt(newNetworkPartnerId.value, 10),
      code: newNetworkCode.value.trim(),
      name: newNetworkName.value.trim(),
    });
    newNetworkCode.value = '';
    newNetworkName.value = '';
    opsFeedback.value = props.messages.networkCreatedSuccess;
  } catch {
    opsError.value = props.messages.accountActionError;
  } finally {
    opsBusy.value = false;
  }
}

async function submitCreateBatch() {
  if (!props.authToken) {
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
  if (!props.authToken || disconnectTargetSessionId.value === null) {
    return;
  }
  const targetId = disconnectTargetSessionId.value;
  opsBusy.value = true;
  opsError.value = null;
  opsFeedback.value = null;

  try {
    await disconnectAdminSession(props.authToken, targetId, 'ADMIN_AUTHORIZED_DISCONNECT');
    sessions.value = sessions.value.map((s) =>
      s.id === targetId ? { ...s, state: 'DISCONNECT_REQUESTED' } : s,
    );
    opsFeedback.value = props.messages.disconnectSuccess;
  } catch {
    opsError.value = props.messages.accountActionError;
  } finally {
    disconnectTargetSessionId.value = null;
    opsBusy.value = false;
  }
}

async function loadIdentityData() {
  if (!props.authToken) {
    error.value = props.messages.unauthorizedNotice;
    return;
  }
  busy.value = true;
  error.value = null;
  try {
    const [fetchedRoles, fetchedUsers] = await Promise.all([
      fetchAdminRoles(props.authToken),
      fetchAdminUsers(props.authToken),
    ]);
    roles.value = fetchedRoles;
    users.value = fetchedUsers;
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
  busy.value = true;
  error.value = null;
  feedback.value = null;
  try {
    const created = await createAdminUser(props.authToken, {
      name: name.value.trim(),
      email: email.value.trim(),
      password: password.value,
      role_slug: roleSlug.value,
      ...(isPartnerAccount.value ? { partner_id: Number(accountPartnerId.value) } : {}),
    });
    users.value = [...users.value, created];
    name.value = '';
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
</script>

<template>
  <div class="space-y-6">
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
        aria-label="Unified Administration Sections"
        data-testid="admin-section-nav"
        class="wr-no-print flex flex-wrap gap-2"
      >
        <button
          v-for="sec in adminSections"
          :key="sec.id"
          type="button"
          :data-admin-section="sec.id"
          :aria-current="activeSection === sec.id ? 'page' : undefined"
          class="rounded-lg px-3 py-1.5 text-xs font-semibold transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary"
          :class="
            activeSection === sec.id
              ? 'bg-slate-900 text-white shadow-sm'
              : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-100'
          "
          @click="emit('select-section', sec.id)"
        >
          {{ sec.label }}
        </button>
      </nav>

      <BaseCard
        v-if="showSection('operations')"
        :title="messages.title"
        :subtitle="messages.subtitle"
      >
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
          <div class="grid flex-1 grid-cols-1 gap-3 sm:grid-cols-3">
            <MetricTile
              :label="messages.healthTitle"
              :value="
                health
                  ? `${health.status.toUpperCase()} (${health.database})`
                  : 'MariaDB + Laravel 12 + FreeRADIUS'
              "
            />
            <MetricTile
              :label="messages.currencyLabel"
              :value="health ? `${health.default_currency} (DECIMAL 18,4)` : 'YER (DECIMAL 18,4)'"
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
          class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4"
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
          <MetricTile :label="messages.archivesMetric" :value="formatNumber(archives.length)" />
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2">
          <UiAlert tone="info" :message="messages.lifecycleRule" class="flex-1" />
          <UiButton
            v-if="authToken"
            data-testid="admin-refresh-ops"
            variant="secondary"
            size="sm"
            :loading="opsBusy"
            @click="refreshAdminOperations"
          >
            {{ messages.refreshOpsButton }}
          </UiButton>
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

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
          <div class="rounded-xl border border-slate-200 p-4">
            <h3 class="mb-3 text-sm font-semibold text-slate-900">
              {{ messages.createNetworkHeading }}
            </h3>
            <UiForm data-testid="admin-create-network-form" @submit="submitCreateNetwork">
              <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <UiInput
                  id="admin-net-partner-id"
                  v-model="newNetworkPartnerId"
                  type="number"
                  dir="ltr"
                  :label="messages.partnerIdLabel"
                  required
                />
                <UiInput
                  id="admin-net-code"
                  v-model="newNetworkCode"
                  dir="ltr"
                  :label="messages.networkCodeLabel"
                  required
                />
                <UiInput
                  id="admin-net-name"
                  v-model="newNetworkName"
                  :label="messages.networkNameLabel"
                  required
                />
              </div>
              <UiButton type="submit" variant="primary" size="sm" :loading="opsBusy">
                {{ messages.createNetworkButton }}
              </UiButton>
            </UiForm>
          </div>

          <div class="rounded-xl border border-slate-200 p-4">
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

        <div class="mt-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
          <div class="space-y-2">
            <h3 class="text-sm font-semibold text-slate-900">{{ messages.sessionsHeading }}</h3>
            <UiTable
              :columns="sessionColumns"
              :rows="sessions as unknown as Record<string, unknown>[]"
              row-key="id"
              :loading="opsBusy"
              :loading-label="common.loading"
              :empty-title="messages.emptySessions"
            >
              <template #cell-state="{ row }">
                <StatusBadge
                  :tone="row.state === 'ACTIVE' ? 'success' : 'warning'"
                  :label="String(row.state)"
                />
              </template>
              <template #cell-action="{ row }">
                <UiButton
                  v-if="row.state === 'ACTIVE'"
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

          <div class="space-y-2">
            <h3 class="text-sm font-semibold text-slate-900">{{ messages.entitlementsHeading }}</h3>
            <UiTable
              :columns="entitlementColumns"
              :rows="entitlements as unknown as Record<string, unknown>[]"
              row-key="id"
              :loading="opsBusy"
              :loading-label="common.loading"
              :empty-title="messages.emptyEntitlements"
            >
              <template #cell-net_payable_amount="{ row }">
                {{
                  formatMoney(
                    String(row.net_payable_amount ?? row.gross_amount ?? '0'),
                    String(row.currency ?? 'YER'),
                  )
                }}
              </template>
            </UiTable>
          </div>
        </div>

        <UiConfirmDialog
          :open="disconnectTargetSessionId !== null"
          :title="messages.disconnectConfirmTitle"
          :message="messages.disconnectConfirmDescription"
          :confirm-label="messages.disconnectButton"
          :cancel-label="common.closeMenu"
          tone="danger"
          @cancel="disconnectTargetSessionId = null"
          @confirm="confirmDisconnectSession"
        />
      </BaseCard>

      <FinanceSection
        v-if="(authToken || activeSection === 'finance') && showSection('finance')"
        :auth-token="authToken"
        :can-access-finance="canAccessFinance"
      />

      <SupportSection
        v-if="(authToken || activeSection === 'support') && showSection('support')"
        :auth-token="authToken"
        :can-access-support="canAccessSupport"
        :can-mutate-session="canAccessSupport"
      />

      <MonitorSection
        v-if="
          (authToken || activeSection === 'monitor') && showSection('monitor') && canAccessMonitor
        "
        :auth-token="authToken"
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
                @click="loadIdentityData"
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
                <StatusBadge
                  :tone="row.status === 'ACTIVE' ? 'success' : 'warning'"
                  :label="`${Array.isArray(row.roles) ? row.roles.join(', ') : ''} (${String(row.status)})`"
                />
              </template>
            </UiTable>
          </div>
        </template>
      </BaseCard>

      <LaunchReadinessCard
        v-if="authToken && showSection('operations')"
        :auth-token="authToken"
        :locale="locale"
        class="mb-4"
      />
      <VoucherStockPanel
        v-if="authToken && showSection('operations')"
        :auth-token="authToken"
        :locale="locale"
        :can-approve="canAccessFinance"
        :refresh-version="stockRefresh"
      />

      <Phase22ServicesPanel
        v-if="showSection('operations')"
        :auth-token="authToken"
        :locale="locale"
        :services="services"
        :common="common"
      />

      <ScreenDesignUploaderPanel
        v-if="showSection('login-pages')"
        :locale="locale"
        :auth-token="authToken"
        :authorized="canAccessAdminPortal !== false"
      />

      <PortalSettingsAndTermsPanel
        v-if="showSection('login-pages')"
        :locale="locale"
        :auth-token="authToken"
        :authorized="canManageIdentity !== false"
      />

      <LoginPageManagementPanel
        v-if="showSection('login-pages')"
        :locale="locale"
        :auth-token="authToken"
      />

      <BackupAndRecoveryPanel
        v-if="showSection('backups')"
        :locale="locale"
        :auth-token="authToken"
      />

      <PartnerRegistrationsPanel
        v-if="showSection('identity')"
        :locale="locale"
        :auth-token="authToken"
        :authorized="canManageIdentity !== false"
      />

      <SystemUpdaterPanel
        v-if="showSection('monitor')"
        :auth-token="authToken"
        :authorized="canManageIdentity !== false"
      />
    </template>
  </div>
</template>

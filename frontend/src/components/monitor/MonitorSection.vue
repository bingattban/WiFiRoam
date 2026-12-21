<script setup lang="ts">
import { computed, ref } from 'vue';
import {
  executeLoginPageOperation,
  fetchAdminAccountingDiagnostics,
  fetchAdminRouters,
  fetchAdminSessionStats,
  fetchBackupStatus,
  fetchRouterLoginPageDetail,
  fetchServiceHealth,
  previewLoginPageProfile,
  type AccountingDiagnosticsResponse,
  type BackupStatusResponse,
  type HealthStatus,
  type LoginPageProfileItem,
  type PartnerRouterItem,
  type SessionStats,
} from '../../api/client';
import BaseCard from '../BaseCard.vue';
import MetricTile from '../MetricTile.vue';
import StatusBadge from '../StatusBadge.vue';
import { UiAlert, UiButton, UiTable, type TableColumn } from '../ui';
import { formatNumber } from '../../utils/formatters';

const props = defineProps<{
  authToken?: string;
}>();

const health = ref<HealthStatus | null>(null);
const healthCheckError = ref<string | null>(null);
const routers = ref<PartnerRouterItem[]>([]);
const sessionStats = ref<SessionStats | null>(null);
const accountingDiag = ref<AccountingDiagnosticsResponse | null>(null);
const backupStatus = ref<BackupStatusResponse | null>(null);
const lastCheckedAt = ref<string | null>(null);
const loading = ref(false);

// Router Detail — Login Page Management (LP-01)
const selectedRouter = ref<PartnerRouterItem | null>(null);
const routerLoginProfiles = ref<LoginPageProfileItem[]>([]);
const routerLoginHistory = ref<Record<string, unknown>[]>([]);
const routerLpLoading = ref(false);
const routerLpError = ref<string | null>(null);
const routerLpFeedback = ref<string | null>(null);
const routerLpPreviewDiff = ref<string>('');

const STALE_THRESHOLD_MS = 10 * 60 * 1000;

function observationFreshness(
  lastContactUtc: string | null,
): 'VERIFIED_CURRENT' | 'STALE' | 'UNKNOWN' {
  if (!lastContactUtc) {
    return 'UNKNOWN';
  }
  const ts = Date.parse(lastContactUtc);
  if (Number.isNaN(ts)) {
    return 'UNKNOWN';
  }
  return Date.now() - ts > STALE_THRESHOLD_MS ? 'STALE' : 'VERIFIED_CURRENT';
}

const routerColumns: TableColumn[] = [
  { key: 'nas_identifier', label: 'NAS Identifier', numeric: true },
  { key: 'availability_state', label: 'Connectivity' },
  { key: 'freshness', label: 'Observation' },
  { key: 'actions', label: 'Login Page', align: 'end' },
];

const enrichedRouters = computed(() =>
  routers.value.map((r) => ({
    ...r,
    freshness: observationFreshness(r.last_verified_contact_utc),
  })),
);

const appHealthLabel = computed(() => {
  if (healthCheckError.value) {
    return 'OFFLINE / ERROR';
  }
  if (!health.value) {
    return 'UNKNOWN (Not Checked)';
  }
  return `${health.value.status.toUpperCase()} / DB: ${health.value.database.toUpperCase()}`;
});

const backupStatusLabel = computed(() => {
  if (!backupStatus.value) {
    return 'UNVERIFIED (Awaiting Live Backup Run)';
  }
  const snaps = backupStatus.value.snapshots ?? [];
  const localOk =
    (backupStatus.value.retained_verified_count ?? 0) > 0 ||
    snaps.some((snap) => snap.local_status === 'VERIFIED');
  const extOk = snaps.some((snap) => snap.external_status === 'VERIFIED');
  if (localOk && extOk) {
    return 'VERIFIED (Local + External)';
  }
  if (localOk) {
    return 'LOCAL VERIFIED / EXTERNAL PENDING';
  }
  return 'UNVERIFIED (No Verified Backup Yet)';
});

async function refreshMonitor() {
  loading.value = true;
  healthCheckError.value = null;

  try {
    health.value = await fetchServiceHealth();
  } catch {
    health.value = null;
    healthCheckError.value = 'Health endpoint unreachable or degraded — never showing mock green.';
  }

  if (props.authToken) {
    const [rtrs, stats, diag, bkp] = await Promise.allSettled([
      fetchAdminRouters(props.authToken),
      fetchAdminSessionStats(props.authToken),
      fetchAdminAccountingDiagnostics(props.authToken),
      fetchBackupStatus(props.authToken),
    ]);
    if (rtrs.status === 'fulfilled') routers.value = rtrs.value;
    if (stats.status === 'fulfilled') sessionStats.value = stats.value;
    if (diag.status === 'fulfilled') accountingDiag.value = diag.value;
    if (bkp.status === 'fulfilled') backupStatus.value = bkp.value;
  }

  lastCheckedAt.value = new Date().toISOString();
  loading.value = false;
}

async function openRouterLoginPageDetail(router: PartnerRouterItem): Promise<void> {
  if (!props.authToken) return;
  selectedRouter.value = router;
  routerLpLoading.value = true;
  routerLpError.value = null;
  routerLpFeedback.value = null;
  routerLpPreviewDiff.value = '';
  try {
    const detail = await fetchRouterLoginPageDetail(props.authToken, router.id);
    routerLoginProfiles.value = detail.profiles ?? [];
    routerLoginHistory.value = detail.history ?? [];
  } catch (err) {
    routerLpError.value = err instanceof Error ? err.message : 'ROUTER_LOGIN_PAGE_LOAD_FAILED';
    routerLoginProfiles.value = [];
    routerLoginHistory.value = [];
  } finally {
    routerLpLoading.value = false;
  }
}

async function handleRouterProfilePreview(profile: LoginPageProfileItem): Promise<void> {
  if (!props.authToken) return;
  routerLpLoading.value = true;
  routerLpError.value = null;
  routerLpFeedback.value = null;
  try {
    const preview = await previewLoginPageProfile(
      props.authToken,
      profile.id,
      0,
      undefined,
      profile.button_visible,
    );
    routerLpPreviewDiff.value = preview.diff_preview;
    routerLpFeedback.value = `Preview generated for profile ${profile.profile_name} (no router mutation).`;
  } catch (err) {
    routerLpError.value = err instanceof Error ? err.message : 'PREVIEW_FAILED';
  } finally {
    routerLpLoading.value = false;
  }
}

async function handleRouterProfileOp(
  profile: LoginPageProfileItem,
  operation:
    | 'ADD'
    | 'UPDATE'
    | 'MOVE'
    | 'HIDE'
    | 'SHOW'
    | 'REMOVE'
    | 'RESTORE_PREVIOUS'
    | 'RESTORE_ORIGINAL'
    | 'VERIFY',
): Promise<void> {
  if (!props.authToken || !selectedRouter.value) return;
  routerLpLoading.value = true;
  routerLpError.value = null;
  routerLpFeedback.value = null;
  try {
    await executeLoginPageOperation(props.authToken, profile.id, {
      operation_type: operation,
      idempotency_key: `router-detail-${profile.id}-${operation}-${Date.now()}`,
    });
    routerLpFeedback.value = `Executed ${operation} on profile ${profile.profile_name}.`;
    await openRouterLoginPageDetail(selectedRouter.value);
  } catch (err) {
    routerLpError.value = err instanceof Error ? err.message : 'OPERATION_FAILED';
  } finally {
    routerLpLoading.value = false;
  }
}
</script>

<template>
  <BaseCard
    data-testid="monitor-section-card"
    title="Wi-Fi Roam Monitor | مراقبة الخدمة والبنية التحتية (A39)"
    subtitle="Live router connectivity, application/DB health, unresolved sessions, and stale-vs-current telemetry differentiation."
  >
    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
      <UiAlert
        :tone="healthCheckError ? 'danger' : 'info'"
        :message="
          healthCheckError
            ? healthCheckError
            : 'Honest telemetry rule: offline or unchecked services report ERROR or UNKNOWN rather than mock green.'
        "
        class="flex-1"
      />
      <UiButton
        data-testid="monitor-refresh-btn"
        variant="secondary"
        size="sm"
        :loading="loading"
        @click="refreshMonitor"
      >
        Check Live Health
      </UiButton>
    </div>

    <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <MetricTile
        data-testid="monitor-app-health"
        label="App & Database Health"
        :value="appHealthLabel"
      />
      <MetricTile
        label="Unresolved / Uncertain Sessions"
        :value="sessionStats ? formatNumber(sessionStats.uncertain_sessions_count) : 'UNKNOWN'"
      />
      <MetricTile
        label="Accounting Missing Stops"
        :value="accountingDiag ? formatNumber(accountingDiag.missing_stop_count ?? 0) : 'UNKNOWN'"
      />
      <MetricTile
        data-testid="monitor-backup-status"
        label="Backup Verification"
        :value="backupStatusLabel"
      />
    </div>

    <UiTable
      data-testid="monitor-routers-table"
      :columns="routerColumns"
      :rows="enrichedRouters as unknown as Record<string, unknown>[]"
      row-key="id"
      :loading="loading"
      empty-title="No router telemetry loaded yet."
    >
      <template #cell-availability_state="{ row }">
        <StatusBadge
          :tone="
            row.availability_state === 'ONLINE'
              ? 'success'
              : row.availability_state === 'OFFLINE'
                ? 'danger'
                : 'neutral'
          "
          :label="String(row.availability_state)"
        />
      </template>
      <template #cell-freshness="{ row }">
        <StatusBadge
          :tone="
            row.freshness === 'VERIFIED_CURRENT'
              ? 'success'
              : row.freshness === 'STALE'
                ? 'warning'
                : 'neutral'
          "
          :label="String(row.freshness)"
        />
      </template>
      <template #cell-actions="{ row }">
        <UiButton
          :data-testid="`router-login-page-btn-${row.id}`"
          variant="secondary"
          size="sm"
          :disabled="!authToken || routerLpLoading"
          @click="openRouterLoginPageDetail(row as unknown as PartnerRouterItem)"
        >
          Login Page
        </UiButton>
      </template>
    </UiTable>

    <!-- Router Detail — Login Page Management Section (LP-01) -->
    <div
      v-if="selectedRouter"
      data-testid="router-detail-login-page"
      class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-4 space-y-3"
    >
      <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
          <h4 class="text-sm font-semibold text-slate-900">
            Router Detail — Login Page | تفاصيل صفحة الدخول ({{ selectedRouter.nas_identifier }})
          </h4>
          <p class="text-xs text-slate-600">
            Shared central Network Connector service, permissions, and audit trail (LP-01).
          </p>
        </div>
        <UiButton variant="secondary" size="sm" @click="selectedRouter = null">Close</UiButton>
      </div>

      <UiAlert v-if="routerLpError" tone="danger" :message="routerLpError" />
      <UiAlert v-if="routerLpFeedback" tone="success" :message="routerLpFeedback" />

      <div
        v-if="routerLoginProfiles.length === 0 && !routerLpLoading"
        class="text-xs text-slate-500"
      >
        No qualified HotSpot profiles recorded for this router yet.
      </div>

      <div
        v-for="prof in routerLoginProfiles"
        :key="prof.id"
        class="rounded-lg border border-slate-200 bg-white p-3 space-y-2"
      >
        <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
          <div>
            <span class="font-mono font-semibold" dir="ltr">{{ prof.profile_name }}</span>
            <span class="ms-2 text-slate-500">
              Desired: <code dir="ltr">{{ prof.desired_release_tag ?? '-' }}</code> | Observed:
              <code dir="ltr">{{ prof.observed_release_tag ?? '-' }}</code>
            </span>
          </div>
          <StatusBadge
            :label="prof.deployment_status"
            :tone="
              prof.deployment_status === 'INSTALLED_AND_VERIFIED'
                ? 'success'
                : ['FAILED', 'UNRECOVERED', 'ROLLBACK_FAILED'].includes(prof.deployment_status)
                  ? 'danger'
                  : ['DRIFT_DETECTED', 'PENDING', 'UNVERIFIED'].includes(prof.deployment_status)
                    ? 'warning'
                    : 'info'
            "
          />
        </div>

        <UiAlert
          v-if="
            ['FAILED', 'DRIFT_DETECTED', 'UNRECOVERED', 'ROLLBACK_FAILED'].includes(
              prof.deployment_status,
            )
          "
          :tone="prof.deployment_status === 'DRIFT_DETECTED' ? 'warning' : 'danger'"
          :message="`LP-04 Alert (${prof.profile_name}): ${prof.deployment_status}. Verify or restore from verified snapshot.`"
        />

        <div class="flex flex-wrap gap-1.5">
          <UiButton
            size="sm"
            variant="secondary"
            :disabled="routerLpLoading"
            @click="handleRouterProfilePreview(prof)"
          >
            Preview
          </UiButton>
          <UiButton
            size="sm"
            variant="primary"
            :disabled="routerLpLoading"
            @click="handleRouterProfileOp(prof, 'ADD')"
          >
            Add Button
          </UiButton>
          <UiButton
            size="sm"
            variant="secondary"
            :disabled="routerLpLoading"
            @click="handleRouterProfileOp(prof, 'UPDATE')"
          >
            Update
          </UiButton>
          <UiButton
            size="sm"
            variant="secondary"
            :disabled="routerLpLoading"
            @click="handleRouterProfileOp(prof, 'MOVE')"
          >
            Move
          </UiButton>
          <UiButton
            size="sm"
            variant="secondary"
            :disabled="routerLpLoading"
            @click="handleRouterProfileOp(prof, prof.button_visible ? 'HIDE' : 'SHOW')"
          >
            {{ prof.button_visible ? 'Hide' : 'Show' }}
          </UiButton>
          <UiButton
            size="sm"
            variant="secondary"
            :disabled="routerLpLoading"
            @click="handleRouterProfileOp(prof, 'VERIFY')"
          >
            Verify Compatibility
          </UiButton>
          <UiButton
            size="sm"
            variant="secondary"
            :disabled="routerLpLoading"
            @click="handleRouterProfileOp(prof, 'RESTORE_PREVIOUS')"
          >
            Restore Previous
          </UiButton>
          <UiButton
            size="sm"
            variant="danger"
            :disabled="routerLpLoading"
            @click="handleRouterProfileOp(prof, 'REMOVE')"
          >
            Remove Button
          </UiButton>
          <UiButton
            size="sm"
            variant="danger"
            :disabled="routerLpLoading"
            @click="handleRouterProfileOp(prof, 'RESTORE_ORIGINAL')"
          >
            Restore Original
          </UiButton>
        </div>
      </div>

      <pre
        v-if="routerLpPreviewDiff"
        data-testid="router-detail-lp-diff"
        class="max-h-36 overflow-auto rounded bg-slate-900 p-2 text-xs text-emerald-300"
        dir="ltr"
        >{{ routerLpPreviewDiff }}</pre>

      <div v-if="routerLoginHistory.length > 0" class="text-xs text-slate-600">
        Operation history entries: {{ routerLoginHistory.length }}
      </div>
    </div>
  </BaseCard>
</template>

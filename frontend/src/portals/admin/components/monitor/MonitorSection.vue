<script setup lang="ts">
import { computed, ref } from 'vue';
import { Activity, RefreshCw, TriangleAlert } from 'lucide-vue-next';
import {
  executeLoginPageOperation,
  fetchAdminAccountingDiagnostics,
  fetchAdminOperationsMetrics,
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
  type OperationsMetricsResponse,
  type PartnerRouterItem,
  type SessionStats,
} from '../../../../api/client';
import BaseCard from '../../../../components/BaseCard.vue';
import MetricTile from '../../../../components/MetricTile.vue';
import StatusBadge from '../../../../components/StatusBadge.vue';
import {
  UiAlert,
  UiButton,
  UiInput,
  UiSelect,
  UiTable,
  type TableColumn,
} from '../../../../components/ui';
import { formatDateTime, formatNumber } from '../../../../utils/formatters';

const props = withDefaults(
  defineProps<{
    authToken?: string;
    canManageLoginPages?: boolean;
    canReadMetrics?: boolean;
    canReadBackupStatus?: boolean;
    locale?: 'ar' | 'en';
  }>(),
  { locale: 'en', canReadMetrics: true, canReadBackupStatus: true },
);
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);

const health = ref<HealthStatus | null>(null);
const healthCheckError = ref<string | null>(null);
const routers = ref<PartnerRouterItem[]>([]);
const sessionStats = ref<SessionStats | null>(null);
const accountingDiag = ref<AccountingDiagnosticsResponse | null>(null);
const backupStatus = ref<BackupStatusResponse | null>(null);
const opsMetrics = ref<OperationsMetricsResponse | null>(null);
const lastCheckedAt = ref<string | null>(null);
const loading = ref(false);
const refreshWarning = ref(false);
const alertSearch = ref('');
const severityFilter = ref('');
const alerts = computed(() =>
  Array.isArray(opsMetrics.value?.alerts) ? opsMetrics.value.alerts : [],
);
const filteredAlerts = computed(() =>
  alerts.value.filter(
    (alert) =>
      (!severityFilter.value || alert.severity === severityFilter.value) &&
      [alert.code, alert.message, alert.message_ar, alert.category].some((v) =>
        String(v ?? '')
          .toLocaleLowerCase()
          .includes(alertSearch.value.trim().toLocaleLowerCase()),
      ),
  ),
);
const alertColumns = computed<TableColumn[]>(() => [
  { key: 'message', label: t('التنبيه والدليل', 'Alert / evidence') },
  { key: 'severity', label: t('الخطورة', 'Severity') },
  { key: 'category', label: t('الفئة', 'Category'), hideOnMobile: true },
  { key: 'state', label: t('الحالة', 'State') },
]);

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
  if (Number.isNaN(ts) || ts > Date.now() + 60_000) {
    return 'UNKNOWN';
  }
  return Date.now() - ts > STALE_THRESHOLD_MS ? 'STALE' : 'VERIFIED_CURRENT';
}

const routerColumns = computed<TableColumn[]>(() => [
  { key: 'nas_identifier', label: 'NAS Identifier', numeric: true },
  { key: 'availability_state', label: t('الاتصال', 'Connectivity') },
  { key: 'freshness', label: t('الرصد', 'Observation') },
  ...(props.canManageLoginPages === false
    ? []
    : [{ key: 'actions', label: t('صفحة الدخول', 'Login Page'), align: 'end' as const }]),
]);

const enrichedRouters = computed(() =>
  routers.value.map((r) => ({
    ...r,
    availability_state:
      r.availability_state === 'ONLINE' &&
      observationFreshness(r.last_verified_contact_utc) !== 'VERIFIED_CURRENT'
        ? 'UNKNOWN'
        : (r.availability_state ?? 'UNKNOWN'),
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
  if (
    snaps.some((snap) => snap.local_status === 'VERIFIED' && snap.external_status === 'VERIFIED')
  ) {
    return 'VERIFIED (Local + External)';
  }
  if (localOk) {
    return 'LOCAL VERIFIED / EXTERNAL PENDING';
  }
  return 'UNVERIFIED (No Verified Backup Yet)';
});

async function refreshMonitor() {
  if (loading.value) return;
  loading.value = true;
  refreshWarning.value = false;
  healthCheckError.value = null;

  try {
    health.value = await fetchServiceHealth();
  } catch {
    health.value = null;
    healthCheckError.value = 'Health endpoint unreachable or degraded — never showing mock green.';
  }

  if (props.authToken) {
    const [rtrs, stats, diag, bkp, metricsRes] = await Promise.allSettled([
      fetchAdminRouters(props.authToken),
      fetchAdminSessionStats(props.authToken),
      fetchAdminAccountingDiagnostics(props.authToken),
      props.canReadBackupStatus ? fetchBackupStatus(props.authToken) : Promise.resolve(null),
      props.canReadMetrics ? fetchAdminOperationsMetrics(props.authToken) : Promise.resolve(null),
    ]);
    routers.value = rtrs.status === 'fulfilled' ? rtrs.value : [];
    sessionStats.value = stats.status === 'fulfilled' ? stats.value : null;
    accountingDiag.value = diag.status === 'fulfilled' ? diag.value : null;
    backupStatus.value = bkp.status === 'fulfilled' ? bkp.value : null;
    opsMetrics.value = metricsRes.status === 'fulfilled' ? metricsRes.value : null;
    refreshWarning.value = [rtrs, stats, diag, bkp, metricsRes].some(
      (result) => result.status === 'rejected',
    );
  }

  lastCheckedAt.value = new Date().toISOString();
  loading.value = false;
}

async function openRouterLoginPageDetail(router: PartnerRouterItem): Promise<void> {
  if (!props.authToken || props.canManageLoginPages === false) return;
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
      profile.desired_release_id ?? undefined,
      profile.placement_anchor || undefined,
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
    const result = await executeLoginPageOperation(props.authToken, profile.id, {
      operation_type: operation,
      idempotency_key: `router-detail-${profile.id}-${operation}-${Date.now()}`,
      expected_observed_content_hash: profile.observed_content_hash || undefined,
      expected_observed_release_id: profile.observed_release_id || undefined,
      release_id: profile.desired_release_id || undefined,
    });
    await openRouterLoginPageDetail(selectedRouter.value);
    if (['INSTALLED_AND_VERIFIED', 'RESTORED_AND_VERIFIED'].includes(result.job.status))
      routerLpFeedback.value = `${operation}: ${result.job.status}`;
    else routerLpError.value = `${operation}: ${result.job.status}. No verified success reported.`;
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
    :title="t('مركز العمليات والمراقبة', 'Operations & monitoring center')"
    :subtitle="
      t(
        'اتصال الموجهات وصحة التطبيق وقاعدة البيانات والجلسات غير المحسومة وأدلة الرصد.',
        'Router connectivity, application/DB health, unresolved sessions and observation evidence.',
      )
    "
  >
    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
      <UiAlert
        :tone="healthCheckError ? 'danger' : 'info'"
        :message="
          healthCheckError
            ? healthCheckError
            : t(
                'الخدمات غير المتحقق منها تُعرض كحالة غير معروفة.',
                'Unchecked services report UNKNOWN rather than presumed success.',
              )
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
        <RefreshCw :size="16" aria-hidden="true" /> {{ t('تحديث الرصد', 'Check Live Health') }}
      </UiButton>
    </div>

    <UiAlert
      v-if="refreshWarning"
      tone="warning"
      :message="
        t(
          'تعذر التحقق من بعض بيانات الرصد؛ لا تعرض كمعلومات حالية.',
          'Some telemetry could not be verified. Results from failed sources are not displayed as current.',
        )
      "
      class="mb-4"
    />
    <div class="mb-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <MetricTile
        data-testid="monitor-app-health"
        :label="t('صحة التطبيق وقاعدة البيانات', 'App & Database Health')"
        :value="appHealthLabel"
      />
      <MetricTile
        :label="t('الجلسات غير المحسومة', 'Unresolved / Uncertain Sessions')"
        :value="sessionStats ? formatNumber(sessionStats.uncertain_sessions_count) : 'UNKNOWN'"
      />
      <MetricTile
        :label="
          t('سجلات المحاسبة غير المحسومة (أحدث 100)', 'Unresolved accounting records (latest 100)')
        "
        :value="
          accountingDiag ? formatNumber(accountingDiag.unresolved_sessions.length) : 'UNKNOWN'
        "
      />
      <MetricTile
        v-if="canReadBackupStatus"
        data-testid="monitor-backup-status"
        :label="t('التحقق من النسخ الاحتياطي', 'Backup Verification')"
        :value="backupStatusLabel"
      />
    </div>

    <div v-if="canReadMetrics" class="mb-5 space-y-3" data-testid="monitor-active-alerts">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="flex items-center gap-2 text-base font-semibold">
          <TriangleAlert :size="19" class="text-amber-700" aria-hidden="true" />
          {{ t('التنبيهات التشغيلية', 'Active operational alerts') }}
        </h3>
        <span v-if="opsMetrics?.observed_at_utc" class="text-xs text-slate-500"
          >{{ t('وقت الرصد:', 'Observed:') }}
          {{ formatDateTime(opsMetrics.observed_at_utc, locale) }}</span
        >
      </div>
      <div v-if="opsMetrics?.backup?.binlog_rpo_state" class="text-xs text-slate-600" dir="ltr">
        Binlog RPO: {{ opsMetrics.backup.binlog_rpo_state }}
      </div>
      <div class="grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_180px_auto]">
        <UiInput
          id="monitor-alert-search"
          v-model="alertSearch"
          type="search"
          :label="t('بحث في التنبيهات', 'Search alerts')"
        />
        <UiSelect
          id="monitor-alert-severity"
          v-model="severityFilter"
          :label="t('الخطورة', 'Severity')"
          :options="[
            { value: '', label: t('الكل', 'All') },
            { value: 'critical', label: t('حرج', 'Critical') },
            { value: 'warning', label: t('تحذير', 'Warning') },
            { value: 'info', label: t('معلومات', 'Info') },
          ]"
        />
        <UiButton
          variant="secondary"
          @click="
            alertSearch = '';
            severityFilter = '';
          "
          >{{ t('إعادة ضبط', 'Reset') }}</UiButton
        >
      </div>
      <UiTable
        :columns="alertColumns"
        :rows="
          filteredAlerts.map((alert) => ({
            ...alert,
            row_id: alert.dedup_key ?? alert.code,
          })) as unknown as Record<string, unknown>[]
        "
        row-key="row_id"
        :loading="loading"
        :empty-title="
          Array.isArray(opsMetrics?.alerts)
            ? t('لا توجد تنبيهات مطابقة.', 'No matching alerts.')
            : t('لا تتوفر بيانات التنبيهات بعد.', 'Alert telemetry not yet available.')
        "
      >
        <template #cell-message="{ row }">
          <p class="font-mono font-semibold" dir="ltr">{{ row.code }}</p>
          <p class="mt-1 text-sm">
            {{ locale === 'ar' ? (row.message_ar ?? row.message) : row.message }}
          </p>
        </template>
        <template #cell-severity="{ row }"
          ><StatusBadge
            :tone="
              row.severity === 'critical'
                ? 'danger'
                : row.severity === 'warning'
                  ? 'warning'
                  : 'info'
            "
            :label="String(row.severity).toUpperCase()"
        /></template>
        <template #cell-state="{ row }">{{ row.state ?? '—' }}</template>
      </UiTable>
    </div>

    <h3 class="mb-3 flex items-center gap-2 text-base font-semibold">
      <Activity :size="18" aria-hidden="true" class="text-teal-700" />
      {{ t('رصد الموجهات', 'Router observations') }}
    </h3>
    <UiTable
      data-testid="monitor-routers-table"
      :columns="routerColumns"
      :rows="enrichedRouters as unknown as Record<string, unknown>[]"
      row-key="id"
      :loading="loading"
      :empty-title="t('بيانات رصد الموجهات غير متوفرة.', 'No router telemetry loaded yet.')"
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
          v-if="canManageLoginPages !== false"
          :data-testid="`router-login-page-btn-${row.id}`"
          variant="secondary"
          size="sm"
          :disabled="!authToken || routerLpLoading"
          @click="openRouterLoginPageDetail(row as unknown as PartnerRouterItem)"
        >
          {{ t('صفحة الدخول', 'Login Page') }}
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
        <UiButton variant="secondary" size="sm" @click="selectedRouter = null">{{
          t('إغلاق', 'Close')
        }}</UiButton>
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
            :disabled="true"
            title="Choose placement in the central Login Pages panel"
          >
            Move (central panel)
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

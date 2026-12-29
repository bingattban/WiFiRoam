<script setup lang="ts">
import { computed, ref } from 'vue';
import { Cloud, DatabaseBackup, ShieldCheck } from 'lucide-vue-next';
import {
  completeGoogleDriveOAuth,
  disconnectGoogleDrive,
  fetchBackupStatus,
  initiateGoogleDriveOAuth,
  refreshGoogleDriveQuota,
  runBackupRecoveryDrill,
  shipBinlogCheckpoint,
  triggerManualBackup,
  updateBackupPolicy,
  verifyBackupSnapshot,
  type BackupStatusResponse,
} from '../../../../api/client';
import BaseCard from '../../../../components/BaseCard.vue';
import StatusBadge from '../../../../components/StatusBadge.vue';
import { UiAlert, UiButton, UiInput, UiSelect } from '../../../../components/ui';
import type { Locale } from '../../../../i18n/messages';
import { formatDateTime, formatNumber } from '../../../../utils/formatters';

const props = withDefaults(
  defineProps<{
    locale?: Locale;
    authToken?: string;
  }>(),
  {
    locale: 'ar',
    authToken: undefined,
  },
);

const isAr = computed(() => props.locale === 'ar');
const loading = ref(false);
const pendingOAuthState = ref('');
const oauthAuthCode = ref('');
const oauthFolderId = ref('');
const errorMessage = ref('');
const successMessage = ref('');
const statusData = ref<BackupStatusResponse | null>(null);
const snapshotSearch = ref('');
const snapshotVerification = ref('');
const filteredSnapshots = computed(() =>
  (statusData.value?.snapshots ?? []).filter(
    (snap) =>
      (!snapshotVerification.value ||
        (snapshotVerification.value === 'LOCAL' && snap.local_status === 'VERIFIED') ||
        (snapshotVerification.value === 'EXTERNAL' && snap.external_status === 'VERIFIED') ||
        (snapshotVerification.value === 'PENDING' && snap.external_status !== 'VERIFIED')) &&
      [snap.filename, snap.snapshot_uuid, snap.id].some((value) =>
        String(value).toLocaleLowerCase().includes(snapshotSearch.value.trim().toLocaleLowerCase()),
      ),
  ),
);
const localBackupLabel = computed(() => {
  if (!statusData.value) return isAr.value ? 'غير متحقق' : 'Unverified';
  return statusData.value.retained_verified_count > 0
    ? isAr.value
      ? 'نسخ محلية محققة'
      : 'Verified local copies'
    : isAr.value
      ? 'لا نسخة محققة'
      : 'No verified copy';
});
const externalBackupLabel = computed(() => {
  if (!statusData.value) return isAr.value ? 'غير متحقق' : 'Unverified';
  if (statusData.value.snapshots.some((snap) => snap.external_status === 'VERIFIED'))
    return isAr.value ? 'نسخة خارجية محققة' : 'Verified external copy';
  return isAr.value ? 'لا نسخة خارجية محققة' : 'No verified external copy';
});

const autoEnabled = ref(true);
const intervalHours = ref('6');
const maxRetainedSnapshots = ref('20');
const binlogIntervalMinutes = ref('15');

async function loadStatus(): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  try {
    const data = await fetchBackupStatus(props.authToken);
    if (!data?.policy || !data.google_drive || !Array.isArray(data.snapshots))
      throw new Error('BACKUP_STATUS_UNVERIFIED');
    statusData.value = data;
    autoEnabled.value = data.policy.auto_enabled;
    intervalHours.value = String(data.policy.interval_hours);
    maxRetainedSnapshots.value = String(data.policy.max_retained_snapshots);
    binlogIntervalMinutes.value = String(data.policy.binlog_shipping_interval_minutes);
  } catch (err) {
    statusData.value = null;
    errorMessage.value = err instanceof Error ? err.message : 'LOAD_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleSavePolicy(): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    await updateBackupPolicy(props.authToken, {
      auto_enabled: autoEnabled.value,
      interval_hours: Number(intervalHours.value),
      max_retained_snapshots: Math.min(20, Math.max(1, Number(maxRetainedSnapshots.value))),
      binlog_shipping_interval_minutes: Math.min(
        15,
        Math.max(1, Number(binlogIntervalMinutes.value)),
      ),
    });
    successMessage.value = isAr.value
      ? 'تم حفظ سياسة النسخ الاحتياطي بنجاح.'
      : 'Backup policy updated.';
    await loadStatus();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'POLICY_UPDATE_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleConnectGoogleDrive(): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    const res = await initiateGoogleDriveOAuth(props.authToken);
    pendingOAuthState.value = res.state;
    successMessage.value = isAr.value
      ? `رابط تفويض Google OAuth 2.0 جاهز (نطاق محدود drive.file): ${res.authorization_url}`
      : `Google OAuth 2.0 URL ready (narrow drive.file scope): ${res.authorization_url}`;
    await loadStatus();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'OAUTH_INIT_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleCompleteGoogleDriveOAuth(): Promise<void> {
  if (!props.authToken || !oauthAuthCode.value.trim() || !pendingOAuthState.value.trim()) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    await completeGoogleDriveOAuth(props.authToken, {
      code: oauthAuthCode.value.trim(),
      state: pendingOAuthState.value.trim(),
      folder_id: oauthFolderId.value.trim() || null,
    });
    oauthAuthCode.value = '';
    pendingOAuthState.value = '';
    successMessage.value = isAr.value
      ? 'تم إكمال ربط حساب Google Drive بنجاح.'
      : 'Google Drive OAuth 2.0 connection completed successfully.';
    await loadStatus();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'OAUTH_COMPLETE_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleDisconnectGoogleDrive(): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    await disconnectGoogleDrive(props.authToken);
    successMessage.value = isAr.value
      ? 'تم فصل حساب Google Drive بأمان دون حذف أي نسخ احتياطية سابقة.'
      : 'Disconnected Google Drive safely without deleting any existing backups.';
    await loadStatus();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'DISCONNECT_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleRefreshQuota(): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  try {
    await refreshGoogleDriveQuota(props.authToken);
    await loadStatus();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'QUOTA_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleTriggerBackup(): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    const snap = await triggerManualBackup(props.authToken);
    successMessage.value = isAr.value
      ? `تم إنشاء النسخة المشفرة ${snap.filename} (محلي: ${snap.local_status} | خارجي: ${snap.external_status}).`
      : `Created encrypted backup ${snap.filename} (local: ${snap.local_status} | external: ${snap.external_status}).`;
    await loadStatus();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'BACKUP_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleShipBinlog(): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    const cp = await shipBinlogCheckpoint(props.authToken);
    successMessage.value = isAr.value
      ? `تم تسجيل نقطة سجل ثنائي (Binlog) ${cp.binlog_file}:${cp.binlog_position}.`
      : `Recorded binlog checkpoint ${cp.binlog_file}:${cp.binlog_position}.`;
    await loadStatus();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'BINLOG_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleVerifySnapshot(snapshotId: number): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    await verifyBackupSnapshot(props.authToken, snapshotId);
    successMessage.value = isAr.value
      ? `تم التحقق من سلامة النسخة #${snapshotId} (SHA-256 وفك التشفير).`
      : `Verified snapshot #${snapshotId} (SHA-256 and decrypt test passed).`;
    await loadStatus();
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'VERIFY_FAILED';
  } finally {
    loading.value = false;
  }
}

async function handleRecoveryDrill(snapshotId: number): Promise<void> {
  if (!props.authToken) return;
  loading.value = true;
  errorMessage.value = '';
  successMessage.value = '';
  try {
    const drill = await runBackupRecoveryDrill(props.authToken, snapshotId);
    await loadStatus();
    if (drill.status === 'BLOCKED') {
      errorMessage.value = isAr.value
        ? 'تم التحقق من سلامة النسخة، لكن تمرين الاستعادة الفعلي يتطلب بيئة معزولة. لم يتم قياس RPO أو RTO.'
        : 'Snapshot integrity verified, but actual recovery requires an isolated environment. RPO and RTO were not measured.';
    } else {
      errorMessage.value = isAr.value
        ? 'لا توجد نتيجة استعادة معزولة مثبتة.'
        : 'No verified isolated recovery result is available.';
    }
  } catch (err) {
    errorMessage.value = err instanceof Error ? err.message : 'DRILL_FAILED';
  } finally {
    loading.value = false;
  }
}

const formattedQuota = computed(() => {
  const gd = statusData.value?.google_drive;
  if (!gd || gd.quota_unknown || gd.quota_available_bytes === null) {
    return isAr.value ? 'غير معروفة (يُتحقق عند الاتصال)' : 'Unknown (unverified)';
  }
  const availableGb = gd.quota_available_bytes / 1_000_000_000;
  return `${formatNumber(availableGb, 2)} GB`;
});
</script>

<template>
  <BaseCard
    data-testid="backup-recovery-panel"
    :title="isAr ? 'النسخ الاحتياطي والاستعادة (ADR-013)' : 'Backup & Recovery (ADR-013)'"
    :subtitle="
      isAr
        ? 'نسخ مشفرة كل 6 ساعات بحد أقصى 20 نسخة محققة، شحن السجلات الثنائية ≤15 دقيقة، وربط Google Drive عبر OAuth 2.0.'
        : 'Encrypted snapshots every 6h (max 20 verified), binlog shipping <=15m, and optional Google Drive OAuth 2.0.'
    "
  >
    <div class="flex flex-wrap justify-between gap-2 mb-4">
      <div class="flex flex-wrap gap-2">
        <UiButton
          data-testid="backup-trigger-btn"
          variant="primary"
          size="sm"
          :disabled="loading || !authToken"
          @click="handleTriggerBackup"
        >
          {{ isAr ? 'نسخة احتياطية فورية مشفرة' : 'Run Encrypted Backup Now' }}
        </UiButton>
        <UiButton
          data-testid="backup-binlog-btn"
          variant="secondary"
          size="sm"
          :disabled="loading || !authToken"
          @click="handleShipBinlog"
        >
          {{ isAr ? 'شحن نقطة Binlog (RPO ≤15m)' : 'Ship Binlog Checkpoint' }}
        </UiButton>
      </div>
      <UiButton
        data-testid="backup-refresh-btn"
        variant="secondary"
        size="sm"
        :disabled="loading || !authToken"
        @click="loadStatus"
      >
        {{ isAr ? 'تحديث' : 'Refresh' }}
      </UiButton>
    </div>

    <UiAlert v-if="errorMessage" tone="danger" :message="errorMessage" class="mb-3" />
    <UiAlert v-if="successMessage" tone="success" :message="successMessage" class="mb-3" />

    <div class="mb-4 grid gap-3 md:grid-cols-3" data-testid="backup-overview">
      <div class="rounded-lg border border-slate-200 p-4">
        <div class="flex items-center gap-2 text-sm text-slate-600">
          <DatabaseBackup class="text-teal-700" :size="20" aria-hidden="true" />
          {{ isAr ? 'النسخ المحلية' : 'Local backup' }}
        </div>
        <p class="mt-2 font-semibold">{{ localBackupLabel }}</p>
        <p class="mt-1 text-sm tabular-nums" dir="ltr">
          {{
            statusData
              ? formatNumber(statusData.retained_verified_count) +
                ' / ' +
                statusData.policy.max_retained_snapshots
              : '—'
          }}
        </p>
      </div>
      <div class="rounded-lg border border-slate-200 p-4">
        <div class="flex items-center gap-2 text-sm text-slate-600">
          <Cloud class="text-teal-700" :size="20" aria-hidden="true" />
          {{ isAr ? 'النسخ الخارجية المستقلة' : 'Independent external backup' }}
        </div>
        <p class="mt-2 font-semibold">{{ externalBackupLabel }}</p>
        <p class="mt-1 text-xs text-slate-500">
          {{
            isAr
              ? 'لا يكفي ربط الحساب لاعتبار النسخة محققة.'
              : 'An OAuth connection alone does not verify a backup.'
          }}
        </p>
      </div>
      <div class="rounded-lg border border-slate-200 p-4">
        <div class="flex items-center gap-2 text-sm text-slate-600">
          <ShieldCheck class="text-teal-700" :size="20" aria-hidden="true" />
          {{ isAr ? 'أهداف الاستمرارية' : 'Continuity targets' }}
        </div>
        <p class="mt-2 font-semibold tabular-nums" dir="ltr">
          {{
            statusData
              ? `RPO ≤ ${statusData.policy.rpo_target_minutes}m · RTO ≤ ${statusData.policy.rto_target_minutes}m`
              : '—'
          }}
        </p>
        <p class="mt-1 text-xs text-slate-500">
          {{
            isAr
              ? 'القياس الفعلي يحتاج تمرين استعادة معزول.'
              : 'Actual measurement requires an isolated recovery drill.'
          }}
        </p>
      </div>
    </div>
    <div class="grid gap-4 md:grid-cols-2 mb-4">
      <!-- Google Drive OAuth Card -->
      <div
        class="rounded-lg border border-slate-200 p-4 space-y-2"
        data-testid="backup-gdrive-card"
      >
        <div class="flex items-center justify-between">
          <h4 class="text-sm font-semibold">
            {{
              isAr ? 'وجهة Google Drive الخارجية (OAuth 2.0)' : 'External Google Drive (OAuth 2.0)'
            }}
          </h4>
          <StatusBadge
            :label="statusData?.google_drive.status ?? 'UNKNOWN'"
            :tone="statusData?.google_drive.status === 'CONNECTED' ? 'success' : 'neutral'"
          />
        </div>
        <p class="text-xs text-slate-600">
          {{ isAr ? 'الحساب المرتبط:' : 'Connected Account:' }}
          <span class="font-mono" dir="ltr">{{
            statusData?.google_drive.account_email_masked ?? '-'
          }}</span>
        </p>
        <p class="text-xs text-slate-600" data-testid="backup-quota-label">
          {{ isAr ? 'المساحة المتاحة:' : 'Available Quota:' }} {{ formattedQuota }}
        </p>
        <p class="text-xs text-slate-500">
          {{
            isAr
              ? 'فصل الحساب أو تغييره لا يحذف أي نسخ احتياطية محفوظة مسبقاً.'
              : 'Disconnecting or changing account never deletes previously stored backups.'
          }}
        </p>
        <div class="flex flex-wrap gap-2 pt-1">
          <UiButton
            data-testid="gdrive-connect-btn"
            variant="primary"
            size="sm"
            :disabled="loading || !authToken"
            @click="handleConnectGoogleDrive"
          >
            {{
              statusData?.google_drive.status === 'CONNECTED'
                ? isAr
                  ? 'تغيير حساب Google Drive'
                  : 'Change Google Drive Account'
                : isAr
                  ? 'ربط Google Drive'
                  : 'Connect Google Drive'
            }}
          </UiButton>
          <UiButton
            v-if="statusData?.google_drive.status === 'CONNECTED'"
            data-testid="gdrive-disconnect-btn"
            variant="danger"
            size="sm"
            :disabled="loading"
            @click="handleDisconnectGoogleDrive"
          >
            {{ isAr ? 'فصل الحساب' : 'Disconnect' }}
          </UiButton>
          <UiButton
            variant="secondary"
            size="sm"
            :disabled="loading || !authToken"
            @click="handleRefreshQuota"
          >
            {{ isAr ? 'تحديث المساحة' : 'Refresh Quota' }}
          </UiButton>
        </div>
        <div
          v-if="pendingOAuthState"
          class="mt-2 space-y-2 rounded border border-slate-200 bg-slate-50 p-2"
          data-testid="gdrive-oauth-complete-form"
        >
          <UiInput
            id="gdrive-oauth-code"
            v-model="oauthAuthCode"
            :label="isAr ? 'رمز التفويض (OAuth Code)' : 'Authorization Code'"
            dir="ltr"
          />
          <UiInput
            id="gdrive-folder-id"
            v-model="oauthFolderId"
            :label="isAr ? 'معرف مجلد Google Drive (اختياري)' : 'Google Drive Folder ID (Optional)'"
            dir="ltr"
          />
          <UiButton
            data-testid="gdrive-complete-btn"
            variant="primary"
            size="sm"
            :disabled="loading || !oauthAuthCode.trim()"
            @click="handleCompleteGoogleDriveOAuth"
          >
            {{ isAr ? 'إكمال ربط Google Drive' : 'Complete Google Drive Link' }}
          </UiButton>
        </div>
      </div>

      <!-- Schedule & Retention Policy Card -->
      <div
        class="rounded-lg border border-slate-200 p-4 space-y-2"
        data-testid="backup-policy-card"
      >
        <h4 class="text-sm font-semibold">
          {{
            isAr ? 'الجدولة والاحتفاظ (الحد الأقصى 20 نسخة)' : 'Schedule & Retention (Max 20 Cap)'
          }}
        </h4>
        <label class="flex items-center gap-2 text-sm">
          <input v-model="autoEnabled" type="checkbox" />
          <span>{{ isAr ? 'تفعيل النسخ التلقائي' : 'Enable Automated Backups' }}</span>
        </label>
        <div class="grid grid-cols-3 gap-2">
          <UiInput
            id="backup-interval-hours"
            v-model="intervalHours"
            :label="isAr ? 'الفترة (ساعة)' : 'Interval (h)'"
          />
          <UiInput
            id="backup-max-retained"
            v-model="maxRetainedSnapshots"
            :label="isAr ? 'الحد الأقصى (≤20)' : 'Max Copies (<=20)'"
          />
          <UiInput
            id="backup-binlog-interval"
            v-model="binlogIntervalMinutes"
            :label="isAr ? 'Binlog (≤15د)' : 'Binlog (<=15m)'"
          />
        </div>
        <p class="text-xs text-slate-500">
          {{
            isAr
              ? 'أهداف الاستعادة: RPO ≤ 15 دقيقة | RTO ≤ 60 دقيقة'
              : 'Targets: RPO <= 15m | RTO <= 60m'
          }}
        </p>
        <UiButton
          data-testid="backup-save-policy-btn"
          variant="primary"
          size="sm"
          :disabled="loading || !authToken"
          @click="handleSavePolicy"
        >
          {{ isAr ? 'حفظ السياسة' : 'Save Policy' }}
        </UiButton>
      </div>
    </div>

    <h3 class="mb-3 mt-5 text-base font-semibold">
      {{ isAr ? 'أرشيف النسخ الاحتياطي' : 'Backup archive' }}
    </h3>
    <div class="mb-3 grid items-end gap-3 sm:grid-cols-[minmax(0,1fr)_220px_auto]">
      <UiInput
        id="backup-snapshot-search"
        v-model="snapshotSearch"
        type="search"
        :label="isAr ? 'البحث باسم الملف أو المعرف' : 'Search filename or ID'"
      />
      <UiSelect
        id="backup-snapshot-filter"
        v-model="snapshotVerification"
        :label="isAr ? 'حالة التحقق' : 'Verification'"
        :options="[
          { value: '', label: isAr ? 'الكل' : 'All' },
          { value: 'LOCAL', label: isAr ? 'محلي محقق' : 'Local verified' },
          { value: 'EXTERNAL', label: isAr ? 'خارجي محقق' : 'External verified' },
          { value: 'PENDING', label: isAr ? 'خارجي غير محقق' : 'External unverified' },
        ]"
      />
      <UiButton
        variant="secondary"
        @click="
          snapshotSearch = '';
          snapshotVerification = '';
        "
        >{{ isAr ? 'إعادة ضبط' : 'Reset' }}</UiButton
      >
    </div>
    <!-- Recent Snapshots Table (Separate Local vs External Status) -->
    <div class="overflow-x-auto rounded-lg border border-slate-200">
      <table class="w-full text-sm border-collapse">
        <thead>
          <tr class="border-b border-slate-200 bg-slate-50 text-start text-xs text-slate-500">
            <th class="py-2 px-2">
              {{ isAr ? 'اسم الملف (توقيت عدن + UTC)' : 'Filename (Asia/Aden + UTC)' }}
            </th>
            <th class="py-2 px-2">{{ isAr ? 'التحقق المحلي' : 'Local Status' }}</th>
            <th class="py-2 px-2">{{ isAr ? 'التحقق الخارجي' : 'External Status' }}</th>
            <th class="py-2 px-2">{{ isAr ? 'الوقت' : 'Created' }}</th>
            <th class="hidden py-2 px-2 sm:table-cell">
              {{ isAr ? 'الحجم والاحتفاظ' : 'Size / retention' }}
            </th>
            <th class="py-2 px-2">{{ isAr ? 'إجراءات' : 'Actions' }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="snap in filteredSnapshots" :key="snap.id" class="border-b border-slate-100">
            <td class="py-2 px-2 font-mono text-xs" dir="ltr">
              <p class="break-all">{{ snap.filename }}</p>
              <details v-if="snap.local_sha256" class="mt-1 text-slate-500">
                <summary class="cursor-pointer">SHA-256</summary>
                <p class="break-all">{{ snap.local_sha256 }}</p>
              </details>
            </td>
            <td class="py-2 px-2">
              <StatusBadge
                :label="snap.local_status"
                :tone="snap.local_status === 'VERIFIED' ? 'success' : 'warning'"
              />
            </td>
            <td class="py-2 px-2">
              <StatusBadge
                :label="snap.external_status"
                :tone="
                  snap.external_status === 'VERIFIED'
                    ? 'success'
                    : snap.external_status === 'FAILED'
                      ? 'danger'
                      : 'neutral'
                "
              />
            </td>
            <td class="py-2 px-2 text-xs">{{ formatDateTime(snap.started_at_utc, locale) }}</td>
            <td class="hidden py-2 px-2 text-xs sm:table-cell">
              <p dir="ltr">
                {{
                  Number.isSafeInteger(snap.size_bytes) && snap.size_bytes >= 0
                    ? formatNumber(snap.size_bytes / 1000000, 2) + ' MB'
                    : '—'
                }}
              </p>
              <p>
                {{
                  snap.is_retained
                    ? isAr
                      ? 'محتفظ بها'
                      : 'Retained'
                    : isAr
                      ? 'غير محتفظ بها'
                      : 'Not retained'
                }}
              </p>
            </td>
            <td class="py-2 px-2 flex flex-wrap gap-1">
              <UiButton
                size="sm"
                variant="secondary"
                :disabled="loading"
                @click="handleVerifySnapshot(snap.id)"
              >
                {{ isAr ? 'تحقق سلامة' : 'Verify' }}
              </UiButton>
              <UiButton
                size="sm"
                variant="primary"
                :disabled="loading"
                @click="handleRecoveryDrill(snap.id)"
              >
                {{ isAr ? 'فحص جاهزية الاستعادة' : 'Recovery Preflight' }}
              </UiButton>
            </td>
          </tr>
          <tr v-if="filteredSnapshots.length === 0">
            <td colspan="6" class="py-4 text-center text-slate-500">
              {{
                statusData
                  ? isAr
                    ? 'لا توجد نسخ مطابقة.'
                    : 'No matching backup snapshots.'
                  : isAr
                    ? 'لم يتم تحميل سجل النسخ.'
                    : 'Backup archive not loaded.'
              }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </BaseCard>
</template>

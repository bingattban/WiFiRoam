<script setup lang="ts">
import { Bell, Download, FileSpreadsheet, Printer, ShieldAlert } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import {
  fetchVerifiedExportFile,
  issueExportDownloadTicket,
  type ExportDownloadReceipt,
  enqueueAsyncReport,
  exportScopedReport,
  fetchExportJobStatus,
  fetchNotifications,
  fetchOperationsAnomalies,
  markNotificationRead,
  printVoucherBatch,
  type AnomalyVisibilityResponse,
  type AsyncExportEnqueueResponse,
  type ExportJobStatusResponse,
  type NotificationItem,
  type ScopedExportResponse,
  type VoucherPrintResponse,
} from '../../../../api/client';
import { MESSAGES, type Locale, type Messages } from '../../../../i18n/messages';
import { formatMoney, formatNumber } from '../../../../utils/formatters';
import BaseCard from '../../../../components/BaseCard.vue';
import MetricTile from '../../../../components/MetricTile.vue';
import StatusBadge from '../../../../components/StatusBadge.vue';
import {
  UiAlert,
  UiButton,
  UiInput,
  UiSelect,
  UiTable,
  type SelectOption,
  type TableColumn,
} from '../../../../components/ui';

const props = withDefaults(
  defineProps<{
    authToken?: string;
    locale?: Locale;
    canAccessFinance?: boolean;
    services?: Messages['services'];
    common?: Messages['common'];
  }>(),
  {
    authToken: undefined,
    locale: 'ar',
    canAccessFinance: false,
    services: () => MESSAGES.ar.services,
    common: () => MESSAGES.ar.common,
  },
);

const t = computed(() => props.services ?? MESSAGES[props.locale].services);

// 1. Notifications state
const notifications = ref<NotificationItem[]>([]);
const unreadCount = ref(0);
const notifBusy = ref(false);
const notifError = ref<string | null>(null);

// 2. Scoped & Async Report Exports state
const exportReportType = ref('consumption');
const exportFormat = ref<'PDF' | 'XLSX'>('PDF');
const exportDateFrom = ref('');
const exportDateTo = ref('');
const exportCurrency = ref('');
const isFinancialExport = computed(() =>
  ['sales', 'commissions', 'entitlements', 'statements'].includes(exportReportType.value),
);
const currencyOptions = computed<SelectOption[]>(() => [
  { value: '', label: props.locale === 'ar' ? 'كشف تلقائي لعملة واحدة' : 'Detect single currency' },
  ...['YER', 'SAR', 'USD'].map((code) => ({ value: code, label: code })),
]);
function reportFilters() {
  return {
    ...(exportDateFrom.value ? { date_from: exportDateFrom.value } : {}),
    ...(exportDateTo.value ? { date_to: exportDateTo.value } : {}),
    ...(isFinancialExport.value && exportCurrency.value
      ? { currency_code: exportCurrency.value }
      : {}),
  };
}

const exportBusy = ref(false);
const exportError = ref<string | null>(null);
const immediateExport = ref<ScopedExportResponse | null>(null);
let exportRevision = 0;
watch(
  () => props.authToken,
  () => {
    exportRevision++;
    immediateExport.value = null;
    asyncJob.value = null;
    asyncJobStatus.value = null;
    exportError.value = null;
    exportBusy.value = false;
  },
);
const asyncJob = ref<AsyncExportEnqueueResponse | null>(null);
const asyncJobStatus = ref<ExportJobStatusResponse | null>(null);

// 3. Voucher Batch Print & QR state
const printBatchId = ref('');
const printTemplate = ref<'STANDARD_GRID_A4' | 'THERMAL_80MM' | 'COMPACT_CARD'>('STANDARD_GRID_A4');
const printBusy = ref(false);
const printError = ref<string | null>(null);
const printResult = ref<VoucherPrintResponse | null>(null);

// 4. Anomaly Visibility state
const anomalies = ref<AnomalyVisibilityResponse | null>(null);
const anomalyBusy = ref(false);
const anomalyError = ref<string | null>(null);

const reportTypeOptions = computed<SelectOption[]>(() => [
  { value: 'consumption', label: t.value.reportTypeUsage },
  { value: 'user_activity', label: props.locale === 'ar' ? 'نشاط المستخدمين' : 'User activity' },
  { value: 'sessions', label: props.locale === 'ar' ? 'الجلسات' : 'Sessions' },
  ...(props.canAccessFinance
    ? [
        { value: 'statements', label: t.value.reportTypeSettlement },
        { value: 'sales', label: t.value.reportTypeSales },
        { value: 'commissions', label: props.locale === 'ar' ? 'العمولات' : 'Commissions' },
        { value: 'entitlements', label: props.locale === 'ar' ? 'المستحقات' : 'Entitlements' },
      ]
    : []),
]);
watch(
  () => props.canAccessFinance,
  () => {
    if (!props.canAccessFinance) {
      if (!reportTypeOptions.value.some((option) => option.value === exportReportType.value))
        exportReportType.value = 'consumption';
      exportRevision++;
      immediateExport.value = null;
      asyncJob.value = null;
      asyncJobStatus.value = null;
      exportBusy.value = false;
      exportError.value = null;
    }
  },
);
const formatOptions: SelectOption[] = [
  { value: 'PDF', label: 'PDF' },
  { value: 'XLSX', label: 'XLSX' },
];

const templateOptions = computed<SelectOption[]>(() => [
  { value: 'STANDARD_GRID_A4', label: t.value.templateA4 },
  { value: 'THERMAL_80MM', label: t.value.templateThermal },
  { value: 'COMPACT_CARD', label: t.value.templateCompact },
]);

const notificationColumns = computed<TableColumn[]>(() => [
  { key: 'title', label: t.value.colTitle },
  { key: 'category', label: t.value.colCategory, hideOnMobile: true },
  { key: 'delivery_status', label: t.value.colStatus, align: 'end' },
  { key: 'action', label: '', align: 'end' },
]);

const anomalyColumns = computed<TableColumn[]>(() => [
  { key: 'partner_name', label: t.value.colPartner },
  { key: 'reason_code', label: t.value.colReason, hideOnMobile: true },
  { key: 'held_net_partner_amount', label: t.value.colHeldAmount, numeric: true },
  { key: 'status', label: t.value.colStatus, align: 'end' },
]);

async function loadNotifications() {
  if (!props.authToken) {
    notifError.value = t.value.authRequired;
    return;
  }
  notifBusy.value = true;
  notifError.value = null;
  try {
    const res = await fetchNotifications(props.authToken);
    notifications.value = res.notifications;
    unreadCount.value = res.unread_count;
  } catch (err) {
    notifError.value = err instanceof Error ? err.message : t.value.requestFailed;
  } finally {
    notifBusy.value = false;
  }
}

async function handleMarkRead(notificationId: number) {
  if (!props.authToken) {
    return;
  }
  notifBusy.value = true;
  notifError.value = null;
  try {
    await markNotificationRead(props.authToken, notificationId);
    notifications.value = notifications.value.map((n) =>
      n.id === notificationId ? { ...n, read_at_utc: new Date().toISOString() } : n,
    );
    unreadCount.value = Math.max(0, unreadCount.value - 1);
  } catch (err) {
    notifError.value = err instanceof Error ? err.message : t.value.requestFailed;
  } finally {
    notifBusy.value = false;
  }
}

async function handleImmediateExport() {
  const token = props.authToken;
  if (
    !token ||
    exportBusy.value ||
    !reportTypeOptions.value.some((option) => option.value === exportReportType.value)
  )
    return;
  const revision = exportRevision;
  exportBusy.value = true;
  exportError.value = null;
  immediateExport.value = null;
  try {
    const result = await exportScopedReport(token, exportReportType.value, {
      format: exportFormat.value,
      ...reportFilters(),
    });
    if (token === props.authToken && revision === exportRevision) immediateExport.value = result;
  } catch (err) {
    if (revision === exportRevision)
      exportError.value =
        err instanceof Error && err.message === 'HTTP_422'
          ? props.locale === 'ar'
            ? 'تحقق من الفترة والعملة. الحد الأقصى للتصدير 10000 صف، ولا يمكن جمع عملات مختلفة.'
            : 'Check the date range and currency. Exports are limited to 10,000 rows and cannot combine currencies.'
          : err instanceof Error
            ? err.message
            : t.value.requestFailed;
  } finally {
    if (revision === exportRevision) exportBusy.value = false;
  }
}

function saveExport(file: Blob, receipt: ExportDownloadReceipt) {
  const objectUrl = URL.createObjectURL(file);
  const link = document.createElement('a');
  link.href = objectUrl;
  link.download = receipt.file_name.replace(/[^\p{L}\p{N}._ -]/gu, '_') || 'report';
  try {
    document.body.appendChild(link);
    link.click();
  } finally {
    link.remove();
    window.setTimeout(() => URL.revokeObjectURL(objectUrl), 1000);
  }
}

async function handleDownloadBackgroundExport() {
  const token = props.authToken,
    job = asyncJob.value,
    status = asyncJobStatus.value;
  if (
    !token ||
    !job ||
    status?.status !== 'COMPLETED' ||
    status.job_uuid !== job.job_uuid ||
    exportBusy.value
  )
    return;
  const revision = exportRevision;
  exportBusy.value = true;
  exportError.value = null;
  try {
    const receipt = await issueExportDownloadTicket(token, job.job_uuid);
    if (receipt.content_sha256 !== status.content_sha256)
      throw new Error('EXPORT_RECEIPT_MISMATCH');
    if (token !== props.authToken || revision !== exportRevision) return;
    const file = await fetchVerifiedExportFile(token, receipt);
    if (
      token === props.authToken &&
      revision === exportRevision &&
      asyncJob.value?.job_uuid === job.job_uuid
    )
      saveExport(file, receipt);
  } catch (err) {
    if (revision === exportRevision)
      exportError.value = err instanceof Error ? err.message : t.value.requestFailed;
  } finally {
    if (revision === exportRevision) exportBusy.value = false;
  }
}

async function handleDownloadExport() {
  const token = props.authToken,
    receipt = immediateExport.value;
  if (!token || !receipt || exportBusy.value) return;
  const revision = exportRevision;
  exportBusy.value = true;
  exportError.value = null;
  try {
    const file = await fetchVerifiedExportFile(token, receipt);
    if (
      token !== props.authToken ||
      revision !== exportRevision ||
      receipt !== immediateExport.value
    )
      return;
    saveExport(file, receipt);
  } catch (err) {
    if (revision === exportRevision)
      exportError.value = err instanceof Error ? err.message : t.value.requestFailed;
  } finally {
    if (revision === exportRevision) exportBusy.value = false;
  }
}

async function handleEnqueueAsyncExport() {
  const token = props.authToken;
  if (
    !token ||
    exportBusy.value ||
    !reportTypeOptions.value.some((option) => option.value === exportReportType.value)
  )
    return;
  const revision = exportRevision;
  exportBusy.value = true;
  exportError.value = null;
  try {
    const key = `ui-async-${exportReportType.value}-${exportFormat.value}-${Date.now()}`;
    const job = await enqueueAsyncReport(token, exportReportType.value, {
      format: exportFormat.value,
      ...reportFilters(),
      idempotency_key: key,
    });
    if (token === props.authToken && revision === exportRevision) {
      asyncJob.value = job;
      asyncJobStatus.value = null;
    }
  } catch (err) {
    if (revision === exportRevision)
      exportError.value =
        err instanceof Error && err.message === 'HTTP_422'
          ? props.locale === 'ar'
            ? 'تحقق من الفترة والعملة. الحد الأقصى للتصدير 10000 صف، ولا يمكن جمع عملات مختلفة.'
            : 'Check the date range and currency. Exports are limited to 10,000 rows and cannot combine currencies.'
          : err instanceof Error
            ? err.message
            : t.value.requestFailed;
  } finally {
    if (revision === exportRevision) exportBusy.value = false;
  }
}

async function handleCheckAsyncStatus() {
  const token = props.authToken,
    job = asyncJob.value;
  if (!token || !job || exportBusy.value) return;
  const revision = exportRevision;
  exportBusy.value = true;
  exportError.value = null;
  try {
    const status = await fetchExportJobStatus(token, job.job_uuid);
    if (
      token === props.authToken &&
      revision === exportRevision &&
      asyncJob.value?.job_uuid === job.job_uuid
    )
      asyncJobStatus.value = status;
  } catch (err) {
    if (revision === exportRevision)
      exportError.value = err instanceof Error ? err.message : t.value.requestFailed;
  } finally {
    if (revision === exportRevision) exportBusy.value = false;
  }
}

async function handlePrintVouchers() {
  if (!props.authToken) {
    printError.value = t.value.authRequired;
    return;
  }
  const parsedBatch = Number(printBatchId.value);
  if (!Number.isInteger(parsedBatch) || parsedBatch < 1) {
    printError.value = t.value.invalidBatchId;
    return;
  }
  printBusy.value = true;
  printError.value = null;
  try {
    printResult.value = await printVoucherBatch(props.authToken, {
      batch_id: parsedBatch,
      template: printTemplate.value,
      include_pdf: true,
      limit: 50,
    });
  } catch (err) {
    printError.value = err instanceof Error ? err.message : t.value.requestFailed;
  } finally {
    printBusy.value = false;
  }
}

async function loadAnomalies() {
  if (!props.authToken) {
    anomalyError.value = t.value.authRequired;
    return;
  }
  anomalyBusy.value = true;
  anomalyError.value = null;
  try {
    anomalies.value = await fetchOperationsAnomalies(props.authToken);
  } catch (err) {
    anomalyError.value = err instanceof Error ? err.message : t.value.requestFailed;
  } finally {
    anomalyBusy.value = false;
  }
}
</script>

<template>
  <section data-testid="phase22-services-panel" class="space-y-6">
    <!-- 1. Notifications Center -->
    <BaseCard :title="t.notificationsTitle" :subtitle="t.notificationsSubtitle">
      <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-2">
          <Bell class="h-4 w-4 text-wr-primary" aria-hidden="true" />
          <StatusBadge
            data-testid="unread-notifications-badge"
            :tone="unreadCount > 0 ? 'warning' : 'success'"
            :label="`${t.unreadLabel}: ${formatNumber(unreadCount)}`"
          />
        </div>
        <UiButton
          data-testid="load-notifications-btn"
          variant="secondary"
          size="sm"
          :loading="notifBusy"
          @click="loadNotifications"
        >
          {{ t.loadNotificationsButton }}
        </UiButton>
      </div>

      <UiAlert v-if="notifError" tone="danger" :message="notifError" class="mb-3" />

      <UiTable
        data-testid="notifications-table"
        :columns="notificationColumns"
        :rows="notifications as unknown as Record<string, unknown>[]"
        row-key="id"
        :loading="notifBusy"
        :loading-label="common.loading"
        :empty-title="t.emptyNotifications"
      >
        <template #cell-title="{ row }">
          {{
            locale === 'ar'
              ? String(row.title_ar ?? row.title_en ?? '-')
              : String(row.title_en ?? row.title_ar ?? '-')
          }}
        </template>
        <template #cell-delivery_status="{ row }">
          <StatusBadge
            :tone="row.read_at_utc ? 'neutral' : 'info'"
            :label="row.read_at_utc ? t.readStatus : String(row.delivery_status ?? t.unreadLabel)"
          />
        </template>
        <template #cell-action="{ row }">
          <UiButton
            v-if="!row.read_at_utc"
            :data-testid="`mark-read-${row.id}`"
            variant="ghost"
            size="sm"
            @click="handleMarkRead(Number(row.id))"
          >
            {{ t.markReadButton }}
          </UiButton>
        </template>
      </UiTable>
    </BaseCard>

    <!-- 2. Scoped & Background Report Exports -->
    <BaseCard :title="t.exportsTitle" :subtitle="t.exportsSubtitle">
      <div class="grid grid-cols-1 gap-3 md:grid-cols-4">
        <UiSelect
          id="phase22-export-report-type"
          v-model="exportReportType"
          :label="t.reportTypeLabel"
          :options="reportTypeOptions"
        />
        <UiSelect
          id="phase22-export-format"
          v-model="exportFormat"
          :label="t.formatLabel"
          :options="formatOptions"
        />
        <UiInput
          id="phase22-export-date-from"
          v-model="exportDateFrom"
          type="date"
          :label="locale === 'ar' ? 'من تاريخ (UTC)' : 'From date (UTC)'"
          :disabled="exportBusy"
        />
        <UiInput
          id="phase22-export-date-to"
          v-model="exportDateTo"
          type="date"
          :label="locale === 'ar' ? 'إلى تاريخ (UTC)' : 'To date (UTC)'"
          :disabled="exportBusy"
        />
        <UiSelect
          v-if="isFinancialExport"
          id="phase22-export-currency"
          v-model="exportCurrency"
          :label="locale === 'ar' ? 'عملة التقرير' : 'Report currency'"
          :options="currencyOptions"
          :disabled="exportBusy"
        />
        <div class="flex flex-wrap items-end gap-2 md:col-span-2">
          <UiButton
            data-testid="export-immediate-btn"
            variant="primary"
            size="sm"
            :loading="exportBusy"
            @click="handleImmediateExport"
          >
            <FileSpreadsheet class="h-4 w-4" aria-hidden="true" />
            <span>{{ t.exportNowButton }}</span>
          </UiButton>
          <UiButton
            data-testid="export-async-btn"
            variant="secondary"
            size="sm"
            :loading="exportBusy"
            @click="handleEnqueueAsyncExport"
          >
            {{ t.enqueueAsyncButton }}
          </UiButton>
          <UiButton
            v-if="asyncJob"
            data-testid="export-status-btn"
            variant="ghost"
            size="sm"
            :loading="exportBusy"
            @click="handleCheckAsyncStatus"
          >
            {{ t.checkJobStatusButton }}
          </UiButton>
        </div>
      </div>

      <UiAlert v-if="exportError" tone="danger" :message="exportError" class="mt-3" />

      <div
        v-if="immediateExport"
        data-testid="immediate-export-result"
        class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-emerald-200 bg-emerald-50/70 p-3 text-xs text-slate-800"
      >
        <div class="space-y-1">
          <p class="font-semibold">{{ immediateExport.file_name }}</p>
          <p class="font-mono text-[11px] text-slate-600">
            SHA-256: {{ immediateExport.content_sha256 }} | {{ t.rowsLabel }}:
            {{ formatNumber(immediateExport.row_count) }}
          </p>
        </div>
        <UiButton
          data-testid="export-download-link"
          variant="secondary"
          :loading="exportBusy"
          @click="handleDownloadExport"
        >
          <Download class="h-3.5 w-3.5" aria-hidden="true" />
          <span>{{ t.downloadExportButton }}</span>
        </UiButton>
      </div>

      <div
        v-if="asyncJob"
        data-testid="async-export-status"
        class="mt-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700"
      >
        <span class="font-semibold">{{ t.asyncJobLabel }}:</span>
        <span class="mx-1 font-mono">{{ asyncJob.job_uuid }}</span>
        <StatusBadge
          tone="info"
          :label="asyncJobStatus ? asyncJobStatus.status : asyncJob.status"
        />
        <UiButton
          v-if="asyncJobStatus?.status === 'COMPLETED'"
          data-testid="async-export-download"
          variant="secondary"
          size="sm"
          :loading="exportBusy"
          @click="handleDownloadBackgroundExport"
        >
          <Download class="h-3.5 w-3.5" aria-hidden="true" />
          {{ t.downloadExportButton }}
        </UiButton>
      </div>
    </BaseCard>

    <!-- 3. Voucher Card Printing & QR -->
    <BaseCard :title="t.printTitle" :subtitle="t.printSubtitle">
      <div class="grid grid-cols-1 gap-3 md:grid-cols-4">
        <UiInput
          id="phase22-print-batch-id"
          v-model="printBatchId"
          data-testid="print-batch-id-input"
          :label="t.batchIdLabel"
          placeholder="1"
        />
        <UiSelect
          id="phase22-print-template"
          v-model="printTemplate"
          :label="t.templateLabel"
          :options="templateOptions"
        />
        <div class="flex items-end md:col-span-2">
          <UiButton
            data-testid="print-vouchers-btn"
            variant="primary"
            size="sm"
            :loading="printBusy"
            @click="handlePrintVouchers"
          >
            <Printer class="h-4 w-4" aria-hidden="true" />
            <span>{{ t.generatePrintSheetButton }}</span>
          </UiButton>
        </div>
      </div>

      <UiAlert v-if="printError" tone="danger" :message="printError" class="mt-3" />

      <div
        v-if="printResult"
        data-testid="voucher-print-result"
        class="mt-4 space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-800"
      >
        <div class="flex flex-wrap items-center justify-between gap-2">
          <span class="font-semibold">
            {{ printResult.batch_code }} ({{ formatNumber(printResult.voucher_count) }})
          </span>
          <StatusBadge tone="success" :label="printResult.template" />
        </div>
        <p class="font-mono text-[11px] text-slate-600">
          SHA-256: {{ printResult.content_sha256 }} | {{ printResult.credential_mode }}
        </p>
      </div>
    </BaseCard>

    <!-- 4. Operations Anomalies Visibility -->
    <BaseCard :title="t.anomaliesTitle" :subtitle="t.anomaliesSubtitle">
      <div class="mb-4 flex items-center justify-between gap-3">
        <div class="flex items-center gap-2 text-xs text-slate-600">
          <ShieldAlert class="h-4 w-4 text-amber-600" aria-hidden="true" />
          <span>{{ t.anomalyPolicyNotice }}</span>
        </div>
        <UiButton
          data-testid="load-anomalies-btn"
          variant="secondary"
          size="sm"
          :loading="anomalyBusy"
          @click="loadAnomalies"
        >
          {{ t.loadAnomaliesButton }}
        </UiButton>
      </div>

      <UiAlert v-if="anomalyError" tone="danger" :message="anomalyError" class="mb-3" />

      <div v-if="anomalies" class="mb-4 grid grid-cols-1 gap-3 md:grid-cols-3">
        <MetricTile
          :label="t.activeHoldsLabel"
          :value="formatNumber(anomalies.summary.active_holds_count)"
        />
        <MetricTile
          :label="t.heldAmountLabel"
          :value="formatMoney(anomalies.summary.active_held_partner_amount, 'YER')"
        />
        <MetricTile
          :label="t.flaggedSignalsLabel"
          :value="formatNumber(anomalies.summary.operational_flagged_signals_count)"
        />
      </div>

      <UiTable
        data-testid="anomalies-table"
        :columns="anomalyColumns"
        :rows="(anomalies?.holds ?? []) as unknown as Record<string, unknown>[]"
        row-key="id"
        :loading="anomalyBusy"
        :loading-label="common.loading"
        :empty-title="t.emptyAnomalies"
      >
        <template #cell-held_net_partner_amount="{ row }">
          {{ formatMoney(String(row.held_net_partner_amount ?? '0'), 'YER') }}
        </template>
        <template #cell-status="{ row }">
          <StatusBadge
            :tone="row.status === 'ACTIVE_HOLD' ? 'warning' : 'neutral'"
            :label="String(row.status)"
          />
        </template>
      </UiTable>
    </BaseCard>
  </section>
</template>

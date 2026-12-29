<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { BarChart3, ListChecks, WalletCards, RefreshCw } from 'lucide-vue-next';
import { UiAlert, UiButton, UiTable, type TableColumn } from '../../../components/ui';
import MetricTile from '../../../components/MetricTile.vue';
import StatusBadge from '../../../components/StatusBadge.vue';
import type { PartnerNetworkItem } from '../../../api/client';
import {
  formatDateTime,
  formatDecimalGb,
  formatDuration,
  formatMoney,
  formatNumber,
} from '../../../utils/formatters';

const props = defineProps<{
  token?: string;
  locale: 'ar' | 'en';
  networks: PartnerNetworkItem[];
}>();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
function displayUtc(value: string) {
  const explicit = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?$/.test(value)
    ? value.replace(' ', 'T') + 'Z'
    : value;
  return formatDateTime(explicit, props.locale);
}
type Section = 'sessions' | 'usage' | 'entitlements';
interface SessionLine {
  id: number;
  network_id: number;
  network_name: string;
  state: string;
  last_accepted_octets: number;
  last_accepted_seconds: number;
  started_at_utc: string;
  last_interim_at_utc: string | null;
}
interface UsageLine {
  network_id: number;
  network_name: string;
  total_accepted_bytes: number;
  total_accepted_seconds: number;
  accepted_records_count: number;
}
interface EntitlementLine {
  id: number;
  network_id: number | null;
  period_code: string;
  billable_bytes: number;
  tariff_version_number: number;
  gross_amount: string;
  platform_commission_amount: string;
  net_partner_amount: string;
  currency_code: string;
  status: string;
}
interface UsageResponse {
  scope: string;
  total_accepted_bytes: number;
  total_accepted_seconds: number;
  accepted_records_count: number;
  by_network: UsageLine[];
}
const sessions = ref<SessionLine[]>([]);
const usage = ref<UsageResponse | null>(null);
const entitlements = ref<EntitlementLine[]>([]);
const state = ref<Record<Section, 'idle' | 'loading' | 'loaded' | 'error'>>({
  sessions: 'idle',
  usage: 'idle',
  entitlements: 'idle',
});
const owned = computed(() => new Set(props.networks.map((n) => n.id)));
const networkName = (id: number | null) =>
  id === null
    ? t('غير مخصص', 'Unallocated')
    : (props.networks.find((n) => n.id === id)?.name ?? '—');
const sectionPaths: Record<Section, string> = {
  sessions: '/api/v1/partner/sessions',
  usage: '/api/v1/partner/accounting/metrics',
  entitlements: '/api/v1/partner/billing/entitlements',
};
let generation = 0;
watch(
  () => props.token,
  () => {
    generation += 1;
    sessions.value = [];
    usage.value = null;
    entitlements.value = [];
    state.value = { sessions: 'idle', usage: 'idle', entitlements: 'idle' };
  },
);
function safeNumber(value: unknown): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= 0;
}
function money(value: unknown): value is string {
  return typeof value === 'string' && /^-?\d{1,14}(?:\.\d{1,4})?$/.test(value);
}
function validUsageLine(row: UsageLine) {
  return (
    owned.value.has(row.network_id) &&
    safeNumber(row.total_accepted_bytes) &&
    safeNumber(row.total_accepted_seconds) &&
    safeNumber(row.accepted_records_count)
  );
}
async function load(section: Section) {
  if (!props.token || state.value[section] === 'loading') return;
  const token = props.token;
  const requestGeneration = generation;
  state.value[section] = 'loading';
  // A failed refresh must not leave a stale financial or usage projection visible.
  if (section === 'sessions') sessions.value = [];
  if (section === 'usage') usage.value = null;
  if (section === 'entitlements') entitlements.value = [];
  try {
    const response = await fetch(sectionPaths[section], {
      headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
    });
    if (!response.ok) throw new Error('Partner data unavailable');
    const result = await response.json();
    if (token !== props.token || requestGeneration !== generation) return;
    const data = result.data;
    if (section === 'sessions') {
      if (!Array.isArray(data?.sessions)) throw new Error('Session list missing');
      const rows = data.sessions as SessionLine[];
      if (
        rows.some(
          (row) =>
            !owned.value.has(row.network_id) ||
            !safeNumber(row.last_accepted_octets) ||
            !safeNumber(row.last_accepted_seconds),
        )
      )
        throw new Error('Invalid session projection');
      sessions.value = rows;
    } else if (section === 'usage') {
      const metrics = data?.metrics as UsageResponse | undefined;
      if (
        !metrics ||
        metrics.scope !== 'ACCEPTED_USAGE_ONLY' ||
        !safeNumber(metrics.total_accepted_bytes) ||
        !safeNumber(metrics.total_accepted_seconds) ||
        !safeNumber(metrics.accepted_records_count) ||
        !Array.isArray(metrics.by_network) ||
        !metrics.by_network.every(validUsageLine)
      )
        throw new Error('Invalid usage projection');
      usage.value = metrics;
    } else {
      if (!Array.isArray(data?.entitlements)) throw new Error('Entitlement list missing');
      const rows = data.entitlements as EntitlementLine[];
      if (
        rows.some(
          (row) =>
            (row.network_id !== null && !owned.value.has(row.network_id)) ||
            !money(row.net_partner_amount) ||
            !money(row.gross_amount) ||
            !money(row.platform_commission_amount) ||
            !/^[A-Z]{3}$/.test(row.currency_code) ||
            !safeNumber(row.billable_bytes),
        )
      )
        throw new Error('Invalid entitlement projection');
      entitlements.value = rows;
    }
    state.value[section] = 'loaded';
  } catch {
    if (token === props.token && requestGeneration === generation) state.value[section] = 'error';
  }
}
const sessionColumns = computed<TableColumn[]>(() => [
  { key: 'network_id', label: t('شبكة الخدمة', 'Serving network') },
  { key: 'state', label: t('الحالة', 'State') },
  { key: 'last_accepted_octets', label: t('البيانات المقبولة', 'Accepted data'), numeric: true },
  { key: 'last_accepted_seconds', label: t('الوقت المقبول', 'Accepted duration'), numeric: true },
  { key: 'started_at_utc', label: t('بدء الجلسة', 'Session start'), hideOnMobile: true },
  { key: 'last_interim_at_utc', label: t('آخر رصد', 'Last report'), hideOnMobile: true },
]);
const usageColumns = computed<TableColumn[]>(() => [
  { key: 'network_id', label: t('الشبكة', 'Network') },
  { key: 'total_accepted_bytes', label: t('الاستهلاك المؤكد', 'Accepted data'), numeric: true },
  {
    key: 'total_accepted_seconds',
    label: t('مدة الاتصال المقبولة', 'Accepted duration'),
    numeric: true,
  },
  {
    key: 'accepted_records_count',
    label: t('عدد سجلات الاستهلاك', 'Accepted records'),
    numeric: true,
  },
]);
const entitlementColumns = computed<TableColumn[]>(() => [
  { key: 'id', label: t('المرجع', 'Reference'), numeric: true },
  { key: 'network_id', label: t('الشبكة', 'Network') },
  { key: 'period_code', label: t('الفترة', 'Period') },
  {
    key: 'tariff_version_number',
    label: t('إصدار التسعيرة', 'Tariff version'),
    hideOnMobile: true,
  },
  { key: 'gross_amount', label: t('الإجمالي', 'Gross'), numeric: true, hideOnMobile: true },
  { key: 'platform_commission_amount', label: t('العمولة', 'Commission'), numeric: true },
  { key: 'net_partner_amount', label: t('الصافي', 'Net'), numeric: true },
  { key: 'status', label: t('الحالة', 'Status') },
]);
const sections = computed(() => [
  {
    id: 'sessions' as const,
    title: t('جلسات الشريك', 'Partner sessions'),
    description: t(
      'جلسات كروت موحدة في شبكاتك فقط؛ لا تظهر بيانات اعتماد الكروت أو عناوين المستخدمين.',
      'Unified voucher sessions on your serving networks only; no voucher credentials or user addresses are shown.',
    ),
    icon: ListChecks,
  },
  {
    id: 'usage' as const,
    title: t('الاستهلاك المؤكد', 'Partner accepted usage'),
    description: t(
      'سجلات الاستخدام المقبول فقط دون تخمين حركة المرور المؤقتة أو المفقودة.',
      'Accepted usage records only; no provisional or missing traffic is inferred.',
    ),
    icon: BarChart3,
  },
  {
    id: 'entitlements' as const,
    title: t('استحقاقات الشريك', 'Partner entitlements'),
    description: t(
      'سجل الاستحقاقات والتسعيرات التاريخية، حتى 100 سجل؛ ليست هذه قائمة التحويلات أو رصيد الدفع.',
      'Entitlement and historical tariff records, up to 100 records; not a transfer list or payment balance.',
    ),
    icon: WalletCards,
  },
]);
</script>

<template>
  <section
    v-for="section in sections"
    :id="`partner-${section.id}`"
    :key="section.id"
    class="partner-read-section min-w-0 space-y-3 rounded-xl border border-slate-200 bg-white p-4"
    :data-stitch-screen="
      section.id === 'sessions' ? 'UI-115' : section.id === 'usage' ? 'UI-116' : 'UI-117'
    "
  >
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <h3 class="flex items-center gap-2 text-base font-semibold text-slate-900">
          <component :is="section.icon" class="h-5 w-5 shrink-0 text-teal-700" aria-hidden="true" />
          {{ section.title }}
        </h3>
        <p class="mt-1 text-xs text-slate-600">{{ section.description }}</p>
      </div>
      <UiButton
        variant="secondary"
        size="sm"
        :disabled="!token"
        :loading="state[section.id] === 'loading'"
        :data-testid="`partner-load-${section.id}`"
        @click="load(section.id)"
      >
        <RefreshCw class="h-4 w-4" aria-hidden="true" />
        {{
          state[section.id] === 'idle'
            ? t('عرض البيانات', 'Load data')
            : t('إعادة المزامنة', 'Refresh')
        }}
      </UiButton>
    </div>
    <UiAlert
      v-if="state[section.id] === 'error'"
      tone="warning"
      :message="
        t(
          'تعذر التحقق من البيانات؛ أعد المحاولة.',
          'Unable to verify this data; retry the request.',
        )
      "
    />
    <UiAlert
      v-else-if="state[section.id] === 'idle'"
      tone="neutral"
      :message="
        t(
          'اعرض البيانات من الخادم للتحقق من الحالة الحالية.',
          'Load data from the server to verify the current state.',
        )
      "
    />
    <template v-else-if="section.id === 'sessions'">
      <UiTable
        :columns="sessionColumns"
        :rows="sessions as unknown as Record<string, unknown>[]"
        row-key="id"
        :loading="state.sessions === 'loading'"
        :loading-label="t('جاري التحميل...', 'Loading...')"
        :empty-title="t('لا توجد جلسات مطابقة.', 'No matching sessions.')"
      >
        <template #cell-network_id="{ row }">{{ networkName(Number(row.network_id)) }}</template>
        <template #cell-state="{ row }"
          ><StatusBadge
            :label="String(row.state)"
            :tone="
              row.state === 'ACTIVE' ? 'success' : row.state === 'UNCERTAIN' ? 'warning' : 'neutral'
            "
        /></template>
        <template #cell-last_accepted_octets="{ row }">{{
          formatDecimalGb(Number(row.last_accepted_octets))
        }}</template>
        <template #cell-last_accepted_seconds="{ row }">{{
          formatDuration(Number(row.last_accepted_seconds), locale)
        }}</template>
        <template #cell-started_at_utc="{ row }">{{
          row.started_at_utc ? displayUtc(String(row.started_at_utc)) : '—'
        }}</template>
        <template #cell-last_interim_at_utc="{ row }">{{
          row.last_interim_at_utc ? displayUtc(String(row.last_interim_at_utc)) : '—'
        }}</template>
      </UiTable>
    </template>
    <template v-else-if="section.id === 'usage'">
      <div v-if="usage" class="grid gap-3 sm:grid-cols-3">
        <MetricTile
          :label="t('البيانات المؤكدة', 'Accepted data')"
          :value="formatDecimalGb(usage.total_accepted_bytes)"
        />
        <MetricTile
          :label="t('الوقت المقبول', 'Accepted duration')"
          :value="formatDuration(usage.total_accepted_seconds, locale)"
        />
        <MetricTile
          :label="t('سجلات الاستهلاك', 'Accepted records')"
          :value="formatNumber(usage.accepted_records_count)"
        />
      </div>
      <UiTable
        :columns="usageColumns"
        :rows="(usage?.by_network ?? []) as unknown as Record<string, unknown>[]"
        row-key="network_id"
        :loading="state.usage === 'loading'"
        :loading-label="t('جاري التحميل...', 'Loading...')"
        :empty-title="t('لا توجد سجلات استخدام مقبولة.', 'No accepted usage records.')"
      >
        <template #cell-network_id="{ row }">{{ networkName(Number(row.network_id)) }}</template>
        <template #cell-total_accepted_bytes="{ row }">{{
          formatDecimalGb(Number(row.total_accepted_bytes))
        }}</template>
        <template #cell-total_accepted_seconds="{ row }">{{
          formatDuration(Number(row.total_accepted_seconds), locale)
        }}</template>
      </UiTable>
    </template>
    <template v-else>
      <UiTable
        :columns="entitlementColumns"
        :rows="entitlements as unknown as Record<string, unknown>[]"
        row-key="id"
        :loading="state.entitlements === 'loading'"
        :loading-label="t('جاري التحميل...', 'Loading...')"
        :empty-title="t('لا توجد استحقاقات مطابقة.', 'No matching entitlements.')"
      >
        <template #cell-network_id="{ row }">{{
          networkName(row.network_id === null ? null : Number(row.network_id))
        }}</template>
        <template #cell-gross_amount="{ row }">{{
          formatMoney(String(row.gross_amount), String(row.currency_code))
        }}</template>
        <template #cell-platform_commission_amount="{ row }">{{
          formatMoney(String(row.platform_commission_amount), String(row.currency_code))
        }}</template>
        <template #cell-net_partner_amount="{ row }">{{
          formatMoney(String(row.net_partner_amount), String(row.currency_code))
        }}</template>
        <template #cell-status="{ row }"
          ><StatusBadge
            :label="String(row.status)"
            :tone="
              row.status === 'CONFIRMED'
                ? 'success'
                : row.status === 'HELD_FOR_REVIEW'
                  ? 'warning'
                  : 'neutral'
            "
        /></template>
      </UiTable>
    </template>
  </section>
</template>

<style scoped>
.partner-read-section {
  scroll-margin-block-start: 5rem;
}
</style>

<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { RefreshCw } from 'lucide-vue-next';
import {
  ApiRequestError,
  fetchPartnerFinancialDashboard,
  type PartnerFinancialDashboardResponse,
} from '../../../api/customerPortal';
import BaseCard from '../../../components/BaseCard.vue';
import MetricTile from '../../../components/MetricTile.vue';
import StatusBadge from '../../../components/StatusBadge.vue';
import { UiAlert, UiButton, UiInput } from '../../../components/ui';
import type { Locale } from '../../../i18n/messages';
import { formatDateTime, formatDecimalGb, formatMoney } from '../../../utils/formatters';

const props = withDefaults(
  defineProps<{
    authToken?: string;
    locale?: Locale;
  }>(),
  {
    authToken: '',
    locale: 'ar',
  },
);

const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const loading = ref(false);
const error = ref<string | null>(null);
const periodFilter = ref('');
const dashboard = ref<PartnerFinancialDashboardResponse | null>(null);

async function loadFinancialDashboard() {
  if (!props.authToken) return;
  loading.value = true;
  error.value = null;
  try {
    const res = await fetchPartnerFinancialDashboard(props.authToken, {
      period_code: periodFilter.value.trim() || undefined,
    });
    dashboard.value = res && res.summary && Array.isArray(res.networks) ? res : null;
  } catch (err) {
    error.value =
      err instanceof ApiRequestError
        ? err.message
        : t(
            'تعذر تحميل اللوحة المالية للشبكة.',
            'Failed to load network owner financial dashboard.',
          );
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  void loadFinancialDashboard();
});
</script>

<template>
  <section class="space-y-4" data-testid="partner-financial-dashboard">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h3 class="text-base font-bold text-slate-900">
          {{
            t(
              'اللوحة المالية المعتمدة لمالك الشبكة (على أساس الاستهلاك الفعلي)',
              'Authoritative Network Owner Financial Dashboard (Consumption-Based)',
            )
          }}
        </h3>
        <p class="text-xs text-slate-600">
          {{
            t(
              'تعرض هذه اللوحة الاستهلاك الفعلي في شبكاتك فقط، وقيمته المالية، وعمولة المنصة، وصافي أرباحك، والمبالغ المسواة، والرصيد القائم غير المسدد.',
              'Displays verified actual consumption on your authorized networks only, recognized value, platform commission, net earnings, settled amounts, and unpaid outstanding balance.',
            )
          }}
        </p>
      </div>
      <div class="flex flex-wrap items-end gap-2">
        <div class="w-36">
          <UiInput
            id="partner-fin-period"
            v-model="periodFilter"
            :label="t('الفترة (YYYY-MM)', 'Period (YYYY-MM)')"
            placeholder="2026-12"
          />
        </div>
        <UiButton variant="secondary" size="sm" :disabled="loading" @click="loadFinancialDashboard">
          <RefreshCw class="h-4 w-4" :class="{ 'animate-spin': loading }" aria-hidden="true" />
          {{ t('تحديث', 'Refresh') }}
        </UiButton>
      </div>
    </div>

    <UiAlert v-if="error" tone="danger" :message="error" />

    <template v-if="dashboard">
      <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6">
        <MetricTile
          :label="t('الاستهلاك الفعلي', 'Actual Consumption')"
          :value="formatDecimalGb(dashboard.summary.total_consumed_bytes)"
          tone="neutral"
        />
        <MetricTile
          :label="t('إجمالي قيمة الاستهلاك المعترف به', 'Recognized Consumption Value')"
          :value="
            formatMoney(dashboard.summary.recognized_consumption_value, dashboard.currency_code)
          "
          tone="primary"
        />
        <MetricTile
          :label="
            t(
              `عمولة المنصة (${dashboard.summary.effective_commission_rate_percent}%)`,
              `Platform Commission (${dashboard.summary.effective_commission_rate_percent}%)`,
            )
          "
          :value="
            formatMoney(dashboard.summary.platform_commission_amount, dashboard.currency_code)
          "
          tone="neutral"
        />
        <MetricTile
          :label="t('صافي المبلغ المكتسب', 'Net Amount Earned')"
          :value="formatMoney(dashboard.summary.net_earned_amount, dashboard.currency_code)"
          tone="success"
        />
        <MetricTile
          :label="t('المبالغ المسواة سابقًا', 'Previously Settled')"
          :value="formatMoney(dashboard.summary.settled_amount, dashboard.currency_code)"
          tone="success"
        />
        <MetricTile
          :label="t('المبالغ القائمة غير المسواة', 'Outstanding Balance')"
          :value="formatMoney(dashboard.summary.outstanding_amount, dashboard.currency_code)"
          tone="warning"
        />
      </div>

      <!-- Per-Network Explicit Separation -->
      <BaseCard
        v-if="dashboard.networks.length > 0"
        :title="t('الملخص المالي لكل شبكة مصرح لك بها', 'Per-Network Financial Breakdown')"
      >
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-xs font-semibold text-slate-600">
              <tr>
                <th class="px-3 py-2 text-start">{{ t('الشبكة', 'Network') }}</th>
                <th class="px-3 py-2 text-start">{{ t('الاستهلاك', 'Consumption') }}</th>
                <th class="px-3 py-2 text-start">{{ t('قيمة الاستهلاك', 'Recognized Value') }}</th>
                <th class="px-3 py-2 text-start">{{ t('نسبة / مبلغ العمولة', 'Commission') }}</th>
                <th class="px-3 py-2 text-start">{{ t('صافي المستحق', 'Net Earned') }}</th>
                <th class="px-3 py-2 text-start">{{ t('المسدد', 'Settled') }}</th>
                <th class="px-3 py-2 text-start">{{ t('القائم', 'Outstanding') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="net in dashboard.networks" :key="net.network_id">
                <td class="px-3 py-2.5 font-medium text-slate-900">
                  {{ net.network_name }}
                  <span class="text-xs text-slate-500" dir="ltr">({{ net.network_code }})</span>
                </td>
                <td class="wr-num px-3 py-2.5 text-slate-700" dir="ltr">
                  {{ formatDecimalGb(net.consumed_bytes) }}
                </td>
                <td class="wr-num px-3 py-2.5 text-slate-900" dir="ltr">
                  {{ formatMoney(net.recognized_consumption_value, net.currency_code) }}
                </td>
                <td class="wr-num px-3 py-2.5 text-slate-700" dir="ltr">
                  {{ formatMoney(net.platform_commission_amount, net.currency_code) }}
                  <span class="text-xs text-slate-500"
                    >({{ net.effective_commission_rate_percent }}%)</span
                  >
                </td>
                <td class="wr-num px-3 py-2.5 font-semibold text-wr-primary" dir="ltr">
                  {{ formatMoney(net.net_earned_amount, net.currency_code) }}
                </td>
                <td class="wr-num px-3 py-2.5 text-emerald-700" dir="ltr">
                  {{ formatMoney(net.settled_amount, net.currency_code) }}
                </td>
                <td class="wr-num px-3 py-2.5 font-semibold text-amber-700" dir="ltr">
                  {{ formatMoney(net.outstanding_amount, net.currency_code) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </BaseCard>

      <!-- Accounting Periods & Settlement History -->
      <div class="grid gap-4 lg:grid-cols-2">
        <BaseCard
          :title="
            t('الفترات المحاسبية (الحالية والسابقة)', 'Accounting Periods (Current & Historical)')
          "
        >
          <div v-if="dashboard.periods.length === 0" class="text-sm text-slate-500">
            {{ t('لا توجد فترات محاسبية مسجلة بعد.', 'No accounting periods recorded yet.') }}
          </div>
          <div v-else class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-xs">
              <thead class="bg-slate-50 font-semibold text-slate-600">
                <tr>
                  <th class="px-2.5 py-2 text-start">{{ t('الفترة', 'Period') }}</th>
                  <th class="px-2.5 py-2 text-start">{{ t('صافي المستحق', 'Net Earned') }}</th>
                  <th class="px-2.5 py-2 text-start">{{ t('المسدد', 'Settled') }}</th>
                  <th class="px-2.5 py-2 text-start">{{ t('القائم', 'Outstanding') }}</th>
                  <th class="px-2.5 py-2 text-start">{{ t('الحالة', 'Status') }}</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-slate-100">
                <tr v-for="p in dashboard.periods" :key="p.period_code">
                  <td class="wr-num px-2.5 py-2 font-medium text-slate-900" dir="ltr">
                    {{ p.period_code }}
                  </td>
                  <td class="wr-num px-2.5 py-2 text-slate-900" dir="ltr">
                    {{ formatMoney(p.net_earned_amount, dashboard.currency_code) }}
                  </td>
                  <td class="wr-num px-2.5 py-2 text-emerald-700" dir="ltr">
                    {{ formatMoney(p.settled_amount, dashboard.currency_code) }}
                  </td>
                  <td class="wr-num px-2.5 py-2 text-amber-700" dir="ltr">
                    {{ formatMoney(p.outstanding_amount, dashboard.currency_code) }}
                  </td>
                  <td class="px-2.5 py-2">
                    <StatusBadge
                      :status="p.payment_status || p.statement_status || p.period_status || 'OPEN'"
                    />
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </BaseCard>

        <BaseCard :title="t('سجل التسويات المالية المكتملة', 'Completed Settlement History')">
          <div v-if="dashboard.settlement_history.length === 0" class="text-sm text-slate-500">
            {{ t('لا توجد تسويات مكتملة بعد.', 'No completed settlements yet.') }}
          </div>
          <div v-else class="space-y-2">
            <div
              v-for="s in dashboard.settlement_history"
              :key="s.payment_id ?? s.id"
              class="flex items-center justify-between gap-2 rounded-lg border border-slate-200 p-2.5 text-xs"
            >
              <div>
                <div class="font-semibold text-slate-900">
                  <span class="wr-num" dir="ltr">{{ s.period_code }}</span> · {{ s.payment_source }}
                </div>
                <div class="text-slate-500" dir="ltr">
                  {{ s.payment_reference }} · {{ formatDateTime(s.paid_at_utc, props.locale) }}
                </div>
              </div>
              <strong class="wr-num text-sm text-emerald-700" dir="ltr">
                {{ formatMoney(s.amount, s.currency_code) }}
              </strong>
            </div>
          </div>
        </BaseCard>
      </div>
    </template>
  </section>
</template>

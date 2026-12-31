<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { RefreshCw } from 'lucide-vue-next';
import {
  ApiRequestError,
  fetchAdminAccountingDashboard,
  type AdminAccountingDashboardResponse,
} from '../../../../api/customerPortal';
import BaseCard from '../../../../components/BaseCard.vue';
import MetricTile from '../../../../components/MetricTile.vue';
import { UiAlert, UiButton, UiInput } from '../../../../components/ui';
import type { Locale } from '../../../../i18n/messages';
import { formatDecimalGb, formatMoney } from '../../../../utils/formatters';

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
const data = ref<AdminAccountingDashboardResponse | null>(null);

async function loadDashboard() {
  if (!props.authToken) return;
  loading.value = true;
  error.value = null;
  try {
    const res = await fetchAdminAccountingDashboard(props.authToken, {
      period_code: periodFilter.value.trim() || undefined,
    });
    data.value =
      res &&
      res.recognized_consumption_revenue &&
      res.liabilities_and_non_revenue &&
      res.settlements
        ? res
        : null;
  } catch (err) {
    error.value =
      err instanceof ApiRequestError
        ? err.message
        : t(
            'تعذر تحميل لوحة المحاسبة المعتمدة.',
            'Failed to load authoritative accounting dashboard.',
          );
  } finally {
    loading.value = false;
  }
}

onMounted(() => {
  void loadDashboard();
});
</script>

<template>
  <div class="space-y-4" data-testid="admin-consumption-accounting-dashboard">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h3 class="text-base font-bold text-slate-900">
          {{
            t(
              'لوحة المحاسبة المالية المعتمدة (الاعتراف بالاستهلاك الفعلي فقط)',
              'Authoritative Financial Accounting (Consumption-Only Recognition)',
            )
          }}
        </h3>
        <p class="text-xs text-slate-600">
          {{
            t(
              'فصل محاسبي صارم بين الالتزامات المسبقة غير الإيرادية (شحن المحافظ، مبيعات الكروت، القيمة الاسمية للكروت) وبين إيراد الاستهلاك الفعلي وعمولات المنصة واستحقاقات الشبكات.',
              'Strict separation between non-revenue prepaid liabilities (wallet funding, card purchases, nominal values) and actual consumption-based revenue, commissions, and network settlements.',
            )
          }}
        </p>
      </div>
      <div class="flex flex-wrap items-end gap-2">
        <div class="w-36">
          <UiInput
            id="admin-accounting-period"
            v-model="periodFilter"
            :label="t('الفترة (YYYY-MM)', 'Period (YYYY-MM)')"
            placeholder="2026-12"
          />
        </div>
        <UiButton variant="secondary" size="sm" :disabled="loading" @click="loadDashboard">
          <RefreshCw class="h-4 w-4" :class="{ 'animate-spin': loading }" aria-hidden="true" />
          {{ t('تحديث', 'Refresh') }}
        </UiButton>
      </div>
    </div>

    <UiAlert v-if="error" tone="danger" :message="error" />

    <template v-if="data">
      <UiAlert
        v-if="data.settlements.legacy_reconciliation_required"
        tone="warning"
        :title="
          t(
            'يتطلب تسوية مدفوعات تاريخية غير موزعة',
            'Unallocated Legacy Payments Reconciliation Required',
          )
        "
        :message="
          t(
            `توجد مدفوعات تسوية سابقة بقيمة ${formatMoney(data.settlements.unallocated_legacy_paid_amount, data.currency_code)} غير موزعة على شبكات محددة؛ لم يتم توزيعها تلقائيًا حفاظًا على الدقة المحاسبية.`,
            `Legacy settlement payments totaling ${formatMoney(data.settlements.unallocated_legacy_paid_amount, data.currency_code)} have no per-network allocation and are held out of automatic allocation pending reconciliation.`,
          )
        "
      />
      <!-- Section A: Recognized Consumption Revenue & Settlements -->
      <BaseCard
        :title="
          t(
            '1. الإيرادات المعترف بها من الاستهلاك الفعلي والتسويات',
            '1. Consumption-Recognized Revenue & Settlements',
          )
        "
      >
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
          <MetricTile
            :label="t('قيمة الاستهلاك المعترف به', 'Recognized Consumption Value')"
            :value="
              formatMoney(
                data.recognized_consumption_revenue.recognized_consumption_value,
                data.currency_code,
              )
            "
            tone="primary"
          />
          <MetricTile
            :label="t('عمولة المنصة المكتسبة', 'Platform Commission')"
            :value="
              formatMoney(
                data.recognized_consumption_revenue.platform_commission_amount,
                data.currency_code,
              )
            "
            tone="success"
          />
          <MetricTile
            :label="t('صافي استحقاق ملاك الشبكات', 'Network Owners Entitlements')"
            :value="
              formatMoney(
                data.recognized_consumption_revenue.network_owner_entitlements_amount,
                data.currency_code,
              )
            "
            tone="neutral"
          />
          <MetricTile
            :label="t('التسويات المكتملة', 'Completed Settlements')"
            :value="formatMoney(data.settlements.completed_settlements_amount, data.currency_code)"
            tone="success"
          />
          <MetricTile
            :label="t('الالتزامات القائمة غير المسددة', 'Outstanding Obligations')"
            :value="
              formatMoney(data.settlements.outstanding_obligations_amount, data.currency_code)
            "
            tone="warning"
          />
        </div>
      </BaseCard>

      <!-- Section B: Non-Revenue Prepaid Balances & Liabilities -->
      <BaseCard
        :title="
          t(
            '2. الالتزامات والأرصدة المسبقة (ليست إيراد خدمة مكتسب)',
            '2. Prepaid Liabilities & Balances (Not Earned Service Revenue)',
          )
        "
      >
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-5">
          <MetricTile
            :label="t('إجمالي تمويل محافظ العملاء', 'Customer Wallet Funding')"
            :value="
              formatMoney(
                data.liabilities_and_non_revenue.customer_wallet_funding_total,
                data.currency_code,
              )
            "
            tone="neutral"
          />
          <MetricTile
            :label="t('أرصدة المحافظ المتاحة', 'Available Wallet Balances')"
            :value="
              formatMoney(
                data.liabilities_and_non_revenue.customer_wallet_available_balances_total,
                data.currency_code,
              )
            "
            tone="neutral"
          />
          <MetricTile
            :label="t('إجمالي مشتريات الكروت', 'Card Purchases Total')"
            :value="
              formatMoney(
                data.liabilities_and_non_revenue.customer_card_purchases_total,
                data.currency_code,
              )
            "
            tone="neutral"
          />
          <MetricTile
            :label="t('التزام الكروت غير المستهلكة', 'Unconsumed Prepaid Liability')"
            :value="
              formatMoney(
                data.liabilities_and_non_revenue.unconsumed_prepaid_obligations_balance,
                data.currency_code,
              )
            "
            tone="warning"
          />
          <UiAlert
            v-if="data.liabilities_and_non_revenue.unconsumed_prepaid_obligations_review_required"
            tone="warning"
            :message="
              t(
                'رصيد الالتزام سالب؛ يلزم إجراء المطابقة المالية قبل الاعتماد.',
                'Negative liability balance: reconciliation is required before approval.',
              )
            "
          />
          <MetricTile
            :label="
              t('القيمة الاسمية للكروت المولدة (غير إيرادية)', 'Generated Cards Nominal (Non-Rev)')
            "
            :value="
              formatMoney(
                data.liabilities_and_non_revenue
                  .active_and_generated_cards_nominal_value_non_revenue,
                data.currency_code,
              )
            "
            tone="neutral"
          />
        </div>
      </BaseCard>

      <!-- Section C: Per-Network Breakdown -->
      <BaseCard
        v-if="data.networks.length > 0"
        :title="t('3. التوزيع المالي لكل شبكة', '3. Per-Network Financial Breakdown')"
      >
        <div class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-xs font-semibold text-slate-600">
              <tr>
                <th class="px-3 py-2 text-start">{{ t('الشبكة', 'Network') }}</th>
                <th class="px-3 py-2 text-start">{{ t('الاستهلاك', 'Consumed') }}</th>
                <th class="px-3 py-2 text-start">{{ t('قيمة الاستهلاك', 'Recognized Value') }}</th>
                <th class="px-3 py-2 text-start">{{ t('عمولة المنصة', 'Commission') }}</th>
                <th class="px-3 py-2 text-start">{{ t('صافي الشبكة', 'Net Entitlement') }}</th>
                <th class="px-3 py-2 text-start">{{ t('المسدد', 'Settled') }}</th>
                <th class="px-3 py-2 text-start">{{ t('المتبقي القائم', 'Outstanding') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="net in data.networks" :key="net.network_id">
                <td class="px-3 py-2.5 font-medium text-slate-900">
                  {{ net.network_name }}
                  <span class="text-xs text-slate-500" dir="ltr">({{ net.network_code }})</span>
                </td>
                <td class="wr-num px-3 py-2.5 text-slate-700" dir="ltr">
                  {{ formatDecimalGb(net.consumed_bytes) }}
                </td>
                <td class="wr-num px-3 py-2.5 text-slate-900" dir="ltr">
                  {{ formatMoney(net.recognized_consumption_value, data.currency_code) }}
                </td>
                <td class="wr-num px-3 py-2.5 text-slate-700" dir="ltr">
                  {{ formatMoney(net.platform_commission_amount, data.currency_code) }}
                </td>
                <td class="wr-num px-3 py-2.5 font-semibold text-wr-primary" dir="ltr">
                  {{ formatMoney(net.net_network_entitlement, data.currency_code) }}
                </td>
                <td class="wr-num px-3 py-2.5 text-emerald-700" dir="ltr">
                  {{ formatMoney(net.settled_amount, data.currency_code) }}
                </td>
                <td class="wr-num px-3 py-2.5 font-semibold text-amber-700" dir="ltr">
                  {{ formatMoney(net.outstanding_amount, data.currency_code) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </BaseCard>
    </template>
  </div>
</template>

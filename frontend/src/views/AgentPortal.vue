<script setup lang="ts">
import { Printer } from 'lucide-vue-next';
import { computed, ref } from 'vue';
import {
  fetchAgentOverview,
  recordAgentVoucherSale,
  type AgentInventoryItem,
  type AgentOverviewResponse,
  type AgentSalesOrderItem,
} from '../api/client';
import BaseCard from '../components/BaseCard.vue';
import MetricTile from '../components/MetricTile.vue';
import StatusBadge from '../components/StatusBadge.vue';
import { UiAlert, UiButton, UiTable, type TableColumn } from '../components/ui';
import { MESSAGES, type Messages } from '../i18n/messages';
import { formatMoney, formatNumber } from '../utils/formatters';

const props = withDefaults(
  defineProps<{
    messages: Messages['agent'];
    common?: Messages['common'];
    services?: Messages['services'];
    authToken?: string;
  }>(),
  {
    common: () => MESSAGES.en.common,
    services: () => MESSAGES.en.services,
    authToken: undefined,
  },
);

const overview = ref<AgentOverviewResponse | null>(null);
const loading = ref(false);
const sellingVoucherId = ref<number | null>(null);
const saleNotice = ref<string | null>(null);
const error = ref<string | null>(null);
const printableOrder = ref<AgentSalesOrderItem | null>(null);

const inventoryColumns = computed<TableColumn[]>(() => [
  { key: 'allocation_reference', label: props.services.agentBatchCol, numeric: true },
  { key: 'voucher_id', label: props.services.agentVoucherIdCol, numeric: true, hideOnMobile: true },
  { key: 'status', label: props.common.status, align: 'end' },
  { key: 'pos_action', label: '', align: 'end' },
]);

const salesColumns = computed<TableColumn[]>(() => [
  { key: 'sale_reference', label: props.services.agentSaleRefCol, numeric: true },
  { key: 'gross_amount', label: props.services.agentGrossCol, numeric: true },
  {
    key: 'commission_amount',
    label: props.services.agentCommission,
    numeric: true,
    hideOnMobile: true,
  },
  { key: 'action', label: '', align: 'end' },
]);

function decimalToScaledUnits(raw: string): bigint {
  const cleaned = raw.trim();
  const match = /^(-?)(\d+)(?:\.(\d+))?$/.exec(cleaned);
  if (!match) {
    return 0n;
  }
  const sign = match[1] === '-' ? -1n : 1n;
  const intPart = BigInt(match[2]);
  const fracPart = (match[3] ?? '').slice(0, 4).padEnd(4, '0');
  return sign * (intPart * 10000n + BigInt(fracPart));
}

function scaledUnitsToDecimal(units: bigint): string {
  const negative = units < 0n;
  const abs = negative ? -units : units;
  const intPart = abs / 10000n;
  const fracPart = (abs % 10000n).toString().padStart(4, '0');
  return `${negative ? '-' : ''}${intPart.toString()}.${fracPart}`;
}

const totalEarnedCommission = computed(() => {
  if (!overview.value?.commission_summary) {
    return formatMoney('0.00', overview.value?.agent.currency_code || 'YER');
  }
  const summary = overview.value.commission_summary;
  const sumUnits =
    decimalToScaledUnits(summary.earned_unpaid_total ?? '0') +
    decimalToScaledUnits(summary.paid_total ?? '0');
  return formatMoney(scaledUnitsToDecimal(sumUnits), overview.value.agent.currency_code || 'YER');
});

async function refreshAgentPortal() {
  if (!props.authToken) {
    return;
  }
  loading.value = true;
  error.value = null;
  try {
    overview.value = await fetchAgentOverview(props.authToken);
  } catch {
    error.value = props.messages.posHint;
  } finally {
    loading.value = false;
  }
}

async function sellAllocatedVoucher(item: AgentInventoryItem) {
  if (!props.authToken || item.status !== 'ALLOCATED') {
    return;
  }
  sellingVoucherId.value = item.voucher_id;
  error.value = null;
  saleNotice.value = null;
  try {
    const idempotencyKey = `pos-sale-v${item.voucher_id}-${Date.now()}`;
    const result = await recordAgentVoucherSale(props.authToken, {
      voucher_id: item.voucher_id,
      idempotency_key: idempotencyKey,
      sale_reference: `POS-${item.voucher_id}`,
      payment_method: 'CASH',
    });
    saleNotice.value = `Order #${result.sales_order_id} recorded.`;
    await refreshAgentPortal();
  } catch {
    error.value = props.messages.posHint;
  } finally {
    sellingVoucherId.value = null;
  }
}

function selectPrintableReceipt(order: AgentSalesOrderItem) {
  printableOrder.value = order;
  if (typeof window !== 'undefined' && typeof window.print === 'function') {
    window.print();
  }
}
</script>

<template>
  <BaseCard :title="messages.title" :subtitle="messages.subtitle">
    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
      <UiAlert tone="info" :message="messages.posHint" class="flex-1" />
      <UiButton
        v-if="authToken"
        data-testid="agent-sync-btn"
        variant="secondary"
        size="sm"
        :loading="loading"
        @click="refreshAgentPortal"
      >
        {{ common.sync }}
      </UiButton>
    </div>

    <UiAlert v-if="error" tone="danger" :message="error" class="mb-4" />
    <UiAlert v-if="saleNotice" tone="success" :message="saleNotice" class="mb-4" />

    <div
      v-if="overview"
      data-testid="agent-live-overview"
      class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4"
    >
      <MetricTile
        :label="services.agentAllocatedStock"
        :value="formatNumber(overview.inventory_summary.allocated_count)"
      />
      <MetricTile
        :label="services.agentSoldVouchers"
        :value="formatNumber(overview.inventory_summary.sold_count)"
      />
      <MetricTile
        :label="services.agentGrossSales"
        :value="
          formatMoney(
            overview.sales_summary?.gross_sales_total ?? '0',
            overview.agent.currency_code || 'YER',
          )
        "
      />
      <MetricTile :label="services.agentCommission" :value="totalEarnedCommission" />
    </div>

    <div v-if="overview" class="mb-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
      <div class="space-y-2">
        <h3 class="text-sm font-semibold text-slate-900">
          {{ overview.agent.display_name }} ({{ overview.agent.agent_code ?? overview.agent.id }})
        </h3>
        <UiTable
          data-testid="agent-inventory-table"
          :columns="inventoryColumns"
          :rows="overview.inventory as unknown as Record<string, unknown>[]"
          row-key="id"
          :loading="loading"
          :loading-label="common.loading"
          :empty-title="services.agentEmptyInventory"
        >
          <template #cell-status="{ row }">
            <StatusBadge
              :tone="row.status === 'ALLOCATED' ? 'success' : 'neutral'"
              :label="String(row.status)"
            />
          </template>
          <template #cell-pos_action="{ row }">
            <UiButton
              v-if="row.status === 'ALLOCATED'"
              :data-testid="`sell-voucher-${row.voucher_id}`"
              variant="primary"
              size="sm"
              :loading="sellingVoucherId === Number(row.voucher_id)"
              @click="sellAllocatedVoucher(row as unknown as AgentInventoryItem)"
            >
              {{ services.agentSellButton }}
            </UiButton>
          </template>
        </UiTable>
      </div>

      <div class="space-y-2">
        <h3 class="text-sm font-semibold text-slate-900">Sales & Customer References</h3>
        <UiTable
          data-testid="agent-sales-table"
          :columns="salesColumns"
          :rows="overview.sales_orders as unknown as Record<string, unknown>[]"
          row-key="id"
          :loading="loading"
          :loading-label="common.loading"
          empty-title="No sales orders yet"
        >
          <template #cell-gross_amount="{ row }">
            {{ formatMoney(String(row.gross_amount), String(row.currency_code ?? 'YER')) }}
          </template>
          <template #cell-commission_amount="{ row }">
            {{ formatMoney(String(row.commission_amount), String(row.currency_code ?? 'YER')) }}
          </template>
          <template #cell-action="{ row }">
            <UiButton
              :data-testid="`print-receipt-${row.id}`"
              variant="ghost"
              size="sm"
              @click="selectPrintableReceipt(row as unknown as AgentSalesOrderItem)"
            >
              <Printer class="h-3.5 w-3.5" aria-hidden="true" />
              <span>{{ common.printReport }}</span>
            </UiButton>
          </template>
        </UiTable>
      </div>
    </div>

    <div
      v-if="printableOrder"
      data-testid="agent-printable-receipt"
      class="mb-4 rounded-xl border border-dashed border-slate-300 bg-slate-50 p-3 text-xs"
    >
      <p class="font-semibold text-slate-900">
        Customer Sales Reference:
        <span class="wr-num font-mono">{{
          printableOrder.sale_reference ?? printableOrder.id
        }}</span>
      </p>
      <p class="wr-num text-slate-700">
        Amount:
        {{ formatMoney(printableOrder.gross_amount, printableOrder.currency_code) }}
      </p>
    </div>

    <h3 class="mb-2 text-sm font-semibold text-slate-900">{{ messages.modesTitle }}</h3>
    <div class="flex flex-wrap gap-2">
      <StatusBadge tone="success" :label="messages.modeCodeOnly" />
      <StatusBadge tone="info" :label="messages.modeEqual" />
      <StatusBadge tone="neutral" :label="messages.modeDistinct" />
    </div>
  </BaseCard>
</template>

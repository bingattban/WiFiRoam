<script setup lang="ts">
import { computed, ref } from 'vue';
import {
  bindCustomerVoucher,
  checkGuestVoucherStatus,
  fetchCustomerBoundVouchers,
  type BoundCustomerVoucherItem,
  type GuestVoucherStatus,
} from '../api/client';
import BaseCard from '../components/BaseCard.vue';
import MetricTile from '../components/MetricTile.vue';
import StatusBadge from '../components/StatusBadge.vue';
import {
  UiAlert,
  UiButton,
  UiForm,
  UiInput,
  UiStatePanel,
  UiTable,
  type TableColumn,
} from '../components/ui';
import type { Locale, Messages } from '../i18n/messages';
import { formatDateTime, formatDecimalGb, formatDuration } from '../utils/formatters';

const props = defineProps<{
  locale: Locale;
  messages: Messages['guest'];
  customerToken?: string;
}>();

const voucherCode = ref('');
const voucherPassword = ref('');
const loading = ref(false);
const validationError = ref<string | null>(null);
const requestError = ref<string | null>(null);
const result = ref<GuestVoucherStatus | null>(null);

// Strictly optional voluntary customer voucher association state
const bindCode = ref('');
const bindPassword = ref('');
const bindBusy = ref(false);
const bindFeedback = ref<string | null>(null);
const bindError = ref<string | null>(null);
const boundVouchers = ref<BoundCustomerVoucherItem[]>([]);

const boundColumns = computed<TableColumn[]>(() => [
  { key: 'uuid', label: 'UUID', numeric: true },
  { key: 'credential_mode', label: props.messages.credentialMode, hideOnMobile: true },
  { key: 'status', label: props.messages.status, align: 'end' },
]);

async function submitLookup() {
  validationError.value = null;
  requestError.value = null;

  const trimmedCode = voucherCode.value.trim();
  if (!trimmedCode) {
    validationError.value = props.messages.codePlaceholder;
    return;
  }

  loading.value = true;
  result.value = null;

  try {
    // Only display success state after an actual confirmed backend response.
    result.value = await checkGuestVoucherStatus(
      trimmedCode,
      voucherPassword.value.trim() || undefined,
    );
  } catch {
    // Preserve voucherCode and voucherPassword so the user can retry without retyping.
    requestError.value = props.messages.errorGeneric;
  } finally {
    loading.value = false;
  }
}

async function submitVoluntaryBind() {
  if (!props.customerToken) {
    return;
  }
  const trimmed = bindCode.value.trim();
  if (!trimmed) {
    return;
  }
  bindBusy.value = true;
  bindFeedback.value = null;
  bindError.value = null;
  try {
    await bindCustomerVoucher(props.customerToken, trimmed, bindPassword.value.trim() || undefined);
    boundVouchers.value = await fetchCustomerBoundVouchers(props.customerToken);
    bindCode.value = '';
    bindPassword.value = '';
    bindFeedback.value = props.messages.bindSuccess;
  } catch {
    bindError.value = props.messages.bindError;
  } finally {
    bindBusy.value = false;
  }
}
</script>

<template>
  <div class="space-y-6">
    <BaseCard :title="messages.title" :subtitle="messages.subtitle">
      <UiAlert tone="success" :message="messages.noAccountNotice" class="mb-4" />

      <UiForm :disabled="loading" @submit="submitLookup">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <UiInput
            id="guest-voucher-code"
            v-model="voucherCode"
            :label="messages.codeLabel"
            :placeholder="messages.codePlaceholder"
            :error="validationError"
            dir="ltr"
            required
            hide-label
          />
          <UiInput
            id="guest-voucher-password"
            v-model="voucherPassword"
            type="password"
            :label="messages.passwordLabel"
            :placeholder="messages.passwordPlaceholder"
            dir="ltr"
            hide-label
          />
          <UiButton type="submit" variant="primary" :loading="loading" block>
            {{ loading ? messages.checking : messages.checkButton }}
          </UiButton>
        </div>
      </UiForm>

      <div v-if="loading" class="mt-4">
        <UiStatePanel state="loading" :title="messages.checking" />
      </div>

      <div v-else-if="requestError" class="mt-4">
        <UiAlert tone="danger" :message="requestError" />
      </div>

      <div
        v-else-if="result && result.found"
        class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4"
      >
        <MetricTile :label="messages.status" :value="result.status ?? '-'" />
        <MetricTile
          :label="messages.remainingData"
          :value="formatDecimalGb(result.remaining_bytes ?? 0)"
        />
        <MetricTile
          :label="messages.remainingTime"
          :value="formatDuration(result.remaining_seconds ?? 0, locale)"
        />
        <MetricTile
          :label="messages.credentialMode"
          :value="result.credential_mode ?? '-'"
          :hint="
            result.expires_at_utc
              ? `${messages.expiresAt}: ${formatDateTime(result.expires_at_utc, locale, 'UTC')}`
              : messages.notActivatedYet
          "
        />
      </div>

      <div v-else-if="result && !result.found" class="mt-4">
        <UiStatePanel state="empty" :title="messages.errorGeneric" />
      </div>
    </BaseCard>

    <BaseCard
      v-if="customerToken"
      data-testid="optional-customer-binding-card"
      :title="messages.optionalBindingTitle"
      :subtitle="messages.optionalBindingSubtitle"
    >
      <UiForm :disabled="bindBusy" @submit="submitVoluntaryBind">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <UiInput
            id="optional-bind-code"
            v-model="bindCode"
            dir="ltr"
            :label="messages.codeLabel"
            :placeholder="messages.codePlaceholder"
            required
          />
          <UiInput
            id="optional-bind-password"
            v-model="bindPassword"
            type="password"
            dir="ltr"
            :label="messages.passwordLabel"
            :placeholder="messages.passwordPlaceholder"
          />
          <div class="flex items-end">
            <UiButton type="submit" variant="secondary" :loading="bindBusy" block>
              {{ messages.bindButton }}
            </UiButton>
          </div>
        </div>
      </UiForm>

      <UiAlert v-if="bindFeedback" tone="success" :message="bindFeedback" class="mt-4" />
      <UiAlert v-if="bindError" tone="danger" :message="bindError" class="mt-4" />

      <div class="mt-4">
        <h3 class="mb-2 text-sm font-semibold text-slate-900">
          {{ messages.boundVouchersHeading }}
        </h3>
        <UiTable
          :columns="boundColumns"
          :rows="boundVouchers as unknown as Record<string, unknown>[]"
          row-key="uuid"
          :empty-title="messages.noBoundVouchers"
        >
          <template #cell-status="{ row }">
            <StatusBadge
              :tone="row.status === 'ACTIVE' ? 'success' : 'neutral'"
              :label="String(row.status)"
            />
          </template>
        </UiTable>
      </div>
    </BaseCard>
  </div>
</template>

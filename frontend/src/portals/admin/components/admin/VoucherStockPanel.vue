<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  approveVoucherStock,
  fetchVoucherStock,
  type VoucherStock,
  type VoucherStockState,
} from '../../../../api/client';
import BaseCard from '../../../../components/BaseCard.vue';
import { UiAlert, UiButton } from '../../../../components/ui';
import type { Locale } from '../../../../i18n/messages';

const props = defineProps<{
  authToken: string;
  locale: Locale;
  canApprove: boolean;
  refreshVersion: number;
}>();
const tr = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const states: VoucherStockState[] = [
  'PENDING_APPROVAL',
  'READY_UNUSED',
  'ACTIVATED_UNUSED',
  'USED',
  'EXPIRED',
  'EXHAUSTED',
  'SUSPENDED',
  'CANCELLED',
  'FUNDING_REVIEW',
];
const stateLabel = (state: VoucherStockState): string =>
  ({
    PENDING_APPROVAL: tr('بانتظار الاعتماد', 'Pending approval'),
    READY_UNUSED: tr('معتمدة وغير مفعلة', 'Approved, unused'),
    ACTIVATED_UNUSED: tr('مفعلة دون استهلاك مؤكد', 'Activated, no confirmed usage'),
    USED: tr('مستخدمة', 'Used'),
    EXPIRED: tr('منتهية الصلاحية', 'Expired'),
    EXHAUSTED: tr('مستنفدة', 'Exhausted'),
    SUSPENDED: tr('موقوفة', 'Suspended'),
    CANCELLED: tr('ملغاة', 'Cancelled'),
    FUNDING_REVIEW: tr('تحتاج مراجعة التمويل', 'Funding review'),
  })[state];

const stock = ref<VoucherStock | null>(null);
const batchId = ref('');
const state = ref('');
const page = ref(1);
const selectedId = ref<number | null>(null);
const externalRef = ref('');
const total = ref('');
const confirmed = ref(false);
const busy = ref(false);
const error = ref('');
const success = ref('');
const selected = computed(() =>
  stock.value?.batches.find((batch) => batch.id === selectedId.value),
);

async function refresh(resetPage = false) {
  if (busy.value) return;
  if (resetPage) page.value = 1;
  busy.value = true;
  error.value = '';
  try {
    stock.value = await fetchVoucherStock(props.authToken, batchId.value, state.value, page.value);
  } catch {
    error.value = tr('تعذّر تحميل المخزون.', 'Could not load voucher stock.');
    stock.value = null;
  } finally {
    busy.value = false;
  }
}

function choose(batch: VoucherStock['batches'][number]) {
  selectedId.value = batch.id;
  externalRef.value = '';
  total.value = '';
  confirmed.value = false;
  success.value = '';
}

async function approve() {
  if (busy.value || !selected.value || !confirmed.value || !props.canApprove) return;
  busy.value = true;
  error.value = '';
  success.value = '';
  try {
    await approveVoucherStock(props.authToken, selected.value.id, externalRef.value, total.value);
    success.value = tr(
      'تم اعتماد تمويل الدفعة. لم تسجل أي عملية بيع.',
      'Batch funding approved. No sale was recorded.',
    );
    selectedId.value = null;
    confirmed.value = false;
    externalRef.value = '';
    total.value = '';
  } catch (e) {
    error.value =
      tr('تعذّر اعتماد الدفعة. ', 'Batch approval failed. ') + (e instanceof Error ? e.message : '');
  } finally {
    busy.value = false;
  }
  if (success.value) await refresh();
}

async function changePage(delta: number) {
  page.value += delta;
  await refresh();
}
watch(
  () => props.refreshVersion,
  () => {
    void refresh(true);
  },
);
</script>

<template>
  <BaseCard
    :title="tr('مخزون الكروت الموحدة واعتماد الدفعات', 'Unified voucher stock and batch approval')"
  >
    <p class="mb-3 text-sm text-slate-600">
      {{
        tr(
          'المخزون هنا هو حالة الكروت في السيرفر، لا جرد المبيعات أو المخزون الفعلي في المحلات. اعتمد التمويل الموثق قبل التوزيع.',
          'Stock reflects server-side voucher states, not retail sales or physical shop stock. Approve verified funding before distribution.',
        )
      }}
    </p>
    <UiAlert v-if="error" tone="danger" :message="error" />
    <UiAlert v-if="success" tone="success" :message="success" />
    <div class="mb-4 flex flex-wrap items-end gap-3">
      <label class="text-sm">
        {{ tr('رقم الدفعة (اختياري)', 'Batch ID (optional)') }}
        <input
          v-model.trim="batchId"
          type="number"
          min="1"
          dir="ltr"
          class="block rounded border border-slate-300 p-2"
        />
      </label>
      <label class="text-sm">
        {{ tr('حالة الكرت', 'Voucher state') }}
        <select v-model="state" class="block rounded border border-slate-300 p-2">
          <option value="">{{ tr('الكل', 'All') }}</option>
          <option v-for="item in states" :key="item" :value="item">{{ stateLabel(item) }}</option>
        </select>
      </label>
      <UiButton :loading="busy" @click="refresh(true)">{{
        tr('عرض وتحديث', 'View / refresh')
      }}</UiButton>
    </div>
    <template v-if="stock">
      <div class="mb-4 grid grid-cols-2 gap-2 sm:grid-cols-4">
        <div
          v-for="(value, label) in {
            [tr('إجمالي الكروت', 'Total')]: stock.total,
            [tr('سبق تفعيلها', 'Ever activated')]: stock.activated,
            [tr('سبق استخدامها', 'Confirmed usage')]: stock.used,
          }"
          :key="label"
          class="rounded border border-slate-200 p-3"
        >
          <p class="text-xs">{{ label }}</p>
          <p class="text-lg font-semibold" dir="ltr">{{ value }}</p>
        </div>
        <div v-for="item in states" :key="item" class="rounded border border-slate-200 p-3">
          <p class="text-xs">{{ stateLabel(item) }}</p>
          <p class="text-lg font-semibold" dir="ltr">{{ stock.counts[item] ?? 0 }}</p>
        </div>
      </div>
      <h3 class="mb-2 text-sm font-semibold">
        {{
          tr(
            'أحدث الدفعات (حتى 100؛ ابحث بالرقم للدفعات الأقدم)',
            'Latest batches (up to 100; search by ID for older batches)',
          )
        }}
      </h3>
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead>
            <tr>
              <th>{{ tr('الدفعة', 'Batch') }}</th>
              <th>{{ tr('الكمية', 'Quantity') }}</th>
              <th>{{ tr('الجاهزة', 'Ready') }}</th>
              <th>{{ tr('التمويل', 'Funding') }}</th>
              <th>{{ tr('الإجراء', 'Action') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="batch in stock.batches" :key="batch.id" class="border-t border-slate-200">
              <td dir="ltr">{{ batch.id }} · {{ batch.batch_code }}</td>
              <td>{{ batch.quantity }}</td>
              <td>{{ batch.counts.READY_UNUSED ?? 0 }}</td>
              <td>
                {{
                  batch.valid_approval
                    ? tr('معتمدة', 'Approved')
                    : batch.approved_at_utc
                      ? tr('مراجعة مطلوبة', 'Review required')
                      : tr('غير معتمدة', 'Not approved')
                }}
              </td>
              <td>
                <UiButton
                  v-if="
                    canApprove &&
                    !batch.approved_at_utc &&
                    Number(batch.counts.PENDING_APPROVAL) === Number(batch.quantity)
                  "
                  size="sm"
                  data-testid="stock-select-batch"
                  @click="choose(batch)"
                  >{{ tr('اعتماد التمويل', 'Approve funding') }}</UiButton
                >
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <form
        v-if="selected && canApprove"
        data-testid="stock-approval-form"
        class="my-4 space-y-3 rounded border border-slate-300 p-3"
        @submit.prevent="approve"
      >
        <h3 class="font-semibold">
          {{ tr('اعتماد الدفعة', 'Approve batch') }} {{ selected.batch_code }}
        </h3>
        <label class="block text-sm"
          >{{ tr('مرجع إثبات التمويل الخارجي', 'External funding evidence reference') }}
          <input
            id="stock-proof-reference"
            v-model.trim="externalRef"
            required
            maxlength="128"
            class="block w-full rounded border border-slate-300 p-2"
          />
        </label>
        <label class="block text-sm"
          >{{ tr('إجمالي التمويل المستلم فعليًا', 'Verified total funds received') }} ({{
            selected.currency_code
          }})
          <input
            id="stock-funding-total"
            v-model.trim="total"
            required
            inputmode="decimal"
            pattern="[0-9]{1,14}(\.[0-9]{1,4})?"
            dir="ltr"
            class="block w-full rounded border border-slate-300 p-2"
          />
        </label>
        <label class="flex items-start gap-2 text-sm">
          <input id="stock-confirm-funding" v-model="confirmed" type="checkbox" required />
          {{
            tr(
              'أؤكد التحقق من استلام هذا التمويل خارج النظام، وأنه لم يسجل أو يخصص سابقًا. هذا ليس تسجيل بيع.',
              'I confirm these funds were independently verified as received outside the platform and have not been recorded or allocated before. This is not a sale.',
            )
          }}
        </label>
        <UiButton type="submit" :disabled="!confirmed" :loading="busy">{{
          tr('اعتماد', 'Approve')
        }}</UiButton>
      </form>
      <h3 class="mb-2 mt-4 text-sm font-semibold">{{ tr('فرز الكروت', 'Voucher inventory') }}</h3>
      <div class="overflow-x-auto">
        <table class="w-full text-sm">
          <thead>
            <tr>
              <th>ID</th>
              <th>{{ tr('الدفعة', 'Batch') }}</th>
              <th>{{ tr('الحالة', 'State') }}</th>
              <th>{{ tr('البايت المؤكد', 'Confirmed bytes') }}</th>
              <th>{{ tr('الثواني المؤكدة', 'Confirmed seconds') }}</th>
              <th>{{ tr('الانتهاء UTC', 'Expires UTC') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="voucher in stock.vouchers"
              :key="voucher.id"
              class="border-t border-slate-200"
            >
              <td>{{ voucher.id }}</td>
              <td>{{ voucher.batch_id }}</td>
              <td>{{ stateLabel(voucher.inventory_state) }}</td>
              <td>{{ voucher.confirmed_bytes_consumed ?? '—' }}</td>
              <td>{{ voucher.confirmed_seconds_consumed ?? '—' }}</td>
              <td dir="ltr">{{ voucher.expires_at_utc ?? '—' }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="mt-3 flex items-center gap-2">
        <UiButton :disabled="busy || stock.page <= 1" size="sm" @click="changePage(-1)">{{
          tr('السابق', 'Previous')
        }}</UiButton>
        <span dir="ltr">{{ stock.page }} / {{ stock.last_page }}</span>
        <UiButton
          :disabled="busy || stock.page >= stock.last_page"
          size="sm"
          @click="changePage(1)"
          >{{ tr('التالي', 'Next') }}</UiButton
        >
      </div>
    </template>
  </BaseCard>
</template>

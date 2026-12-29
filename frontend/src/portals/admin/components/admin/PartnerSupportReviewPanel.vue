<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { UiAlert, UiButton, UiPagination, UiSelect } from '../../../../components/ui';
import {
  getSupportTickets,
  reviewSupportTicket,
  type SupportTicket,
} from '../../../../api/partnerServices';
import { formatDateTime } from '../../../../utils/formatters';

const props = defineProps<{ token?: string; locale: 'ar' | 'en' }>();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const tickets = ref<SupportTicket[]>([]);
const total = ref(0);
const page = ref(1);
const status = ref('');
const pageSize = 15;
const state = ref<'idle' | 'loading' | 'loaded' | 'error'>('idle');
const selected = ref<SupportTicket | null>(null);
const response = ref('');
const resolution = ref<'IN_PROGRESS' | 'RESOLVED'>('IN_PROGRESS');
const submitting = ref(false);
const message = ref<'idle' | 'success' | 'error'>('idle');
let generation = 0;
watch(
  () => props.token,
  () => {
    generation++;
    tickets.value = [];
    total.value = 0;
    page.value = 1;
    selected.value = null;
    response.value = '';
    state.value = message.value = 'idle';
    submitting.value = false;
  },
);
const statuses = computed(() => [
  { value: '', label: t('كل الحالات', 'All statuses') },
  { value: 'OPEN', label: t('مفتوح', 'Open') },
  { value: 'IN_PROGRESS', label: t('قيد المراجعة', 'In progress') },
  { value: 'RESOLVED', label: t('تم الحل', 'Resolved') },
]);
function statusLabel(status: string) {
  return statuses.value.find((row) => row.value === status)?.label ?? status;
}
async function load() {
  if (!props.token || state.value === 'loading') return;
  const gen = generation;
  state.value = 'loading';
  tickets.value = [];
  selected.value = null;
  response.value = '';
  try {
    const result = await getSupportTickets(props.token, true, {
      status: status.value,
      page: page.value,
      per_page: pageSize,
    });
    if (gen !== generation) return;
    tickets.value = result.tickets;
    total.value = result.total;
    state.value = 'loaded';
  } catch {
    if (gen === generation) state.value = 'error';
  }
}
function select(ticket: SupportTicket) {
  selected.value = ticket;
  response.value = '';
  resolution.value = 'IN_PROGRESS';
  message.value = 'idle';
}
async function review() {
  if (
    !props.token ||
    !selected.value ||
    selected.value.status === 'RESOLVED' ||
    !response.value.trim() ||
    submitting.value
  )
    return;
  const gen = generation;
  const ticket = selected.value;
  submitting.value = true;
  message.value = 'idle';
  try {
    await reviewSupportTicket(props.token, ticket.id, {
      revision: ticket.revision,
      status: resolution.value,
      response: response.value.trim(),
    });
    if (gen === generation) {
      message.value = 'success';
      await load();
    }
  } catch {
    if (gen === generation) message.value = 'error';
  } finally {
    if (gen === generation) submitting.value = false;
  }
}
function date(value: string) {
  return formatDateTime(
    /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?$/.test(value)
      ? value.replace(' ', 'T') + 'Z'
      : value,
    props.locale,
  );
}
</script>

<template>
  <section
    class="space-y-4 rounded-xl border border-slate-200 bg-white p-4"
    :dir="locale === 'ar' ? 'rtl' : 'ltr'"
    data-testid="admin-partner-support-panel"
  >
    <div class="flex flex-wrap items-center justify-between gap-3">
      <h2 class="font-semibold">
        {{ t('مراجعة تذاكر دعم الشركاء', 'Partner support ticket review') }}
      </h2>
      <UiButton
        variant="secondary"
        size="sm"
        :disabled="!token || submitting"
        :loading="state === 'loading'"
        @click="load"
        >{{ t('عرض / تحديث', 'Load / refresh') }}</UiButton
      >
    </div>
    <p class="text-xs text-slate-600">
      {{
        t(
          'المراجعة تسجل رد الدعم وحالة الطلب فقط. لا تغير أي بيانات مالية أو شبكية.',
          'Review records only a support response and ticket status. It does not modify financial or network data.',
        )
      }}
    </p>
    <UiSelect
      id="admin-partner-ticket-status"
      v-model="status"
      :label="t('الحالة', 'Status')"
      :options="statuses"
      :disabled="state === 'loading' || submitting"
      @update:model-value="
        page = 1;
        load();
      "
    />
    <UiAlert
      v-if="state === 'error'"
      tone="danger"
      :message="t('تعذر تحميل التذاكر. أعد المحاولة.', 'Cannot load tickets. Retry.')"
    />
    <UiAlert
      v-if="message === 'success'"
      tone="success"
      :message="t('تم حفظ مراجعة التذكرة.', 'Ticket review saved.')"
    />
    <p v-if="state === 'loading'" role="status" class="text-sm">
      {{ t('جارٍ التحميل', 'Loading') }}
    </p>
    <p v-if="state === 'loaded' && !tickets.length" class="text-sm text-slate-600">
      {{ t('لا طلبات مطابقة.', 'No matching tickets.') }}
    </p>
    <div
      v-for="ticket in tickets"
      :key="ticket.id"
      class="flex flex-wrap items-center gap-3 justify-between border rounded-lg border-slate-200 p-3"
    >
      <div class="min-w-0 break-words">
        <p class="font-semibold text-sm">#{{ ticket.id }} · {{ ticket.subject }}</p>
        <p class="text-xs text-slate-600">
          {{ t('الشريك', 'Partner') }} #{{ ticket.partner_id }} · {{ t('الشبكة', 'Network') }}
          {{ ticket.network_id === null ? '—' : '#' + ticket.network_id }} ·
          {{ statusLabel(ticket.status) }} · {{ date(ticket.created_at) }}
        </p>
      </div>
      <UiButton size="sm" variant="secondary" :disabled="submitting" @click="select(ticket)">{{
        t('التفاصيل', 'Details')
      }}</UiButton>
    </div>
    <UiPagination
      v-if="state === 'loaded'"
      :page="page"
      :page-size="pageSize"
      :total-items="total"
      :previous-label="t('السابق', 'Previous')"
      :next-label="t('التالي', 'Next')"
      @update:page="
        page = $event;
        load();
      "
    />
    <div v-if="selected" class="space-y-2 rounded-lg bg-slate-50 p-3">
      <h3 class="text-sm font-semibold break-words">#{{ selected.id }} · {{ selected.subject }}</h3>
      <p class="text-sm whitespace-pre-wrap break-words">{{ selected.description }}</p>
      <p v-if="selected.response" class="border-t pt-2 text-sm whitespace-pre-wrap break-words">
        {{ t('الرد السابق:', 'Previous response:') }} {{ selected.response }}
      </p>
      <form v-if="selected.status !== 'RESOLVED'" class="space-y-3" @submit.prevent="review">
        <UiSelect
          id="support-review-status"
          :model-value="resolution"
          :label="t('حالة المراجعة', 'Review status')"
          :disabled="submitting"
          :options="statuses.filter((s) => s.value === 'IN_PROGRESS' || s.value === 'RESOLVED')"
          @update:model-value="resolution = $event as 'IN_PROGRESS' | 'RESOLVED'"
        />
        <label class="flex flex-col gap-1 text-xs font-semibold"
          >{{ t('رد الدعم (بدون أسرار)', 'Support response (no secrets)')
          }}<textarea
            v-model="response"
            required
            maxlength="4000"
            class="min-h-24 rounded-lg border border-slate-300 p-2 text-sm"
            :disabled="submitting"
          />
        </label>
        <UiAlert
          v-if="message === 'error'"
          tone="warning"
          :message="
            t(
              'لم يتأكد الحفظ، أو تمت مراجعة الطلب مسبقاً. تحقق بعد التحديث.',
              'Save was not confirmed, or the ticket changed. Refresh to verify.',
            )
          "
        />
        <UiButton type="submit" :disabled="!response.trim()" :loading="submitting">{{
          t('حفظ مراجعة الطلب', 'Save ticket review')
        }}</UiButton>
      </form>
    </div>
  </section>
</template>

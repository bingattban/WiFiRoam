<script setup lang="ts">
import { meetsAccountPasswordPolicy } from '../../../utils/accountPassword';
import { computed, ref, watch } from 'vue';
import { Bell, CircleHelp, Contact, ReceiptText, RefreshCw } from 'lucide-vue-next';
import {
  UiAlert,
  UiButton,
  UiPagination,
  UiSelect,
  UiTable,
  type TableColumn,
} from '../../../components/ui';
import { formatDateTime } from '../../../utils/formatters';
import type { PartnerNetworkItem } from '../../../api/client';
import { confirmPortalMfa, enrollPortalMfa } from '../../../api/client';
import {
  changePartnerPassword,
  getPartnerNotifications,
  getProfile,
  getSupportTickets,
  getTariffs,
  PartnerHttpError,
  submitSupportTicket,
  type PartnerNotifications,
  type PartnerProfile,
  type SupportInput,
  type SupportList,
  type TariffProjection,
} from '../../../api/partnerServices';

const props = defineProps<{
  token?: string;
  locale: 'ar' | 'en';
  networks: PartnerNetworkItem[];
}>();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const pageSize = 15;
type Section = 'profile' | 'tariffs' | 'notifications' | 'support';
type State = 'idle' | 'loading' | 'loaded' | 'error';
const states = ref<Record<Section, State>>({
  profile: 'idle',
  tariffs: 'idle',
  notifications: 'idle',
  support: 'idle',
});
const profile = ref<PartnerProfile | null>(null);
const tariffs = ref<TariffProjection | null>(null);
const notes = ref<PartnerNotifications | null>(null);
const tickets = ref<SupportList | null>(null);
const partnerId = ref('');
const supportPartner = ref('');
const supportNetwork = ref('');
const ticketStatus = ref('');
const tariffPeriod = ref('ALL');
const tariffPage = ref(1);
const commissionPage = ref(1);
const notePage = ref(1);
const ticketPage = ref(1);
const noteCategory = ref('');
const unreadOnly = ref(false);
const noteSearch = ref('');
const subject = ref('');
const description = ref('');
const pending = ref<SupportInput | null>(null);
const sending = ref(false);
const submitError = ref('');
const sentId = ref<number | null>(null);
const password = ref('');
const nextPassword = ref('');
const confirmPassword = ref('');
const passwordBusy = ref(false);
const passwordState = ref<'idle' | 'success' | 'error'>('idle');
const mfaSecret = ref('');
const mfaCode = ref('');
const mfaBusy = ref(false);
const mfaState = ref<'idle' | 'success' | 'error'>('idle');
const mfaErrorMessage = ref('');
let generation = 0;

function reset() {
  generation++;
  states.value = { profile: 'idle', tariffs: 'idle', notifications: 'idle', support: 'idle' };
  profile.value = tariffs.value = notes.value = tickets.value = null;
  partnerId.value = supportPartner.value = supportNetwork.value = '';
  subject.value = description.value = '';
  pending.value = null;
  sending.value = false;
  submitError.value = '';
  sentId.value = null;
  password.value =
    nextPassword.value =
    confirmPassword.value =
    mfaSecret.value =
    mfaCode.value =
      '';
  passwordState.value = mfaState.value = 'idle';
  mfaErrorMessage.value = '';
  passwordBusy.value = mfaBusy.value = false;
  tariffPage.value = commissionPage.value = notePage.value = ticketPage.value = 1;
}
watch(() => props.token, reset);

function date(value: string | null | undefined) {
  if (!value) return '—';
  const explicit = /^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d+)?$/.test(value)
    ? value.replace(' ', 'T') + 'Z'
    : value;
  return formatDateTime(explicit, props.locale);
}
const partnerName = (id: number) => {
  const row = profile.value?.partners.find((p) => p.id === id);
  return row ? (props.locale === 'ar' ? row.display_name_ar : row.display_name_en) : `#${id}`;
};
const partnerOptions = computed(() =>
  (profile.value?.partners ?? []).map((p) => ({
    value: String(p.id),
    label: partnerName(p.id),
  })),
);
const supportNetworkOptions = computed(() => [
  { value: '', label: t('الشريك عموماً', 'Partner-wide') },
  ...props.networks
    .filter((n) => String(n.partner_id) === supportPartner.value)
    .map((n) => ({
      value: String(n.id),
      label: n.name,
    })),
]);
const statusOptions = computed(() => [
  { value: '', label: t('كل الحالات', 'All statuses') },
  { value: 'OPEN', label: t('مفتوح', 'Open') },
  { value: 'IN_PROGRESS', label: t('قيد المراجعة', 'In progress') },
  { value: 'RESOLVED', label: t('تم الحل', 'Resolved') },
]);
function statusLabel(value: string) {
  return statusOptions.value.find((o) => o.value === value)?.label ?? value;
}

async function loadProfile() {
  if (!props.token) return false;
  // One request at a time; other sections have a separate retry action.
  if (states.value.profile === 'loading') return false;
  const gen = generation;
  const token = props.token;
  states.value.profile = 'loading';
  profile.value = null;
  try {
    const result = await getProfile(token);
    if (gen !== generation) return false;
    if (!Array.isArray(result.partners) || !Array.isArray(result.memberships) || !result.account)
      throw new Error('INVALID_RESPONSE');
    profile.value = result;
    const ids = result.partners.map((p) => String(p.id));
    if (tickets.value?.tickets.some((ticket) => !ids.includes(String(ticket.partner_id)))) {
      tickets.value = null;
      states.value.support = 'idle';
    }
    if (
      notes.value?.notifications.some(
        (note) => note.partner_id != null && !ids.includes(String(note.partner_id)),
      )
    ) {
      notes.value = null;
      states.value.notifications = 'idle';
    }
    if (!ids.includes(partnerId.value)) {
      partnerId.value = ids[0] ?? '';
      tariffs.value = null;
    }
    if (!ids.includes(supportPartner.value)) {
      supportPartner.value = ids[0] ?? '';
      supportNetwork.value = '';
    }
    states.value.profile = 'loaded';
    return true;
  } catch {
    if (gen === generation) {
      states.value.profile = 'error';
      tariffs.value = tickets.value = notes.value = null;
      states.value.tariffs = states.value.support = states.value.notifications = 'idle';
    }
    return false;
  }
}
async function loadTariffs() {
  if (!props.token || states.value.tariffs === 'loading') return;
  const token = props.token;
  const gen = generation;
  states.value.tariffs = 'loading';
  tariffs.value = null;
  try {
    if (!profile.value && !(await loadProfile())) throw new Error('PROFILE_REQUIRED');
    if (gen !== generation) return;
    const id = Number(partnerId.value);
    if (!id) {
      states.value.tariffs = 'loaded';
      return;
    }
    const result = await getTariffs(token, {
      partner_id: id,
      period: tariffPeriod.value,
      tariff_page: tariffPage.value,
      commission_page: commissionPage.value,
      per_page: pageSize,
    });
    if (gen !== generation) return;
    if (
      result.partner_id !== id ||
      !Array.isArray(result.tariffs) ||
      !Array.isArray(result.commissions) ||
      [...result.tariffs, ...result.commissions].some(
        (r) => r.partner_id !== null && r.partner_id !== id,
      )
    ) {
      throw new Error('INVALID_SCOPE');
    }
    tariffs.value = result;
    states.value.tariffs = 'loaded';
  } catch {
    if (gen === generation) states.value.tariffs = 'error';
  }
}
async function loadNotes() {
  if (!props.token || states.value.notifications === 'loading') return;
  const token = props.token;
  const gen = generation;
  states.value.notifications = 'loading';
  notes.value = null;
  try {
    const result = await getPartnerNotifications(token, {
      category: noteCategory.value,
      search: noteSearch.value.trim(),
      unread_only: unreadOnly.value ? 1 : undefined,
      page: notePage.value,
      per_page: pageSize,
    });
    if (gen !== generation) return;
    if (!Array.isArray(result.notifications) || !result.pagination)
      throw new Error('INVALID_RESPONSE');
    notes.value = result;
    states.value.notifications = 'loaded';
  } catch {
    if (gen === generation) states.value.notifications = 'error';
  }
}
async function loadTickets() {
  if (!props.token || states.value.support === 'loading') return;
  const gen = generation;
  const token = props.token;
  states.value.support = 'loading';
  tickets.value = null;
  try {
    if (!profile.value && !(await loadProfile())) throw new Error('PROFILE_REQUIRED');
    if (gen !== generation) return;
    const result = await getSupportTickets(token, false, {
      status: ticketStatus.value,
      page: ticketPage.value,
      per_page: pageSize,
    });
    if (gen !== generation) return;
    const ids = new Set(profile.value?.partners.map((p) => p.id));
    if (!Array.isArray(result.tickets) || result.tickets.some((r) => !ids.has(r.partner_id)))
      throw new Error('INVALID_SCOPE');
    tickets.value = result;
    states.value.support = 'loaded';
  } catch {
    if (gen === generation) states.value.support = 'error';
  }
}
function changeTariffFilter() {
  tariffPage.value = commissionPage.value = 1;
  void loadTariffs();
}
async function sendTicket() {
  if (!props.token || sending.value) return;
  const token = props.token;
  const gen = generation;
  submitError.value = '';
  sentId.value = null;
  if (!pending.value) {
    const id = Number(supportPartner.value);
    if (
      !profile.value?.partners.some((p) => p.id === id) ||
      !subject.value.trim() ||
      !description.value.trim()
    )
      return;
    if (typeof crypto.randomUUID !== 'function') {
      submitError.value = t(
        'يتطلب إرسال الطلب اتصالاً آمناً يدعم مفاتيح الطلب.',
        'Submitting a ticket requires a secure connection that supports request keys.',
      );
      return;
    }
    pending.value = {
      partner_id: id,
      network_id: supportNetwork.value ? Number(supportNetwork.value) : null,
      request_key: crypto.randomUUID(),
      subject: subject.value.trim(),
      description: description.value.trim(),
    };
  }
  sending.value = true;
  try {
    const result = await submitSupportTicket(token, pending.value);
    if (gen !== generation) return;
    sentId.value = result.ticket.id;
    pending.value = null;
    subject.value = description.value = '';
    ticketPage.value = 1;
    void loadTickets();
  } catch (error) {
    if (gen !== generation) return;
    // A confirmed rejection may be corrected. For an ambiguous transport failure,
    // retain the identical idempotency key + content for retry.
    if (error instanceof PartnerHttpError && [400, 403, 422].includes(error.status)) {
      pending.value = null;
      submitError.value = t(
        'رُفض الطلب؛ تحقق من المدخلات والنطاق.',
        'Request rejected; check the input and scope.',
      );
    } else {
      submitError.value = t(
        'لم يتأكد الاستلام. أعد محاولة الطلب نفسه دون تغيير محتواه.',
        'Delivery not confirmed. Retry the same request without changing its content.',
      );
    }
  } finally {
    if (gen === generation) sending.value = false;
  }
}
async function changePassword() {
  if (
    !props.token ||
    passwordBusy.value ||
    nextPassword.value !== confirmPassword.value ||
    !meetsAccountPasswordPolicy(nextPassword.value, 12)
  )
    return;
  const gen = generation;
  passwordBusy.value = true;
  passwordState.value = 'idle';
  try {
    const result = await changePartnerPassword(props.token, password.value, nextPassword.value);
    if (gen === generation) passwordState.value = result.password_changed ? 'success' : 'error';
  } catch {
    if (gen === generation) passwordState.value = 'error';
  } finally {
    if (gen === generation) {
      passwordBusy.value = false;
      password.value = nextPassword.value = confirmPassword.value = '';
    }
  }
}
async function setupMfa() {
  if (!props.token || mfaBusy.value) return;
  const gen = generation;
  mfaBusy.value = true;
  mfaState.value = 'idle';
  mfaErrorMessage.value = '';
  try {
    const secret = await enrollPortalMfa(props.token);
    if (gen === generation) mfaSecret.value = secret;
  } catch {
    if (gen === generation) mfaState.value = 'error';
  } finally {
    if (gen === generation) mfaBusy.value = false;
  }
}
async function verifyMfa() {
  if (!props.token || mfaBusy.value || !/^\d{6}$/.test(mfaCode.value)) return;
  const gen = generation;
  mfaBusy.value = true;
  mfaErrorMessage.value = '';
  try {
    await confirmPortalMfa(props.token, mfaCode.value);
    if (gen === generation) {
      mfaCode.value = mfaSecret.value = '';
      mfaState.value = 'success';
      void loadProfile();
    }
  } catch (err) {
    if (gen === generation) {
      mfaState.value = 'error';
      if (err instanceof Error && err.message.startsWith('MFA_LOCKED:')) {
        const seconds = err.message.slice('MFA_LOCKED:'.length);
        mfaErrorMessage.value = t(
          `تم تجاوز عدد محاولات التحقق المسموح بها. يرجى الانتظار ${seconds} ثانية ثم المحاولة مجددًا.`,
          `Too many verification attempts. Please wait ${seconds} seconds and try again.`,
        );
      } else if (err instanceof Error && err.message === 'HTTP_429') {
        mfaErrorMessage.value = t(
          'محاولات كثيرة جدًا. يرجى الانتظار قليلًا ثم المحاولة مجددًا.',
          'Too many attempts. Please wait briefly and try again.',
        );
      }
    }
  } finally {
    if (gen === generation) {
      mfaBusy.value = false;
      mfaCode.value = '';
    }
  }
}

function packageLabel(r: { package_name_ar: string | null; package_name_en: string | null }) {
  return (
    (props.locale === 'ar' ? r.package_name_ar : r.package_name_en) ??
    t('كل الباقات', 'All packages')
  );
}
function ruleScope(id: number | null) {
  return id === null ? t('قاعدة عامة', 'Global candidate') : partnerName(id);
}
const tariffRows = computed(() =>
  (tariffs.value?.tariffs ?? []).map((r) => ({
    id: r.id,
    scope: ruleScope(r.partner_id),
    package: packageLabel(r),
    version: r.version_number,
    rate:
      r.pricing_basis === 'TIME_ONLY_APPROVED'
        ? `${r.rate_per_hour ?? '—'} ${r.currency_code}/h`
        : `${r.rate_per_gb} ${r.currency_code}/GB`,
    period: `${date(r.effective_from_utc)} — ${date(r.effective_to_utc)}`,
  })),
);
const commissionRows = computed(() =>
  (tariffs.value?.commissions ?? []).map((r) => ({
    id: r.id,
    scope: ruleScope(r.partner_id),
    package: packageLabel(r),
    commission: `${r.rate_percent}% + ${r.fixed_amount} ${r.currency_code}`,
    basis: r.commission_basis,
    liable: r.liable_party,
    period: `${date(r.effective_from_utc)} — ${date(r.effective_to_utc)}`,
  })),
);
const tariffColumns = computed<TableColumn[]>(() => [
  { key: 'scope', label: t('النطاق', 'Scope') },
  { key: 'package', label: t('الباقة', 'Package') },
  { key: 'version', label: t('الإصدار', 'Version') },
  { key: 'rate', label: t('السعر', 'Rate') },
  { key: 'period', label: t('فترة السريان', 'Effective period') },
]);
const commissionColumns = computed<TableColumn[]>(() => [
  { key: 'scope', label: t('النطاق', 'Scope') },
  { key: 'package', label: t('الباقة', 'Package') },
  { key: 'commission', label: t('العمولة', 'Fee') },
  { key: 'basis', label: t('الأساس', 'Basis') },
  { key: 'liable', label: t('الطرف الملزم', 'Liable party') },
  { key: 'period', label: t('فترة السريان', 'Effective period') },
]);
</script>

<template>
  <section id="partner-tariffs" data-stitch-screen="UI-120" class="service-panel">
    <header class="service-header">
      <h2>
        <ReceiptText aria-hidden="true" />
        {{ t('أسعار وعمولات الشريك', 'Partner tariffs and commissions') }}
      </h2>
      <UiButton
        variant="secondary"
        size="sm"
        :disabled="!token"
        :loading="states.tariffs === 'loading'"
        data-testid="partner-load-tariffs"
        @click="loadTariffs"
        ><RefreshCw class="h-4 w-4" aria-hidden="true" />{{
          t('عرض / تحديث', 'Load / refresh')
        }}</UiButton
      >
    </header>
    <p class="text-xs text-slate-600">
      {{
        t(
          'القواعد المعتمدة للشريك والباقة، بما فيها القواعد العامة المرشحة. لا توجد تعرفة خاصة بالشبكة؛ الأولوية يحددها محرك الفوترة عند الاستهلاك، ولا تعيد هذه الشاشة احتساب الاستحقاقات.',
          'Approved partner/package rules and global candidates. There is no network-specific tariff; the billing engine determines precedence at usage time. This view never recalculates entitlements.',
        )
      }}
    </p>
    <div v-if="profile" class="grid gap-3 sm:grid-cols-2">
      <UiSelect
        id="tariff-partner"
        v-model="partnerId"
        :label="t('الشريك ضمن نطاقي', 'Partner in scope')"
        :options="partnerOptions"
        :disabled="states.tariffs === 'loading'"
        @update:model-value="changeTariffFilter"
      />
      <UiSelect
        id="tariff-period"
        v-model="tariffPeriod"
        :label="t('فترة السريان', 'Effective period')"
        :disabled="states.tariffs === 'loading'"
        :options="[
          { value: 'ALL', label: t('الكل', 'All') },
          { value: 'CURRENT', label: t('الحالية', 'Current') },
          { value: 'HISTORICAL', label: t('التاريخية', 'Historical') },
          { value: 'FUTURE', label: t('المستقبلية', 'Future') },
        ]"
        @update:model-value="changeTariffFilter"
      />
    </div>
    <UiAlert
      v-if="states.tariffs === 'error'"
      tone="danger"
      :message="t('تعذر التحقق من التعرفة. أعد المحاولة.', 'Unable to verify tariffs. Retry.')"
    />
    <template v-if="states.tariffs === 'loaded' || states.tariffs === 'loading'">
      <h3 class="font-semibold text-sm">
        {{ t('إصدارات التعرفة المعتمدة', 'Approved tariff versions') }}
      </h3>
      <UiTable
        :rows="tariffRows"
        :columns="tariffColumns"
        row-key="id"
        :loading="states.tariffs === 'loading'"
        :loading-label="t('جارٍ التحميل', 'Loading')"
        :empty-title="t('لا توجد تعرفة ضمن النطاق', 'No tariff in scope')"
      />
      <UiPagination
        v-if="tariffs"
        :page="tariffPage"
        :page-size="pageSize"
        :total-items="tariffs.tariff_total"
        :previous-label="t('السابق', 'Previous')"
        :next-label="t('التالي', 'Next')"
        @update:page="
          tariffPage = $event;
          loadTariffs();
        "
      />
      <h3 class="font-semibold text-sm">
        {{ t('قواعد عمولة المنصة', 'Platform commission rules') }}
      </h3>
      <UiTable
        :rows="commissionRows"
        :columns="commissionColumns"
        row-key="id"
        :loading="states.tariffs === 'loading'"
        :loading-label="t('جارٍ التحميل', 'Loading')"
        :empty-title="t('لا توجد عمولة ضمن النطاق', 'No fee in scope')"
      />
      <UiPagination
        v-if="tariffs"
        :page="commissionPage"
        :page-size="pageSize"
        :total-items="tariffs.commission_total"
        :previous-label="t('السابق', 'Previous')"
        :next-label="t('التالي', 'Next')"
        @update:page="
          commissionPage = $event;
          loadTariffs();
        "
      />
    </template>
  </section>

  <section id="partner-notifications" data-stitch-screen="UI-121" class="service-panel">
    <header class="service-header">
      <h2>
        <Bell aria-hidden="true" /> {{ t('إشعارات الشريك', 'Partner notifications') }}
        <span v-if="notes" class="text-xs font-normal"
          >({{ notes.unread_count }} {{ t('غير مقروء', 'unread') }})</span
        >
      </h2>
      <UiButton
        variant="secondary"
        size="sm"
        :disabled="!token"
        :loading="states.notifications === 'loading'"
        data-testid="partner-load-notifications"
        @click="loadNotes"
        ><RefreshCw class="h-4 w-4" aria-hidden="true" />{{
          t('عرض / تحديث', 'Load / refresh')
        }}</UiButton
      >
    </header>
    <form
      v-if="states.notifications !== 'idle'"
      class="grid items-end gap-3 sm:grid-cols-3"
      @submit.prevent="
        notePage = 1;
        loadNotes();
      "
    >
      <label class="service-label"
        >{{ t('بحث في الإشعارات', 'Search notifications')
        }}<input
          v-model="noteSearch"
          class="service-input"
          type="search"
          maxlength="150"
          :disabled="states.notifications === 'loading'"
      /></label>
      <UiSelect
        id="note-category"
        v-model="noteCategory"
        :label="t('الفئة', 'Category')"
        :options="[
          { value: '', label: t('الكل', 'All') },
          ...['SYSTEM', 'VOUCHER', 'QUOTA', 'EXPIRY', 'FINANCIAL', 'OPERATIONAL'].map((value) => ({
            value,
            label: value,
          })),
        ]"
        :disabled="states.notifications === 'loading'"
      />
      <div class="flex flex-wrap gap-3 items-center">
        <label class="flex items-center gap-2 text-xs"
          ><input v-model="unreadOnly" type="checkbox" />{{
            t('غير مقروء فقط', 'Unread only')
          }}</label
        ><UiButton
          type="submit"
          size="sm"
          :disabled="!token || states.notifications === 'loading'"
          >{{ t('تصفية', 'Filter') }}</UiButton
        >
      </div>
    </form>
    <UiAlert
      v-if="states.notifications === 'error'"
      tone="danger"
      :message="t('تعذر تحميل الإشعارات. أعد المحاولة.', 'Cannot load notifications. Retry.')"
    />
    <p v-if="states.notifications === 'loading'" role="status" class="text-sm text-slate-600">
      {{ t('جارٍ التحميل', 'Loading') }}
    </p>
    <p v-if="notes && !notes.notifications.length" class="text-sm text-slate-600">
      {{ t('لا إشعارات مطابقة', 'No matching notifications') }}
    </p>
    <div v-if="notes" class="grid gap-2">
      <article
        v-for="note in notes.notifications"
        :key="note.id"
        class="rounded-lg border border-slate-200 p-3"
      >
        <div class="flex flex-wrap justify-between gap-2">
          <h3 class="font-semibold break-words">
            {{ locale === 'ar' ? note.title_ar : note.title_en }}
          </h3>
          <span class="text-xs text-slate-600"
            >{{ note.category }} ·
            {{ note.read_at_utc ? t('مقروء', 'Read') : t('غير مقروء', 'Unread') }}</span
          >
        </div>
        <p class="text-sm whitespace-pre-wrap break-words mt-1">
          {{ locale === 'ar' ? note.body_ar : note.body_en }}
        </p>
        <p class="mt-1 text-xs text-slate-500">#{{ note.id }} · {{ date(note.created_at) }}</p>
      </article>
      <UiPagination
        :page="notePage"
        :page-size="pageSize"
        :total-items="notes.pagination.total"
        :previous-label="t('السابق', 'Previous')"
        :next-label="t('التالي', 'Next')"
        @update:page="
          notePage = $event;
          loadNotes();
        "
      />
    </div>
    <p class="text-xs text-slate-500">
      {{
        t(
          'سجل الإشعارات للقراءة فقط في هذا الإصدار.',
          'Notification history is read-only in this release.',
        )
      }}
    </p>
  </section>

  <section id="partner-support" data-stitch-screen="UI-122" class="service-panel">
    <header class="service-header">
      <h2><CircleHelp aria-hidden="true" />{{ t('دعم الشريك', 'Partner support') }}</h2>
      <UiButton
        variant="secondary"
        size="sm"
        :disabled="!token"
        :loading="states.support === 'loading'"
        data-testid="partner-load-support"
        @click="loadTickets"
        ><RefreshCw class="h-4 w-4" aria-hidden="true" />{{
          t('عرض / تحديث', 'Load / refresh')
        }}</UiButton
      >
    </header>
    <p class="text-xs text-slate-600">
      {{
        t(
          'الطلب يفتح تذكرة مراجعة فقط، ولا يغير إعدادات الشبكة أو الأرصدة أو التسوية. لا تضع كلمات مرور أو مفاتيح في الرسالة.',
          'A request opens a support ticket only; it does not change network settings, balances or settlements. Do not include passwords or keys.',
        )
      }}
    </p>
    <UiSelect
      id="ticket-status"
      v-model="ticketStatus"
      :label="t('حالة الطلب', 'Ticket status')"
      :options="statusOptions"
      :disabled="states.support === 'loading' || !token"
      @update:model-value="
        ticketPage = 1;
        loadTickets();
      "
    />
    <UiAlert
      v-if="states.support === 'error'"
      tone="danger"
      :message="t('تعذر تحميل الطلبات. أعد المحاولة.', 'Cannot load tickets. Retry.')"
    />
    <p v-if="states.support === 'loading'" role="status" class="text-sm text-slate-600">
      {{ t('جارٍ التحميل', 'Loading') }}
    </p>
    <p v-if="tickets && !tickets.tickets.length" class="text-sm text-slate-600">
      {{ t('لا طلبات مطابقة', 'No matching tickets') }}
    </p>
    <div v-if="tickets" class="grid gap-2">
      <details
        v-for="ticket in tickets.tickets"
        :key="ticket.id"
        class="rounded-lg border border-slate-200 p-3 text-sm"
      >
        <summary class="cursor-pointer font-semibold break-words">
          #{{ ticket.id }} · {{ ticket.subject }} · {{ statusLabel(ticket.status) }}
        </summary>
        <p class="text-xs text-slate-600 mt-2">
          {{ partnerName(ticket.partner_id) }} ·
          {{
            ticket.network_id
              ? (networks.find((n) => n.id === ticket.network_id)?.name ?? '#' + ticket.network_id)
              : t('الشريك عموماً', 'Partner-wide')
          }}
          · {{ date(ticket.created_at) }}
        </p>
        <p class="mt-2 whitespace-pre-wrap break-words">{{ ticket.description }}</p>
        <p v-if="ticket.response" class="mt-2 border-t pt-2 whitespace-pre-wrap break-words">
          {{ t('رد الدعم:', 'Support response:') }} {{ ticket.response }}
        </p>
      </details>
      <UiPagination
        :page="ticketPage"
        :page-size="pageSize"
        :total-items="tickets.total"
        :previous-label="t('السابق', 'Previous')"
        :next-label="t('التالي', 'Next')"
        @update:page="
          ticketPage = $event;
          loadTickets();
        "
      />
    </div>
    <form
      v-if="partnerOptions.length"
      class="space-y-3 border-t border-slate-200 pt-3"
      @submit.prevent="sendTicket"
    >
      <h3 class="font-semibold">{{ t('فتح طلب دعم مقيد', 'Open scoped support ticket') }}</h3>
      <div class="grid gap-3 sm:grid-cols-2">
        <UiSelect
          id="support-partner"
          v-model="supportPartner"
          :label="t('الشريك', 'Partner')"
          :options="partnerOptions"
          :disabled="!!pending || sending"
          @update:model-value="supportNetwork = ''"
        />
        <UiSelect
          id="support-network"
          v-model="supportNetwork"
          :label="t('الشبكة المشمولة', 'Network scope')"
          :options="supportNetworkOptions"
          :disabled="!!pending || sending"
        />
      </div>
      <label class="service-label"
        >{{ t('الموضوع', 'Subject')
        }}<input
          v-model="subject"
          data-testid="support-subject"
          class="service-input"
          maxlength="160"
          required
          :disabled="!!pending || sending"
      /></label>
      <label class="service-label"
        >{{ t('الوصف', 'Description')
        }}<textarea
          v-model="description"
          data-testid="support-description"
          class="service-input min-h-24"
          maxlength="4000"
          required
          :disabled="!!pending || sending"
        />
      </label>
      <UiAlert v-if="submitError" tone="warning" :message="submitError" />
      <UiAlert
        v-if="sentId !== null"
        tone="success"
        :message="t('تم تسجيل الطلب رقم', 'Ticket recorded #') + ' ' + sentId"
      />
      <UiButton
        type="submit"
        :loading="sending"
        :disabled="!token || !supportPartner || !subject.trim() || !description.trim()"
        data-testid="support-submit"
        >{{
          pending
            ? t('إعادة المحاولة نفسها', 'Retry same request')
            : t('إرسال طلب الدعم', 'Submit support ticket')
        }}</UiButton
      >
    </form>
  </section>

  <section id="partner-profile" data-stitch-screen="UI-123" class="service-panel">
    <header class="service-header">
      <h2><Contact aria-hidden="true" />{{ t('ملف الشريك', 'Partner profile') }}</h2>
      <UiButton
        variant="secondary"
        size="sm"
        :disabled="!token"
        :loading="states.profile === 'loading'"
        data-testid="partner-load-profile"
        @click="loadProfile"
        ><RefreshCw class="h-4 w-4" aria-hidden="true" />{{
          t('عرض / تحديث', 'Load / refresh')
        }}</UiButton
      >
    </header>
    <UiAlert
      v-if="states.profile === 'error'"
      tone="danger"
      :message="t('تعذر التحقق من الملف. أعد المحاولة.', 'Cannot verify profile. Retry.')"
    />
    <template v-if="profile">
      <div
        v-for="p in profile.partners"
        :key="p.id"
        class="rounded-lg border border-slate-200 p-3 text-sm"
      >
        <h3 class="font-semibold break-words">{{ partnerName(p.id) }}</h3>
        <p class="break-words">
          {{ p.legal_name }} · #{{ p.id }} · {{ p.default_currency }} · {{ p.status }}
        </p>
        <p class="text-xs mt-1 text-slate-600">
          {{ t('العضوية:', 'Membership:') }}
          {{
            profile.memberships
              .filter((m) => m.partner_id === p.id)
              .map((m) => m.role)
              .join(', ')
          }}
        </p>
        <ul class="mt-2 grid gap-2 sm:grid-cols-2">
          <li
            v-for="n in networks.filter((n) => n.partner_id === p.id)"
            :key="n.id"
            class="rounded bg-slate-50 p-2 break-words"
          >
            {{ n.name }} · {{ n.location_label ?? '—' }} · {{ n.status }}
          </li>
        </ul>
      </div>
      <p v-if="!profile.partners.length" class="text-sm">
        {{ t('لا عضوية شريك نشطة', 'No active partner membership') }}
      </p>
      <div class="border-t pt-3 space-y-3">
        <h3 class="font-semibold">{{ t('أمان حسابي', 'My account security') }}</h3>
        <p class="text-sm break-words">
          {{ profile.account.name }} · <bdi>{{ profile.account.email }}</bdi>
        </p>
        <p class="text-xs">
          {{ t('المصادقة الثنائية:', 'MFA:') }}
          {{ profile.account.mfa_enabled ? t('مفعلة', 'Enabled') : t('غير مفعلة', 'Not enabled') }}
        </p>
        <form class="space-y-2" @submit.prevent="changePassword">
          <label class="service-label"
            >{{ t('كلمة المرور الحالية', 'Current password')
            }}<input
              v-model="password"
              class="service-input"
              type="password"
              autocomplete="current-password"
              required
          /></label>
          <label class="service-label"
            >{{
              t(
                'كلمة المرور الجديدة (12 حرفًا ورقم ورمز خاص على الأقل)',
                'New password (min 12, number and symbol)',
              )
            }}<input
              v-model="nextPassword"
              class="service-input"
              type="password"
              autocomplete="new-password"
              required
              minlength="12"
              maxlength="128"
          /></label>
          <label class="service-label"
            >{{ t('تأكيد كلمة المرور', 'Confirm password')
            }}<input
              v-model="confirmPassword"
              class="service-input"
              type="password"
              autocomplete="new-password"
              required
          /></label>
          <UiButton
            type="submit"
            size="sm"
            :loading="passwordBusy"
            :disabled="
              !password ||
              !meetsAccountPasswordPolicy(nextPassword, 12) ||
              nextPassword !== confirmPassword ||
              nextPassword === password
            "
            >{{ t('تغيير كلمة المرور', 'Change password') }}</UiButton
          >
          <UiAlert
            v-if="passwordState !== 'idle'"
            :tone="passwordState === 'success' ? 'success' : 'danger'"
            :message="
              passwordState === 'success'
                ? t('تم تغيير كلمة المرور.', 'Password changed.')
                : t('تعذر تأكيد تغيير كلمة المرور.', 'Could not confirm password change.')
            "
          />
        </form>
        <div v-if="!profile.account.mfa_enabled && mfaState !== 'success'" class="space-y-2">
          <UiButton
            v-if="!mfaSecret"
            size="sm"
            variant="secondary"
            :loading="mfaBusy"
            @click="setupMfa"
            >{{ t('إعداد المصادقة الثنائية', 'Set up MFA') }}</UiButton
          >
          <form v-else class="space-y-2" @submit.prevent="verifyMfa">
            <p class="text-xs">
              {{
                t(
                  'أدخل مفتاح الإعداد في تطبيق المصادقة، ولا تشاركه.',
                  'Enter this setup key in your authenticator app. Do not share it.',
                )
              }}
            </p>
            <code dir="ltr" class="block break-all rounded bg-slate-100 p-2">{{ mfaSecret }}</code>
            <label class="service-label"
              >{{ t('رمز التحقق', 'Verification code')
              }}<input
                v-model="mfaCode"
                class="service-input"
                maxlength="6"
                inputmode="numeric"
                autocomplete="one-time-code"
                required
            /></label>
            <UiButton
              type="submit"
              size="sm"
              :loading="mfaBusy"
              :disabled="!/^\d{6}$/.test(mfaCode)"
              >{{ t('تأكيد المصادقة الثنائية', 'Confirm MFA') }}</UiButton
            >
          </form>
          <UiAlert
            v-if="mfaState === 'error'"
            tone="danger"
            :message="
              mfaErrorMessage || t('تعذر تأكيد المصادقة الثنائية.', 'Could not confirm MFA.')
            "
          />
        </div>
        <UiAlert
          v-if="mfaState === 'success'"
          tone="success"
          :message="t('تم تفعيل المصادقة الثنائية.', 'MFA enabled.')"
        />
      </div>
      <p class="text-xs text-slate-600">
        {{
          t(
            'بيانات الشريك المعتمدة للعرض فقط. لا توجد بيانات حساب مصرفي أو قنوات اتصال رسمية مسجلة في هذا العرض.',
            'Approved partner details are read-only. No bank account data or official contact channel is recorded in this view.',
          )
        }}
      </p>
    </template>
  </section>
</template>

<style scoped>
.service-panel {
  @apply min-w-0 space-y-3 rounded-xl border p-4;
  background-color: var(--wr-surface);
  border-color: var(--wr-border);
}
.service-header {
  @apply flex flex-wrap items-center justify-between gap-3;
}
.service-header h2 {
  @apply flex items-center gap-2 font-semibold;
  color: var(--wr-brand-ink);
}
.service-header h2 svg {
  @apply h-5 w-5 shrink-0;
  color: var(--wr-brand-primary);
}
.service-label {
  @apply flex flex-col gap-1 text-xs font-semibold;
  color: var(--wr-text-muted);
}
.service-input {
  @apply w-full rounded-lg border px-3 py-2.5 text-sm font-normal focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-500;
  background-color: var(--wr-surface);
  border-color: var(--wr-border-strong);
  color: var(--wr-brand-ink);
}
.service-input:disabled {
  background-color: var(--wr-surface-muted);
}
</style>

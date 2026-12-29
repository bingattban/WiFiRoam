<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import type { Locale } from '../../../../i18n/messages';
import BaseCard from '../../../../components/BaseCard.vue';
import UiButton from '../../../../components/ui/UiButton.vue';
import {
  getAlertRules,
  getAuditDetail,
  getAuditPage,
  getDisplayPreferences,
  getSystemSettings,
  saveAlertRule,
  saveDisplayPreferences,
  saveSystemSettings,
  type AlertRule,
  type AlertRuleInput,
  type AlertRules,
  type AlertRuleType,
  type AuditDetail,
  type AuditFilters,
  type AuditPage,
  type DisplayPreferences,
  type SystemSettings,
} from '../../../../api/settingsAudit';

const props = defineProps<{ authToken: string; locale: Locale; canManageSystem: boolean }>();
const emit = defineEmits<{ 'locale-change': [locale: Locale] }>();
const tr = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
type Section = 'general' | 'display' | 'alerts' | 'audit';
const section = ref<Section>(props.canManageSystem ? 'general' : 'display');
const sections = computed(() => [
  ...(props.canManageSystem ? [{ key: 'general' as const, label: tr('عام', 'General') }] : []),
  { key: 'display' as const, label: tr('العرض', 'Display') },
  { key: 'alerts' as const, label: tr('قواعد التنبيه', 'Alert rules') },
  ...(props.canManageSystem
    ? [{ key: 'audit' as const, label: tr('سجل التدقيق', 'Audit log') }]
    : []),
]);

const busy = ref(false);
const error = ref('');
const feedback = ref('');
const general = ref<SystemSettings | null>(null);
const defaultLocale = ref<Locale>('ar');
const reason = ref('LOCALE_CHANGE');
const prefs = ref<DisplayPreferences | null>(null);
const localeOverride = ref<Locale | ''>('');
const rowsPerPage = ref(25);
const showPartner = ref(true);
const showTarget = ref(true);
const alertRules = ref<AlertRules | null>(null);
const alertEditing = ref(false);
const freshRule = (): AlertRuleInput => ({
  rule_type: 'QUOTA_DATA_PERCENT',
  threshold_value: 80,
  in_app_enabled: true,
  email_enabled: false,
  webhook_enabled: false,
  is_active: true,
});
const alertForm = ref<AlertRuleInput>(freshRule());
const auditPage = ref<AuditPage | null>(null);
const auditDetail = ref<AuditDetail | null>(null);
const filterDraft = ref<AuditFilters>({});
const appliedFilters = ref<AuditFilters>({});
const auditNumber = ref(1);
let active: AbortController | null = null;

function clearData() {
  general.value = null;
  defaultLocale.value = 'ar';
  reason.value = 'LOCALE_CHANGE';
  prefs.value = null;
  localeOverride.value = '';
  rowsPerPage.value = 25;
  showPartner.value = true;
  showTarget.value = true;
  alertRules.value = null;
  alertEditing.value = false;
  alertForm.value = freshRule();
  auditPage.value = null;
  auditDetail.value = null;
  filterDraft.value = {};
  appliedFilters.value = {};
  auditNumber.value = 1;
}

async function run<T>(
  load: (token: string, signal: AbortSignal) => Promise<T>,
  receive: (result: T) => void,
) {
  active?.abort();
  const controller = new AbortController();
  active = controller;
  const token = props.authToken;
  if (!token) {
    busy.value = false;
    error.value = '';
    feedback.value = '';
    return;
  }
  busy.value = true;
  error.value = '';
  feedback.value = '';
  try {
    const result = await load(token, controller.signal);
    if (!controller.signal.aborted && active === controller && props.authToken === token)
      receive(result);
  } catch (err) {
    if (!controller.signal.aborted && active === controller) {
      const code =
        err instanceof Error && /^HTTP_\d+$/.test(err.message) ? ` (${err.message})` : '';
      error.value =
        tr(
          'تعذر تنفيذ الطلب. تحقق من الصلاحية والاتصال.',
          'Request failed. Check permissions and connectivity.',
        ) + code;
    }
  } finally {
    if (active === controller) busy.value = false;
  }
}

function receivePreferences(result: DisplayPreferences) {
  prefs.value = result;
  localeOverride.value = result.locale_override ?? '';
  rowsPerPage.value = result.audit_rows_per_page;
  showPartner.value = result.audit_show_partner !== false;
  showTarget.value = result.audit_show_target !== false;
}
function resetDisplay() {
  localeOverride.value = '';
  rowsPerPage.value = 25;
  showPartner.value = true;
  showTarget.value = true;
}

function load() {
  if (section.value === 'general' && props.canManageSystem) {
    return run(getSystemSettings, (result) => {
      general.value = result;
      defaultLocale.value = result.default_locale;
    });
  }
  if (section.value === 'display') return run(getDisplayPreferences, receivePreferences);
  if (section.value === 'alerts')
    return run(getAlertRules, (result) => {
      alertRules.value = result;
    });
  if (section.value === 'audit' && props.canManageSystem) {
    auditDetail.value = null;
    return run(
      async (token, signal) => {
        const preferences = await getDisplayPreferences(token, signal);
        return {
          preferences,
          page: await getAuditPage(
            token,
            {
              page: auditNumber.value,
              per_page: preferences.audit_rows_per_page,
              ...appliedFilters.value,
            },
            signal,
          ),
        };
      },
      (result) => {
        receivePreferences(result.preferences);
        auditPage.value = result.page;
      },
    );
  }
}

watch(
  () => [props.authToken, props.canManageSystem],
  () => {
    active?.abort();
    clearData();
    section.value = props.canManageSystem ? 'general' : 'display';
    void load();
  },
  { immediate: true },
);
onBeforeUnmount(() => active?.abort());

function navigate(next: Section) {
  if (section.value === next) return;
  section.value = next;
  void load();
}

function saveGeneral() {
  if (!general.value || !props.canManageSystem) return;
  void run(
    (token, signal) =>
      saveSystemSettings(
        token,
        {
          default_locale: defaultLocale.value,
          reason_code: reason.value,
        },
        signal,
      ),
    (result) => {
      general.value = result;
      defaultLocale.value = result.default_locale;
      feedback.value = tr('تم حفظ اللغة الافتراضية للنظام.', 'System default language saved.');
    },
  );
}

function saveDisplay() {
  if (!prefs.value) return;
  void run(
    (token, signal) =>
      saveDisplayPreferences(
        token,
        {
          locale_override: localeOverride.value || null,
          audit_rows_per_page: rowsPerPage.value,
          audit_show_partner: showPartner.value,
          audit_show_target: showTarget.value,
        },
        signal,
      ),
    (result) => {
      receivePreferences(result);
      emit('locale-change', result.locale);
      feedback.value = tr('تم حفظ تفضيلات حسابك.', 'Your preferences have been saved.');
    },
  );
}

function selectRule(rule: AlertRule) {
  alertEditing.value = true;
  alertForm.value = {
    rule_type: rule.rule_type,
    threshold_value: rule.threshold_value,
    in_app_enabled: rule.in_app_enabled,
    email_enabled: rule.email_enabled,
    webhook_enabled: rule.webhook_enabled,
    is_active: rule.is_active,
  };
}

function newRule() {
  alertEditing.value = false;
  alertForm.value = freshRule();
}

function saveRule() {
  if (!alertRules.value) return;
  // Rule identity is (type, threshold); preserve external channel settings on editing.
  // For an existing identity entered as "new", direct the user to explicit editing.
  if (
    !alertEditing.value &&
    alertRules.value.user_rules.some(
      (rule) =>
        rule.rule_type === alertForm.value.rule_type &&
        rule.threshold_value === alertForm.value.threshold_value,
    )
  ) {
    error.value = tr(
      'القاعدة موجودة. اختر تعديل من القائمة.',
      'This rule already exists. Select Edit from the list.',
    );
    feedback.value = '';
    return;
  }
  void run(
    (token, signal) => saveAlertRule(token, { ...alertForm.value }, signal),
    (result) => {
      if (!alertRules.value) return;
      const existing = alertRules.value.user_rules.filter((rule) => rule.id !== result.id);
      alertRules.value = { ...alertRules.value, user_rules: [...existing, result] };
      selectRule(result);
      feedback.value = tr('تم حفظ قاعدة حسابك.', 'Your account rule has been saved.');
    },
  );
}

const ruleTypes = computed<{ id: AlertRuleType; name: string }[]>(() => [
  { id: 'QUOTA_DATA_PERCENT', name: tr('نسبة استهلاك البيانات', 'Data usage (%)') },
  { id: 'QUOTA_TIME_PERCENT', name: tr('نسبة استهلاك الوقت', 'Time usage (%)') },
  { id: 'EXPIRY_HOURS_BEFORE', name: tr('قبل الانتهاء (ساعات)', 'Before expiry (hours)') },
]);
function ruleName(type: AlertRuleType) {
  return ruleTypes.value.find((item) => item.id === type)?.name ?? type;
}
const usesDefaults = computed(
  () => !!alertRules.value && !alertRules.value.user_rules.some((rule) => rule.is_active),
);
const policyNames = computed<Record<keyof SystemSettings['commercial_policy'], string>>(() => ({
  default_currency: tr('العملة المحاسبية', 'Accounting currency'),
  accounting_timezone: tr('المنطقة الزمنية المحاسبية', 'Accounting timezone'),
  rounding_scale: tr('دقة التقريب', 'Rounding scale'),
  yer_display_decimals: tr('منازل عرض الريال اليمني', 'YER display decimals'),
  allow_direct_customer_checkout: tr('شراء العميل المباشر', 'Direct customer checkout'),
  allow_customer_refunds: tr('ردّ أموال العميل', 'Customer refunds'),
  allow_unused_balance_refunds: tr('رد الرصيد غير المستهلك', 'Unused balance refunds'),
  recognize_expired_breakage_as_revenue: tr(
    'اعتبار الرصيد المنتهي إيراداً',
    'Expired breakage as revenue',
  ),
  time_only_and_open_plan_enabled: tr('باقات الوقت فقط والمفتوحة', 'Time-only and open plans'),
  promotional_campaigns_enabled: tr('الحملات الترويجية', 'Promotional campaigns'),
}));
function policyValue(value: string | number | boolean) {
  return typeof value === 'boolean'
    ? value
      ? tr('مفعّل', 'Enabled')
      : tr('معطّل', 'Disabled')
    : value;
}

function applyFilter() {
  auditNumber.value = 1;
  const draft = filterDraft.value;
  appliedFilters.value = {
    action: draft.action?.trim() || undefined,
    partner_id: typeof draft.partner_id === 'number' ? draft.partner_id : undefined,
    actor_user_id: typeof draft.actor_user_id === 'number' ? draft.actor_user_id : undefined,
    target_type: draft.target_type?.trim() || undefined,
    target_id: draft.target_id?.trim() || undefined,
    correlation_id: draft.correlation_id?.trim() || undefined,
    date_from: draft.date_from || undefined,
    date_to: draft.date_to || undefined,
  };
  void load();
}
function resetFilters() {
  filterDraft.value = {};
  applyFilter();
}
function turnPage(next: number) {
  auditNumber.value = next;
  void load();
}
function viewEvent(id: number) {
  auditDetail.value = null;
  void run(
    (token, signal) => getAuditDetail(token, id, signal),
    (result) => {
      auditDetail.value = result;
    },
  );
}
const comparisons = computed(() => {
  const metadata = auditDetail.value?.metadata;
  if (
    !metadata ||
    (!Object.prototype.hasOwnProperty.call(metadata, 'before') &&
      !Object.prototype.hasOwnProperty.call(metadata, 'after'))
  )
    return [];
  const normalize = (value: unknown): Record<string, unknown> =>
    value !== null && typeof value === 'object' && !Array.isArray(value)
      ? (value as Record<string, unknown>)
      : { [tr('القيمة', 'Value')]: value };
  const before = normalize(metadata.before);
  const after = normalize(metadata.after);
  return [...new Set([...Object.keys(before), ...Object.keys(after)])].map((key) => ({
    key,
    before: Object.prototype.hasOwnProperty.call(before, key)
      ? JSON.stringify(before[key])
      : undefined,
    after: Object.prototype.hasOwnProperty.call(after, key)
      ? JSON.stringify(after[key])
      : undefined,
  }));
});
const fields = computed(
  () =>
    [
      { key: 'action', title: tr('الإجراء', 'Action') },
      { key: 'created_at_utc', title: tr('وقت الحدث (UTC)', 'Event time (UTC)') },
      { key: 'actor_user_id', title: tr('معرّف المنفذ', 'Actor ID') },
      { key: 'actor_role', title: tr('دور المنفذ', 'Actor role') },
      { key: 'partner_id', title: tr('معرّف الشريك', 'Partner ID') },
      { key: 'target_type', title: tr('نوع الهدف', 'Target type') },
      { key: 'target_id', title: tr('معرّف الهدف', 'Target ID') },
      { key: 'reason_code', title: tr('رمز السبب', 'Reason code') },
      { key: 'correlation_id', title: tr('معرّف الارتباط', 'Correlation ID') },
    ] as const,
);
</script>

<template>
  <BaseCard
    :title="tr('الإعدادات والتدقيق', 'Settings and audit')"
    data-testid="settings-audit-panel"
    class="min-w-0 max-w-full"
  >
    <nav :aria-label="tr('أقسام الإعدادات', 'Settings sections')" class="mb-4 flex flex-wrap gap-2">
      <UiButton
        v-for="tab in sections"
        :key="tab.key"
        :variant="section === tab.key ? 'primary' : 'secondary'"
        :aria-current="section === tab.key ? 'page' : undefined"
        :data-testid="'settings-tab-' + tab.key"
        @click="navigate(tab.key)"
        >{{ tab.label }}</UiButton
      >
    </nav>
    <p v-if="busy" role="status" class="mb-3 text-sm text-slate-600">
      {{ tr('جارٍ التحميل…', 'Loading…') }}
    </p>
    <p v-if="error" role="alert" class="mb-3 rounded-lg bg-rose-50 p-3 text-sm text-rose-800">
      {{ error }}
    </p>
    <p
      v-if="feedback"
      role="status"
      class="mb-3 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800"
    >
      {{ feedback }}
    </p>
    <UiButton v-if="error && !busy" variant="secondary" class="mb-4" @click="load">{{
      tr('إعادة تحميل', 'Reload')
    }}</UiButton>

    <section v-if="section === 'general' && canManageSystem && general" class="space-y-5">
      <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="saveGeneral">
        <label class="space-y-2 text-sm font-medium"
          >{{ tr('لغة النظام الافتراضية', 'Default system language') }}
          <select
            v-model="defaultLocale"
            :disabled="busy"
            class="block w-full rounded-lg border p-2"
            data-testid="system-locale"
          >
            <option value="ar">{{ tr('العربية', 'Arabic') }}</option>
            <option value="en">English</option>
          </select>
        </label>
        <label class="space-y-2 text-sm font-medium"
          >{{ tr('رمز سبب التعديل', 'Change reason code') }}
          <input
            v-model="reason"
            dir="ltr"
            required
            maxlength="64"
            pattern="[A-Z][A-Z0-9_]*"
            :disabled="busy"
            class="block w-full rounded-lg border p-2"
          />
        </label>
        <UiButton type="submit" :disabled="busy || defaultLocale === general.default_locale">{{
          tr('حفظ إعدادات النظام', 'Save system settings')
        }}</UiButton>
      </form>
      <div class="rounded-lg border border-slate-200 p-4">
        <h3 class="font-semibold">
          {{
            tr(
              'السياسة التجارية والمحاسبية (للقراءة فقط)',
              'Commercial and accounting policy (read-only)',
            )
          }}
        </h3>
        <dl class="mt-4 grid gap-3 sm:grid-cols-2">
          <div
            v-for="(value, key) in general.commercial_policy"
            :key="key"
            class="rounded-lg bg-slate-50 p-3"
          >
            <dt class="text-xs text-slate-600">{{ policyNames[key] }}</dt>
            <dd class="mt-1 font-semibold">{{ policyValue(value) }}</dd>
          </div>
        </dl>
      </div>
    </section>

    <form
      v-if="section === 'display' && prefs"
      class="grid gap-4 sm:grid-cols-2"
      @submit.prevent="saveDisplay"
    >
      <label class="space-y-2 text-sm font-medium"
        >{{ tr('لغة حسابك', 'Your account language') }}
        <select
          v-model="localeOverride"
          :disabled="busy"
          class="block w-full rounded-lg border p-2"
          data-testid="personal-locale"
        >
          <option value="">
            {{ tr('اتّباع إعداد النظام الافتراضي', 'Follow system default') }}
          </option>
          <option value="ar">{{ tr('العربية', 'Arabic') }}</option>
          <option value="en">English</option>
        </select>
      </label>
      <label v-if="canManageSystem" class="space-y-2 text-sm font-medium"
        >{{ tr('عدد أحداث التدقيق في الصفحة', 'Audit events per page') }}
        <select
          v-model.number="rowsPerPage"
          :disabled="busy"
          class="block w-full rounded-lg border p-2"
          data-testid="audit-page-size"
        >
          <option v-for="size in [10, 25, 50, 100]" :key="size" :value="size">{{ size }}</option>
        </select>
      </label>
      <fieldset v-if="canManageSystem" class="rounded-lg border p-3 sm:col-span-2">
        <legend class="px-2 text-sm font-semibold">
          {{ tr('أعمدة التدقيق الاختيارية', 'Optional audit columns') }}
        </legend>
        <p class="mb-3 text-sm text-slate-600">
          {{
            tr(
              'معرّف الحدث والإجراء والتاريخ والمنفذ وتفاصيل الحدث تبقى ظاهرة دائماً.',
              'Event ID, action, time, actor and event details always remain visible.',
            )
          }}
        </p>
        <label class="flex items-center gap-2 text-sm">
          <input
            v-model="showPartner"
            type="checkbox"
            :disabled="busy"
            data-testid="audit-show-partner"
          />
          {{ tr('معرّف الشريك', 'Partner ID') }}
        </label>
        <label class="mt-2 flex items-center gap-2 text-sm">
          <input
            v-model="showTarget"
            type="checkbox"
            :disabled="busy"
            data-testid="audit-show-target"
          />
          {{ tr('الهدف', 'Target') }}
        </label>
      </fieldset>
      <UiButton :disabled="busy" type="submit">{{
        tr('حفظ تفضيلات العرض', 'Save display preferences')
      }}</UiButton>
      <UiButton :disabled="busy" variant="secondary" @click="resetDisplay">{{
        tr('استعادة الافتراضي (ثم حفظ)', 'Restore defaults (then save)')
      }}</UiButton>
    </form>

    <section v-if="section === 'alerts' && alertRules" class="space-y-4">
      <p class="text-sm text-slate-600">
        {{
          tr(
            'قواعد الحصص والانتهاء تخص حساب المستخدم. التقييم الحالي مرتبط بالقسائم ذات حساب عميل مرتبط ومؤكد، ولا ينشئ تنبيهات تشغيلية مركزية. القنوات الخارجية خاضعة لاعتماد النظام.',
            'Quota and expiry rules belong to the user account. Current evaluation applies to vouchers with verified linked customer accounts; it does not create central operational alerts. External channels are subject to platform approval.',
          )
        }}
      </p>
      <div class="rounded-lg bg-slate-50 p-3">
        <h3 class="font-semibold">
          {{ tr('القواعد الافتراضية', 'Default rules') }} —
          {{
            usesDefaults
              ? tr('مطبقة عند عدم وجود قواعد فعالة', 'Fallback when no active rules exist')
              : tr('لا تُطبّق مع وجود قواعد فعالة', 'Not applied while active rules exist')
          }}
        </h3>
        <ul class="mt-2 grid gap-2 text-sm sm:grid-cols-2">
          <li
            v-for="item in alertRules.default_thresholds"
            :key="item.rule_type + item.threshold_value"
          >
            {{ ruleName(item.rule_type) }}: {{ item.threshold_value }}
          </li>
        </ul>
      </div>
      <p v-if="!alertRules.user_rules.length" class="text-sm text-slate-600">
        {{ tr('لم تضف قواعد مخصصة.', 'No custom rules saved.') }}
      </p>
      <div v-else class="min-w-0 max-w-full overflow-x-auto">
        <table class="w-full text-start text-sm">
          <caption class="sr-only">
            {{
              tr('قواعد الحساب', 'Account rules')
            }}
          </caption>
          <thead>
            <tr class="border-b text-start">
              <th class="p-2 text-start" scope="col">{{ tr('النوع', 'Type') }}</th>
              <th class="p-2 text-start" scope="col">{{ tr('الحد', 'Threshold') }}</th>
              <th class="p-2 text-start" scope="col">{{ tr('الحالة', 'State') }}</th>
              <th class="p-2 text-start" scope="col">{{ tr('داخل التطبيق', 'In-app') }}</th>
              <th scope="col">
                <span class="sr-only">{{ tr('إجراء', 'Action') }}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="rule in alertRules.user_rules" :key="rule.id" class="border-b">
              <td class="p-2">{{ ruleName(rule.rule_type) }}</td>
              <td class="p-2">{{ rule.threshold_value }}</td>
              <td class="p-2">{{ policyValue(rule.is_active) }}</td>
              <td class="p-2">{{ policyValue(rule.in_app_enabled) }}</td>
              <td class="p-2">
                <UiButton
                  size="sm"
                  variant="secondary"
                  :disabled="busy"
                  @click="selectRule(rule)"
                  >{{ tr('تعديل', 'Edit') }}</UiButton
                >
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <form class="grid gap-4 rounded-lg border p-4 sm:grid-cols-2" @submit.prevent="saveRule">
        <h3 class="font-semibold sm:col-span-2">
          {{
            alertEditing
              ? tr('تعديل القاعدة المحددة', 'Edit selected rule')
              : tr('إضافة قاعدة', 'Add rule')
          }}
        </h3>
        <label class="space-y-2 text-sm font-medium"
          >{{ tr('نوع القاعدة', 'Rule type') }}
          <select
            v-model="alertForm.rule_type"
            :disabled="busy || alertEditing"
            class="block w-full rounded-lg border p-2"
          >
            <option v-for="type in ruleTypes" :key="type.id" :value="type.id">
              {{ type.name }}
            </option>
          </select>
        </label>
        <label class="space-y-2 text-sm font-medium"
          >{{ tr('الحد', 'Threshold') }}
          <input
            v-model.number="alertForm.threshold_value"
            :disabled="busy || alertEditing"
            required
            type="number"
            min="1"
            :max="alertForm.rule_type === 'EXPIRY_HOURS_BEFORE' ? 720 : 100"
            step="1"
            class="block w-full rounded-lg border p-2"
          />
        </label>
        <label class="flex items-center gap-2 text-sm"
          ><input v-model="alertForm.is_active" :disabled="busy" type="checkbox" />{{
            tr('قاعدة فعالة', 'Active rule')
          }}</label
        >
        <label class="flex items-center gap-2 text-sm"
          ><input v-model="alertForm.in_app_enabled" :disabled="busy" type="checkbox" />{{
            tr('التنبيه داخل التطبيق', 'In-app alert')
          }}</label
        >
        <p v-if="alertEditing" class="text-xs text-slate-600 sm:col-span-2">
          {{ tr('البريد الإلكتروني', 'Email') }}: {{ policyValue(alertForm.email_enabled) }} ·
          Webhook: {{ policyValue(alertForm.webhook_enabled) }}
        </p>
        <UiButton type="submit" :disabled="busy">{{ tr('حفظ القاعدة', 'Save rule') }}</UiButton>
        <UiButton v-if="alertEditing" variant="secondary" :disabled="busy" @click="newRule">{{
          tr('قاعدة جديدة', 'New rule')
        }}</UiButton>
      </form>
    </section>

    <section v-if="section === 'audit' && canManageSystem" class="min-w-0 max-w-full space-y-4">
      <form class="grid min-w-0 grid-cols-1 gap-3 sm:grid-cols-3" @submit.prevent="applyFilter">
        <label class="text-sm font-medium"
          >{{ tr('رمز الإجراء المطابق', 'Exact action code') }}
          <input
            v-model="filterDraft.action"
            :disabled="busy"
            maxlength="128"
            dir="ltr"
            class="mt-2 block w-full min-w-0 max-w-full rounded-lg border p-2"
          />
        </label>
        <label class="text-sm font-medium"
          >{{ tr('معرّف الشريك', 'Partner ID') }}
          <input
            v-model.number="filterDraft.partner_id"
            :disabled="busy"
            type="number"
            min="1"
            step="1"
            class="mt-2 block w-full min-w-0 max-w-full rounded-lg border p-2"
          />
        </label>
        <label class="text-sm font-medium">
          {{ tr('معرّف المنفذ', 'Actor ID') }}
          <input
            v-model.number="filterDraft.actor_user_id"
            :disabled="busy"
            type="number"
            min="1"
            step="1"
            class="mt-2 block w-full min-w-0 max-w-full rounded-lg border p-2"
            data-testid="audit-filter-actor"
          />
        </label>
        <label class="text-sm font-medium">
          {{ tr('نوع الهدف', 'Target type') }}
          <input
            v-model="filterDraft.target_type"
            :disabled="busy"
            maxlength="128"
            dir="ltr"
            class="mt-2 block w-full min-w-0 max-w-full rounded-lg border p-2"
          />
        </label>
        <label class="text-sm font-medium">
          {{ tr('معرّف الهدف', 'Target ID') }}
          <input
            v-model="filterDraft.target_id"
            :disabled="busy"
            maxlength="64"
            dir="ltr"
            class="mt-2 block w-full min-w-0 max-w-full rounded-lg border p-2"
          />
        </label>
        <label class="text-sm font-medium">
          {{ tr('معرّف الارتباط', 'Correlation ID') }}
          <input
            v-model="filterDraft.correlation_id"
            :disabled="busy"
            maxlength="64"
            dir="ltr"
            class="mt-2 block w-full min-w-0 max-w-full rounded-lg border p-2"
          />
        </label>
        <label class="text-sm font-medium">
          {{ tr('من تاريخ (UTC)', 'From date (UTC)') }}
          <input
            v-model="filterDraft.date_from"
            :disabled="busy"
            type="date"
            :max="filterDraft.date_to"
            class="mt-2 block w-full min-w-0 max-w-full rounded-lg border p-2"
            data-testid="audit-filter-from"
          />
        </label>
        <label class="text-sm font-medium">
          {{ tr('إلى تاريخ (UTC)', 'To date (UTC)') }}
          <input
            v-model="filterDraft.date_to"
            :disabled="busy"
            type="date"
            :min="filterDraft.date_from"
            class="mt-2 block w-full min-w-0 max-w-full rounded-lg border p-2"
            data-testid="audit-filter-to"
          />
        </label>
        <div class="flex flex-wrap gap-2 self-end">
          <UiButton type="submit" :disabled="busy">{{ tr('تصفية', 'Filter') }}</UiButton>
          <UiButton variant="secondary" :disabled="busy" @click="resetFilters">{{
            tr('مسح التصفية', 'Reset filters')
          }}</UiButton>
          <UiButton variant="secondary" :disabled="busy" @click="load">{{
            tr('تحديث', 'Refresh')
          }}</UiButton>
        </div>
      </form>
      <p v-if="auditPage && !auditPage.events.length" class="text-sm text-slate-600">
        {{ tr('لا توجد أحداث تطابق عوامل التصفية.', 'No matching audit events.') }}
      </p>
      <div v-if="auditPage?.events.length" class="space-y-3 sm:hidden">
        <article
          v-for="event in auditPage.events"
          :key="'mobile-' + event.id"
          class="min-w-0 rounded-lg border p-3"
        >
          <p class="break-all font-semibold" dir="auto">{{ event.action }}</p>
          <dl class="mt-2 grid grid-cols-1 gap-2 text-sm">
            <div>
              <dt class="text-xs text-slate-600">ID · UTC</dt>
              <dd class="break-all">
                <bdi>{{ event.id }} · {{ event.created_at_utc }}</bdi>
              </dd>
            </div>
            <div>
              <dt class="text-xs text-slate-600">{{ tr('المنفذ', 'Actor') }}</dt>
              <dd class="break-all">
                {{ event.actor_user_id ?? '—' }} · {{ event.actor_role ?? '—' }}
              </dd>
            </div>
            <div v-if="showPartner">
              <dt class="text-xs text-slate-600">{{ tr('الشريك', 'Partner') }}</dt>
              <dd>{{ event.partner_id ?? '—' }}</dd>
            </div>
            <div v-if="showTarget">
              <dt class="text-xs text-slate-600">{{ tr('الهدف', 'Target') }}</dt>
              <dd class="break-all">
                {{ event.target_type ?? '—' }} · {{ event.target_id ?? '—' }}
              </dd>
            </div>
          </dl>
          <UiButton
            class="mt-3"
            size="sm"
            variant="secondary"
            :disabled="busy"
            :aria-label="tr('تفاصيل الحدث ', 'Event details ') + event.id"
            @click="viewEvent(event.id)"
            >{{ tr('تفاصيل', 'Details') }}</UiButton
          >
        </article>
      </div>
      <div
        v-if="auditPage?.events.length"
        class="hidden min-w-0 max-w-full overflow-x-auto sm:block"
      >
        <table class="w-full text-sm">
          <caption class="sr-only">
            {{
              tr('أحداث التدقيق للقراءة فقط', 'Read-only audit events')
            }}
          </caption>
          <thead>
            <tr class="border-b">
              <th scope="col" class="p-2 text-start">ID</th>
              <th scope="col" class="p-2 text-start">{{ tr('الإجراء', 'Action') }}</th>
              <th scope="col" class="p-2 text-start">UTC</th>
              <th scope="col" class="p-2 text-start">{{ tr('المنفذ', 'Actor') }}</th>
              <th v-if="showPartner" scope="col" class="p-2 text-start">
                {{ tr('معرّف الشريك', 'Partner ID') }}
              </th>
              <th v-if="showTarget" scope="col" class="p-2 text-start">
                {{ tr('الهدف', 'Target') }}
              </th>
              <th scope="col">
                <span class="sr-only">{{ tr('تفاصيل', 'Details') }}</span>
              </th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="event in auditPage.events" :key="event.id" class="border-b">
              <td class="p-2">{{ event.id }}</td>
              <td class="p-2 break-all" dir="ltr">{{ event.action }}</td>
              <td class="p-2 whitespace-nowrap" dir="ltr">{{ event.created_at_utc }}</td>
              <td class="p-2">
                {{ event.actor_user_id ?? '—'
                }}<span v-if="event.actor_role" class="block text-xs text-slate-600">{{
                  event.actor_role
                }}</span>
              </td>
              <td v-if="showPartner" class="p-2">{{ event.partner_id ?? '—' }}</td>
              <td v-if="showTarget" class="p-2 break-all">
                {{ event.target_type ?? '—'
                }}<span v-if="event.target_id" class="block text-xs text-slate-600">{{
                  event.target_id
                }}</span>
              </td>
              <td class="p-2">
                <UiButton
                  size="sm"
                  :disabled="busy"
                  variant="secondary"
                  :aria-label="tr('تفاصيل الحدث ', 'Event details ') + event.id"
                  @click="viewEvent(event.id)"
                  >{{ tr('تفاصيل', 'Details') }}</UiButton
                >
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-if="auditPage" class="flex flex-wrap items-center gap-3 text-sm">
        <UiButton
          :disabled="busy || auditPage.pagination.page <= 1"
          variant="secondary"
          @click="turnPage(auditPage.pagination.page - 1)"
          >{{ tr('السابق', 'Previous') }}</UiButton
        >
        <span>{{ tr('صفحة', 'Page') }} {{ auditPage.pagination.page }}</span>
        <UiButton
          :disabled="busy || !auditPage.pagination.has_more"
          variant="secondary"
          @click="turnPage(auditPage.pagination.page + 1)"
          >{{ tr('التالي', 'Next') }}</UiButton
        >
      </div>
      <section v-if="auditDetail" class="rounded-lg border p-4" data-testid="audit-event-details">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h3 class="font-semibold">
            {{ tr('تفاصيل الحدث', 'Event details') }} #{{ auditDetail.id }}
          </h3>
          <UiButton variant="secondary" @click="auditDetail = null">{{
            tr('إغلاق التفاصيل', 'Close details')
          }}</UiButton>
        </div>
        <dl class="mt-3 grid gap-3 sm:grid-cols-2">
          <div v-for="field in fields" :key="field.key" class="rounded-lg bg-slate-50 p-3">
            <dt class="text-xs text-slate-600">{{ field.title }}</dt>
            <dd class="mt-1 break-all" dir="auto">{{ auditDetail[field.key] ?? '—' }}</dd>
          </div>
        </dl>
        <div v-if="comparisons.length" class="mt-4 min-w-0 max-w-full overflow-x-auto">
          <table class="w-full text-sm">
            <caption class="mb-2 text-start font-semibold">
              {{
                tr('المقارنة المنقحة قبل وبعد', 'Redacted before/after comparison')
              }}
            </caption>
            <thead>
              <tr class="border-b">
                <th scope="col" class="p-2 text-start">{{ tr('الحقل', 'Field') }}</th>
                <th scope="col" class="p-2 text-start">{{ tr('قبل', 'Before') }}</th>
                <th scope="col" class="p-2 text-start">{{ tr('بعد', 'After') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="row in comparisons" :key="row.key" class="border-b">
                <th scope="row" class="p-2 text-start">{{ row.key }}</th>
                <td class="p-2 break-all" dir="auto">{{ row.before ?? '—' }}</td>
                <td class="p-2 break-all" dir="auto">{{ row.after ?? '—' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <h4 class="mt-4 text-sm font-semibold">
          {{ tr('البيانات الوصفية المنقحة', 'Redacted metadata') }}
        </h4>
        <pre dir="ltr" class="mt-2 max-w-full overflow-x-auto rounded-lg bg-slate-50 p-3 text-xs">{{
          JSON.stringify(auditDetail.metadata, null, 2)
        }}</pre>
      </section>
    </section>
  </BaseCard>
</template>

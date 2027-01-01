<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import {
  adminApplications,
  adminChanges,
  adminLegal,
  adminLocations,
  changeFieldText,
  createLegal,
  createLocation,
  publishLegal,
  provisionApprovedOwner,
  reviewApplication,
  reviewChange,
  statusText,
  updateLocation,
  type Application,
  type Change,
  type Decision,
  type LegalVersion,
  type ManagedLocation,
  type NetworkChoice,
} from '../../../api/onboarding';
import { fetchAdminPartners, type AdminPartnerItem } from '../../../api/client';
import { meetsAccountPasswordPolicy } from '../../../utils/accountPassword';
import type { Locale } from '../../../i18n/messages';

const props = defineProps<{ authToken: string; locale: Locale; canPublishLegal?: boolean }>();
const ar = computed(() => props.locale === 'ar');
const t = (a: string, e: string) => (ar.value ? a : e);
type Tab = 'applications' | 'changes' | 'locations' | 'legal';
const tab = ref<Tab | null>(null);
const busy = ref(false);
const error = ref('');
const message = ref('');
const page = ref(1);
const lastPage = ref(1);
const networkPage = ref(1);
const networkLastPage = ref(1);
const applications = ref<Application[]>([]);
const canProvisionOwner = ref(false);
const ownerTarget = ref<Application | null>(null);
const ownerPartners = ref<AdminPartnerItem[]>([]);
const owner = reactive({
  partner_id: 0,
  username: '',
  password: '',
  phone: '',
  ownership_confirmed: false,
  handoff_reference: '',
  current_password: '',
  totp_code: '',
});
function resetOwner() {
  ownerTarget.value = null;
  ownerPartners.value = [];
  Object.assign(owner, {
    partner_id: 0,
    username: '',
    password: '',
    phone: '',
    ownership_confirmed: false,
    handoff_reference: '',
    current_password: '',
    totp_code: '',
  });
}

const changes = ref<Change[]>([]);
const locations = ref<ManagedLocation[]>([]);
const networks = ref<NetworkChoice[]>([]);
const versions = ref<LegalVersion[]>([]);
const legal = reactive({ version: '', terms_ar: '', terms_en: '', privacy_ar: '', privacy_en: '' });
const location = reactive({
  network_id: 0,
  label_ar: '',
  label_en: '',
  address_ar: '',
  address_en: '',
});
const editing = ref<number | null>(null);
const reviewTarget = ref<number | null>(null);
const decision = ref<Decision>('NEEDS_CLARIFICATION');
const reason = ref('');
const external = ref(false);
const confirmVersion = ref<number | null>(null);
const approvalReference = ref('');
const decisions: Decision[] = ['NEEDS_CLARIFICATION', 'APPROVED', 'REJECTED'];
async function run(operation: () => Promise<void>) {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  message.value = '';
  try {
    await operation();
  } catch (e) {
    error.value =
      e instanceof Error && e.message === '403'
        ? t('لا تملك صلاحية هذه العملية.', 'You are not authorized for this operation.')
        : t(
            'تعذر تنفيذ الطلب. تحقق من البيانات والحالة وحاول مجدداً.',
            'Request failed. Check the details and state before retrying.',
          );
  } finally {
    busy.value = false;
  }
}
async function refresh(target = 1, nPage = 1) {
  const token = props.authToken;
  switch (tab.value) {
    case 'applications': {
      const r = await adminApplications(token, target);
      if (props.authToken !== token) return;
      applications.value = r.applications;
      canProvisionOwner.value = r.can_provision_owner === true;
      page.value = r.page;
      lastPage.value = r.last_page;
      break;
    }
    case 'changes': {
      const r = await adminChanges(token, target);
      if (props.authToken !== token) return;
      changes.value = r.requests;
      page.value = r.page;
      lastPage.value = r.last_page;
      break;
    }
    case 'locations': {
      const r = await adminLocations(token, target, nPage);
      if (props.authToken !== token) return;
      locations.value = r.locations;
      networks.value = r.networks;
      page.value = r.page;
      lastPage.value = r.last_page;
      networkPage.value = r.network_page;
      networkLastPage.value = r.network_last_page;
      break;
    }
    case 'legal': {
      const r = await adminLegal(token, target);
      if (props.authToken !== token) return;
      versions.value = r.versions;
      page.value = r.page;
      lastPage.value = r.last_page;
      break;
    }
  }
}
const load = (target = 1, nPage = networkPage.value) =>
  run(async () => {
    if (target !== page.value) resetOwner();
    await refresh(target, nPage);
  });
function selectTab(value: Tab) {
  if (busy.value) return;
  tab.value = value;
  resetOwner();
  reviewTarget.value = null;
  reason.value = '';
  external.value = false;
  confirmVersion.value = null;
  approvalReference.value = '';
  editing.value = null;
  applications.value = [];
  changes.value = [];
  locations.value = [];
  networks.value = [];
  versions.value = [];
  page.value = 1;
  lastPage.value = 1;
  networkPage.value = 1;
  networkLastPage.value = 1;
  void load(1, 1);
}
function startReview(id: number) {
  resetOwner();
  reviewTarget.value = id;
  reason.value = '';
  external.value = false;
  decision.value = 'NEEDS_CLARIFICATION';
}
const review = () =>
  run(async () => {
    if (reviewTarget.value === null) return;
    if (tab.value === 'applications')
      await reviewApplication(props.authToken, reviewTarget.value, {
        status: decision.value,
        reason: reason.value,
        external_review_confirmed: external.value,
      });
    else if (tab.value === 'changes')
      await reviewChange(props.authToken, reviewTarget.value, {
        status: decision.value,
        reason: reason.value,
      });
    reviewTarget.value = null;
    reason.value = '';
    external.value = false;
    message.value = t(
      'تم تسجيل قرار المراجعة دون تهيئة حساب أو تعديل بيانات.',
      'Review decision recorded; no account provisioning or direct data changes.',
    );
    await refresh(page.value);
  });
const startOwnerProvisioning = (item: Application) =>
  run(async () => {
    if (!canProvisionOwner.value || item.status !== 'APPROVED' || item.owner_user_id) return;
    resetOwner();
    reviewTarget.value = null;
    reason.value = '';
    external.value = false;
    const token = props.authToken;
    const partners = await fetchAdminPartners(token);
    if (props.authToken !== token) return;
    ownerPartners.value = partners.filter((partner) => partner.status === 'ACTIVE');
    ownerTarget.value = item;
  });
const submitOwnerProvisioning = () =>
  run(async () => {
    const item = ownerTarget.value;
    if (!item || !canProvisionOwner.value || !owner.ownership_confirmed) return;
    if (
      !ownerPartners.value.some((partner) => partner.id === owner.partner_id) ||
      !meetsAccountPasswordPolicy(owner.password, 10)
    ) {
      error.value = t(
        'اختر شريكاً نشطاً وأدخل كلمة مرور قوية.',
        'Select an active partner and enter a strong password.',
      );
      return;
    }
    const token = props.authToken;
    try {
      const result = await provisionApprovedOwner(token, {
        approved_application_id: item.id,
        partner_id: owner.partner_id,
        username: owner.username.trim(),
        email: item.contact_email,
        ...(owner.phone.trim() ? { phone: owner.phone.trim() } : {}),
        password: owner.password,
        ownership_confirmed: owner.ownership_confirmed,
        handoff_reference: owner.handoff_reference.trim(),
        current_password: owner.current_password,
        totp_code: owner.totp_code,
      });
      if (props.authToken !== token) return;
      resetOwner();
      message.value = result.already_provisioned
        ? t(
            'الحساب مهيأ مسبقاً. لم تتغير بيانات الدخول.',
            'Owner account already provisioned. Credentials were not changed.',
          )
        : t(
            'تم إنشاء حساب المالك وربطه بالشريك. سلّم بيانات الدخول عبر القناة الآمنة المراجعة؛ لم يرسل النظام رسالة.',
            'Owner account linked to partner. Hand off credentials through the reviewed secure channel; no message was sent.',
          );
      await refresh(page.value);
    } finally {
      owner.password = '';
      owner.current_password = '';
      owner.totp_code = '';
    }
  });
const createTerms = () =>
  run(async () => {
    await createLegal(props.authToken, legal);
    Object.assign(legal, {
      version: '',
      terms_ar: '',
      terms_en: '',
      privacy_ar: '',
      privacy_en: '',
    });
    message.value = t('تم حفظ مسودة غير منشورة.', 'Unpublished draft saved.');
    await refresh();
  });
const publish = () =>
  run(async () => {
    if (confirmVersion.value === null || !approvalReference.value.trim()) return;
    await publishLegal(props.authToken, confirmVersion.value, approvalReference.value.trim());
    confirmVersion.value = null;
    approvalReference.value = '';
    message.value = t('تم نشر الإصدار.', 'Version published.');
    await refresh(page.value);
  });
function editLocation(item: ManagedLocation) {
  editing.value = item.id;
  Object.assign(location, {
    network_id: item.network_id,
    label_ar: item.label_ar,
    label_en: item.label_en,
    address_ar: item.address_ar,
    address_en: item.address_en,
  });
}
function resetLocation() {
  editing.value = null;
  Object.assign(location, {
    network_id: 0,
    label_ar: '',
    label_en: '',
    address_ar: '',
    address_en: '',
  });
}
const saveLocation = () =>
  run(async () => {
    const { network_id, ...fields } = location;
    if (editing.value === null) await createLocation(props.authToken, { network_id, ...fields });
    else await updateLocation(props.authToken, editing.value, fields);
    resetLocation();
    message.value = t('تم حفظ نقطة البيع.', 'Point of sale saved.');
    await refresh(page.value, networkPage.value);
  });
const toggleLocation = (item: ManagedLocation) =>
  run(async () => {
    await updateLocation(props.authToken, item.id, { active: !item.active });
    message.value = t('تم تحديث النشر.', 'Publication updated.');
    await refresh(page.value, networkPage.value);
  });
watch(
  () => props.authToken,
  () => {
    tab.value = null;
    resetOwner();
    canProvisionOwner.value = false;
    applications.value = [];
    changes.value = [];
    locations.value = [];
    networks.value = [];
    versions.value = [];
    reviewTarget.value = null;
    reason.value = '';
    external.value = false;
    confirmVersion.value = null;
    approvalReference.value = '';
    resetLocation();
    Object.assign(legal, {
      version: '',
      terms_ar: '',
      terms_en: '',
      privacy_ar: '',
      privacy_en: '',
    });
    error.value = '';
    message.value = '';
  },
);
</script>

<template>
  <section
    data-testid="onboarding-admin-panel"
    class="space-y-4 rounded-xl border border-slate-200 bg-white p-5"
  >
    <h2 class="text-xl font-semibold">
      {{ t('إدارة الانضمام والدليل العام', 'Onboarding and public directory administration') }}
    </h2>
    <nav :aria-label="t('أقسام الانضمام', 'Onboarding sections')" class="flex flex-wrap gap-2">
      <button
        type="button"
        :disabled="busy"
        :aria-pressed="tab === 'applications'"
        class="rounded border px-3 py-2 aria-pressed:bg-teal-50"
        @click="selectTab('applications')"
      >
        {{ t('طلبات الانضمام', 'Applications') }}
      </button>
      <button
        type="button"
        :disabled="busy"
        :aria-pressed="tab === 'changes'"
        class="rounded border px-3 py-2 aria-pressed:bg-teal-50"
        @click="selectTab('changes')"
      >
        {{ t('طلبات التعديل', 'Change requests') }}
      </button>
      <button
        type="button"
        :disabled="busy"
        :aria-pressed="tab === 'locations'"
        class="rounded border px-3 py-2 aria-pressed:bg-teal-50"
        @click="selectTab('locations')"
      >
        {{ t('نقاط البيع', 'Points of sale') }}
      </button>
      <button
        v-if="canPublishLegal !== false"
        type="button"
        :disabled="busy"
        :aria-pressed="tab === 'legal'"
        class="rounded border px-3 py-2 aria-pressed:bg-teal-50"
        @click="selectTab('legal')"
      >
        {{ t('الشروط والخصوصية', 'Terms and privacy') }}
      </button>
    </nav>
    <div v-if="tab === 'applications'" class="space-y-3">
      <p class="text-sm text-slate-600">
        {{
          t(
            'تأكيد الإيصال لا يتحقق من هوية جهة الاتصال. يجب إجراء مراجعة خارجية قبل الموافقة.',
            'Receipt confirmation does not verify contact identity. Perform an external review before approval.',
          )
        }}
      </p>
      <article
        v-for="item in applications"
        :key="item.id"
        class="space-y-2 rounded border p-3 text-sm"
      >
        <h3 class="font-semibold">{{ item.legal_name }} · {{ item.network_name }}</h3>
        <p>{{ statusText(item.status, ar) }} · {{ item.coverage }}</p>
        <p>{{ item.contact_name }} · {{ item.contact_email }} · {{ item.contact_phone || '—' }}</p>
        <p>
          {{ t('إصدار الشروط المقبول', 'Accepted legal version') }} #{{ item.terms_version_id }} ·
          {{ item.consented_at }}
        </p>
        <p>
          {{ t('تأكيد الإيصال', 'Receipt confirmation') }}: {{ item.receipt_confirmed_at || '—' }}
        </p>
        <p v-if="item.review_reason">{{ item.review_reason }}</p>
        <template v-if="item.status === 'APPROVED'">
          <p v-if="item.owner_user_id">
            {{ t('حساب المالك المهيأ', 'Provisioned owner') }} #{{ item.owner_user_id }} ·
            {{ t('الشريك', 'Partner') }} #{{ item.owner_partner_id }} ·
            {{ item.owner_provisioned_at }}
          </p>
          <template v-else>
            <p>
              {{
                t(
                  'الموافقة لا تنشئ حساباً. تجهيز المالك معلق.',
                  'Approval does not create an account. Owner provisioning pending.',
                )
              }}
            </p>
            <button
              v-if="canProvisionOwner"
              type="button"
              :disabled="busy"
              class="rounded border px-3 py-2"
              @click="startOwnerProvisioning(item)"
            >
              {{ t('تهيئة حساب المالك', 'Provision owner account') }}
            </button>
            <p v-else class="text-sm text-slate-600">
              {{
                t(
                  'يلزم المدير الأعلى وسياسة MFA المُفعلة لتهيئة المالك.',
                  'Super Admin and enabled privileged MFA policy required to provision an owner.',
                )
              }}
            </p>
          </template>
        </template>
        <button
          v-if="item.status === 'PENDING_REVIEW' || item.status === 'NEEDS_CLARIFICATION'"
          type="button"
          :disabled="busy"
          class="rounded border px-3 py-2"
          @click="startReview(item.id)"
        >
          {{ t('مراجعة الطلب', 'Review application') }}
        </button>
      </article>
      <form
        v-if="ownerTarget"
        class="space-y-3 rounded border border-teal-600 p-4"
        data-testid="approved-owner-provisioning"
        @submit.prevent="submitOwnerProvisioning"
      >
        <h3 class="font-semibold">
          {{ t('ربط حساب مالك جديد بطلب معتمد', 'Link a new owner to an approved application') }}
          #{{ ownerTarget.id }}
        </h3>
        <p>
          {{ ownerTarget.contact_name }} · <span dir="ltr">{{ ownerTarget.contact_email }}</span>
        </p>
        <p class="text-sm">
          {{
            t(
              'اختر الشريك الموجود بعد التحقق الخارجي من الملكية. لا تُنشأ شبكة جديدة ولا يُحوّل حساب عميل، ولا ترسل كلمة المرور بالبريد.',
              'Select the existing partner after external ownership verification. No network is created, no customer is converted, and no password is emailed.',
            )
          }}
        </p>
        <label class="block">
          {{ t('الشريك النشط', 'Active partner') }}
          <select
            v-model.number="owner.partner_id"
            required
            class="block w-full rounded border p-2"
          >
            <option :value="0" disabled>{{ t('اختر الشريك', 'Choose partner') }}</option>
            <option v-for="partner in ownerPartners" :key="partner.id" :value="partner.id">
              #{{ partner.id }} —
              {{
                (ar ? partner.display_name_ar : partner.display_name_en) ||
                partner.legal_name ||
                partner.name
              }}
            </option>
          </select>
        </label>
        <label class="block"
          >{{ t('اسم مستخدم المالك', 'Owner username') }}
          <input
            v-model="owner.username"
            dir="ltr"
            autocomplete="off"
            required
            minlength="3"
            maxlength="64"
            class="block w-full rounded border p-2"
          />
        </label>
        <label class="block"
          >{{ t('كلمة مرور المالك الأولية', 'Owner initial password') }}
          <input
            v-model="owner.password"
            type="password"
            dir="ltr"
            autocomplete="new-password"
            required
            minlength="10"
            maxlength="128"
            class="block w-full rounded border p-2"
          />
        </label>
        <label class="block"
          >{{ t('رقم هاتف الحساب (اختياري)', 'Account phone (optional)') }}
          <input
            v-model="owner.phone"
            type="tel"
            dir="ltr"
            autocomplete="off"
            maxlength="32"
            class="block w-full rounded border p-2"
          />
        </label>
        <label class="block"
          >{{ t('مرجع قناة التسليم والمراجعة (غير سري)', 'Non-secret review / handoff reference') }}
          <input
            v-model="owner.handoff_reference"
            autocomplete="off"
            required
            maxlength="100"
            class="block w-full rounded border p-2"
          />
        </label>
        <label class="flex items-start gap-2">
          <input v-model="owner.ownership_confirmed" type="checkbox" required />
          {{
            t(
              'أؤكد هوية جهة الاتصال وملكية الشريك المحدد خارجياً وقناة تسليم آمنة.',
              'I confirm the contact identity, selected partner ownership and secure handoff channel through external review.',
            )
          }}
        </label>
        <label class="block"
          >{{ t('كلمة مرور المدير الحالية', 'Current administrator password') }}
          <input
            v-model="owner.current_password"
            type="password"
            dir="ltr"
            autocomplete="current-password"
            required
            maxlength="128"
            class="block w-full rounded border p-2"
          />
        </label>
        <label class="block"
          >{{ t('رمز MFA للمدير', 'Administrator MFA code') }}
          <input
            v-model="owner.totp_code"
            inputmode="numeric"
            dir="ltr"
            autocomplete="one-time-code"
            required
            pattern="[0-9]{6}"
            maxlength="6"
            class="block w-full rounded border p-2"
          />
        </label>
        <div class="flex flex-wrap gap-2">
          <button
            type="submit"
            :disabled="busy || !ownerPartners.length"
            class="rounded bg-teal-700 px-3 py-2 text-white"
          >
            {{ t('تهيئة الحساب', 'Provision account') }}
          </button>
          <button
            type="button"
            :disabled="busy"
            class="rounded border px-3 py-2"
            @click="resetOwner"
          >
            {{ t('إلغاء', 'Cancel') }}
          </button>
        </div>
      </form>
      <p v-if="!applications.length && !busy" role="status">
        {{ t('لا توجد طلبات انضمام في هذه الصفحة.', 'No applications on this page.') }}
      </p>
    </div>
    <div v-if="tab === 'changes'" class="space-y-3">
      <p class="text-sm text-slate-600">
        {{
          t(
            'الموافقة تسجل القرار فقط. استخدم إدارة الشركاء أو الشبكات لإجراء التعديل المصرح به لاحقاً.',
            'Approval records a decision only. Use partner or network management separately for any authorized amendment.',
          )
        }}
      </p>
      <article v-for="item in changes" :key="item.id" class="space-y-2 rounded border p-3 text-sm">
        <h3 class="font-semibold">
          {{ changeFieldText(item.field, ar) }} · {{ statusText(item.status, ar) }}
        </h3>
        <p>
          {{ t('الشريك', 'Partner') }} #{{ item.partner_id
          }}<span v-if="item.network_id">
            · {{ t('الشبكة', 'Network') }} #{{ item.network_id }}</span
          >
        </p>
        <p>{{ t('القيمة السابقة', 'Previous value') }}: {{ item.old_value || '—' }}</p>
        <p>{{ t('المقترحة', 'Proposed') }}: {{ item.proposed_value }}</p>
        <p>{{ item.reason }}</p>
        <p v-if="item.review_reason">{{ item.review_reason }}</p>
        <button
          v-if="item.status === 'PENDING_REVIEW'"
          type="button"
          :disabled="busy"
          class="rounded border px-3 py-2"
          @click="startReview(item.id)"
        >
          {{ t('مراجعة الطلب', 'Review request') }}
        </button>
      </article>
      <p v-if="!changes.length && !busy" role="status">
        {{ t('لا توجد طلبات تعديل في هذه الصفحة.', 'No change requests on this page.') }}
      </p>
    </div>
    <form
      v-if="reviewTarget !== null"
      class="grid gap-3 rounded-lg border border-teal-200 bg-teal-50/50 p-4"
      @submit.prevent="review"
    >
      <h3 class="font-semibold">{{ t('قرار الطلب', 'Request decision') }} #{{ reviewTarget }}</h3>
      <label class="flex flex-col gap-1 text-sm"
        >{{ t('القرار', 'Decision') }}
        <select v-model="decision" class="rounded border p-2">
          <option v-for="option in decisions" :key="option" :value="option">
            {{ statusText(option, ar) }}
          </option>
        </select>
      </label>
      <label class="flex flex-col gap-1 text-sm"
        >{{ t('سبب القرار', 'Decision reason')
        }}<textarea v-model.trim="reason" required maxlength="1000" class="rounded border p-2" />
      </label>
      <label v-if="tab === 'applications' && decision === 'APPROVED'" class="flex gap-2">
        <input v-model="external" required type="checkbox" />{{
          t(
            'أؤكد إجراء مراجعة خارجية للهوية وطلب الانضمام.',
            'I confirm external review of the identity and application.',
          )
        }}
      </label>
      <div class="flex gap-2">
        <button
          type="submit"
          :disabled="busy"
          class="min-h-11 rounded bg-teal-700 px-4 py-2 text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
        >
          {{ t('حفظ القرار', 'Record decision') }}
        </button>
        <button
          type="button"
          :disabled="busy"
          class="rounded border px-4 py-2"
          @click="reviewTarget = null"
        >
          {{ t('إلغاء', 'Cancel') }}
        </button>
      </div>
    </form>
    <div v-if="tab === 'locations'" class="space-y-4">
      <p class="text-sm text-slate-600">
        {{
          t(
            'لا تنشر إلا العناوين المصرح بعرضها للعموم. لا عمليات مالية هنا.',
            'Publish only addresses authorized for public display. No financial operations here.',
          )
        }}
      </p>
      <form class="grid gap-3 md:grid-cols-2" @submit.prevent="saveLocation">
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('الشبكة', 'Network') }}
          <select
            v-model="location.network_id"
            required
            :disabled="editing !== null"
            class="rounded border p-2"
          >
            <option disabled :value="0">{{ t('اختر الشبكة', 'Select network') }}</option>
            <option
              v-if="editing !== null && !networks.some((n) => n.id === location.network_id)"
              :value="location.network_id"
            >
              #{{ location.network_id }}
            </option>
            <option v-for="network in networks" :key="network.id" :value="network.id">
              {{ network.name }} · {{ network.code }}
            </option>
          </select>
        </label>
        <div v-if="networkLastPage > 1" class="flex items-center gap-2">
          <button
            type="button"
            :disabled="busy || networkPage <= 1 || editing !== null"
            class="rounded border px-3 py-2 disabled:opacity-50"
            @click="load(page, networkPage - 1)"
          >
            {{ t('شبكات سابقة', 'Previous networks') }}
          </button>
          <span>{{ networkPage }} / {{ networkLastPage }}</span>
          <button
            type="button"
            :disabled="busy || networkPage >= networkLastPage || editing !== null"
            class="rounded border px-3 py-2 disabled:opacity-50"
            @click="load(page, networkPage + 1)"
          >
            {{ t('شبكات تالية', 'Next networks') }}
          </button>
        </div>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('الاسم بالعربية', 'Arabic name')
          }}<input
            v-model.trim="location.label_ar"
            required
            maxlength="160"
            class="rounded border p-2"
        /></label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('الاسم بالإنجليزية', 'English name')
          }}<input
            v-model.trim="location.label_en"
            required
            maxlength="160"
            class="rounded border p-2"
        /></label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('العنوان بالعربية', 'Arabic address')
          }}<input
            v-model.trim="location.address_ar"
            required
            maxlength="255"
            class="rounded border p-2"
        /></label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('العنوان بالإنجليزية', 'English address')
          }}<input
            v-model.trim="location.address_en"
            required
            maxlength="255"
            class="rounded border p-2"
        /></label>
        <button
          type="submit"
          :disabled="busy || location.network_id === 0"
          class="min-h-11 rounded bg-teal-700 px-4 py-2 text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
        >
          {{
            editing !== null
              ? t('حفظ التعديلات', 'Save changes')
              : t('إضافة نقطة غير منشورة', 'Add unpublished location')
          }}
        </button>
        <button
          v-if="editing !== null"
          type="button"
          :disabled="busy"
          class="rounded border px-4 py-2"
          @click="resetLocation"
        >
          {{ t('إلغاء التعديل', 'Cancel editing') }}
        </button>
      </form>
      <ul v-if="locations.length" class="space-y-2">
        <li v-for="item in locations" :key="item.id" class="space-y-2 rounded border p-3">
          <h3 class="font-semibold">{{ ar ? item.label_ar : item.label_en }}</h3>
          <p>
            {{ ar ? item.address_ar : item.address_en }} ·
            {{
              item.active
                ? t('منشورة (للشبكات النشطة)', 'Published (for active networks)')
                : t('غير منشورة', 'Unpublished')
            }}
          </p>
          <div class="flex gap-2">
            <button
              type="button"
              :disabled="busy"
              class="rounded border px-3 py-2"
              @click="editLocation(item)"
            >
              {{ t('تعديل', 'Edit') }}
            </button>
            <button
              type="button"
              :disabled="busy"
              class="rounded border px-3 py-2"
              @click="toggleLocation(item)"
            >
              {{ item.active ? t('إلغاء النشر', 'Unpublish') : t('نشر', 'Publish') }}
            </button>
          </div>
        </li>
      </ul>
      <p v-else-if="!busy" role="status">{{ t('لا توجد نقاط بيع.', 'No sale locations.') }}</p>
    </div>
    <div v-if="tab === 'legal'" class="space-y-4">
      <p class="text-sm text-slate-600">
        {{
          t(
            'أدخل النص القانوني المعتمد فقط. لا توجد نصوص افتراضية. يصبح الإصدار غير قابل للتعديل بمجرد نشره.',
            'Enter approved legal text only. No default text exists. A published version is immutable.',
          )
        }}
      </p>
      <form class="grid gap-3 md:grid-cols-2" @submit.prevent="createTerms">
        <label class="flex flex-col gap-1 text-sm md:col-span-2"
          >{{ t('اسم الإصدار', 'Version name')
          }}<input v-model.trim="legal.version" class="rounded border p-2" required maxlength="64"
        /></label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('الشروط بالعربية', 'Terms (Arabic)')
          }}<textarea
            v-model="legal.terms_ar"
            required
            maxlength="15000"
            rows="6"
            class="rounded border p-2"
          />
        </label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('الشروط بالإنجليزية', 'Terms (English)')
          }}<textarea
            v-model="legal.terms_en"
            required
            maxlength="15000"
            rows="6"
            class="rounded border p-2"
          />
        </label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('الخصوصية بالعربية', 'Privacy (Arabic)')
          }}<textarea
            v-model="legal.privacy_ar"
            required
            maxlength="15000"
            rows="6"
            class="rounded border p-2"
          />
        </label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('الخصوصية بالإنجليزية', 'Privacy (English)')
          }}<textarea
            v-model="legal.privacy_en"
            required
            maxlength="15000"
            rows="6"
            class="rounded border p-2"
          />
        </label>
        <button
          type="submit"
          :disabled="busy"
          class="min-h-11 rounded bg-teal-700 px-4 py-2 text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
        >
          {{ t('حفظ مسودة جديدة', 'Save new draft') }}
        </button>
      </form>
      <article v-for="version in versions" :key="version.id" class="space-y-2 rounded border p-3">
        <h3 class="font-semibold">
          {{ version.version }} —
          {{ version.published_at ? t('منشور', 'Published') : t('مسودة', 'Draft') }}
        </h3>
        <p v-if="version.approval_reference" class="text-sm">
          {{ t('مرجع اعتماد المالك', 'Owner approval reference') }}:
          {{ version.approval_reference }}
        </p>
        <details class="text-sm">
          <summary>{{ t('معاينة الشروط', 'Preview terms') }}</summary>
          <p class="whitespace-pre-wrap break-words">
            {{ ar ? version.terms_ar : version.terms_en }}
          </p>
        </details>
        <details class="text-sm">
          <summary>{{ t('معاينة الخصوصية', 'Preview privacy') }}</summary>
          <p class="whitespace-pre-wrap break-words">
            {{ ar ? version.privacy_ar : version.privacy_en }}
          </p>
        </details>
        <button
          v-if="!version.published_at && confirmVersion !== version.id"
          type="button"
          :disabled="busy"
          class="rounded border px-3 py-2"
          @click="
            confirmVersion = version.id;
            approvalReference = '';
          "
        >
          {{ t('بدء النشر', 'Start publication') }}
        </button>
        <div v-if="confirmVersion === version.id" class="space-y-2 rounded bg-amber-50 p-3">
          <p>
            {{
              t(
                'تأكيد نشر هذا المحتوى القانوني للعامة؛ لا يمكن تعديل الإصدار المنشور.',
                'Confirm public publication of this legal text; published versions cannot be edited.',
              )
            }}
          </p>
          <label class="flex flex-col gap-1 text-sm"
            >{{ t('مرجع اعتماد المالك', 'Owner approval reference')
            }}<input
              v-model.trim="approvalReference"
              required
              maxlength="160"
              class="rounded border p-2"
          /></label>
          <button
            type="button"
            :disabled="busy || !approvalReference.trim()"
            class="rounded bg-teal-700 px-3 py-2 text-white"
            @click="publish"
          >
            {{ t('تأكيد النشر', 'Confirm publication') }}
          </button>
          <button
            type="button"
            :disabled="busy"
            class="rounded border px-3 py-2"
            @click="confirmVersion = null"
          >
            {{ t('إلغاء', 'Cancel') }}
          </button>
        </div>
      </article>
      <p v-if="!versions.length && !busy" role="status">
        {{ t('لا توجد إصدارات قانونية.', 'No legal versions.') }}
      </p>
    </div>
    <div v-if="tab && lastPage > 1" class="flex gap-2">
      <button
        type="button"
        :disabled="busy || page <= 1"
        class="rounded border px-3 py-2 disabled:opacity-50"
        @click="load(page - 1)"
      >
        {{ t('السابق', 'Previous') }}
      </button>
      <span class="self-center">{{ page }} / {{ lastPage }}</span>
      <button
        type="button"
        :disabled="busy || page >= lastPage"
        class="rounded border px-3 py-2 disabled:opacity-50"
        @click="load(page + 1)"
      >
        {{ t('التالي', 'Next') }}
      </button>
    </div>
    <p v-if="busy" role="status">{{ t('جاري التحميل…', 'Loading…') }}</p>
    <p v-if="message" role="status" class="rounded bg-teal-50 p-3 text-teal-900">{{ message }}</p>
    <p v-if="error" role="alert" class="rounded bg-red-50 p-3 text-red-800">{{ error }}</p>
  </section>
</template>

<script setup lang="ts">
import { computed, reactive, ref } from 'vue';
import {
  legalPublic,
  publicLocations,
  receiptAction,
  requestUuid,
  statusText,
  submitApplication,
  type ApplicationStatus,
  type LegalVersion,
  type SaleLocation,
} from '../../../api/onboarding';
import type { Locale } from '../../../i18n/messages';

const props = defineProps<{ locale: Locale }>();
const ar = computed(() => props.locale === 'ar');
const t = (a: string, e: string) => (ar.value ? a : e);
const busy = ref(false);
const error = ref('');
const version = ref<LegalVersion | null>(null);
const legalLoaded = ref(false);
const locationsLoaded = ref(false);
const locations = ref<SaleLocation[]>([]);
const page = ref(1);
const lastPage = ref(1);
const code = ref('');
const consent = ref(false);
const form = reactive({
  legal_name: '',
  network_name: '',
  coverage: '',
  contact_name: '',
  contact_email: '',
  contact_phone: '',
});
const reference = ref('');
const receiptToken = ref('');
const expiry = ref('');
const status = ref<ApplicationStatus | null>(null);
let requestId = '';
async function run(operation: () => Promise<void>) {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  try {
    await operation();
  } catch (exception) {
    const code = exception instanceof Error ? exception.message : '';
    error.value =
      code === '409'
        ? t(
            'تعذر إكمال الطلب بسبب تضارب الحالة. تحقق من الشروط أو استخدم الإيصال الأصلي.',
            'Request conflict. Check current terms or use the original receipt.',
          )
        : t(
            'تعذر إكمال الطلب. تحقق من البيانات وحاول مرة أخرى.',
            'Request failed. Check the details and retry.',
          );
  } finally {
    busy.value = false;
  }
}
const loadLegal = () =>
  run(async () => {
    version.value = (await legalPublic()).version;
    legalLoaded.value = true;
    consent.value = false;
  });
const apply = () =>
  run(async () => {
    if (!version.value || !consent.value) return;
    requestId ||= requestUuid();
    const result = await submitApplication({
      ...form,
      contact_phone: form.contact_phone || null,
      request_id: requestId,
      terms_version_id: version.value.id,
      accepted_terms: true,
    });
    reference.value = result.reference;
    receiptToken.value = result.receipt_token;
    expiry.value = result.receipt_expires_at;
    status.value = result.status;
    Object.assign(form, {
      legal_name: '',
      network_name: '',
      coverage: '',
      contact_name: '',
      contact_email: '',
      contact_phone: '',
    });
    consent.value = false;
    requestId = '';
  });
const checkReceipt = (action: 'verify' | 'status') =>
  run(async () => {
    status.value = (
      await receiptAction(action, {
        reference: reference.value.trim(),
        receipt_token: receiptToken.value.trim(),
      })
    ).status;
  });
const loadLocations = (target = 1) =>
  run(async () => {
    const result = await publicLocations(target, code.value.trim());
    locations.value = result.locations;
    page.value = result.page;
    lastPage.value = result.last_page;
    locationsLoaded.value = true;
  });
</script>

<template>
  <section id="sales-locations" class="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="text-xl font-semibold text-slate-900">
      {{ t('دليل نقاط بيع الكروت', 'Voucher points of sale') }}
    </h2>
    <p class="text-sm text-slate-600">
      {{
        t(
          'عناوين معلنة من الإدارة فقط. لا يتم البيع أو الدفع هنا.',
          'Administration-published addresses only. No sale or payment takes place here.',
        )
      }}
    </p>
    <form class="flex flex-wrap items-end gap-3" @submit.prevent="loadLocations()">
      <label class="flex min-w-52 flex-col gap-1 text-sm"
        >{{ t('رمز الشبكة (اختياري)', 'Network code (optional)') }}
        <input v-model="code" maxlength="64" class="rounded border p-2" />
      </label>
      <button
        type="submit"
        :disabled="busy"
        class="min-h-11 rounded bg-teal-700 px-4 py-2 text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
      >
        {{ t('بحث', 'Search') }}
      </button>
    </form>
    <ul v-if="locations.length" class="grid gap-3 md:grid-cols-2">
      <li v-for="item in locations" :key="item.id" class="rounded-lg border p-3">
        <h3 class="font-semibold">{{ ar ? item.label_ar : item.label_en }}</h3>
        <p class="text-sm">{{ ar ? item.address_ar : item.address_en }}</p>
        <p class="text-xs text-slate-600">{{ item.network_name }} · {{ item.network_code }}</p>
      </li>
    </ul>
    <p v-else-if="locationsLoaded" role="status" class="text-sm text-slate-600">
      {{ t('لا توجد نقاط بيع منشورة.', 'No published points of sale found.') }}
    </p>
    <div v-if="locationsLoaded && lastPage > 1" class="flex gap-2">
      <button
        :disabled="busy || page <= 1"
        type="button"
        class="min-h-11 rounded border px-3 py-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
        @click="loadLocations(page - 1)"
      >
        {{ t('السابق', 'Previous') }}
      </button>
      <span class="self-center">{{ page }} / {{ lastPage }}</span>
      <button
        :disabled="busy || page >= lastPage"
        type="button"
        class="min-h-11 rounded border px-3 py-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
        @click="loadLocations(page + 1)"
      >
        {{ t('التالي', 'Next') }}
      </button>
    </div>
  </section>
  <section
    id="partner-application"
    class="space-y-4 rounded-xl border border-slate-200 bg-white p-5"
  >
    <h2 class="text-xl font-semibold">
      {{ t('طلب الانضمام كشريك', 'Apply to join as a partner') }}
    </h2>
    <p class="text-sm text-slate-600">
      {{
        t(
          'طلب للمراجعة الإدارية ولا ينشئ حساباً أو شبكة. احفظ إيصال الطلب سراً.',
          'A request for administrative review; no account or network is created. Keep your receipt private.',
        )
      }}
    </p>
    <button
      type="button"
      :disabled="busy"
      class="min-h-11 rounded border border-teal-700 px-4 py-2 text-teal-800 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
      @click="loadLegal"
    >
      {{ t('عرض الشروط وسياسة الخصوصية', 'Read terms and privacy policy') }}
    </button>
    <p v-if="legalLoaded && !version" role="status" class="text-sm text-slate-600">
      {{
        t(
          'لم تُنشر الشروط وسياسة الخصوصية بعد، لذا استقبال الطلبات غير متاح.',
          'Terms and privacy policy have not been published; applications are unavailable.',
        )
      }}
    </p>
    <div v-if="version" class="space-y-3">
      <p class="text-sm font-semibold">{{ t('الإصدار', 'Version') }}: {{ version.version }}</p>
      <details open class="rounded border p-3">
        <summary class="cursor-pointer font-semibold">{{ t('الشروط', 'Terms') }}</summary>
        <p class="mt-2 whitespace-pre-wrap break-words text-sm">
          {{ ar ? version.terms_ar : version.terms_en }}
        </p>
      </details>
      <details open class="rounded border p-3">
        <summary class="cursor-pointer font-semibold">
          {{ t('سياسة الخصوصية', 'Privacy policy') }}
        </summary>
        <p class="mt-2 whitespace-pre-wrap break-words text-sm">
          {{ ar ? version.privacy_ar : version.privacy_en }}
        </p>
      </details>
      <form class="grid gap-3 md:grid-cols-2" @submit.prevent="apply">
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('الاسم القانوني', 'Legal name')
          }}<input
            v-model.trim="form.legal_name"
            required
            maxlength="160"
            class="rounded border p-2"
        /></label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('اسم الشبكة', 'Network name')
          }}<input
            v-model.trim="form.network_name"
            required
            maxlength="160"
            class="rounded border p-2"
        /></label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('منطقة التغطية', 'Coverage area')
          }}<input v-model.trim="form.coverage" required maxlength="160" class="rounded border p-2"
        /></label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('اسم جهة الاتصال', 'Contact name')
          }}<input
            v-model.trim="form.contact_name"
            required
            maxlength="160"
            autocomplete="name"
            class="rounded border p-2"
        /></label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('البريد الإلكتروني', 'Email')
          }}<input
            v-model.trim="form.contact_email"
            required
            maxlength="254"
            type="email"
            autocomplete="email"
            class="rounded border p-2"
        /></label>
        <label class="flex flex-col gap-1 text-sm"
          >{{ t('الهاتف (اختياري)', 'Telephone (optional)')
          }}<input
            v-model.trim="form.contact_phone"
            type="tel"
            maxlength="40"
            autocomplete="tel"
            class="rounded border p-2"
        /></label>
        <label class="flex items-center gap-2 md:col-span-2"
          ><input v-model="consent" type="checkbox" required />{{
            t(
              'قرأت ووافقت على الشروط وسياسة الخصوصية المعروضة.',
              'I read and agree to the displayed terms and privacy policy.',
            )
          }}</label
        >
        <button
          type="submit"
          :disabled="busy || !consent"
          class="min-h-11 rounded bg-teal-700 px-4 py-2 text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
        >
          {{ t('إرسال الطلب', 'Submit application') }}
        </button>
      </form>
    </div>
  </section>
  <section class="space-y-4 rounded-xl border border-slate-200 bg-white p-5">
    <h2 class="text-xl font-semibold">
      {{ t('تأكيد الإيصال ومتابعة طلب الانضمام', 'Receipt confirmation and application status') }}
    </h2>
    <p class="text-sm text-slate-600">
      {{
        t(
          'تأكيد الإيصال يثبت حيازته فقط، وليس التحقق من البريد أو الهاتف. لا تشاركه.',
          'Confirmation demonstrates receipt possession only, not email or telephone verification. Do not share it.',
        )
      }}
    </p>
    <p v-if="expiry" role="status" class="text-sm">
      {{ t('مهلة تأكيد الإيصال', 'Receipt confirmation deadline') }}: {{ expiry }}
    </p>
    <form class="grid gap-3" @submit.prevent="checkReceipt('status')">
      <label class="flex flex-col gap-1 text-sm"
        >{{ t('الرقم المرجعي', 'Reference')
        }}<input
          v-model.trim="reference"
          required
          maxlength="36"
          dir="ltr"
          autocomplete="off"
          class="rounded border p-2"
      /></label>
      <label class="flex flex-col gap-1 text-sm"
        >{{ t('رمز الإيصال السري', 'Secret receipt token')
        }}<input
          v-model.trim="receiptToken"
          required
          minlength="64"
          maxlength="64"
          dir="ltr"
          autocomplete="off"
          class="rounded border p-2 font-mono"
      /></label>
      <div class="flex flex-wrap gap-2">
        <button
          type="button"
          :disabled="busy || reference.length !== 36 || receiptToken.length !== 64"
          class="min-h-11 rounded bg-teal-700 px-4 py-2 text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
          @click="checkReceipt('verify')"
        >
          {{ t('تأكيد الإيصال', 'Confirm receipt') }}
        </button>
        <button
          type="submit"
          :disabled="busy"
          class="min-h-11 rounded border px-4 py-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
        >
          {{ t('استعلام الحالة', 'Check status') }}
        </button>
      </div>
    </form>
    <p v-if="status" role="status" class="rounded bg-slate-100 p-3">{{ statusText(status, ar) }}</p>
  </section>
  <p v-if="busy" role="status">{{ t('جاري تحميل البيانات…', 'Loading…') }}</p>
  <p v-if="error" role="alert" class="rounded border border-red-200 bg-red-50 p-3 text-red-800">
    {{ error }}
  </p>
</template>

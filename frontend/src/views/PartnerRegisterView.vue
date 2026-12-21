<script setup lang="ts">
import { ArrowRight, CheckCircle2, KeyRound, Mail, ShieldCheck, UserPlus } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import {
  fetchPublicPartnerTerms,
  resendPartnerEmailOtp,
  submitPartnerRegistration,
  verifyPartnerEmailOtp,
  type PartnerTermsDocument,
} from '../api/client';
import BaseCard from '../components/BaseCard.vue';
import StatusBadge from '../components/StatusBadge.vue';
import { UiAlert, UiButton, UiInput } from '../components/ui';
import type { Locale } from '../i18n/messages';

const props = defineProps<{
  locale: Locale;
}>();

const emit = defineEmits<{
  (e: 'open-login'): void;
  (e: 'back-home'): void;
}>();

const isAr = computed(() => props.locale === 'ar');

const step = ref<'form' | 'otp' | 'pending_approval'>('form');
const busy = ref(false);
const errorMsg = ref<string | null>(null);
const infoMsg = ref<string | null>(null);

// Step 1 fields
const ownerName = ref('');
const networkName = ref('');
const coverageAreas = ref('');
const username = ref('');
const password = ref('');
const passwordConfirmation = ref('');
const email = ref('');
const alomqiAccountNumber = ref('');
const acceptedTerms = ref(false);
const showTermsModal = ref(false);
const termsDoc = ref<PartnerTermsDocument | null>(null);

onMounted(async () => {
  try {
    termsDoc.value = await fetchPublicPartnerTerms();
  } catch {
    // Keep inline fallback if offline
  }
});

// Step 2 Email OTP state
const registrationUuid = ref('');
const maskedEmail = ref('');
const emailProviderConfigured = ref(true);
const otpCode = ref('');
const pendingNotice = ref('');

const englishLetterCount = computed(() => (password.value.match(/[A-Za-z]/g) || []).length);
const passwordPolicyValid = computed(
  () => password.value.length >= 6 && englishLetterCount.value >= 3,
);
const passwordsMatch = computed(
  () => password.value !== '' && password.value === passwordConfirmation.value,
);

function localizeRegError(err: unknown, fallback: string): string {
  const raw = err instanceof Error ? err.message : fallback;
  if (raw.includes('USERNAME_ALREADY_TAKEN')) {
    return isAr.value
      ? 'اسم المستخدم مسجّل مسبقاً، يرجى اختيار اسم مستخدم آخر.'
      : 'This username is already taken.';
  }
  if (raw.includes('EMAIL_ALREADY_TAKEN')) {
    return isAr.value
      ? 'البريد الإلكتروني مسجّل مسبقاً.'
      : 'This email address is already registered.';
  }
  if (raw.includes('INVALID_EMAIL_ADDRESS')) {
    return isAr.value ? 'يرجى إدخال بريد إلكتروني صحيح.' : 'Please enter a valid email address.';
  }
  if (raw.includes('INVALID_OTP_CODE')) {
    return isAr.value
      ? 'رمز التحقق غير صحيح، يرجى المحاولة مرة أخرى.'
      : 'Incorrect verification code.';
  }
  if (raw.includes('OTP_EXPIRED')) {
    return isAr.value
      ? 'انتهت صلاحية رمز التحقق، يرجى طلب رمز جديد.'
      : 'Verification code expired. Please request a new one.';
  }
  if (raw.includes('OTP_MAX_ATTEMPTS_EXCEEDED')) {
    return isAr.value
      ? 'تم تجاوز الحد الأقصى لمحاولات التحقق، يرجى طلب رمز جديد.'
      : 'Maximum attempts exceeded. Please request a new code.';
  }
  if (raw.includes('OTP_RESEND_COOLDOWN')) {
    return isAr.value
      ? 'يرجى الانتظار 60 ثانية قبل إعادة إرسال رمز جديد.'
      : 'Please wait 60 seconds before requesting another code.';
  }
  return raw;
}

async function handleSubmitRegistration() {
  errorMsg.value = null;
  infoMsg.value = null;

  if (!passwordPolicyValid.value) {
    errorMsg.value = isAr.value
      ? 'كلمة المرور يجب أن لا تقل عن 6 خانات وتحتوي على 3 أحرف إنجليزية على الأقل.'
      : 'Password must be at least 6 characters and contain at least 3 English letters.';
    return;
  }
  if (!passwordsMatch.value) {
    errorMsg.value = isAr.value
      ? 'تأكيد كلمة المرور غير مطابق.'
      : 'Password confirmation does not match.';
    return;
  }
  if (!acceptedTerms.value) {
    errorMsg.value = isAr.value
      ? 'يجب الموافقة على الشروط والأحكام للمتابعة.'
      : 'You must accept the terms and conditions to continue.';
    return;
  }

  busy.value = true;
  try {
    const res = await submitPartnerRegistration({
      owner_name: ownerName.value.trim(),
      network_name: networkName.value.trim(),
      coverage_areas: coverageAreas.value.trim(),
      username: username.value.trim(),
      password: password.value,
      password_confirmation: passwordConfirmation.value,
      email: email.value.trim(),
      alomqi_account_number: alomqiAccountNumber.value.trim(),
      accepted_terms: acceptedTerms.value,
      locale: props.locale,
    });
    registrationUuid.value = res.registration_uuid;
    maskedEmail.value = res.email_masked;
    emailProviderConfigured.value = res.email_provider_configured;
    step.value = 'otp';
  } catch (err) {
    errorMsg.value = localizeRegError(err, 'REGISTRATION_FAILED');
  } finally {
    busy.value = false;
  }
}

async function handleVerifyOtp() {
  errorMsg.value = null;
  infoMsg.value = null;
  busy.value = true;
  try {
    const res = await verifyPartnerEmailOtp(registrationUuid.value, otpCode.value.trim());
    pendingNotice.value = isAr.value ? res.message_ar : res.message_en;
    step.value = 'pending_approval';
  } catch (err) {
    errorMsg.value = localizeRegError(err, 'OTP_VERIFICATION_FAILED');
  } finally {
    busy.value = false;
  }
}

async function handleResendOtp() {
  errorMsg.value = null;
  infoMsg.value = null;
  busy.value = true;
  try {
    const res = await resendPartnerEmailOtp(registrationUuid.value, props.locale);
    emailProviderConfigured.value = res.email_provider_configured;
    infoMsg.value = isAr.value
      ? 'تم توليد وإعادة إرسال رمز التحقق إلى بريدك الإلكتروني بنجاح.'
      : 'Verification code has been resent to your email address.';
  } catch (err) {
    errorMsg.value = localizeRegError(err, 'OTP_RESEND_FAILED');
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <div data-testid="partner-register-view" class="mx-auto max-w-2xl space-y-5">
    <div class="flex items-center justify-between gap-3">
      <UiButton variant="secondary" size="sm" @click="emit('back-home')">
        <ArrowRight class="h-4 w-4" aria-hidden="true" />
        <span>{{ isAr ? 'العودة للصفحة الرئيسية' : 'Back to Home' }}</span>
      </UiButton>
      <StatusBadge tone="info" :label="isAr ? 'مخصص لملاك الشبكات فقط' : 'Network Owners Only'" />
    </div>

    <BaseCard
      :title="
        isAr ? 'إنشاء حساب جديد — انضمام مالك شبكة' : 'Create Partner Account — Network Owners Only'
      "
      :subtitle="
        isAr
          ? 'املأ بيانات شبكتك بدقة؛ بعد التحقق من البريد الإلكتروني سيُحال طلبك للإدارة لتأكيد انضمام الشبكة وتفعيل الدخول.'
          : 'Provide your network details; after email verification your request is reviewed by administration to activate login.'
      "
    >
      <UiAlert v-if="errorMsg" tone="danger" class="mb-4" :message="errorMsg" />
      <UiAlert v-if="infoMsg" tone="info" class="mb-4" :message="infoMsg" />

      <!-- STEP 1: Registration Form -->
      <form
        v-if="step === 'form'"
        data-testid="partner-register-form"
        class="space-y-4"
        @submit.prevent="handleSubmitRegistration"
      >
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <UiInput
            id="reg-owner-name"
            v-model="ownerName"
            :label="isAr ? 'اسم صاحب الشبكة' : 'Network Owner Name'"
            required
          />
          <UiInput
            id="reg-network-name"
            v-model="networkName"
            :label="isAr ? 'اسم الشبكة' : 'Network Name'"
            required
          />
        </div>

        <div>
          <label for="reg-coverage-areas" class="mb-1 block text-xs font-semibold text-slate-700">
            {{ isAr ? 'مناطق انتشار الشبكة والتي تغطيها' : 'Network Coverage Areas' }}
          </label>
          <textarea
            id="reg-coverage-areas"
            v-model="coverageAreas"
            rows="3"
            required
            class="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900 focus:border-wr-primary focus:outline-none"
            :placeholder="
              isAr ? 'مثال: المكلا - الديس - فوه - الشرج...' : 'Example: Mukalla, Al-Dis, Fuwah...'
            "
          />
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <UiInput
              id="reg-username"
              v-model="username"
              :label="isAr ? 'اسم المستخدم' : 'Username'"
              dir="ltr"
              required
            />
          </div>
          <div>
            <UiInput
              id="reg-email"
              v-model="email"
              type="email"
              :label="
                isAr
                  ? 'البريد الإلكتروني (للتحقق برمز التفعيل)'
                  : 'Email Address (OTP Verification)'
              "
              placeholder="owner@example.com"
              dir="ltr"
              required
            />
          </div>
        </div>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <div>
            <UiInput
              id="reg-password"
              v-model="password"
              type="password"
              :label="isAr ? 'كلمة المرور' : 'Password'"
              required
            />
            <p
              class="mt-1 text-xs"
              :class="passwordPolicyValid ? 'text-emerald-700' : 'text-slate-500'"
            >
              {{
                isAr
                  ? 'لا تقل عن 6 خانات وتحتوي على 3 أحرف إنجليزية على الأقل.'
                  : 'Minimum 6 characters including at least 3 English letters.'
              }}
            </p>
          </div>
          <div>
            <UiInput
              id="reg-password-confirm"
              v-model="passwordConfirmation"
              type="password"
              :label="isAr ? 'تأكيد كلمة المرور' : 'Confirm Password'"
              required
            />
          </div>
        </div>

        <div>
          <UiInput
            id="reg-alomqi-account"
            v-model="alomqiAccountNumber"
            :label="isAr ? 'رقم حساب العمقي (للتسويات المالية)' : 'Al-Omqi Account Number'"
            dir="ltr"
            required
          />
        </div>

        <label
          class="flex items-start gap-2.5 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700"
        >
          <input
            id="reg-accept-terms"
            v-model="acceptedTerms"
            type="checkbox"
            class="mt-0.5 h-4 w-4 rounded border-slate-300"
            required
          />
          <span class="flex flex-wrap items-center gap-1.5">
            <span>
              {{
                isAr
                  ? 'أوافق على الشروط والأحكام وسياسة التسويات المالية، وأقرّ بأنني مالك/مفوّض رسمي للشبكة المذكورة.'
                  : 'I accept the terms, conditions, and financial settlement policy, and confirm I am the authorized owner of this network.'
              }}
            </span>
            <button
              type="button"
              data-testid="open-partner-terms-btn"
              class="font-bold text-wr-primary underline"
              @click.prevent="showTermsModal = true"
            >
              {{
                isAr
                  ? `قراءة الشروط (v${termsDoc?.version ?? 1})`
                  : `Read Terms (v${termsDoc?.version ?? 1})`
              }}
            </button>
          </span>
        </label>

        <div class="flex flex-wrap items-center justify-between gap-3 pt-2">
          <UiButton
            data-testid="submit-partner-registration-btn"
            type="submit"
            variant="primary"
            size="md"
            :disabled="busy"
          >
            <UserPlus class="h-4 w-4" aria-hidden="true" />
            <span>{{ isAr ? 'إنشاء حساب' : 'Create Account' }}</span>
          </UiButton>
          <button
            type="button"
            class="text-xs font-semibold text-wr-primary underline"
            @click="emit('open-login')"
          >
            {{ isAr ? 'لديك حساب مفعّل؟ تسجيل الدخول' : 'Already approved? Sign in' }}
          </button>
        </div>
      </form>

      <!-- STEP 2: Email OTP Verification -->
      <form
        v-if="step === 'otp'"
        data-testid="partner-otp-form"
        class="space-y-4"
        @submit.prevent="handleVerifyOtp"
      >
        <div class="rounded-xl border border-teal-200 bg-teal-50/70 p-4 text-sm text-teal-950">
          <div class="mb-1 flex items-center gap-2 font-bold">
            <Mail class="h-4 w-4" aria-hidden="true" />
            <span>{{ isAr ? 'التحقق من البريد الإلكتروني' : 'Email Verification' }}</span>
          </div>
          <p class="text-xs leading-relaxed">
            {{
              isAr
                ? `تم إرسال رمز تحقق مكون من 6 أرقام إلى بريدك الإلكتروني المسجّل (${maskedEmail}). أدخل الرمز أدناه لإرسال طلبك لمراجعة الإدارة.`
                : `A 6-digit verification code was sent to your registered email (${maskedEmail}). Enter it below to submit your request for admin approval.`
            }}
          </p>
          <p
            v-if="!emailProviderConfigured"
            class="mt-2 rounded-lg bg-amber-100 px-3 py-2 text-xs text-amber-900"
          >
            {{
              isAr
                ? 'ملاحظة تشغيلية: إعدادات خادم البريد الإلكتروني (SMTP في ملف .env) غير مضبوطة بعد. بمجرد ضبط بيانات MAIL_HOST وMAIL_USERNAME وMAIL_PASSWORD سيصل الرمز مباشرة إلى بريد مالك الشبكة.'
                : 'Operational note: Outbound SMTP mail transport is not configured yet in .env. Once configured, codes will be delivered directly to your email.'
            }}
          </p>
        </div>

        <UiInput
          id="reg-otp-code"
          v-model="otpCode"
          :label="isAr ? 'رمز التحقق (6 أرقام)' : '6-Digit Verification Code'"
          placeholder="123456"
          dir="ltr"
          maxlength="6"
          required
        />

        <div class="flex flex-wrap items-center justify-between gap-3">
          <UiButton
            data-testid="verify-partner-otp-btn"
            type="submit"
            variant="primary"
            size="md"
            :disabled="busy"
          >
            <KeyRound class="h-4 w-4" aria-hidden="true" />
            <span>{{ isAr ? 'التحقق والمتابعة' : 'Verify & Continue' }}</span>
          </UiButton>
          <UiButton
            type="button"
            variant="secondary"
            size="sm"
            :disabled="busy"
            @click="handleResendOtp"
          >
            <span>{{ isAr ? 'إعادة إرسال الرمز' : 'Resend Code' }}</span>
          </UiButton>
        </div>
      </form>

      <!-- STEP 3: Pending Admin Approval Notice -->
      <div
        v-if="step === 'pending_approval'"
        data-testid="partner-pending-approval-notice"
        class="space-y-4 rounded-xl border border-emerald-200 bg-emerald-50/80 p-5 text-center"
      >
        <div
          class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-emerald-600 text-white"
        >
          <CheckCircle2 class="h-6 w-6" aria-hidden="true" />
        </div>
        <h3 class="text-lg font-extrabold text-emerald-950">
          {{ isAr ? 'بانتظار تأكيد الإدارة على انضمام الشبكة' : 'Awaiting Administrator Approval' }}
        </h3>
        <p class="text-sm leading-relaxed text-emerald-900">
          {{
            pendingNotice ||
            (isAr
              ? 'تم التحقق من بريدك الإلكتروني بنجاح واستلام طلب انضمام شبكتك. سيتم تفعيل تسجيل الدخول فور تأكيد الإدارة.'
              : 'Your email has been verified and your network application has been received. Login will be enabled once approved by administration.')
          }}
        </p>
        <div class="flex flex-wrap items-center justify-center gap-3 pt-2">
          <UiButton variant="primary" size="md" @click="emit('back-home')">
            <ShieldCheck class="h-4 w-4" aria-hidden="true" />
            <span>{{ isAr ? 'العودة للصفحة الرئيسية' : 'Return to Home' }}</span>
          </UiButton>
          <UiButton variant="secondary" size="md" @click="emit('open-login')">
            <span>{{ isAr ? 'الذهاب لتسجيل الدخول' : 'Go to Sign In' }}</span>
          </UiButton>
        </div>
      </div>
    </BaseCard>

    <!-- Partner Terms & Conditions Modal -->
    <div
      v-if="showTermsModal"
      data-testid="partner-terms-modal"
      class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4"
      role="dialog"
      aria-modal="true"
    >
      <div
        class="max-h-[80vh] w-full max-w-xl overflow-y-auto rounded-2xl border border-slate-200 bg-white p-5 shadow-xl"
      >
        <div class="mb-3 flex items-center justify-between gap-2 border-b border-slate-100 pb-3">
          <h3 class="text-base font-bold text-slate-900">
            {{
              isAr
                ? `الشروط والأحكام (الإصدار v${termsDoc?.version ?? 1})`
                : `Terms & Conditions (v${termsDoc?.version ?? 1})`
            }}
          </h3>
          <button
            type="button"
            class="text-xs font-semibold text-slate-500 hover:text-slate-900"
            @click="showTermsModal = false"
          >
            {{ isAr ? 'إغلاق' : 'Close' }}
          </button>
        </div>
        <div class="whitespace-pre-line text-sm leading-relaxed text-slate-700">
          {{
            isAr
              ? termsDoc?.content_ar || 'الشروط والأحكام المبدئية قيد التحديث من قبل الإدارة.'
              : termsDoc?.content_en ||
                'Initial terms and conditions are being updated by administration.'
          }}
        </div>
        <div class="mt-4 flex justify-end gap-2 border-t border-slate-100 pt-3">
          <UiButton
            variant="primary"
            size="sm"
            @click="
              acceptedTerms = true;
              showTermsModal = false;
            "
          >
            {{ isAr ? 'أوافق وإغلاق' : 'Accept & Close' }}
          </UiButton>
        </div>
      </div>
    </div>
  </div>
</template>

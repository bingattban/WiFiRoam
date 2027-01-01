<script setup lang="ts">
import { KeyRound, LockKeyhole, ShieldCheck, UserPlus } from 'lucide-vue-next';
import { computed, onUnmounted, ref, watch } from 'vue';
import {
  confirmPortalMfa,
  enrollPortalMfa,
  loginWithCredentials,
  logoutPortal,
  requestPasswordRecovery,
  resetPasswordWithToken,
} from '../../api/client';
import { registerCustomerAccount } from '../../api/customerPortal';
import { legalPublic, type LegalVersion } from '../../api/onboarding';
import { UiAlert, UiButton, UiInput } from '../../components/ui';
import AdministrativeRecoveryForm from '../../features/identity/components/AdministrativeRecoveryForm.vue';
import type { Locale } from '../../i18n/messages';
import { useThemeMode } from '../../composables/useThemeMode';
import { BRANDING_ASSETS } from '../../config/brandingAssets';
import { meetsAccountPasswordPolicy } from '../../utils/accountPassword';
import { useSessionStore } from '../../stores/sessionStore';

const props = defineProps<{
  layer: 'ADMINISTRATION' | 'PARTNER_READ_ONLY' | 'CUSTOMER';
  locale: Locale;
  title: string;
}>();
const emit = defineEmits<{ authenticated: [portal: 'admin' | 'partner' | 'customer'] }>();
const session = useSessionStore();
const { isNightMode, themeBackgroundUrl } = useThemeMode();
const ar = computed(() => props.locale === 'ar');
const isCustomerLayer = computed(() => props.layer === 'CUSTOMER');
const mode = ref<'signIn' | 'register' | 'requestRecovery' | 'resetPassword' | 'reviewRecovery'>(
  'signIn',
);
const fullName = ref('');
const legalVersion = ref<LegalVersion | null>(null);
const consent = ref(false);
const legalLoading = ref(false);
const legalError = ref(false);
const legalRequired = ref(false);
const registrationUsername = ref('');
const email = ref('');
const newUsername = ref('');
const usernameSetup = ref(false);
const phone = ref('');
const password = ref('');
const code = ref('');
const secret = ref('');
const pendingToken = ref('');
const busy = ref(false);
const error = ref('');
const notice = ref('');
const recoveryToken = ref('');
const newPassword = ref('');
const confirmation = ref('');
let disposed = false;

async function loadRegistrationTerms() {
  legalLoading.value = true;
  legalError.value = false;
  consent.value = false;
  legalVersion.value = null;
  try {
    const result = await legalPublic();
    legalVersion.value = result.version;
    legalRequired.value = result.identity_gate_enabled === true;
  } catch {
    legalError.value = true;
  } finally {
    legalLoading.value = false;
  }
}
watch(mode, (value) => {
  if (value === 'register') void loadRegistrationTerms();
});

const heading = computed(() => {
  if (secret.value) return ar.value ? 'التحقق متعدد العوامل' : 'Multi-factor verification';
  if (mode.value === 'register') return ar.value ? 'إنشاء حساب عميل' : 'Create customer account';
  if (mode.value === 'requestRecovery')
    return ar.value ? 'استعادة كلمة المرور' : 'Password recovery';
  if (mode.value === 'reviewRecovery')
    return ar.value ? 'الاسترداد بالمراجعة' : 'Reviewed account recovery';
  if (mode.value === 'resetPassword') return ar.value ? 'تعيين كلمة مرور جديدة' : 'Reset password';
  return ar.value ? 'تسجيل الدخول' : 'Sign in';
});

const subtitle = computed(() => {
  if (isCustomerLayer.value) {
    if (mode.value === 'register') {
      return ar.value
        ? 'أنشئ حسابك فورًا لشراء كروت الإنترنت وإدارة محفظتك — يتم التحقق من البريد عند تقديمه، وفق متطلبات الحساب التي يحددها الخادم.'
        : 'Create your account immediately to purchase internet cards and manage your wallet — email verification requirements are determined by the server when an email is supplied.';
    }
    if (mode.value === 'signIn') {
      return ar.value
        ? 'سجّل الدخول وسيتم توجيهك إلى البوابة المخصصة لحسابك.'
        : 'Sign in to open the portal assigned to your account.';
    }
    return ar.value ? 'استعادة كلمة مرور حساب العميل.' : 'Recover your customer account password.';
  }
  return mode.value === 'signIn'
    ? ar.value
      ? 'سجّل الدخول وسيتم توجيهك إلى البوابة المخصصة لحسابك.'
      : 'Sign in to open the portal assigned to your account.'
    : ar.value
      ? 'استعادة حساب إداري أو حساب شريك معتمد فقط، وليست لاستعادة كروت الضيوف.'
      : 'For approved administrative or partner accounts only, not guest vouchers.';
});

async function discardPending() {
  const token = pendingToken.value;
  pendingToken.value = '';
  secret.value = '';
  if (token) await logoutPortal(token).catch(() => undefined);
}

function clearCredentials() {
  newUsername.value = '';
  usernameSetup.value = false;
  password.value = '';
  code.value = '';
  recoveryToken.value = '';
  newPassword.value = '';
  confirmation.value = '';
}

onUnmounted(() => {
  disposed = true;
  clearCredentials();
  void discardPending();
});

function changeMode(next: typeof mode.value) {
  if (busy.value) return;
  clearCredentials();
  error.value = '';
  notice.value = '';
  mode.value = next;
}

async function cancelEnrollment() {
  if (busy.value) return;
  busy.value = true;
  await discardPending();
  clearCredentials();
  error.value = '';
  busy.value = false;
}

async function submit() {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  notice.value = '';
  try {
    if (pendingToken.value && secret.value) {
      await confirmPortalMfa(pendingToken.value, code.value);
      await discardPending();
      if (disposed) return;
    }
    const result = await loginWithCredentials(
      email.value.trim(),
      password.value,
      code.value || undefined,
      usernameSetup.value ? newUsername.value.trim() : undefined,
    );
    const assignedLayer = result.user.portal_layer;
    const assignedPortal =
      assignedLayer === 'ADMINISTRATION'
        ? 'admin'
        : assignedLayer === 'PARTNER_READ_ONLY'
          ? 'partner'
          : assignedLayer === 'CUSTOMER'
            ? 'customer'
            : null;
    if (disposed || assignedPortal === null) {
      await logoutPortal(result.token).catch(() => undefined);
      if (!disposed) {
        error.value = ar.value
          ? 'الحساب لا يملك صلاحية الدخول إلى هذه البوابة.'
          : 'This account cannot access this portal.';
      }
      return;
    }
    if (result.mfa_enrollment_required) {
      pendingToken.value = result.token;
      try {
        const provisioningSecret = await enrollPortalMfa(result.token);
        if (disposed) {
          await discardPending();
          return;
        }
        if (!provisioningSecret) throw new Error('MISSING_MFA_SECRET');
        secret.value = provisioningSecret;
        code.value = '';
      } catch (enrollmentError) {
        await discardPending();
        throw enrollmentError;
      }
      return;
    }
    session.setAuthenticatedSession(
      result.token,
      result.user.roles,
      assignedPortal === 'customer' ? null : (result.user.partner_ids?.[0]?.toString() ?? null),
      result.user.identity_readiness ?? null,
      assignedLayer,
      result.user.capabilities ?? null,
    );
    emit('authenticated', assignedPortal);
    clearCredentials();
  } catch (err) {
    if (!disposed) {
      if (
        err instanceof Error &&
        ['USERNAME_SETUP_REQUIRED', 'USERNAME_ALREADY_IN_USE'].includes(err.message)
      ) {
        usernameSetup.value = true;
        error.value =
          err.message === 'USERNAME_ALREADY_IN_USE'
            ? ar.value
              ? 'اسم المستخدم مستخدم بالفعل. اختر اسمًا آخر.'
              : 'Username already in use. Choose another.'
            : ar.value
              ? 'اختر اسم مستخدم فريدًا لإكمال تسجيل الدخول.'
              : 'Choose a unique username to complete sign-in.';
        return;
      }
      if (err instanceof Error && err.message.startsWith('MFA_LOCKED:')) {
        const seconds = err.message.slice('MFA_LOCKED:'.length);
        error.value = ar.value
          ? `تم تجاوز عدد محاولات التحقق المسموح بها. يرجى الانتظار ${seconds} ثانية ثم المحاولة مجددًا.`
          : `Too many verification attempts. Please wait ${seconds} seconds and try again.`;
        return;
      }
      if (err instanceof Error && err.message === 'HTTP_429') {
        error.value = ar.value
          ? 'محاولات كثيرة جدًا. يرجى الانتظار قليلًا ثم المحاولة مجددًا.'
          : 'Too many attempts. Please wait briefly and try again.';
        return;
      }
      error.value = ar.value
        ? 'تعذر تسجيل الدخول. تحقق من البيانات ورمز التحقق إن كان مطلوبًا.'
        : 'Sign-in failed. Check credentials and the verification code if required.';
    }
  } finally {
    busy.value = false;
  }
}

async function submitRegister() {
  if (busy.value) return;
  error.value = '';
  notice.value = '';
  if (!/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}$/.test(registrationUsername.value.trim())) {
    error.value = ar.value
      ? 'أدخل اسم مستخدم صالحًا من 3 إلى 64 حرفًا أو رقمًا.'
      : 'Enter a valid username of 3–64 characters.';
    return;
  }
  if (!meetsAccountPasswordPolicy(password.value, 8) || password.value !== confirmation.value) {
    error.value = ar.value
      ? 'يجب أن تكون كلمة المرور من 8 إلى 128 حرفًا وتحتوي على رقم ورمز خاص وتطابق التأكيد.'
      : 'Use 8–128 characters, including a number and a symbol, and match confirmation.';
    return;
  }
  if (!phone.value.trim()) {
    error.value = ar.value ? 'أدخل رقم الهاتف.' : 'Enter a phone number.';
    return;
  }
  busy.value = true;
  try {
    const result = await registerCustomerAccount({
      name: fullName.value.trim(),
      username: registrationUsername.value.trim(),
      email: email.value.trim() || undefined,
      phone: phone.value.trim(),
      password: password.value,
      password_confirmation: confirmation.value,
      ...(legalVersion.value && consent.value
        ? { terms_version_id: legalVersion.value.id, accepted_terms: true }
        : {}),
    });
    if (disposed) {
      await logoutPortal(result.token).catch(() => undefined);
      return;
    }
    session.setAuthenticatedSession(
      result.token,
      result.user.roles,
      null,
      result.user.identity_readiness ?? null,
      'CUSTOMER',
    );
    emit('authenticated', 'customer');
    registrationUsername.value = '';
    clearCredentials();
  } catch (err) {
    if (!disposed) {
      const msg = err instanceof Error ? err.message : '';
      error.value =
        msg ||
        (ar.value
          ? 'تعذر إنشاء الحساب. تحقق من البيانات أو استخدم بريدًا إلكترونيًا آخر.'
          : 'Account registration failed. Check your details or use another email.');
    }
  } finally {
    busy.value = false;
  }
}

async function requestRecovery() {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  notice.value = '';
  try {
    const response = await requestPasswordRecovery(email.value.trim());
    if (response.accepted !== true) throw new Error('RECOVERY_NOT_ACCEPTED');
    if (!disposed) {
      // The API deliberately does not disclose account existence or prove token delivery.
      notice.value = ar.value
        ? 'تم قبول الطلب دون الكشف عن حالة الحساب. إذا كان البريد موثقًا وخدمة البريد متاحة، فتحقق من صندوق الوارد للحصول على الرمز. إن لم يكن لديك بريد موثق، تواصل مع الإدارة لإثبات الملكية.'
        : 'Request accepted without revealing account status. If the address is verified and email delivery is available, check your inbox for the token. Without a verified email, contact administration for proof-of-ownership review.';
    }
  } catch {
    if (!disposed) {
      error.value = ar.value
        ? 'تعذر تقديم طلب الاستعادة. أعد المحاولة لاحقًا.'
        : 'The recovery request could not be submitted. Try again later.';
    }
  } finally {
    busy.value = false;
  }
}

async function resetPassword() {
  if (busy.value) return;
  error.value = '';
  notice.value = '';
  if (
    !meetsAccountPasswordPolicy(newPassword.value, 12) ||
    newPassword.value !== confirmation.value
  ) {
    error.value = ar.value
      ? 'أدخل كلمة مرور من 12 إلى 128 حرفًا تتضمن رقمًا ورمزًا خاصًا وأكدها بصورة مطابقة.'
      : 'Enter 12–128 characters, including a number and a symbol, and match confirmation.';
    return;
  }
  busy.value = true;
  try {
    const response = await resetPasswordWithToken({
      email: email.value.trim(),
      token: recoveryToken.value.trim(),
      new_password: newPassword.value,
    });
    if (!response.password_reset || !response.sessions_revoked)
      throw new Error('RESET_NOT_CONFIRMED');
    if (!disposed) {
      session.logout();
      clearCredentials();
      mode.value = 'signIn';
      notice.value = ar.value
        ? 'تم تغيير كلمة المرور وإلغاء الجلسات السابقة. سجل الدخول مجددًا.'
        : 'Your password was changed and prior sessions revoked. Sign in again.';
    }
  } catch {
    if (!disposed) {
      error.value = ar.value
        ? 'تعذر إعادة تعيين كلمة المرور. تحقق من رمز الاستعادة وصلاحيته.'
        : 'The password reset failed. Check the recovery token and its validity.';
    }
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <!-- Stitch UI-005/006/007: sign-in, MFA enrollment, customer self-registration, and password recovery. -->
  <section
    :lang="locale"
    :dir="ar ? 'rtl' : 'ltr'"
    class="mx-auto max-w-[480px] overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"
  >
    <header class="relative overflow-hidden p-5 sm:p-6" data-testid="signin-brand-header">
      <img
        :src="themeBackgroundUrl"
        :alt="ar ? 'خلفية تجوال واي فاي' : 'Wi-Fi Roam backdrop'"
        class="pointer-events-none absolute inset-0 h-full w-full object-cover object-center"
      />
      <div
        class="pointer-events-none absolute inset-0"
        :class="
          isNightMode
            ? 'bg-gradient-to-t from-slate-950/92 via-slate-950/80 to-slate-900/60'
            : 'bg-gradient-to-t from-white/95 via-white/88 to-teal-50/65'
        "
      />
      <div class="relative z-10 space-y-3">
        <div class="flex items-center justify-between gap-3">
          <div
            class="inline-flex rounded-lg bg-white/95 p-2.5 text-wr-primary ring-1 ring-teal-200 shadow-xs"
          >
            <ShieldCheck v-if="secret" class="h-6 w-6" aria-hidden="true" />
            <UserPlus v-else-if="mode === 'register'" class="h-6 w-6" aria-hidden="true" />
            <KeyRound v-else-if="mode !== 'signIn'" class="h-6 w-6" aria-hidden="true" />
            <LockKeyhole v-else class="h-6 w-6" aria-hidden="true" />
          </div>
          <div
            class="wr-logo-frame flex h-12 w-12 items-center justify-center overflow-hidden rounded-xl border border-teal-200 p-1 shadow-xs"
          >
            <img
              :src="BRANDING_ASSETS.logo"
              :alt="ar ? 'شعار تجوال واي فاي' : 'Wi-Fi Roam Logo'"
              class="h-full w-full object-contain"
            />
          </div>
        </div>
        <h1 class="text-2xl font-semibold" :class="isNightMode ? 'text-white' : 'text-slate-900'">
          {{ heading }}
        </h1>
        <p
          class="text-sm leading-relaxed"
          :class="isNightMode ? 'text-slate-100' : 'text-slate-700'"
        >
          {{ subtitle }}
        </p>
      </div>
    </header>
    <div class="space-y-4 p-5 sm:p-6">
      <div
        v-if="isCustomerLayer && !secret"
        data-testid="customer-auth-tabs"
        class="grid grid-cols-2 gap-2 rounded-lg border border-slate-200 bg-slate-50 p-1"
      >
        <button
          type="button"
          class="min-h-10 rounded-md px-3 text-sm font-semibold transition"
          :class="
            mode === 'signIn' ? 'bg-teal-700 text-white shadow-sm' : 'text-slate-700 hover:bg-white'
          "
          @click="changeMode('signIn')"
        >
          {{ ar ? 'تسجيل الدخول' : 'Sign in' }}
        </button>
        <button
          type="button"
          data-testid="customer-register-tab"
          class="min-h-10 rounded-md px-3 text-sm font-semibold transition"
          :class="
            mode === 'register'
              ? 'bg-teal-700 text-white shadow-sm'
              : 'text-slate-700 hover:bg-white'
          "
          @click="changeMode('register')"
        >
          {{ ar ? 'إنشاء حساب' : 'Create account' }}
        </button>
      </div>

      <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
        <p class="text-xs text-slate-600">{{ ar ? 'البوابة المطلوبة' : 'Requested portal' }}</p>
        <p class="mt-1 text-sm font-semibold text-slate-900">{{ title }}</p>
      </div>
      <UiAlert v-if="error" tone="danger" :message="error" />
      <UiAlert v-if="notice" tone="success" :message="notice" />

      <form
        v-if="mode === 'signIn'"
        data-testid="portal-sign-in"
        class="space-y-4"
        @submit.prevent="submit"
      >
        <div v-if="!secret" class="space-y-4">
          <UiInput
            id="portal-email"
            v-model="email"
            type="text"
            :label="ar ? 'اسم المستخدم أو البريد الإلكتروني' : 'Username or email address'"
            autocomplete="username"
            dir="ltr"
            required
            :disabled="busy"
          />
          <UiInput
            v-if="usernameSetup"
            id="portal-new-username"
            v-model="newUsername"
            :label="ar ? 'اسم المستخدم الجديد' : 'New username'"
            :hint="
              ar
                ? 'من 3 إلى 64 حرفًا إنجليزيًا أو رقمًا، مع النقطة والشرطة والشرطة السفلية.'
                : '3–64 English letters or digits; dots, hyphens and underscores allowed.'
            "
            :minlength="3"
            autocomplete="off"
            dir="ltr"
            required
            :disabled="busy"
          />
          <UiInput
            id="portal-password"
            v-model="password"
            type="password"
            :label="ar ? 'كلمة المرور' : 'Password'"
            autocomplete="current-password"
            required
            :disabled="busy"
          />
        </div>
        <div v-else class="space-y-2 rounded-lg border border-teal-200 bg-teal-50 p-3 text-sm">
          <p>
            {{
              ar
                ? 'أضف مفتاح التحقق إلى تطبيق المصادقة الخاص بك ثم أدخل الرمز.'
                : 'Add this key to your authenticator app, then enter its code.'
            }}
          </p>
          <p class="break-all font-mono" dir="ltr">{{ secret }}</p>
          <p class="text-xs text-slate-700">
            {{ ar ? 'لا تشارك هذا المفتاح.' : 'Do not share this key.' }}
          </p>
        </div>
        <label class="block space-y-1 text-sm">
          <span class="text-xs font-semibold text-slate-700">{{
            ar ? 'رمز التحقق (إن كان مطلوبًا)' : 'Verification code (if required)'
          }}</span>
          <input
            v-model="code"
            dir="ltr"
            inputmode="numeric"
            autocomplete="one-time-code"
            maxlength="6"
            pattern="[0-9]{6}"
            :required="!!secret"
            :disabled="busy"
            class="w-full rounded-lg border border-slate-300 px-3.5 py-2.5 text-center font-mono tracking-widest focus:border-wr-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-teal-100 disabled:bg-slate-100"
          />
        </label>
        <UiButton type="submit" :loading="busy" block>
          {{
            secret
              ? ar
                ? 'تأكيد التحقق'
                : 'Confirm verification'
              : ar
                ? 'تسجيل الدخول'
                : 'Sign in'
          }}
        </UiButton>
        <UiButton
          v-if="secret"
          variant="secondary"
          :disabled="busy"
          block
          @click="cancelEnrollment"
        >
          {{ ar ? 'إلغاء تسجيل الدخول' : 'Cancel sign-in' }}
        </UiButton>
        <UiButton
          v-else-if="isCustomerLayer"
          variant="secondary"
          :disabled="busy"
          block
          @click="changeMode('register')"
        >
          {{ ar ? 'مستخدم جديد؟ إنشاء حساب عميل' : 'New here? Create customer account' }}
        </UiButton>
        <UiButton
          v-if="!secret"
          variant="ghost"
          :disabled="busy"
          block
          @click="changeMode('requestRecovery')"
        >
          {{ ar ? 'نسيت كلمة المرور؟' : 'Forgot password?' }}
        </UiButton>
      </form>

      <form
        v-else-if="mode === 'register' && isCustomerLayer"
        data-testid="customer-register-form"
        class="space-y-4"
        @submit.prevent="submitRegister"
      >
        <UiInput
          id="customer-register-name"
          v-model="fullName"
          type="text"
          :label="ar ? 'الاسم الكامل' : 'Full name'"
          autocomplete="name"
          required
          :disabled="busy"
        />
        <UiInput
          id="customer-register-username"
          v-model="registrationUsername"
          :label="ar ? 'اسم المستخدم' : 'Username'"
          :hint="
            ar
              ? 'استخدم الحروف الإنجليزية والأرقام والنقطة والشرطة والشرطة السفلية.'
              : 'Use English letters, digits, dots, hyphens and underscores.'
          "
          :minlength="3"
          autocomplete="username"
          dir="ltr"
          required
          :disabled="busy"
        />
        <UiInput
          id="customer-register-email"
          v-model="email"
          type="email"
          :label="ar ? 'البريد الإلكتروني (اختياري)' : 'Email address (optional)'"
          :hint="
            ar
              ? 'إذا أضفت بريدًا فعليك التحقق من ملكيته.'
              : 'If you provide an email, verify its ownership.'
          "
          autocomplete="email"
          dir="ltr"
          :disabled="busy"
        />
        <UiInput
          id="customer-register-phone"
          v-model="phone"
          type="tel"
          :label="ar ? 'رقم الهاتف' : 'Phone number'"
          :hint="
            ar
              ? 'رقم يمني محلي أو دولي مع رمز الدولة'
              : 'Yemeni mobile or international country code'
          "
          required
          autocomplete="tel"
          dir="ltr"
          :disabled="busy"
        />
        <UiInput
          id="customer-register-password"
          v-model="password"
          type="password"
          :label="ar ? 'كلمة المرور (8 أحرف على الأقل)' : 'Password (min 8 characters)'"
          :hint="ar ? 'رقم ورمز خاص على الأقل' : 'At least one number and symbol'"
          autocomplete="new-password"
          :minlength="8"
          required
          :disabled="busy"
        />
        <UiInput
          id="customer-register-confirm"
          v-model="confirmation"
          type="password"
          :label="ar ? 'تأكيد كلمة المرور' : 'Confirm password'"
          autocomplete="new-password"
          :minlength="8"
          required
          :disabled="busy"
        />
        <p v-if="legalLoading" class="text-sm">
          {{ ar ? 'جاري تحميل الشروط…' : 'Loading terms…' }}
        </p>
        <div v-if="legalVersion" class="space-y-2 rounded-lg border p-3">
          <p class="font-semibold">
            {{ ar ? 'الشروط والخصوصية' : 'Terms and privacy' }} — {{ legalVersion.version }}
          </p>
          <div class="max-h-48 overflow-auto whitespace-pre-wrap text-sm">
            {{ ar ? legalVersion.terms_ar : legalVersion.terms_en }}
          </div>
          <div class="max-h-48 overflow-auto whitespace-pre-wrap text-sm">
            {{ ar ? legalVersion.privacy_ar : legalVersion.privacy_en }}
          </div>
          <label class="flex items-center gap-2 text-sm">
            <input v-model="consent" type="checkbox" :disabled="busy" />
            {{ ar ? 'أوافق على الشروط وسياسة الخصوصية' : 'I accept the terms and privacy policy' }}
          </label>
        </div>
        <UiAlert
          v-if="legalError || (legalRequired && !legalVersion && !legalLoading)"
          tone="warning"
          :message="ar ? 'لم تتوفر الشروط المنشورة.' : 'Published terms are unavailable.'"
        />
        <UiButton
          v-if="legalError"
          type="button"
          variant="secondary"
          block
          @click="loadRegistrationTerms"
          >{{ ar ? 'إعادة التحميل' : 'Reload terms' }}</UiButton
        >
        <UiButton
          type="submit"
          :loading="busy"
          :disabled="legalLoading || (legalRequired && (!legalVersion || !consent))"
          block
        >
          {{ ar ? 'إنشاء الحساب والدخول فورًا' : 'Create account & sign in' }}
        </UiButton>
        <UiButton variant="ghost" :disabled="busy" block @click="changeMode('signIn')">
          {{ ar ? 'لديك حساب بالفعل؟ تسجيل الدخول' : 'Already have an account? Sign in' }}
        </UiButton>
      </form>

      <AdministrativeRecoveryForm
        v-else-if="mode === 'reviewRecovery'"
        :locale="locale"
        @close="changeMode('signIn')"
      />

      <form
        v-else-if="mode === 'requestRecovery'"
        data-testid="portal-recovery-request"
        class="space-y-4"
        @submit.prevent="requestRecovery"
      >
        <UiAlert
          tone="info"
          :message="
            ar
              ? 'الاستجابة محايدة ولا تكشف وجود الحساب أو حالته. قبول الطلب لا يعني تسليم رمز الاستعادة.'
              : 'The response does not disclose account existence or status. Request acceptance does not prove recovery token delivery.'
          "
        />
        <UiInput
          id="portal-recovery-email"
          v-model="email"
          type="email"
          :label="ar ? 'البريد الإلكتروني المعتمد' : 'Approved email address'"
          autocomplete="username"
          required
          dir="ltr"
          :disabled="busy"
        />
        <UiButton type="submit" :loading="busy" block>
          {{ ar ? 'إرسال طلب الاستعادة' : 'Submit recovery request' }}
        </UiButton>
        <UiButton variant="secondary" :disabled="busy" block @click="changeMode('resetPassword')">
          {{ ar ? 'لدي رمز استعادة' : 'I have a recovery token' }}
        </UiButton>
        <UiButton variant="secondary" :disabled="busy" block @click="changeMode('reviewRecovery')">
          {{ ar ? 'لا أمتلك بريدًا موثقًا' : 'I do not have a verified email' }}
        </UiButton>
        <UiButton variant="ghost" :disabled="busy" block @click="changeMode('signIn')">
          {{ ar ? 'العودة إلى تسجيل الدخول' : 'Back to sign in' }}
        </UiButton>
      </form>

      <form
        v-else
        data-testid="portal-password-reset"
        class="space-y-4"
        @submit.prevent="resetPassword"
      >
        <UiInput
          id="portal-reset-email"
          v-model="email"
          type="email"
          :label="ar ? 'البريد الإلكتروني المعتمد' : 'Approved email address'"
          autocomplete="username"
          required
          dir="ltr"
          :disabled="busy"
        />
        <UiInput
          id="portal-recovery-token"
          v-model="recoveryToken"
          type="password"
          :label="ar ? 'رمز الاستعادة' : 'Recovery token'"
          dir="ltr"
          autocomplete="off"
          :minlength="32"
          required
          :disabled="busy"
        />
        <UiInput
          id="portal-new-password"
          v-model="newPassword"
          type="password"
          :label="ar ? 'كلمة المرور الجديدة' : 'New password'"
          autocomplete="new-password"
          :minlength="12"
          required
          :disabled="busy"
        />
        <UiInput
          id="portal-confirm-password"
          v-model="confirmation"
          type="password"
          :label="ar ? 'تأكيد كلمة المرور' : 'Confirm password'"
          autocomplete="new-password"
          :minlength="12"
          required
          :disabled="busy"
        />
        <UiButton type="submit" :loading="busy" block>
          {{ ar ? 'تعيين كلمة المرور' : 'Reset password' }}
        </UiButton>
        <UiButton variant="ghost" :disabled="busy" block @click="changeMode('signIn')">
          {{ ar ? 'العودة إلى تسجيل الدخول' : 'Back to sign in' }}
        </UiButton>
      </form>
    </div>
  </section>
</template>

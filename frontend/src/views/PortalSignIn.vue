<script setup lang="ts">
import { ArrowRight, KeyRound, LogIn, UserPlus } from 'lucide-vue-next';
import { computed, onUnmounted, ref } from 'vue';
import {
  confirmPortalMfa,
  enrollPortalMfa,
  loginWithCredentials,
  logoutPortal,
  requestPasswordRecovery,
  resetPasswordWithToken,
} from '../api/client';
import BaseCard from '../components/BaseCard.vue';
import { UiAlert, UiButton } from '../components/ui';
import type { Locale } from '../i18n/messages';
import { useSessionStore } from '../stores/sessionStore';

const props = withDefaults(
  defineProps<{
    layer?: 'ADMINISTRATION' | 'PARTNER_READ_ONLY' | 'ANY';
    locale: Locale;
    title?: string;
    showBackHome?: boolean;
  }>(),
  {
    layer: 'ANY',
    title: '',
    showBackHome: false,
  },
);

const emit = defineEmits<{
  (e: 'authenticated', roles: string[]): void;
  (e: 'open-register-partner'): void;
  (e: 'back-home'): void;
}>();

const session = useSessionStore();
const ar = computed(() => props.locale === 'ar');
const loginIdentifier = ref('');
const password = ref('');
const code = ref('');
const secret = ref('');
const pendingToken = ref('');
const busy = ref(false);
const error = ref('');
const infoMessage = ref('');
const recoveryMode = ref<'NONE' | 'REQUEST' | 'RESET'>('NONE');
const recoveryEmail = ref('');
const recoveryToken = ref('');
const newPassword = ref('');
let disposed = false;

const resolvedTitle = computed(() => {
  if (recoveryMode.value !== 'NONE') {
    return ar.value ? 'استعادة كلمة المرور' : 'Password Recovery';
  }
  if (props.title) return props.title;
  return ar.value ? 'تسجيل الدخول' : 'Sign In';
});

const resolvedSubtitle = computed(() =>
  recoveryMode.value !== 'NONE'
    ? ar.value
      ? 'أدخل بريدك الإلكتروني المسجل لاستلام رمز الاستعادة ثم تعيين كلمة مرور جديدة (12 حرفاً على الأقل).'
      : 'Enter your registered email to request a recovery token, then set a new password (min 12 characters).'
    : ar.value
      ? 'الدخول متاح لحسابات الإدارة وحسابات ملاك الشبكات بعد التحقق من البريد وتأكيد الإدارة.'
      : 'Sign in is enabled for administrative accounts and administrator-approved network owners.',
);

async function discardPending() {
  const token = pendingToken.value;
  pendingToken.value = '';
  secret.value = '';
  if (token) await logoutPortal(token).catch(() => undefined);
}

onUnmounted(() => {
  disposed = true;
  password.value = '';
  newPassword.value = '';
  void discardPending();
});

function openRecovery() {
  error.value = '';
  infoMessage.value = '';
  recoveryEmail.value = loginIdentifier.value.includes('@') ? loginIdentifier.value.trim() : '';
  recoveryToken.value = '';
  newPassword.value = '';
  recoveryMode.value = 'REQUEST';
}

function closeRecovery() {
  error.value = '';
  recoveryToken.value = '';
  newPassword.value = '';
  recoveryMode.value = 'NONE';
}

async function submitRecoveryRequest() {
  if (busy.value || !recoveryEmail.value.trim()) return;
  busy.value = true;
  error.value = '';
  infoMessage.value = '';
  try {
    const res = await requestPasswordRecovery(recoveryEmail.value);
    infoMessage.value = ar.value
      ? `إذا كان البريد مسجلاً ومفعلاً، تم إنشاء رمز استعادة صالح لمدة ${res.ttl_minutes} دقيقة. أدخل الرمز أدناه لإكمال التعيين.`
      : `If the email is registered and active, a recovery token valid for ${res.ttl_minutes} minutes has been issued. Enter it below to reset your password.`;
    recoveryMode.value = 'RESET';
  } catch {
    error.value = ar.value
      ? 'تعذر إرسال طلب الاستعادة حالياً. يرجى المحاولة لاحقاً.'
      : 'Could not submit recovery request right now. Please try again later.';
  } finally {
    busy.value = false;
  }
}

async function submitPasswordReset() {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  infoMessage.value = '';
  try {
    await resetPasswordWithToken({
      email: recoveryEmail.value,
      token: recoveryToken.value,
      new_password: newPassword.value,
    });
    infoMessage.value = ar.value
      ? 'تم تحديث كلمة المرور بنجاح وإلغاء الجلسات السابقة. يمكنك تسجيل الدخول الآن.'
      : 'Password updated successfully and prior sessions revoked. You can sign in now.';
    loginIdentifier.value = recoveryEmail.value.trim();
    password.value = '';
    closeRecovery();
  } catch (err) {
    const raw = err instanceof Error ? err.message : '';
    error.value = raw.includes('INVALID_RECOVERY_TOKEN')
      ? ar.value
        ? 'رمز الاستعادة غير صحيح أو منتهي الصلاحية.'
        : 'Recovery token is invalid or expired.'
      : ar.value
        ? 'تعذر تحديث كلمة المرور. تأكد من الرمز وأن كلمة المرور 12 حرفاً على الأقل.'
        : 'Could not reset password. Verify the token and ensure password is at least 12 characters.';
  } finally {
    busy.value = false;
  }
}

function localizeError(raw: string): string {
  if (raw.includes('ACCOUNT_PENDING_ADMIN_APPROVAL')) {
    return ar.value
      ? 'حسابك ما زال في انتظار تأكيد الإدارة على انضمام الشبكة.'
      : 'Your account is still awaiting administrator approval.';
  }
  if (raw.includes('EMAIL_VERIFICATION_REQUIRED')) {
    return ar.value
      ? 'يرجى إكمال التحقق من البريد الإلكتروني أولاً.'
      : 'Please complete email verification first.';
  }
  if (raw.includes('REGISTRATION_REJECTED') || raw.includes('ACCOUNT_REJECTED')) {
    return ar.value
      ? 'تم رفض طلب تسجيل الشبكة من قبل الإدارة.'
      : 'Your network registration request was declined by administration.';
  }
  if (raw.includes('PORTAL_ACCESS_DISABLED')) {
    return ar.value
      ? 'وصول هذا الحساب معطّل في هذا الإصدار.'
      : 'Account access is disabled in this release.';
  }
  if (raw.includes('MFA_REQUIRED')) {
    return ar.value
      ? 'يرجى إدخال رمز التحقق الثنائي (TOTP) المكون من 6 أرقام.'
      : 'A 6-digit TOTP verification code is required.';
  }
  if (raw.includes('INVALID_MFA_CODE')) {
    return ar.value ? 'رمز التحقق الثنائي غير صحيح.' : 'Invalid TOTP verification code.';
  }
  if (raw.includes('INVALID_CREDENTIALS') || raw.includes('HTTP_401')) {
    return ar.value
      ? 'بيانات الدخول غير صحيحة. تأكد من اسم المستخدم أو البريد الإلكتروني وكلمة المرور.'
      : 'Invalid credentials. Check your username/email and password.';
  }
  return ar.value
    ? 'تعذر تسجيل الدخول. تحقق من البيانات ورمز التحقق إن كان مطلوبًا.'
    : 'Sign-in failed. Check credentials and the verification code if required.';
}

async function submit() {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  infoMessage.value = '';
  try {
    if (pendingToken.value && secret.value) {
      await confirmPortalMfa(pendingToken.value, code.value);
      await discardPending();
    }
    const result = await loginWithCredentials(
      loginIdentifier.value.trim(),
      password.value,
      code.value.trim() || undefined,
    );
    const portalLayer = result.user.portal_layer ?? null;
    const layerMismatch =
      props.layer === 'ANY'
        ? portalLayer !== null &&
          portalLayer !== 'ADMINISTRATION' &&
          portalLayer !== 'PARTNER_READ_ONLY'
        : portalLayer !== props.layer;

    if (disposed || layerMismatch) {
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
      secret.value = await enrollPortalMfa(result.token);
      code.value = '';
      return;
    }
    const roles = result.user.roles;
    session.setAuthenticatedSession(
      result.token,
      props.layer === 'PARTNER_READ_ONLY' &&
        !roles.some((r) => r === 'partner_owner' || r === 'partner_operator')
        ? ['partner_owner']
        : roles,
      result.user.partner_ids?.[0]?.toString() ?? null,
    );
    password.value = '';
    code.value = '';
    emit('authenticated', roles);
  } catch (err) {
    const raw = err instanceof Error ? err.message : 'LOGIN_FAILED';
    error.value = localizeError(raw);
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <div data-testid="login-view" class="mx-auto max-w-md space-y-4">
    <UiButton v-if="showBackHome" variant="secondary" size="sm" @click="emit('back-home')">
      <ArrowRight class="h-4 w-4" aria-hidden="true" />
      <span>{{ ar ? 'العودة للصفحة الرئيسية' : 'Back to Home' }}</span>
    </UiButton>

    <BaseCard :title="resolvedTitle" :subtitle="resolvedSubtitle">
      <UiAlert v-if="error" tone="danger" role="alert" class="mb-4" :message="error" />
      <UiAlert v-if="infoMessage" tone="success" class="mb-4" :message="infoMessage" />

      <form
        v-if="recoveryMode === 'NONE'"
        data-testid="portal-sign-in"
        class="mx-auto max-w-md space-y-4"
        @submit.prevent="submit"
      >
        <label class="block space-y-1 text-sm">
          <span>{{ ar ? 'اسم المستخدم أو البريد الإلكتروني' : 'Username or Email' }}</span>
          <input
            id="login-identifier"
            v-model="loginIdentifier"
            type="text"
            autocomplete="username"
            required
            dir="ltr"
            :disabled="!!secret"
            class="w-full rounded-lg border border-slate-300 p-2"
          />
        </label>
        <label class="block space-y-1 text-sm">
          <span class="flex items-center justify-between gap-2">
            <span>{{ ar ? 'كلمة المرور' : 'Password' }}</span>
            <button
              type="button"
              data-testid="forgot-password-btn"
              class="text-xs font-medium text-wr-primary underline"
              @click="openRecovery"
            >
              {{ ar ? 'نسيت كلمة المرور؟' : 'Forgot password?' }}
            </button>
          </span>
          <input
            id="login-password"
            v-model="password"
            type="password"
            autocomplete="current-password"
            required
            :disabled="!!secret"
            class="w-full rounded-lg border border-slate-300 p-2"
          />
        </label>
        <p v-if="secret" class="rounded-lg bg-slate-100 p-3 text-sm">
          {{
            ar
              ? 'أضف مفتاح التحقق إلى تطبيق المصادقة ثم أدخل الرمز.'
              : 'Add this key to your authenticator app, then enter its code.'
          }}
          <span class="block break-all font-mono" dir="ltr">{{ secret }}</span>
        </p>
        <label class="block space-y-1 text-sm">
          <span>{{
            ar ? 'رمز التحقق الثنائي MFA (إن كان مطلوبًا)' : 'TOTP MFA Code (if required)'
          }}</span>
          <input
            id="login-totp"
            v-model="code"
            dir="ltr"
            inputmode="numeric"
            autocomplete="one-time-code"
            maxlength="6"
            pattern="[0-9]{6}"
            :required="!!secret"
            class="w-full rounded-lg border border-slate-300 p-2"
          />
        </label>
        <button
          data-testid="login-submit-btn"
          type="submit"
          :disabled="busy"
          class="inline-flex w-full items-center justify-center gap-2 rounded-lg bg-wr-primary p-2.5 font-semibold text-white disabled:opacity-60"
        >
          <LogIn class="h-4 w-4" aria-hidden="true" />
          <span>{{ ar ? 'دخول' : 'Sign in' }}</span>
        </button>
      </form>

      <form
        v-else-if="recoveryMode === 'REQUEST'"
        data-testid="password-recovery-request-form"
        class="mx-auto max-w-md space-y-4"
        @submit.prevent="submitRecoveryRequest"
      >
        <label class="block space-y-1 text-sm">
          <span>{{ ar ? 'البريد الإلكتروني المسجل' : 'Registered Email Address' }}</span>
          <input
            v-model="recoveryEmail"
            type="email"
            required
            dir="ltr"
            class="w-full rounded-lg border border-slate-300 p-2"
          />
        </label>
        <div class="flex flex-wrap gap-2">
          <UiButton type="submit" :loading="busy" class="flex-1">
            <KeyRound class="h-4 w-4" aria-hidden="true" />
            <span>{{ ar ? 'طلب رمز الاستعادة' : 'Request Recovery Token' }}</span>
          </UiButton>
          <UiButton type="button" variant="secondary" @click="closeRecovery">
            {{ ar ? 'إلغاء' : 'Cancel' }}
          </UiButton>
        </div>
      </form>

      <form
        v-else
        data-testid="password-recovery-reset-form"
        class="mx-auto max-w-md space-y-4"
        @submit.prevent="submitPasswordReset"
      >
        <label class="block space-y-1 text-sm">
          <span>{{ ar ? 'البريد الإلكتروني' : 'Email Address' }}</span>
          <input
            v-model="recoveryEmail"
            type="email"
            required
            dir="ltr"
            class="w-full rounded-lg border border-slate-300 p-2"
          />
        </label>
        <label class="block space-y-1 text-sm">
          <span>{{ ar ? 'رمز الاستعادة' : 'Recovery Token' }}</span>
          <input
            v-model="recoveryToken"
            type="text"
            required
            minlength="32"
            dir="ltr"
            class="w-full rounded-lg border border-slate-300 p-2 font-mono text-xs"
          />
        </label>
        <label class="block space-y-1 text-sm">
          <span>{{
            ar ? 'كلمة المرور الجديدة (12 حرفاً على الأقل)' : 'New Password (min 12 chars)'
          }}</span>
          <input
            v-model="newPassword"
            type="password"
            required
            minlength="12"
            maxlength="128"
            autocomplete="new-password"
            class="w-full rounded-lg border border-slate-300 p-2"
          />
        </label>
        <div class="flex flex-wrap gap-2">
          <UiButton type="submit" :loading="busy" class="flex-1">
            {{ ar ? 'حفظ كلمة المرور الجديدة' : 'Save New Password' }}
          </UiButton>
          <UiButton type="button" variant="secondary" @click="closeRecovery">
            {{ ar ? 'العودة للدخول' : 'Back to Sign In' }}
          </UiButton>
        </div>
      </form>

      <div class="mt-4 border-t border-slate-200 pt-4 text-center">
        <button
          type="button"
          class="inline-flex items-center gap-1.5 text-xs font-semibold text-wr-primary underline"
          @click="emit('open-register-partner')"
        >
          <UserPlus class="h-3.5 w-3.5" aria-hidden="true" />
          <span>{{
            ar ? 'مالك شبكة جديد؟ إنشاء حساب جديد' : 'New network owner? Create an account'
          }}</span>
        </button>
      </div>
    </BaseCard>
  </div>
</template>

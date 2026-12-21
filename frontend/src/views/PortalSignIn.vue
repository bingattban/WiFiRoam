<script setup lang="ts">
import { computed, onUnmounted, ref } from 'vue';
import {
  confirmPortalMfa,
  enrollPortalMfa,
  loginWithCredentials,
  logoutPortal,
} from '../api/client';
import BaseCard from '../components/BaseCard.vue';
import type { Locale } from '../i18n/messages';
import { useSessionStore } from '../stores/sessionStore';

const props = defineProps<{
  layer: 'ADMINISTRATION' | 'PARTNER_READ_ONLY';
  locale: Locale;
  title: string;
}>();
const session = useSessionStore();
const ar = computed(() => props.locale === 'ar');
const email = ref('');
const password = ref('');
const code = ref('');
const secret = ref('');
const pendingToken = ref('');
const busy = ref(false);
const error = ref('');
let disposed = false;

async function discardPending() {
  const token = pendingToken.value;
  pendingToken.value = '';
  secret.value = '';
  if (token) await logoutPortal(token).catch(() => undefined);
}

onUnmounted(() => {
  disposed = true;
  password.value = '';
  void discardPending();
});

async function submit() {
  if (busy.value) return;
  busy.value = true;
  error.value = '';
  try {
    if (pendingToken.value && secret.value) {
      await confirmPortalMfa(pendingToken.value, code.value);
      await discardPending();
    }
    const result = await loginWithCredentials(
      email.value.trim(),
      password.value,
      code.value || undefined,
    );
    if (disposed || result.user.portal_layer !== props.layer) {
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
  } catch {
    error.value = ar.value
      ? 'تعذر تسجيل الدخول. تحقق من البيانات ورمز التحقق إن كان مطلوبًا.'
      : 'Sign-in failed. Check credentials and the verification code if required.';
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <BaseCard :title="title" :subtitle="ar ? 'تسجيل الدخول' : 'Sign in'">
    <form data-testid="portal-sign-in" class="mx-auto max-w-md space-y-4" @submit.prevent="submit">
      <label class="block space-y-1 text-sm">
        <span>{{ ar ? 'البريد الإلكتروني' : 'Email' }}</span>
        <input
          v-model="email"
          type="email"
          autocomplete="username"
          required
          dir="ltr"
          :disabled="!!secret"
          class="w-full rounded-lg border border-slate-300 p-2"
        />
      </label>
      <label class="block space-y-1 text-sm">
        <span>{{ ar ? 'كلمة المرور' : 'Password' }}</span>
        <input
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
        <span>{{ ar ? 'رمز التحقق (إن كان مطلوبًا)' : 'Verification code (if required)' }}</span>
        <input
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
      <p v-if="error" role="alert" class="text-sm text-red-700">{{ error }}</p>
      <button
        type="submit"
        :disabled="busy"
        class="w-full rounded-lg bg-wr-primary p-2 font-semibold text-white disabled:opacity-60"
      >
        {{ ar ? 'دخول' : 'Sign in' }}
      </button>
    </form>
  </BaseCard>
</template>

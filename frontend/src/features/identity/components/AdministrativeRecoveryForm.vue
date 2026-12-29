<script setup lang="ts">
import { computed, ref } from 'vue';
import { createRecoveryReview, resetReviewedAccount } from '../../../api/administrativeRecovery';
import { meetsAccountPasswordPolicy } from '../../../utils/accountPassword';
import { UiAlert, UiButton, UiInput } from '../../../components/ui';
import type { Locale } from '../../../i18n/messages';

const props = defineProps<{ locale: Locale }>();
const emit = defineEmits<{ close: [] }>();
const ar = computed(() => props.locale === 'ar');
const identifier = ref('');
const reference = ref('');
const token = ref('');
const password = ref('');
const confirmation = ref('');
const mode = ref<'request' | 'reset'>('request');
const busy = ref(false);
const message = ref('');
const error = ref('');
const issued = ref(false);
const submitLabel = computed(() =>
  mode.value === 'request'
    ? ar.value
      ? 'طلب مراجعة'
      : 'Request review'
    : ar.value
      ? 'استعادة الحساب'
      : 'Reset account',
);

async function submit() {
  if (busy.value) return;
  error.value = '';
  message.value = '';
  busy.value = true;
  try {
    if (mode.value === 'request') {
      const result = await createRecoveryReview(identifier.value.trim());
      reference.value = result.reference;
      token.value = result.secret;
      issued.value = true;
      message.value = ar.value
        ? 'احفظ المرجع والرمز الآن. قدم المرجع فقط للإدارة مع إثبات الملكية خلال 24 ساعة. بعد الموافقة لديك 30 دقيقة للاسترداد. قبول الطلب لا يثبت وجود الحساب أو الموافقة.'
        : 'Save the reference and secret now. Give only the reference to administration with proof of ownership within 24 hours. Reset within 30 minutes after approval. Acceptance does not confirm account existence or approval.';
    } else {
      if (
        !meetsAccountPasswordPolicy(password.value, 12) ||
        password.value !== confirmation.value
      ) {
        throw new Error('PASSWORD_POLICY');
      }
      const response = await resetReviewedAccount(
        reference.value.trim(),
        token.value.trim(),
        password.value,
      );
      if (!response.password_reset || !response.sessions_revoked) throw new Error('RESET_FAILED');
      token.value = '';
      password.value = '';
      confirmation.value = '';
      issued.value = false;
      message.value = ar.value
        ? 'تم تغيير كلمة المرور وإلغاء الجلسات السابقة.'
        : 'Password changed and previous sessions revoked.';
    }
  } catch {
    error.value = ar.value
      ? 'تعذر إكمال العملية. تحقق من البيانات وصلاحية الطلب.'
      : 'Unable to complete the operation. Check the details and review validity.';
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <form class="space-y-4" @submit.prevent="submit">
    <UiAlert
      tone="info"
      :message="
        ar
          ? 'استرداد الحساب بلا بريد موثق عبر مراجعة الإدارة.'
          : 'Recover an account without a verified email through administrative review.'
      "
    />
    <UiInput
      v-if="mode === 'request'"
      id="review-recovery-identifier"
      v-model="identifier"
      :label="ar ? 'اسم المستخدم أو البريد القديم' : 'Username or legacy email'"
      dir="ltr"
      required
      :disabled="busy || issued"
    />
    <div v-if="issued && mode === 'request'" class="space-y-2">
      <p>
        {{ ar ? 'مرجع الطلب (شاركه مع الإدارة)' : 'Review reference (share with administration)' }}
      </p>
      <p id="review-recovery-issued-reference" class="select-all break-all font-mono" dir="ltr">
        {{ reference }}
      </p>
      <p>{{ ar ? 'الرمز السري (لا تشاركه)' : 'Private secret (do not share)' }}</p>
      <p id="review-recovery-issued-secret" class="select-all break-all font-mono" dir="ltr">
        {{ token }}
      </p>
    </div>
    <template v-if="mode === 'reset'">
      <UiInput
        id="review-recovery-reference"
        v-model="reference"
        :label="ar ? 'مرجع الطلب' : 'Review reference'"
        dir="ltr"
        required
        :disabled="busy"
      />
      <UiInput
        id="review-recovery-secret"
        v-model="token"
        type="password"
        :label="ar ? 'الرمز السري (لا تشاركه)' : 'Private secret (do not share)'"
        autocomplete="off"
        dir="ltr"
        required
        :disabled="busy"
      />
    </template>
    <template v-if="mode === 'reset'">
      <UiInput
        id="review-recovery-password"
        v-model="password"
        type="password"
        :label="ar ? 'كلمة المرور الجديدة' : 'New password'"
        autocomplete="new-password"
        :minlength="12"
        required
        :disabled="busy"
      />
      <UiInput
        id="review-recovery-confirm"
        v-model="confirmation"
        type="password"
        :label="ar ? 'تأكيد كلمة المرور' : 'Confirm password'"
        autocomplete="new-password"
        :minlength="12"
        required
        :disabled="busy"
      />
    </template>
    <UiAlert v-if="message" tone="info" :message="message" />
    <UiAlert v-if="error" tone="danger" :message="error" />
    <UiButton v-if="!issued || mode === 'reset'" type="submit" block :loading="busy">
      {{ submitLabel }}
    </UiButton>
    <UiButton
      v-if="mode === 'request'"
      variant="secondary"
      block
      :disabled="busy"
      @click="mode = 'reset'"
    >
      {{ ar ? 'لدي مرجع ورمز سري' : 'I have a reference and secret' }}
    </UiButton>
    <UiButton variant="ghost" block :disabled="busy" @click="emit('close')">
      {{ ar ? 'العودة إلى تسجيل الدخول' : 'Back to sign in' }}
    </UiButton>
  </form>
</template>

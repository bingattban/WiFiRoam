<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  acceptAccountTerms,
  fetchIdentityReadiness,
  type IdentityReadiness,
} from '../../../api/client';
import {
  requestCustomerEmailVerification,
  confirmCustomerEmailVerification,
} from '../../../api/customerPortal';
import { legalPublic, type LegalVersion } from '../../../api/onboarding';
import { UiAlert, UiButton, UiInput } from '../../../components/ui';
import type { Locale } from '../../../i18n/messages';

const props = defineProps<{ authToken: string; locale: Locale; readiness: IdentityReadiness }>();
const emit = defineEmits<{ update: [value: IdentityReadiness] }>();
const ar = computed(() => props.locale === 'ar');
const busy = ref(false);
const code = ref('');
const legal = ref<LegalVersion | null>(null);
const consent = ref(false);
const notice = ref('');
const error = ref('');
const legalLoading = ref(false);

async function loadTerms() {
  legalLoading.value = true;
  consent.value = false;
  legal.value = null;
  try {
    legal.value = (await legalPublic()).version;
  } catch {
    error.value = ar.value ? 'تعذر تحميل الشروط.' : 'Unable to load terms.';
  } finally {
    legalLoading.value = false;
  }
}
watch(
  () => props.readiness.terms_version_id,
  () => {
    if (props.readiness.terms_required) void loadTerms();
  },
  { immediate: true },
);

async function act(action: 'send' | 'verify' | 'accept' | 'refresh') {
  if (busy.value) return;
  busy.value = true;
  notice.value = '';
  error.value = '';
  try {
    if (action === 'send') {
      const result = await requestCustomerEmailVerification(props.authToken);
      if (!result.sent) throw new Error('EMAIL_NOT_SENT');
      notice.value = ar.value ? 'أُرسل الرمز إلى بريد الحساب.' : 'Code sent to the account email.';
    }
    if (action === 'verify') {
      const result = await confirmCustomerEmailVerification(props.authToken, code.value.trim());
      if (!result.verified) throw new Error('EMAIL_NOT_VERIFIED');
      code.value = '';
    }
    if (action === 'accept' && legal.value && consent.value) {
      await acceptAccountTerms(props.authToken, legal.value.id);
    }
    const state = await fetchIdentityReadiness(props.authToken);
    emit('update', state);
  } catch {
    error.value = ar.value
      ? 'تعذر إكمال الطلب. تحقق من البيانات أو أعد المحاولة.'
      : 'Unable to complete the request. Check the details or retry.';
  } finally {
    busy.value = false;
  }
}
</script>

<template>
  <section class="mx-auto max-w-xl space-y-4 rounded-lg border bg-white p-5">
    <h2 class="text-xl font-semibold">
      {{ ar ? 'استكمال متطلبات الحساب' : 'Complete account requirements' }}
    </h2>
    <UiAlert
      tone="info"
      :message="
        ar
          ? 'يحدد الخادم المتطلبات قبل السماح بالوصول إلى الخدمات.'
          : 'The server determines the requirements before enabling service access.'
      "
    />
    <div v-if="readiness.email_required" class="space-y-3">
      <h3 class="font-semibold">{{ ar ? 'التحقق من البريد' : 'Verify your email' }}</h3>
      <UiButton type="button" :disabled="busy" @click="act('send')">{{
        ar ? 'إرسال رمز التحقق' : 'Send verification code'
      }}</UiButton>
      <form class="space-y-2" @submit.prevent="act('verify')">
        <UiInput
          id="identity-email-code"
          v-model="code"
          :label="ar ? 'رمز التحقق' : 'Verification code'"
          dir="ltr"
          autocomplete="one-time-code"
          required
          :disabled="busy"
        />
        <UiButton type="submit" :loading="busy">{{ ar ? 'تحقق' : 'Verify' }}</UiButton>
      </form>
    </div>
    <div v-if="readiness.terms_required" class="space-y-3">
      <h3 class="font-semibold">{{ ar ? 'الشروط والخصوصية' : 'Terms and privacy' }}</h3>
      <p v-if="legalLoading">{{ ar ? 'جاري التحميل...' : 'Loading...' }}</p>
      <template v-else-if="legal">
        <p>{{ legal.version }}</p>
        <div class="max-h-48 overflow-auto whitespace-pre-wrap text-sm">
          {{ ar ? legal.terms_ar : legal.terms_en }}
        </div>
        <div class="max-h-48 overflow-auto whitespace-pre-wrap text-sm">
          {{ ar ? legal.privacy_ar : legal.privacy_en }}
        </div>
        <label class="flex items-center gap-2">
          <input v-model="consent" type="checkbox" :disabled="busy" />
          {{ ar ? 'أوافق على هذا الإصدار' : 'I accept this version' }}
        </label>
        <UiButton :disabled="!consent || busy" @click="act('accept')">{{
          ar ? 'تسجيل الموافقة' : 'Record acceptance'
        }}</UiButton>
      </template>
      <p v-else>
        {{
          ar
            ? 'الشروط المنشورة غير متاحة. تواصل مع الإدارة.'
            : 'Published terms are unavailable. Contact administration.'
        }}
      </p>
      <UiButton variant="secondary" :disabled="busy || legalLoading" @click="loadTerms">{{
        ar ? 'إعادة تحميل الشروط' : 'Reload terms'
      }}</UiButton>
    </div>
    <UiAlert v-if="notice" tone="success" :message="notice" />
    <UiAlert v-if="error" tone="danger" :message="error" />
    <UiButton variant="secondary" :disabled="busy" @click="act('refresh')">{{
      ar ? 'تحديث حالة الحساب' : 'Refresh account status'
    }}</UiButton>
  </section>
</template>

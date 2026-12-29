<script setup lang="ts">
import { computed, ref } from 'vue';
import { decideRecoveryReview, getRecoveryReview } from '../../../../api/administrativeRecovery';
import type { Locale } from '../../../../i18n/messages';
import { UiAlert, UiButton, UiInput } from '../../../../components/ui';

const props = defineProps<{ authToken: string; locale: Locale }>();
const ar = computed(() => props.locale === 'ar');
const reference = ref('');
const record = ref<Awaited<ReturnType<typeof getRecoveryReview>> | null>(null);
const evidence = ref('');
const password = ref('');
const code = ref('');
const busy = ref(false);
const feedback = ref('');
const error = ref('');

async function load() {
  if (busy.value) return;
  busy.value = true;
  record.value = null;
  feedback.value = '';
  error.value = '';
  try {
    record.value = await getRecoveryReview(props.authToken, reference.value.trim());
  } catch {
    error.value = ar.value ? 'تعذر العثور على طلب صالح.' : 'Unable to find a review.';
  } finally {
    busy.value = false;
  }
}

async function decide(decision: 'APPROVED' | 'REJECTED') {
  if (busy.value || !record.value) return;
  busy.value = true;
  feedback.value = '';
  error.value = '';
  try {
    const result = await decideRecoveryReview(props.authToken, record.value.reference, {
      decision,
      evidence_reference: evidence.value.trim(),
      current_password: password.value,
      totp_code: code.value.trim(),
    });
    record.value.status = result.status;
    feedback.value = ar.value ? 'تم تسجيل القرار.' : 'Review decision recorded.';
  } catch {
    error.value = ar.value
      ? 'تعذر تسجيل القرار. تحقق من صلاحية الطلب وكلمة المرور ورمز MFA.'
      : 'Unable to record the decision. Check review validity, password and MFA code.';
  } finally {
    password.value = '';
    code.value = '';
    busy.value = false;
  }
}
</script>

<template>
  <section class="mt-6 space-y-3">
    <h3 class="text-lg font-semibold">
      {{ ar ? 'استرداد الحسابات بالمراجعة' : 'Account recovery reviews' }}
    </h3>
    <UiAlert
      tone="warning"
      :message="
        ar
          ? 'تحقق من ملكية الحساب خارج النظام قبل الموافقة. سجّل مرجع الدليل فقط ولا تطلب الرمز السري من العميل.'
          : 'Verify account ownership outside the system before approval. Record only the evidence reference; never ask for the claimant’s private secret.'
      "
    />
    <form class="space-y-2" @submit.prevent="load">
      <UiInput
        id="admin-recovery-reference"
        v-model="reference"
        :label="ar ? 'مرجع الطلب' : 'Review reference'"
        dir="ltr"
        required
        :disabled="busy"
      />
      <UiButton type="submit" :loading="busy">{{ ar ? 'عرض الطلب' : 'Find review' }}</UiButton>
    </form>
    <template v-if="record">
      <p class="text-sm">
        {{ record.name }} — {{ record.username || record.user_id }} — {{ record.status }}
      </p>
      <p class="text-sm">
        {{ ar ? 'انتهاء الصلاحية (UTC)' : 'Expires (UTC)' }}: {{ record.expires_at }}
      </p>
      <form
        v-if="record.status === 'PENDING'"
        class="space-y-2"
        @submit.prevent="decide('APPROVED')"
      >
        <UiInput
          id="admin-recovery-evidence"
          v-model="evidence"
          :label="ar ? 'مرجع إثبات الملكية' : 'Ownership evidence reference'"
          dir="ltr"
          required
          :disabled="busy"
        />
        <UiInput
          id="admin-recovery-password"
          v-model="password"
          type="password"
          :label="ar ? 'كلمة مرور المشرف الحالية' : 'Current administrator password'"
          autocomplete="current-password"
          required
          :disabled="busy"
        />
        <UiInput
          id="admin-recovery-mfa"
          v-model="code"
          :label="ar ? 'رمز MFA' : 'MFA code'"
          autocomplete="one-time-code"
          dir="ltr"
          required
          :disabled="busy"
        />
        <div class="flex flex-wrap gap-2">
          <UiButton type="submit" :loading="busy">{{
            ar ? 'تم التحقق — موافقة' : 'Ownership verified — approve'
          }}</UiButton>
          <UiButton
            type="button"
            variant="secondary"
            :disabled="busy || !evidence || !password || !code"
            @click="decide('REJECTED')"
            >{{ ar ? 'رفض' : 'Reject' }}</UiButton
          >
        </div>
      </form>
    </template>
    <UiAlert v-if="feedback" tone="success" :message="feedback" />
    <UiAlert v-if="error" tone="danger" :message="error" />
  </section>
</template>

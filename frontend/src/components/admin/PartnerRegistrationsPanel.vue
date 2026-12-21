<script setup lang="ts">
import { Check, Mail, RefreshCw, X } from 'lucide-vue-next';
import { computed, onMounted, ref } from 'vue';
import {
  approvePartnerRegistration,
  fetchAdminPartnerRegistrations,
  rejectPartnerRegistration,
  resendPartnerRegistrationNotification,
  type AdminPartnerRegistrationItem,
} from '../../api/client';
import BaseCard from '../BaseCard.vue';
import StatusBadge from '../StatusBadge.vue';
import { UiAlert, UiButton } from '../ui';
import type { Locale } from '../../i18n/messages';

const props = defineProps<{
  locale: Locale;
  authToken?: string;
  authorized?: boolean;
}>();

const isAr = computed(() => props.locale === 'ar');
const items = ref<AdminPartnerRegistrationItem[]>([]);
const busy = ref(false);
const errorMsg = ref<string | null>(null);
const statusMsg = ref<string | null>(null);
const statusFilter = ref<string>('');
const rejectionReasons = ref<Record<number, string>>({});
const internalNotes = ref<Record<number, string>>({});

async function loadRegistrations() {
  if (!props.authToken) return;
  busy.value = true;
  errorMsg.value = null;
  try {
    items.value = await fetchAdminPartnerRegistrations(
      props.authToken,
      statusFilter.value || undefined,
    );
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'LOAD_FAILED';
  } finally {
    busy.value = false;
  }
}

async function handleApprove(id: number) {
  if (!props.authToken) return;
  busy.value = true;
  errorMsg.value = null;
  statusMsg.value = null;
  try {
    await approvePartnerRegistration(
      props.authToken,
      id,
      (internalNotes.value[id] || '').trim() || undefined,
    );
    statusMsg.value = isAr.value
      ? 'تم تأكيد انضمام الشبكة وتفعيل حساب مالك الشبكة وإرسال إشعار بريدي له بنجاح.'
      : 'Network approved, partner owner account activated, and email notification queued.';
    await loadRegistrations();
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'APPROVE_FAILED';
  } finally {
    busy.value = false;
  }
}

async function handleReject(id: number) {
  if (!props.authToken) return;
  busy.value = true;
  errorMsg.value = null;
  statusMsg.value = null;
  try {
    const customReason = (rejectionReasons.value[id] || '').trim();
    await rejectPartnerRegistration(
      props.authToken,
      id,
      customReason ||
        (isAr.value ? 'تم الرفض أثناء مراجعة الإدارة' : 'Declined during admin review'),
      (internalNotes.value[id] || '').trim() || undefined,
    );
    statusMsg.value = isAr.value
      ? 'تم رفض الطلب وإشعار مقدم الطلب.'
      : 'Registration request rejected.';
    await loadRegistrations();
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'REJECT_FAILED';
  } finally {
    busy.value = false;
  }
}

async function handleResendNotification(id: number) {
  if (!props.authToken) return;
  busy.value = true;
  errorMsg.value = null;
  statusMsg.value = null;
  try {
    const res = await resendPartnerRegistrationNotification(props.authToken, id);
    statusMsg.value = res.notification_sent
      ? isAr.value
        ? 'تمت إعادة إرسال إشعار البريد الإلكتروني لمالك الشبكة بنجاح.'
        : 'Status notification email re-sent to network owner.'
      : isAr.value
        ? 'تعذر إرسال البريد الإلكتروني حالياً؛ تحقق من إعدادات SMTP.'
        : 'Email delivery failed; check SMTP settings.';
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'RESEND_NOTIFICATION_FAILED';
  } finally {
    busy.value = false;
  }
}

onMounted(() => {
  if (props.authToken) {
    void loadRegistrations();
  }
});
</script>

<template>
  <BaseCard
    v-if="authorized !== false"
    data-testid="admin-partner-registrations-panel"
    :title="isAr ? 'طلبات انضمام ملاك الشبكات' : 'Partner Network Registration Requests'"
    :subtitle="
      isAr
        ? 'مراجعة وتأكيد طلبات ملاك الشبكات بعد التحقق من البريد الإلكتروني لتفعيل دخولهم للنظام.'
        : 'Review and approve email-verified network owner requests to activate system login.'
    "
  >
    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
      <div class="flex flex-wrap gap-1.5">
        <UiButton
          v-for="tab in [
            { value: '', ar: 'الكل', en: 'All' },
            { value: 'PENDING_ADMIN_APPROVAL', ar: 'بانتظار الموافقة', en: 'Pending Approval' },
            { value: 'APPROVED', ar: 'معتمدة', en: 'Approved' },
            { value: 'REJECTED', ar: 'مرفوضة', en: 'Rejected' },
          ]"
          :key="tab.value || 'all'"
          :variant="statusFilter === tab.value ? 'primary' : 'secondary'"
          size="sm"
          :disabled="busy || !authToken"
          @click="
            statusFilter = tab.value;
            loadRegistrations();
          "
        >
          <span>{{ isAr ? tab.ar : tab.en }}</span>
        </UiButton>
      </div>
      <UiButton
        variant="secondary"
        size="sm"
        :disabled="busy || !authToken"
        @click="loadRegistrations"
      >
        <RefreshCw class="h-4 w-4" aria-hidden="true" />
        <span>{{ isAr ? 'تحديث الطلبات' : 'Refresh Requests' }}</span>
      </UiButton>
    </div>

    <UiAlert v-if="errorMsg" tone="danger" class="mb-3" :message="errorMsg" />
    <UiAlert v-if="statusMsg" tone="success" class="mb-3" :message="statusMsg" />

    <div v-if="items.length === 0" class="text-xs text-slate-500">
      {{ isAr ? 'لا توجد طلبات مطابقة حالياً.' : 'No matching registration requests.' }}
    </div>

    <div v-else class="space-y-3">
      <div
        v-for="req in items"
        :key="req.id"
        class="rounded-xl border border-slate-200 bg-slate-50/70 p-4 text-xs"
      >
        <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
          <div>
            <p class="text-sm font-bold text-slate-900">
              {{ req.network_name }} — {{ req.owner_name }}
            </p>
            <p class="text-slate-600">{{ req.coverage_areas }}</p>
          </div>
          <StatusBadge
            :tone="
              req.status === 'APPROVED'
                ? 'success'
                : req.status === 'PENDING_ADMIN_APPROVAL'
                  ? 'warning'
                  : 'neutral'
            "
            :label="req.status"
          />
        </div>
        <div class="mb-3 flex flex-wrap gap-4 text-slate-700">
          <span
            >{{ isAr ? 'المستخدم:' : 'User:' }} <strong dir="ltr">{{ req.username }}</strong></span
          >
          <span
            >{{ isAr ? 'البريد الإلكتروني:' : 'Email:' }}
            <strong dir="ltr">{{ req.email }}</strong></span
          >
          <span
            >{{ isAr ? 'حساب العمقي:' : 'Al-Omqi:' }}
            <strong dir="ltr">{{ req.alomqi_account_number }}</strong></span
          >
        </div>
        <p v-if="req.rejection_reason" class="mb-2 text-rose-700">
          {{ isAr ? 'سبب الرفض:' : 'Rejection reason:' }} {{ req.rejection_reason }}
        </p>
        <p
          v-if="req.internal_review_notes"
          class="mb-2 rounded-lg bg-slate-100 px-2.5 py-1.5 text-slate-700"
        >
          <strong>{{ isAr ? 'ملاحظة إدارية داخلية:' : 'Internal review note:' }}</strong>
          {{ req.internal_review_notes }}
        </p>
        <div v-if="req.status === 'PENDING_ADMIN_APPROVAL'" class="space-y-2">
          <input
            v-model="rejectionReasons[req.id]"
            type="text"
            class="w-full rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs text-slate-900 focus:border-wr-primary focus:outline-none"
            :placeholder="
              isAr ? 'سبب الرفض (اختياري عند الضغط على رفض)...' : 'Rejection reason (optional)...'
            "
          />
          <div class="flex flex-wrap gap-2">
            <UiButton variant="primary" size="sm" :disabled="busy" @click="handleApprove(req.id)">
              <Check class="h-4 w-4" aria-hidden="true" />
              <span>{{ isAr ? 'تأكيد انضمام الشبكة' : 'Approve Network' }}</span>
            </UiButton>
            <UiButton variant="secondary" size="sm" :disabled="busy" @click="handleReject(req.id)">
              <X class="h-4 w-4" aria-hidden="true" />
              <span>{{ isAr ? 'رفض' : 'Reject' }}</span>
            </UiButton>
          </div>
        </div>
        <div v-else-if="req.status === 'APPROVED' || req.status === 'REJECTED'" class="mt-2">
          <UiButton
            variant="secondary"
            size="sm"
            :disabled="busy"
            @click="handleResendNotification(req.id)"
          >
            <Mail class="h-4 w-4" aria-hidden="true" />
            <span>{{ isAr ? 'إعادة إرسال إشعار البريد' : 'Resend Status Email' }}</span>
          </UiButton>
        </div>
      </div>
    </div>
  </BaseCard>
</template>

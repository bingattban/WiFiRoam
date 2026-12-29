<script setup lang="ts">
import { LockKeyhole, RefreshCw, Ticket } from 'lucide-vue-next';
import { computed, ref, watch } from 'vue';
import {
  bindCustomerVoucher,
  checkGuestVoucherStatus,
  fetchCustomerBoundVouchers,
  type BoundCustomerVoucherItem,
  type GuestVoucherStatus,
} from '../../api/client';
import BaseCard from '../../components/BaseCard.vue';
import BrandedVoucherCard from '../../components/branding/BrandedVoucherCard.vue';
import { useThemeMode } from '../../composables/useThemeMode';
import { BRANDING_ASSETS } from '../../config/brandingAssets';
import MetricTile from '../../components/MetricTile.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import {
  UiAlert,
  UiButton,
  UiForm,
  UiInput,
  UiStatePanel,
  UiTable,
  type TableColumn,
} from '../../components/ui';
import type { Locale, Messages } from '../../i18n/messages';
import { formatDateTime, formatDecimalGb, formatDuration } from '../../utils/formatters';

const props = defineProps<{
  locale: Locale;
  messages: Messages['guest'];
  customerToken?: string;
}>();

const { isNightMode, themeBackgroundUrl } = useThemeMode();
const voucherCode = ref('');
const voucherPassword = ref('');
const loading = ref(false);
const validationError = ref<string | null>(null);
const requestError = ref<string | null>(null);
const result = ref<GuestVoucherStatus | null>(null);

watch([voucherCode, voucherPassword], () => {
  result.value = null;
  requestError.value = null;
  validationError.value = null;
});

function clearLookup() {
  if (loading.value) return;
  voucherCode.value = '';
  voucherPassword.value = '';
  result.value = null;
  requestError.value = null;
  validationError.value = null;
}

function hasBalance(value: unknown): value is number {
  return typeof value === 'number' && Number.isFinite(value) && value >= 0;
}

// Strictly optional voluntary customer voucher association state
const bindCode = ref('');
const bindPassword = ref('');
const bindBusy = ref(false);
const bindFeedback = ref<string | null>(null);
const bindError = ref<string | null>(null);
const boundVouchers = ref<BoundCustomerVoucherItem[]>([]);

const boundColumns = computed<TableColumn[]>(() => [
  { key: 'uuid', label: 'UUID', numeric: true },
  { key: 'credential_mode', label: props.messages.credentialMode, hideOnMobile: true },
  { key: 'status', label: props.messages.status, align: 'end' },
]);

async function submitLookup() {
  if (loading.value) return;
  validationError.value = null;
  requestError.value = null;

  const trimmedCode = voucherCode.value.trim();
  if (
    trimmedCode.length < 4 ||
    trimmedCode.length > 64 ||
    voucherPassword.value.trim().length > 64
  ) {
    validationError.value =
      props.locale === 'ar'
        ? 'يجب أن يتكون رمز الكرت من 4 إلى 64 حرفًا، وألا تتجاوز كلمة المرور 64 حرفًا.'
        : 'Enter a voucher code of 4–64 characters and a password of no more than 64 characters.';
    return;
  }

  loading.value = true;
  result.value = null;

  try {
    // Only display success state after an actual confirmed backend response.
    result.value = await checkGuestVoucherStatus(
      trimmedCode,
      voucherPassword.value.trim() || undefined,
    );
  } catch {
    // Preserve voucherCode and voucherPassword so the user can retry without retyping.
    requestError.value = props.messages.errorGeneric;
  } finally {
    loading.value = false;
  }
}

async function submitVoluntaryBind() {
  if (!props.customerToken) {
    return;
  }
  const trimmed = bindCode.value.trim();
  if (!trimmed) {
    return;
  }
  bindBusy.value = true;
  bindFeedback.value = null;
  bindError.value = null;
  try {
    await bindCustomerVoucher(props.customerToken, trimmed, bindPassword.value.trim() || undefined);
    boundVouchers.value = await fetchCustomerBoundVouchers(props.customerToken);
    bindCode.value = '';
    bindPassword.value = '';
    bindFeedback.value = props.messages.bindSuccess;
  } catch {
    bindError.value = props.messages.bindError;
  } finally {
    bindBusy.value = false;
  }
}
</script>

<template>
  <div :lang="locale" :dir="locale === 'ar' ? 'rtl' : 'ltr'" class="mx-auto max-w-4xl space-y-6">
    <!-- Stitch UI-003: compact, account-free lookup form. -->
    <section
      class="mx-auto max-w-[500px] overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"
    >
      <header class="relative overflow-hidden p-5 sm:p-6" data-testid="guest-brand-header">
        <img
          :src="themeBackgroundUrl"
          :alt="locale === 'ar' ? 'خلفية تجوال واي فاي' : 'Wi-Fi Roam backdrop'"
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
              <Ticket class="h-6 w-6" aria-hidden="true" />
            </div>
            <div
              class="wr-logo-frame flex h-12 w-12 items-center justify-center overflow-hidden rounded-xl border border-teal-200 p-1 shadow-xs"
            >
              <img
                :src="BRANDING_ASSETS.logo"
                :alt="locale === 'ar' ? 'شعار تجوال واي فاي' : 'Wi-Fi Roam Logo'"
                class="h-full w-full object-contain"
              />
            </div>
          </div>
          <h1 class="text-2xl font-semibold" :class="isNightMode ? 'text-white' : 'text-slate-900'">
            {{ messages.title }}
          </h1>
          <p
            class="text-sm leading-relaxed"
            :class="isNightMode ? 'text-slate-100' : 'text-slate-700'"
          >
            {{ messages.subtitle }}
          </p>
        </div>
      </header>
      <div class="space-y-4 p-5 sm:p-6">
        <UiAlert tone="success" :message="messages.noAccountNotice" />
        <UiForm :disabled="loading" @submit="submitLookup">
          <UiInput
            id="guest-voucher-code"
            v-model="voucherCode"
            :label="messages.codeLabel"
            :placeholder="messages.codePlaceholder"
            :error="validationError"
            dir="ltr"
            required
            :hint="
              locale === 'ar'
                ? 'أدخل الرمز كما هو مطبوع على الكرت.'
                : 'Enter the code as printed on your voucher.'
            "
          />
          <UiInput
            id="guest-voucher-password"
            v-model="voucherPassword"
            type="password"
            :label="messages.passwordLabel"
            :placeholder="messages.passwordPlaceholder"
            :hint="
              locale === 'ar'
                ? 'مطلوب فقط للكروت ذات كلمة المرور.'
                : 'Required only for vouchers protected by a password.'
            "
            dir="ltr"
          />
          <p
            class="flex items-start gap-2 rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs leading-relaxed text-slate-600"
          >
            <LockKeyhole class="mt-0.5 h-4 w-4 shrink-0 text-wr-primary" aria-hidden="true" />
            {{
              locale === 'ar'
                ? 'الاستعلام لحظي ولا ينشئ حسابًا شخصيًا. لا تشارك بيانات الكرت مع أي طرف غير مخول.'
                : 'This lookup does not create an account. Never share voucher credentials with unauthorized parties.'
            }}
          </p>
          <div class="grid grid-cols-2 gap-2">
            <UiButton variant="secondary" block @click="clearLookup">
              {{ locale === 'ar' ? 'مسح' : 'Clear' }}
            </UiButton>
            <UiButton type="submit" variant="primary" :loading="loading" block>
              {{ loading ? messages.checking : messages.checkButton }}
            </UiButton>
          </div>
        </UiForm>
        <UiStatePanel v-if="loading" state="loading" :title="messages.checking" />
        <UiAlert v-else-if="requestError" tone="danger" :message="requestError" />
        <UiStatePanel
          v-else-if="result && !result.found"
          state="empty"
          :title="messages.errorGeneric"
        />
      </div>
    </section>

    <!-- Stitch UI-004: only fields supplied by a successful authoritative lookup. -->
    <section
      v-if="result && result.found"
      data-testid="guest-voucher-result"
      class="mx-auto max-w-[760px] overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm"
      aria-live="polite"
    >
      <header
        class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 px-5 py-4 sm:px-6"
      >
        <div>
          <h2 class="text-lg font-semibold text-slate-900">
            {{ locale === 'ar' ? 'نتيجة استعلام الكرت' : 'Voucher lookup result' }}
          </h2>
          <p class="mt-1 text-xs text-slate-600">
            {{
              locale === 'ar'
                ? 'القيم وفق آخر استجابة مؤكدة من الخادم'
                : 'Values from the latest confirmed server response'
            }}
          </p>
        </div>
        <StatusBadge
          :tone="result.status === 'ACTIVE' ? 'success' : 'neutral'"
          :label="result.status ?? '-'"
        />
      </header>
      <div class="space-y-4 p-5 sm:p-6">
        <div class="mx-auto max-w-sm">
          <BrandedVoucherCard
            :locale="locale"
            :validity-seconds="
              hasBalance(result.remaining_seconds) ? result.remaining_seconds : 86400
            "
            :pill-text="
              hasBalance(result.remaining_bytes)
                ? formatDecimalGb(result.remaining_bytes)
                : (result.status ?? '-')
            "
            :primary-text="voucherCode.trim() || 'WI-FI ROAM'"
            :badge-text="result.status ?? '-'"
            :mono-primary="true"
          />
        </div>
        <div class="grid gap-3 sm:grid-cols-2">
          <MetricTile
            :label="messages.remainingData"
            :value="
              hasBalance(result.remaining_bytes) ? formatDecimalGb(result.remaining_bytes) : '-'
            "
          />
          <MetricTile
            :label="messages.remainingTime"
            :value="
              hasBalance(result.remaining_seconds)
                ? formatDuration(result.remaining_seconds, locale)
                : '-'
            "
          />
          <MetricTile :label="messages.credentialMode" :value="result.credential_mode ?? '-'" />
          <MetricTile
            :label="messages.expiresAt"
            :value="
              result.expires_at_utc
                ? formatDateTime(result.expires_at_utc, locale, 'Asia/Aden')
                : messages.notActivatedYet
            "
            :hint="result.expires_at_utc ? 'Asia/Aden' : undefined"
          />
        </div>
        <p class="text-xs leading-relaxed text-slate-600">
          {{
            locale === 'ar'
              ? 'تعرض هذه الصفحة الرصيد الإجمالي فقط. لإدارة الاتصال الحالي استخدم بوابة الشبكة المحلية.'
              : 'This page displays overall balance only. Manage a current connection through the local network portal.'
          }}
        </p>
        <div class="flex flex-col gap-2 sm:flex-row sm:justify-end">
          <UiButton variant="secondary" @click="clearLookup">{{
            locale === 'ar' ? 'استعلام كرت آخر' : 'Check another voucher'
          }}</UiButton>
          <UiButton @click="submitLookup"
            ><RefreshCw class="h-4 w-4" aria-hidden="true" />{{
              locale === 'ar' ? 'تحديث الرصيد' : 'Refresh balance'
            }}</UiButton
          >
        </div>
      </div>
    </section>

    <BaseCard
      v-if="customerToken"
      data-testid="optional-customer-binding-card"
      :title="messages.optionalBindingTitle"
      :subtitle="messages.optionalBindingSubtitle"
    >
      <UiForm :disabled="bindBusy" @submit="submitVoluntaryBind">
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-3">
          <UiInput
            id="optional-bind-code"
            v-model="bindCode"
            dir="ltr"
            :label="messages.codeLabel"
            :placeholder="messages.codePlaceholder"
            required
          />
          <UiInput
            id="optional-bind-password"
            v-model="bindPassword"
            type="password"
            dir="ltr"
            :label="messages.passwordLabel"
            :placeholder="messages.passwordPlaceholder"
          />
          <div class="flex items-end">
            <UiButton type="submit" variant="secondary" :loading="bindBusy" block>
              {{ messages.bindButton }}
            </UiButton>
          </div>
        </div>
      </UiForm>

      <UiAlert v-if="bindFeedback" tone="success" :message="bindFeedback" class="mt-4" />
      <UiAlert v-if="bindError" tone="danger" :message="bindError" class="mt-4" />

      <div class="mt-4">
        <h3 class="mb-2 text-sm font-semibold text-slate-900">
          {{ messages.boundVouchersHeading }}
        </h3>
        <UiTable
          :columns="boundColumns"
          :rows="boundVouchers as unknown as Record<string, unknown>[]"
          row-key="uuid"
          :empty-title="messages.noBoundVouchers"
        >
          <template #cell-status="{ row }">
            <StatusBadge
              :tone="row.status === 'ACTIVE' ? 'success' : 'neutral'"
              :label="String(row.status)"
            />
          </template>
        </UiTable>
      </div>
    </BaseCard>
  </div>
</template>

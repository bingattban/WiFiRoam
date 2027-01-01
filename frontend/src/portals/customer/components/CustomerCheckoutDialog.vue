<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
  AlertTriangle,
  CheckCircle2,
  Clock,
  CreditCard,
  Minus,
  Plus,
  RefreshCw,
  ShieldCheck,
  Wifi,
  X,
} from 'lucide-vue-next';
import {
  ApiRequestError,
  fetchCustomerCardDetail,
  fetchCustomerWallet,
  purchaseCustomerCard,
  type CustomerCardCatalogItem,
  type CustomerPurchaseResult,
} from '../../../api/customerPortal';
import type { Locale } from '../../../i18n/messages';
import {
  compareDecimalMoney,
  multiplyDecimalMoney,
  parseValidatedQuantity,
  subtractDecimalMoney,
} from '../../../utils/decimalMoney';
import { formatDecimalGb, formatMoney } from '../../../utils/formatters';
import { UiAlert, UiButton } from '../../../components/ui';
import BrandedVoucherCard from '../../../components/branding/BrandedVoucherCard.vue';

const props = defineProps<{
  open: boolean;
  authToken: string;
  locale: Locale;
  initialPackage: CustomerCardCatalogItem | null;
  initialQuantity: number;
  walletBalance: string;
  walletStatus: string;
  accountStatus: string;
  currencyCode: string;
}>();

const emit = defineEmits<{
  close: [];
  'purchase-completed': [result: CustomerPurchaseResult];
  unauthorized: [payload: { status: number; message: string }];
  'request-recharge': [];
}>();

const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);

const dialogRef = ref<HTMLElement | null>(null);
const revalidating = ref(false);
const submitting = ref(false);
let submissionLock = false;

const authoritativePackage = ref<CustomerCardCatalogItem | null>(null);
const authoritativeBalance = ref<string>('0.0000');
const authoritativeWalletStatus = ref<string>('ACTIVE');
const authoritativeCurrency = ref<string>('YER');

const catalogSnapshotPrice = ref<string>('0.0000');
const priceChangeAcknowledged = ref(false);
const packageUnavailable = ref(false);

const quantityInput = ref<string>('1');
const idempotencyKey = ref<string>('');
const lastKeySignature = ref<string>('');

const networkRetryNeeded = ref(false);
const unauthorizedError = ref<string | null>(null);
const submitError = ref<string | null>(null);

function generateIdempotencyKey(packageId: number, qty: number): string {
  const rand =
    typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function'
      ? crypto.randomUUID()
      : `${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
  return `cust-buy-${packageId}-q${qty}-${rand}`;
}

function ensureIdempotencyKey(packageId: number, qty: number) {
  const sig = `${packageId}:${qty}`;
  if (!idempotencyKey.value || lastKeySignature.value !== sig) {
    idempotencyKey.value = generateIdempotencyKey(packageId, qty);
    lastKeySignature.value = sig;
    networkRetryNeeded.value = false;
  }
}

const activePackage = computed(() => authoritativePackage.value ?? props.initialPackage);

const minQty = computed(() => Math.max(1, activePackage.value?.min_purchase_quantity ?? 1));
const maxQty = computed(() =>
  Math.max(minQty.value, activePackage.value?.max_purchase_quantity ?? 20),
);
const availableInventory = computed<number | null>(() => {
  if (packageUnavailable.value) return 0;
  const count = activePackage.value?.available_inventory_count;
  return typeof count === 'number' ? count : null;
});

const quantityValidation = computed(() =>
  parseValidatedQuantity(quantityInput.value, minQty.value, maxQty.value, availableInventory.value),
);

const quantityErrorText = computed<string | null>(() => {
  const reason = quantityValidation.value.reason;
  if (!reason) return null;
  if (reason === 'EMPTY') {
    return t('يرجى إدخال عدد الكروت المطلوب.', 'Please enter the number of cards to purchase.');
  }
  if (reason === 'NON_INTEGER') {
    return t(
      'يجب أن تكون الكمية عددًا صحيحًا موجبًا فقط (بدون كسور أو رموز).',
      'Quantity must be a whole positive integer (no decimals or symbols).',
    );
  }
  if (reason === 'BELOW_MIN') {
    return t(
      `الحد الأدنى للشراء هو ${minQty.value} كرت.`,
      `Minimum purchase quantity is ${minQty.value}.`,
    );
  }
  if (reason === 'ABOVE_MAX') {
    return t(
      `الحد الأقصى المسموح به في الطلب الواحد هو ${maxQty.value} كرت.`,
      `Maximum allowed quantity per order is ${maxQty.value}.`,
    );
  }
  if (reason === 'EXCEEDS_STOCK') {
    const avail = availableInventory.value ?? 0;
    return t(
      `المخزون المتاح حاليًا (${avail}) أقل من الكمية المطلوبة.`,
      `Currently available inventory (${avail}) is lower than the requested quantity.`,
    );
  }
  return null;
});

const validQuantity = computed(() =>
  quantityValidation.value.valid && quantityValidation.value.value !== null
    ? quantityValidation.value.value
    : null,
);

const authoritativeUnitPrice = computed(() => activePackage.value?.price_amount ?? '0.0000');

const priceChanged = computed(() => {
  if (!authoritativePackage.value || !catalogSnapshotPrice.value) return false;
  return compareDecimalMoney(authoritativeUnitPrice.value, catalogSnapshotPrice.value) !== 0;
});

const totalOrderPrice = computed(() => {
  if (validQuantity.value === null) return '0.0000';
  return multiplyDecimalMoney(authoritativeUnitPrice.value, validQuantity.value);
});

const projectedBalanceAfter = computed(() => {
  if (validQuantity.value === null) return authoritativeBalance.value;
  return subtractDecimalMoney(authoritativeBalance.value, totalOrderPrice.value);
});

const isInsufficientBalance = computed(() => {
  if (validQuantity.value === null) return false;
  return compareDecimalMoney(authoritativeBalance.value, totalOrderPrice.value) < 0;
});

const isInventoryBlocked = computed(() => {
  if (packageUnavailable.value) return true;
  if (activePackage.value?.is_available === false) return true;
  if (availableInventory.value !== null && availableInventory.value <= 0) return true;
  return quantityValidation.value.reason === 'EXCEEDS_STOCK';
});

const isAccountOrWalletBlocked = computed(
  () => props.accountStatus !== 'ACTIVE' || authoritativeWalletStatus.value !== 'ACTIVE',
);

const canConfirmPurchase = computed(() => {
  if (!props.open || !activePackage.value) return false;
  if (revalidating.value || submitting.value) return false;
  if (unauthorizedError.value) return false;
  if (isAccountOrWalletBlocked.value) return false;
  if (isInventoryBlocked.value) return false;
  if (!quantityValidation.value.valid || validQuantity.value === null) return false;
  if (isInsufficientBalance.value) return false;
  if (priceChanged.value && !priceChangeAcknowledged.value) return false;
  return true;
});

function formatValidity(seconds: number): string {
  if (!seconds || seconds <= 0) return t('مفتوحة', 'Flexible');
  const days = Math.floor(seconds / 86400);
  if (days >= 1) return props.locale === 'ar' ? `${days} يوم` : `${days}d`;
  const hours = Math.max(1, Math.floor(seconds / 3600));
  return props.locale === 'ar' ? `${hours} ساعة` : `${hours}h`;
}

function formatSpeed(downKbps?: number | null, upKbps?: number | null): string {
  if (!downKbps && !upKbps) return t('سرعة مفتوحة حسب الشبكة', 'Network Standard Speed');
  const fmt = (kbps: number) =>
    kbps >= 1000 ? `${(kbps / 1000).toFixed(kbps % 1000 === 0 ? 0 : 1)} Mbps` : `${kbps} Kbps`;
  if (downKbps && upKbps) return `${fmt(downKbps)} ↓ / ${fmt(upKbps)} ↑`;
  if (downKbps) return `${fmt(downKbps)} ↓`;
  return `${fmt(upKbps ?? 0)} ↑`;
}

function adjustQuantity(delta: number) {
  if (submitting.value) return;
  const current = validQuantity.value ?? minQty.value;
  const ceiling =
    availableInventory.value !== null
      ? Math.min(maxQty.value, availableInventory.value)
      : maxQty.value;
  const next = Math.max(minQty.value, Math.min(Math.max(minQty.value, ceiling), current + delta));
  quantityInput.value = String(next);
}

async function revalidateCheckoutState() {
  if (!props.initialPackage || !props.open) return;
  revalidating.value = true;
  unauthorizedError.value = null;
  submitError.value = null;
  packageUnavailable.value = false;

  const pkgId = props.initialPackage.package_id;

  const [detailRes, walletRes] = await Promise.allSettled([
    fetchCustomerCardDetail(props.authToken, pkgId),
    fetchCustomerWallet(props.authToken),
  ]);

  if (detailRes.status === 'fulfilled' && detailRes.value?.card) {
    const serverCard = detailRes.value.card;
    const prevPrice = authoritativePackage.value?.price_amount ?? catalogSnapshotPrice.value;
    authoritativePackage.value = serverCard;
    if (compareDecimalMoney(serverCard.price_amount, prevPrice) !== 0) {
      priceChangeAcknowledged.value = false;
    }
    if (
      serverCard.is_available === false ||
      (typeof serverCard.available_inventory_count === 'number' &&
        serverCard.available_inventory_count <= 0)
    ) {
      packageUnavailable.value = true;
    }
  } else if (detailRes.status === 'rejected') {
    const err = detailRes.reason;
    if (err instanceof ApiRequestError && (err.status === 401 || err.status === 403)) {
      const msg = t(
        'انتهت صلاحية الجلسة أو ليس لديك صلاحية لإتمام هذه العملية. يرجى تسجيل الدخول مجددًا.',
        'Your session has expired or you are not authorized for this action. Please sign in again.',
      );
      unauthorizedError.value = msg;
      emit('unauthorized', { status: err.status, message: msg });
    } else if (
      err instanceof ApiRequestError &&
      (err.status === 404 ||
        err.code === 'CARD_NOT_FOUND' ||
        err.code === 'CARD_INVENTORY_UNAVAILABLE')
    ) {
      packageUnavailable.value = true;
      authoritativePackage.value = {
        ...props.initialPackage,
        is_available: false,
        available_inventory_count: 0,
      };
    } else {
      submitError.value = t(
        'تعذر التحقق من أحدث سعر ومخزون من الخادم. يرجى المحاولة مجددًا.',
        'Could not revalidate the latest price and stock from the server. Please retry.',
      );
    }
  }

  if (walletRes.status === 'fulfilled' && walletRes.value?.wallet) {
    authoritativeBalance.value = walletRes.value.wallet.balance;
    authoritativeWalletStatus.value = walletRes.value.wallet.status;
    authoritativeCurrency.value = walletRes.value.wallet.currency_code || props.currencyCode;
  } else if (walletRes.status === 'rejected') {
    const err = walletRes.reason;
    if (err instanceof ApiRequestError && (err.status === 401 || err.status === 403)) {
      const msg = t(
        'انتهت صلاحية الجلسة أو ليس لديك صلاحية للوصول إلى المحفظة.',
        'Your session has expired or you are not authorized to access this wallet.',
      );
      unauthorizedError.value = msg;
      emit('unauthorized', { status: err.status, message: msg });
    }
  }

  revalidating.value = false;
}

async function handleConfirmPurchase() {
  if (
    !canConfirmPurchase.value ||
    submissionLock ||
    !activePackage.value ||
    validQuantity.value === null
  ) {
    return;
  }

  submissionLock = true;
  submitting.value = true;
  submitError.value = null;
  unauthorizedError.value = null;

  const pkgId = activePackage.value.package_id;
  const qty = validQuantity.value;
  ensureIdempotencyKey(pkgId, qty);

  try {
    const result = await purchaseCustomerCard(props.authToken, {
      package_id: pkgId,
      quantity: qty,
      idempotency_key: idempotencyKey.value,
    });
    networkRetryNeeded.value = false;
    // Reset key after confirmed server completion so a future purchase gets a fresh key
    idempotencyKey.value = '';
    lastKeySignature.value = '';
    emit('purchase-completed', result);
  } catch (err) {
    if (err instanceof ApiRequestError) {
      if (err.status === 401 || err.status === 403) {
        const msg = t(
          'انتهت صلاحية الجلسة أو تم رفض الصلاحية (401/403). يرجى تسجيل الدخول مجددًا.',
          'Session expired or unauthorized (401/403). Please sign in again.',
        );
        unauthorizedError.value = msg;
        emit('unauthorized', { status: err.status, message: msg });
      } else if (err.status >= 500 || err.status === 408) {
        // Server timeout / transient failure: keep the EXACT same idempotency key for safe retry
        networkRetryNeeded.value = true;
        submitError.value = t(
          'انقطع الاتصال بالخادم قبل تأكيد النتيجة. يمكنك إعادة المحاولة بأمان باستخدام نفس مفتاح الطلب دون خصم مكرر.',
          'Connection was interrupted before confirmation. You can safely retry using the same request key without duplicate charges.',
        );
      } else {
        submitError.value = err.message;
        // Revalidate live stock/balance/price after business rejection (422 / 409)
        if (
          err.code === 'CARD_INVENTORY_UNAVAILABLE' ||
          err.code === 'INSUFFICIENT_WALLET_BALANCE' ||
          err.code === 'WALLET_NOT_ACTIVE' ||
          err.code === 'CARD_NOT_FOUND'
        ) {
          void revalidateCheckoutState();
        }
      }
    } else {
      // Network error (TypeError: Failed to fetch, offline, reset): preserve exact idempotency_key
      networkRetryNeeded.value = true;
      submitError.value = t(
        'انقطع الاتصال بالشبكة أثناء إرسال الطلب. أعد المحاولة الآن وسيُعاد استخدام نفس مفتاح الطلب لمنع الشراء المكرر.',
        'Network interrupted while submitting your order. Retry now — the same request key will be reused to prevent duplicate billing.',
      );
    }
  } finally {
    submitting.value = false;
    submissionLock = false;
  }
}

function handleClose() {
  if (submitting.value) return;
  emit('close');
}

function handleKeydown(event: KeyboardEvent) {
  if (!props.open) return;
  if (event.key === 'Escape') {
    event.preventDefault();
    handleClose();
  }
}

watch(
  () => [props.open, props.initialPackage?.package_id] as const,
  async ([isOpen]) => {
    if (!isOpen || !props.initialPackage) return;
    authoritativePackage.value = props.initialPackage;
    catalogSnapshotPrice.value = props.initialPackage.price_amount;
    authoritativeBalance.value = props.walletBalance;
    authoritativeWalletStatus.value = props.walletStatus || 'ACTIVE';
    authoritativeCurrency.value = props.currencyCode || 'YER';
    quantityInput.value = String(Math.max(1, props.initialQuantity || 1));
    priceChangeAcknowledged.value = false;
    packageUnavailable.value = false;
    networkRetryNeeded.value = false;
    unauthorizedError.value = null;
    submitError.value = null;
    ensureIdempotencyKey(props.initialPackage.package_id, Math.max(1, props.initialQuantity || 1));

    await nextTick();
    dialogRef.value?.focus();
    await revalidateCheckoutState();
  },
  { immediate: true },
);

watch(validQuantity, (newQty) => {
  if (props.open && activePackage.value && newQty !== null) {
    ensureIdempotencyKey(activePackage.value.package_id, newQty);
  }
});

onMounted(() => {
  window.addEventListener('keydown', handleKeydown);
});

onBeforeUnmount(() => {
  window.removeEventListener('keydown', handleKeydown);
});
</script>

<template>
  <div
    v-if="open && activePackage"
    class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/50 p-4 backdrop-blur-xs"
    :dir="props.locale === 'ar' ? 'rtl' : 'ltr'"
    data-testid="checkout-dialog-backdrop"
    @click.self="handleClose"
  >
    <div
      ref="dialogRef"
      role="dialog"
      aria-modal="true"
      aria-labelledby="checkout-dialog-title"
      tabindex="-1"
      data-testid="purchase-confirm-panel"
      class="max-h-[92vh] w-full max-w-xl overflow-y-auto rounded-2xl border border-slate-200 bg-white p-5 shadow-xl focus:outline-none sm:p-6"
    >
      <!-- Dialog Header -->
      <div class="flex items-start justify-between gap-3 border-b border-slate-200 pb-4">
        <div>
          <h3 id="checkout-dialog-title" class="text-lg font-bold text-slate-900">
            {{ t('تأكيد شراء كروت الإنترنت', 'Confirm Internet Card Purchase') }}
          </h3>
          <p class="mt-0.5 text-xs text-slate-600">
            {{ props.locale === 'ar' ? activePackage.name_ar : activePackage.name_en }}
            · <span class="wr-num font-mono" dir="ltr">{{ activePackage.code }}</span>
          </p>
        </div>
        <div class="flex items-center gap-1.5">
          <button
            type="button"
            class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
            :disabled="revalidating || submitting"
            :aria-label="t('تحديث السعر والمخزون', 'Revalidate price and stock')"
            data-testid="checkout-revalidate-btn"
            @click="revalidateCheckoutState"
          >
            <RefreshCw
              class="h-4 w-4"
              :class="{ 'animate-spin': revalidating }"
              aria-hidden="true"
            />
          </button>
          <button
            type="button"
            class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-50"
            :disabled="submitting"
            :aria-label="t('إغلاق نافذة التأكيد', 'Close confirmation dialog')"
            data-testid="checkout-close-btn"
            @click="handleClose"
          >
            <X class="h-4 w-4" aria-hidden="true" />
          </button>
        </div>
      </div>

      <div class="mt-4 space-y-4">
        <BrandedVoucherCard
          data-testid="checkout-branded-card"
          :locale="props.locale"
          :code="activePackage.code"
          :name-ar="activePackage.name_ar"
          :name-en="activePackage.name_en"
          :validity-seconds="activePackage.validity_duration_seconds"
          :package-model="activePackage.package_model"
          :primary-text="formatDecimalGb(activePackage.data_limit_bytes)"
          :secondary-text="formatMoney(authoritativeUnitPrice, authoritativeCurrency)"
          :badge-text="formatValidity(activePackage.validity_duration_seconds)"
        />

        <!-- Authoritative Revalidation Status -->
        <div
          v-if="revalidating"
          class="flex items-center gap-2 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600"
          role="status"
        >
          <RefreshCw class="h-3.5 w-3.5 animate-spin text-wr-primary" aria-hidden="true" />
          <span>{{
            t(
              'جاري التحقق من السعر المعتمد والمخزون ورصيد المحفظة…',
              'Verifying authoritative price, inventory, and wallet balance…',
            )
          }}</span>
        </div>

        <!-- Unauthorized Alert -->
        <div v-if="unauthorizedError" data-testid="checkout-unauthorized-alert">
          <UiAlert tone="danger" :message="unauthorizedError" />
        </div>

        <!-- Account / Wallet Status Alert -->
        <div v-if="isAccountOrWalletBlocked" data-testid="checkout-account-status-alert">
          <UiAlert
            tone="danger"
            :message="
              t(
                'حسابك أو محفظتك غير نشطة حاليًا ولا يمكن إتمام الشراء. يرجى مراجعة الإدارة.',
                'Your account or wallet is currently not active and cannot complete purchases. Please contact administration.',
              )
            "
          />
        </div>

        <!-- Price Change Re-Confirmation Gate -->
        <div
          v-if="priceChanged"
          data-testid="checkout-price-changed-alert"
          class="space-y-3 rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950"
          role="alert"
        >
          <div class="flex items-start gap-2">
            <AlertTriangle class="mt-0.5 h-4 w-4 shrink-0 text-amber-700" aria-hidden="true" />
            <div>
              <div class="font-semibold">
                {{ t('تغير السعر المعتمد للباقة', 'Authoritative Package Price Changed') }}
              </div>
              <p class="mt-1 text-xs text-amber-900">
                {{ t('تغير سعر الكرت الواحد من', 'Unit price changed from') }}
                <strong class="wr-num line-through" dir="ltr">
                  {{ formatMoney(catalogSnapshotPrice, authoritativeCurrency) }}
                </strong>
                {{ t('إلى', 'to') }}
                <strong class="wr-num" dir="ltr">
                  {{ formatMoney(authoritativeUnitPrice, authoritativeCurrency) }}
                </strong>
                {{
                  t(
                    'بعد التحقق من الخادم. يرجى تأكيد موافقتك على السعر الجديد للمتابعة.',
                    'after server verification. Please confirm you accept the updated price to continue.',
                  )
                }}
              </p>
            </div>
          </div>
          <label class="flex cursor-pointer items-center gap-2 text-xs font-medium text-amber-950">
            <input
              v-model="priceChangeAcknowledged"
              type="checkbox"
              class="h-4 w-4 rounded border-amber-400 text-wr-primary focus:ring-wr-primary"
              data-testid="confirm-price-change-checkbox"
            />
            <span>
              {{
                t(
                  'أوافق على السعر المعتمد الجديد وأرغب في متابعة الشراء.',
                  'I acknowledge the updated authoritative price and want to proceed.',
                )
              }}
            </span>
          </label>
        </div>

        <!-- Inventory Change / Unavailable Alert -->
        <div
          v-if="isInventoryBlocked"
          data-testid="checkout-inventory-alert"
          class="rounded-xl border border-rose-200 bg-rose-50 p-3.5 text-xs text-rose-800"
          role="alert"
        >
          <div class="font-semibold">
            {{
              t(
                'المخزون غير كافٍ أو الباقة غير متاحة حاليًا',
                'Inventory Unavailable or Insufficient',
              )
            }}
          </div>
          <p class="mt-1">
            {{
              availableInventory === 0 || packageUnavailable
                ? t(
                    'نفد المخزون المعتمد لهذه الباقة حاليًا. يرجى اختيار باقة أخرى أو المحاولة لاحقًا.',
                    'Approved stock for this package is currently exhausted. Please select another package or try again later.',
                  )
                : t(
                    `الكمية المتاحة حاليًا هي ${availableInventory} كرت فقط. يرجى تقليل الكمية المطلوبة.`,
                    `Only ${availableInventory} card(s) are currently available. Please reduce your quantity.`,
                  )
            }}
          </p>
        </div>

        <!-- Network Interruption Safe Retry Alert -->
        <div
          v-if="networkRetryNeeded && submitError"
          data-testid="checkout-network-retry-alert"
          class="rounded-xl border border-amber-300 bg-amber-50 p-3.5 text-xs text-amber-950"
          role="alert"
        >
          <div class="font-semibold">
            {{ t('انقطاع الاتصال — إعادة محاولة آمنة', 'Connection Interrupted — Safe Retry') }}
          </div>
          <p class="mt-1">{{ submitError }}</p>
        </div>

        <!-- Other Submit Errors -->
        <UiAlert v-else-if="submitError" tone="danger" :message="submitError" />

        <!-- Package Specs Summary -->
        <div class="grid grid-cols-2 gap-2.5 text-xs sm:grid-cols-4">
          <div class="rounded-lg bg-slate-50 p-2.5">
            <div class="text-slate-500">{{ t('حصة البيانات', 'Data') }}</div>
            <strong class="wr-num mt-0.5 block text-slate-900" dir="ltr">
              {{ formatDecimalGb(activePackage.data_limit_bytes) }}
            </strong>
          </div>
          <div class="rounded-lg bg-slate-50 p-2.5">
            <div class="text-slate-500">{{ t('الصلاحية', 'Validity') }}</div>
            <strong class="mt-0.5 block text-slate-900">
              {{ formatValidity(activePackage.validity_duration_seconds) }}
            </strong>
          </div>
          <div class="rounded-lg bg-slate-50 p-2.5">
            <div class="text-slate-500">{{ t('السرعة', 'Speed') }}</div>
            <strong class="wr-num mt-0.5 block text-slate-900" dir="ltr">
              {{
                formatSpeed(activePackage.rate_limit_down_kbps, activePackage.rate_limit_up_kbps)
              }}
            </strong>
          </div>
          <div class="rounded-lg bg-slate-50 p-2.5">
            <div class="text-slate-500">{{ t('المخزون المتاح', 'Available Stock') }}</div>
            <strong
              class="wr-num mt-0.5 block text-slate-900"
              dir="ltr"
              data-testid="checkout-stock-count"
            >
              {{ availableInventory !== null ? availableInventory : t('متاح', 'Available') }}
            </strong>
          </div>
        </div>

        <!-- Quantity Selector -->
        <div class="rounded-xl border border-slate-200 p-4">
          <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
              <label for="checkout-qty-input" class="block text-sm font-semibold text-slate-900">
                {{ t('عدد الكروت', 'Card Quantity') }}
              </label>
              <span class="text-xs text-slate-500">
                {{
                  t(
                    `المسموح: من ${minQty} إلى ${maxQty} كرت`,
                    `Allowed: ${minQty} to ${maxQty} cards`,
                  )
                }}
              </span>
            </div>
            <div class="flex items-center gap-2" dir="ltr">
              <button
                type="button"
                class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-40"
                :disabled="submitting || (validQuantity !== null && validQuantity <= minQty)"
                :aria-label="t('تقليل الكمية', 'Decrease quantity')"
                data-testid="checkout-qty-dec"
                @click="adjustQuantity(-1)"
              >
                <Minus class="h-4 w-4" aria-hidden="true" />
              </button>
              <input
                id="checkout-qty-input"
                v-model="quantityInput"
                type="text"
                inputmode="numeric"
                autocomplete="off"
                :disabled="submitting"
                :aria-invalid="Boolean(quantityErrorText)"
                aria-describedby="checkout-qty-error-msg"
                data-testid="checkout-qty-input"
                class="wr-num h-9 w-20 rounded-lg border px-2 text-center text-sm font-semibold text-slate-900 focus:border-wr-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary/20"
                :class="
                  quantityErrorText ? 'border-rose-400 bg-rose-50' : 'border-slate-300 bg-white'
                "
              />
              <button
                type="button"
                class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-lg border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-40"
                :disabled="
                  submitting ||
                  (validQuantity !== null &&
                    validQuantity >=
                      (availableInventory !== null ? Math.min(maxQty, availableInventory) : maxQty))
                "
                :aria-label="t('زيادة الكمية', 'Increase quantity')"
                data-testid="checkout-qty-inc"
                @click="adjustQuantity(1)"
              >
                <Plus class="h-4 w-4" aria-hidden="true" />
              </button>
            </div>
          </div>
          <p
            v-if="quantityErrorText"
            id="checkout-qty-error-msg"
            data-testid="checkout-qty-error"
            class="mt-2 text-xs font-medium text-rose-700"
            role="alert"
          >
            {{ quantityErrorText }}
          </p>
        </div>

        <!-- Authoritative Financial Breakdown -->
        <div class="space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-4 text-sm">
          <div class="flex items-center justify-between gap-2">
            <span class="text-slate-600">{{
              t('سعر الكرت الواحد (معتمد)', 'Authoritative Unit Price')
            }}</span>
            <strong class="wr-num text-slate-900" dir="ltr" data-testid="checkout-unit-price">
              {{ formatMoney(authoritativeUnitPrice, authoritativeCurrency) }}
            </strong>
          </div>
          <div class="flex items-center justify-between gap-2">
            <span class="text-slate-600">{{ t('إجمالي الطلب', 'Total Order Price') }}</span>
            <strong
              class="wr-num text-base text-wr-primary"
              dir="ltr"
              data-testid="checkout-total-price"
            >
              {{ formatMoney(totalOrderPrice, authoritativeCurrency) }}
            </strong>
          </div>
          <div class="my-1 border-t border-slate-200" />
          <div class="flex items-center justify-between gap-2 text-xs">
            <span class="text-slate-600">{{
              t('رصيد المحفظة قبل الشراء', 'Wallet Balance Before')
            }}</span>
            <strong class="wr-num text-slate-900" dir="ltr" data-testid="checkout-balance-before">
              {{ formatMoney(authoritativeBalance, authoritativeCurrency) }}
            </strong>
          </div>
          <div class="flex items-center justify-between gap-2 text-xs">
            <span class="text-slate-600">{{
              t('رصيد المحفظة المتوقع بعد الشراء', 'Projected Balance After')
            }}</span>
            <strong
              class="wr-num"
              :class="isInsufficientBalance ? 'text-rose-700' : 'text-emerald-700'"
              dir="ltr"
              data-testid="checkout-balance-after"
            >
              {{ formatMoney(projectedBalanceAfter, authoritativeCurrency) }}
            </strong>
          </div>
        </div>

        <!-- Insufficient Balance Actionable Alert -->
        <div
          v-if="isInsufficientBalance"
          data-testid="checkout-insufficient-balance"
          class="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-rose-200 bg-rose-50 p-3.5 text-xs text-rose-800"
          role="alert"
        >
          <span>
            {{
              t(
                'رصيد محفظتك الحالي لا يكفي لإتمام هذا الطلب. يمكنك تقليل الكمية أو تقديم طلب شحن محفظة.',
                'Your current wallet balance is insufficient for this order. Reduce the quantity or submit a wallet recharge request.',
              )
            }}
          </span>
          <UiButton
            variant="secondary"
            size="sm"
            data-testid="checkout-request-recharge-btn"
            @click="emit('request-recharge')"
          >
            <CreditCard class="h-3.5 w-3.5" aria-hidden="true" />
            {{ t('طلب شحن محفظة', 'Request Recharge') }}
          </UiButton>
        </div>

        <!-- Mandatory Validity & Device Policy Notice -->
        <div
          data-testid="checkout-validity-notice"
          class="flex items-start gap-2.5 rounded-xl border border-teal-200 bg-teal-50/70 p-3 text-xs text-teal-900"
        >
          <Clock class="mt-0.5 h-4 w-4 shrink-0 text-teal-700" aria-hidden="true" />
          <div class="space-y-1">
            <p class="font-medium">
              {{
                t(
                  'تبدأ مدة صلاحية كل كرت فقط عند أول مصادقة ناجحة ومصرح بها على الشبكة، وليس عند وقت الشراء.',
                  'Validity for each card starts only upon the first successful authorized network authentication, never at purchase time.',
                )
              }}
            </p>
            <p class="flex items-center gap-1.5 text-teal-800">
              <Wifi class="h-3.5 w-3.5 shrink-0" aria-hidden="true" />
              <span>
                {{
                  t(
                    `حد الأجهزة: جهاز واحد متصل في نفس الوقت لكل كرت (${activePackage.max_concurrent_sessions ?? 1} جلسة نشطة).`,
                    `Device limit: ${activePackage.max_concurrent_sessions ?? 1} active concurrent session/device per card.`,
                  )
                }}
              </span>
            </p>
          </div>
        </div>

        <!-- Actions -->
        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-slate-200 pt-4">
          <UiButton
            variant="secondary"
            :disabled="submitting"
            data-testid="cancel-purchase-btn"
            @click="handleClose"
          >
            {{ t('إلغاء', 'Cancel') }}
          </UiButton>
          <UiButton
            variant="primary"
            :disabled="!canConfirmPurchase"
            data-testid="confirm-purchase-btn"
            @click="handleConfirmPurchase"
          >
            <ShieldCheck v-if="!submitting" class="h-4 w-4" aria-hidden="true" />
            <CheckCircle2 v-else class="h-4 w-4 animate-pulse" aria-hidden="true" />
            {{
              submitting
                ? t('جاري إتمام الشراء…', 'Completing Purchase…')
                : networkRetryNeeded
                  ? t('إعادة المحاولة الآمنة', 'Retry Safely')
                  : t('تأكيد الشراء الفوري', 'Confirm Purchase')
            }}
          </UiButton>
        </div>
      </div>
    </div>
  </div>
</template>

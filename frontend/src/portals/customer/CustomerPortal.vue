<script setup lang="ts">
import { meetsAccountPasswordPolicy } from '../../utils/accountPassword';
import { computed, onMounted, ref } from 'vue';
import {
  Clock,
  Copy,
  CreditCard,
  Eye,
  EyeOff,
  Gauge,
  History,
  KeyRound,
  LayoutDashboard,
  Minus,
  Plus,
  RefreshCw,
  Search,
  ShieldAlert,
  ShoppingBag,
  Smartphone,
  Ticket,
  UserCog,
  Wallet,
} from 'lucide-vue-next';
import {
  ApiRequestError,
  changeCustomerPassword,
  confirmCustomerEmailVerification,
  requestCustomerEmailVerification,
  fetchCustomerCardDetail,
  fetchCustomerCardsCatalog,
  fetchCustomerDashboard,
  fetchCustomerModificationRequests,
  fetchCustomerPurchaseDetail,
  fetchCustomerPurchases,
  fetchCustomerRechargeRequests,
  fetchCustomerWalletTransactions,
  submitCustomerModificationRequest,
  submitCustomerRechargeRequest,
  uploadCustomerRechargeEvidence,
  deleteCustomerRechargeEvidence,
  cancelCustomerRechargeRequest,
  downloadRechargeEvidence,
  type RechargeEvidenceItem,
  type CustomerCardCatalogItem,
  type CustomerDashboardResponse,
  type CustomerModificationRequestItem,
  type CustomerPurchaseItem,
  type CustomerPurchaseResult,
  type CustomerPurchasedCardInfo,
  type CustomerRechargeRequestItem,
  type CustomerWalletTransactionItem,
} from '../../api/customerPortal';
import BaseCard from '../../components/BaseCard.vue';
import BrandedVoucherCard from '../../components/branding/BrandedVoucherCard.vue';
import { useThemeMode } from '../../composables/useThemeMode';
import { BRANDING_ASSETS } from '../../config/brandingAssets';
import MetricTile from '../../components/MetricTile.vue';
import StatusBadge from '../../components/StatusBadge.vue';
import CustomerCheckoutDialog from './components/CustomerCheckoutDialog.vue';
import {
  UiAlert,
  UiButton,
  UiConfirmDialog,
  UiInput,
  UiSelect,
  type SelectOption,
} from '../../components/ui';
import type { Locale } from '../../i18n/messages';
import {
  compareDecimalMoney,
  multiplyDecimalMoney,
  parseValidatedQuantity,
  subtractDecimalMoney,
} from '../../utils/decimalMoney';
import { formatDateTime, formatDecimalGb, formatMoney } from '../../utils/formatters';

const props = withDefaults(
  defineProps<{
    authToken: string;
    locale?: Locale;
  }>(),
  {
    locale: 'ar',
  },
);

type CustomerTab =
  'dashboard' | 'catalog' | 'cards' | 'wallet' | 'recharges' | 'profile' | 'security';
type CatalogSortMode =
  'recommended' | 'price_asc' | 'price_desc' | 'data_desc' | 'availability_desc';
type CatalogAvailabilityFilter = 'ALL' | 'AVAILABLE' | 'LOW_STOCK';

const LOW_STOCK_THRESHOLD = 5;

const { isNightMode, themeBackgroundUrl } = useThemeMode();
const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const activeTab = ref<CustomerTab>('dashboard');
const loading = ref(false);
const busy = ref(false);
const error = ref<string | null>(null);
const unauthorizedError = ref<string | null>(null);
const notice = ref<string | null>(null);

const dashboard = ref<CustomerDashboardResponse | null>(null);
const catalog = ref<CustomerCardCatalogItem[]>([]);
const purchases = ref<CustomerPurchaseItem[]>([]);
const transactions = ref<CustomerWalletTransactionItem[]>([]);
const rechargeRequests = ref<CustomerRechargeRequestItem[]>([]);
const modificationRequests = ref<CustomerModificationRequestItem[]>([]);

// Catalog search, sort, availability, and per-package quantity state
const catalogSearch = ref('');
const catalogSort = ref<CatalogSortMode>('recommended');
const catalogAvailabilityFilter = ref<CatalogAvailabilityFilter>('ALL');
const packageQuantityInputs = ref<Record<number, string>>({});

// Checkout dialog & post-purchase result state
const checkoutOpen = ref(false);
const selectedPackage = ref<CustomerCardCatalogItem | null>(null);
const selectedQuantity = ref<number>(1);
const latestPurchaseResult = ref<CustomerPurchaseResult | null>(null);
const revealedVoucherIds = ref<Record<number, boolean>>({});
const detailPackage = ref<CustomerCardCatalogItem | null>(null);
const purchaseFailureMessage = ref<string | null>(null);
const selectedPurchaseDetail = ref<CustomerPurchaseItem | null>(null);

const txDirectionFilter = ref<'ALL' | 'CREDIT' | 'DEBIT'>('ALL');
const txDirectionOptions = computed<SelectOption[]>(() => [
  { value: 'ALL', label: t('كل الحركات', 'All Transactions') },
  { value: 'CREDIT', label: t('شحن / إضافة (+)', 'Credits (+)') },
  { value: 'DEBIT', label: t('شراء / خصم (-)', 'Debits (-)') },
]);
const filteredTransactions = computed(() =>
  txDirectionFilter.value === 'ALL'
    ? transactions.value
    : transactions.value.filter((tx) => tx.direction === txDirectionFilter.value),
);

const catalogSortOptions = computed<SelectOption[]>(() => [
  { value: 'recommended', label: t('الترتيب الافتراضي', 'Recommended') },
  { value: 'price_asc', label: t('السعر: من الأقل للأعلى', 'Price: Low to High') },
  { value: 'price_desc', label: t('السعر: من الأعلى للأقل', 'Price: High to Low') },
  { value: 'data_desc', label: t('البيانات: الأكبر أولاً', 'Data: Highest First') },
  { value: 'availability_desc', label: t('التوفر: الأكثر مخزونًا', 'Availability: Most In Stock') },
]);

const catalogAvailabilityOptions = computed<SelectOption[]>(() => [
  { value: 'ALL', label: t('كل الباقات', 'All Packages') },
  { value: 'AVAILABLE', label: t('متاحة للشراء', 'Available Only') },
  { value: 'LOW_STOCK', label: t('مخزون منخفض', 'Low Stock') },
]);

// Recharge form state
const rechargeAmount = ref('');
const rechargeMethod = ref('BANK_TRANSFER');
const rechargeReference = ref('');
const rechargeNotes = ref('');
const rechargeFiles = ref<File[]>([]);
const rechargeFileInput = ref<HTMLInputElement | null>(null);
const pendingRechargeAction = ref<{ requestId: number; evidence?: RechargeEvidenceItem } | null>(
  null,
);
const customerEvidenceAccept = 'image/jpeg,image/png,image/webp,application/pdf';
const rechargeMethodOptions = computed<SelectOption[]>(() => [
  { value: 'BANK_TRANSFER', label: t('تحويل بنكي', 'Bank Transfer') },
  { value: 'CASH', label: t('إيداع نقدي', 'Cash') },
  { value: 'REMITTANCE', label: t('صرافة / مكتب تحويل', 'Exchange Office') },
  { value: 'ELECTRONIC_WALLET', label: t('محفظة إلكترونية', 'Electronic Wallet') },
]);

// Profile modification request state
const modName = ref('');
const modEmail = ref('');
const modPhone = ref('');
const modAddress = ref('');
const modReason = ref('');
const emailVerificationToken = ref('');

// Security / password state
const currentPassword = ref('');
const newPassword = ref('');
const confirmPassword = ref('');

const tabs = computed(() => [
  { id: 'dashboard' as const, label: t('لوحة العميل', 'Dashboard'), icon: LayoutDashboard },
  { id: 'catalog' as const, label: t('شراء كرت إنترنت', 'Buy Internet Card'), icon: ShoppingBag },
  { id: 'cards' as const, label: t('كروتي المشتراة', 'My Cards'), icon: Ticket },
  { id: 'wallet' as const, label: t('المحفظة والعمليات', 'Wallet & History'), icon: Wallet },
  { id: 'recharges' as const, label: t('طلبات الشحن', 'Recharge Requests'), icon: CreditCard },
  { id: 'profile' as const, label: t('حسابي والتعديلات', 'Profile & Requests'), icon: UserCog },
  { id: 'security' as const, label: t('الأمان وكلمة المرور', 'Security'), icon: KeyRound },
]);

const walletBalance = computed(() => dashboard.value?.wallet.balance ?? '0.0000');
const walletStatus = computed(() => dashboard.value?.wallet.status ?? 'ACTIVE');
const accountStatus = computed(() => dashboard.value?.profile.status ?? 'ACTIVE');
const currencyCode = computed(() => dashboard.value?.wallet.currency_code ?? 'YER');

function isPackageAvailable(pkg: CustomerCardCatalogItem): boolean {
  if (pkg.is_available === false) return false;
  if (typeof pkg.available_inventory_count === 'number') {
    return pkg.available_inventory_count > 0;
  }
  return true;
}

function isPackageLowStock(pkg: CustomerCardCatalogItem): boolean {
  return (
    isPackageAvailable(pkg) &&
    typeof pkg.available_inventory_count === 'number' &&
    pkg.available_inventory_count <= LOW_STOCK_THRESHOLD
  );
}

const filteredCatalog = computed(() => {
  const q = catalogSearch.value.trim().toLowerCase();
  const list = catalog.value.filter((pkg) => {
    if (catalogAvailabilityFilter.value === 'AVAILABLE' && !isPackageAvailable(pkg)) {
      return false;
    }
    if (catalogAvailabilityFilter.value === 'LOW_STOCK' && !isPackageLowStock(pkg)) {
      return false;
    }
    if (!q) return true;
    return (
      pkg.name_ar.toLowerCase().includes(q) ||
      pkg.name_en.toLowerCase().includes(q) ||
      pkg.code.toLowerCase().includes(q)
    );
  });

  const sorted = [...list];
  if (catalogSort.value === 'price_asc') {
    sorted.sort((a, b) => compareDecimalMoney(a.price_amount, b.price_amount));
  } else if (catalogSort.value === 'price_desc') {
    sorted.sort((a, b) => compareDecimalMoney(b.price_amount, a.price_amount));
  } else if (catalogSort.value === 'data_desc') {
    sorted.sort((a, b) => b.data_limit_bytes - a.data_limit_bytes);
  } else if (catalogSort.value === 'availability_desc') {
    sorted.sort((a, b) => (b.available_inventory_count ?? 0) - (a.available_inventory_count ?? 0));
  }
  return sorted;
});

const latestOrderCards = computed<CustomerPurchasedCardInfo[]>(() => {
  const res = latestPurchaseResult.value;
  if (!res) return [];
  if (Array.isArray(res.cards) && res.cards.length > 0) return res.cards;
  if (Array.isArray(res.purchases) && res.purchases.length > 0) {
    return res.purchases.map((p) => p.card);
  }
  if (res.card) return [res.card];
  if (res.purchase?.card) return [res.purchase.card];
  return [];
});

const latestOrderTotalCharged = computed(() => {
  const res = latestPurchaseResult.value;
  if (!res) return '0.0000';
  if (res.order?.total_amount) return res.order.total_amount;
  if (res.purchase?.price_amount) {
    return multiplyDecimalMoney(
      res.purchase.price_amount,
      Math.max(1, latestOrderCards.value.length),
    );
  }
  return '0.0000';
});

function purchasePriceLabel(item: CustomerPurchaseItem): string {
  if (item.received_as_gift) return t('هدية', 'Gift');
  return item.price_amount !== null ? formatMoney(item.price_amount, item.currency_code) : '—';
}

function getRawQuantity(packageId: number): string {
  return packageQuantityInputs.value[packageId] ?? '1';
}

function setRawQuantity(packageId: number, value: string) {
  packageQuantityInputs.value = {
    ...packageQuantityInputs.value,
    [packageId]: value,
  };
}

function getPackageQtyValidation(pkg: CustomerCardCatalogItem) {
  const min = Math.max(1, pkg.min_purchase_quantity ?? 1);
  const max = Math.max(min, pkg.max_purchase_quantity ?? 20);
  const stock =
    typeof pkg.available_inventory_count === 'number' ? pkg.available_inventory_count : null;
  return parseValidatedQuantity(getRawQuantity(pkg.package_id), min, max, stock);
}

function getPackageQtyError(pkg: CustomerCardCatalogItem): string | null {
  const validation = getPackageQtyValidation(pkg);
  if (!validation.reason) return null;
  const min = Math.max(1, pkg.min_purchase_quantity ?? 1);
  const max = Math.max(min, pkg.max_purchase_quantity ?? 20);
  switch (validation.reason) {
    case 'EMPTY':
      return t('أدخل الكمية.', 'Enter quantity.');
    case 'NON_INTEGER':
      return t('أدخل عددًا صحيحًا موجبًا فقط.', 'Enter a positive whole integer only.');
    case 'BELOW_MIN':
      return t(`الحد الأدنى ${min}.`, `Minimum is ${min}.`);
    case 'ABOVE_MAX':
      return t(`الحد الأقصى ${max}.`, `Maximum is ${max}.`);
    case 'EXCEEDS_STOCK':
      return t(
        `المتاح ${pkg.available_inventory_count ?? 0} فقط.`,
        `Only ${pkg.available_inventory_count ?? 0} available.`,
      );
    default:
      return null;
  }
}

function stepPackageQuantity(pkg: CustomerCardCatalogItem, delta: number) {
  const min = Math.max(1, pkg.min_purchase_quantity ?? 1);
  const max = Math.max(min, pkg.max_purchase_quantity ?? 20);
  const ceiling =
    typeof pkg.available_inventory_count === 'number'
      ? Math.min(max, Math.max(min, pkg.available_inventory_count))
      : max;
  const validation = getPackageQtyValidation(pkg);
  const current = validation.valid && validation.value !== null ? validation.value : min;
  const next = Math.max(min, Math.min(ceiling, current + delta));
  setRawQuantity(pkg.package_id, String(next));
}

function getPackageTotalPreview(pkg: CustomerCardCatalogItem): string {
  const validation = getPackageQtyValidation(pkg);
  const qty = validation.valid && validation.value !== null ? validation.value : 1;
  return multiplyDecimalMoney(pkg.price_amount, qty);
}

function getPackageBalanceAfterPreview(pkg: CustomerCardCatalogItem): string {
  return subtractDecimalMoney(walletBalance.value, getPackageTotalPreview(pkg));
}

function formatValidity(seconds: number): string {
  if (!seconds || seconds <= 0) return t('مفتوحة', 'Flexible');
  const days = Math.floor(seconds / 86400);
  if (days >= 1) return props.locale === 'ar' ? `${days} يوم` : `${days}d`;
  const hours = Math.max(1, Math.floor(seconds / 3600));
  return props.locale === 'ar' ? `${hours} ساعة` : `${hours}h`;
}

function formatSpeed(downKbps?: number | null, upKbps?: number | null): string {
  if (!downKbps && !upKbps) return t('سرعة الشبكة المتاحة', 'Standard Network Speed');
  const fmt = (kbps: number) =>
    kbps >= 1000 ? `${(kbps / 1000).toFixed(kbps % 1000 === 0 ? 0 : 1)} Mbps` : `${kbps} Kbps`;
  if (downKbps && upKbps) return `${fmt(downKbps)} ↓ / ${fmt(upKbps)} ↑`;
  if (downKbps) return `${fmt(downKbps)} ↓`;
  return `${fmt(upKbps ?? 0)} ↑`;
}

function maskCredential(value: string): string {
  if (!value) return '••••••••';
  if (value.length <= 4) return '••••';
  return `${'•'.repeat(Math.max(4, value.length - 4))}${value.slice(-4)}`;
}

function toggleRevealVoucher(voucherId: number) {
  revealedVoucherIds.value = {
    ...revealedVoucherIds.value,
    [voucherId]: !revealedVoucherIds.value[voucherId],
  };
}

function handleApiError(err: unknown, fallbackAr: string, fallbackEn: string) {
  if (err instanceof ApiRequestError) {
    if (err.status === 401 || err.status === 403) {
      const msg = t(
        'انتهت صلاحية الجلسة أو ليس لديك صلاحية للوصول إلى هذا المورد (401/403). يرجى تسجيل الدخول مجددًا.',
        'Your session expired or access was denied (401/403). Please sign in again.',
      );
      unauthorizedError.value = msg;
      error.value = msg;
      return;
    }
    error.value = err.message;
    return;
  }
  error.value = t(fallbackAr, fallbackEn);
}

async function syncAll() {
  loading.value = true;
  error.value = null;
  unauthorizedError.value = null;
  try {
    const [dash, cat, purch, tx, rech, mod] = await Promise.all([
      fetchCustomerDashboard(props.authToken),
      fetchCustomerCardsCatalog(props.authToken),
      fetchCustomerPurchases(props.authToken),
      fetchCustomerWalletTransactions(props.authToken),
      fetchCustomerRechargeRequests(props.authToken),
      fetchCustomerModificationRequests(props.authToken),
    ]);
    dashboard.value = dash;
    catalog.value = Array.isArray(cat?.cards) ? cat.cards : [];
    purchases.value = Array.isArray(purch?.purchases) ? purch.purchases : [];
    transactions.value = Array.isArray(tx?.transactions) ? tx.transactions : [];
    rechargeRequests.value = Array.isArray(rech?.recharge_requests) ? rech.recharge_requests : [];
    modificationRequests.value = Array.isArray(mod?.modification_requests)
      ? mod.modification_requests
      : [];
  } catch (err) {
    handleApiError(err, 'تعذر تحميل بيانات بوابة العميل.', 'Failed to load customer portal data.');
  } finally {
    loading.value = false;
  }
}

async function openCardDetail(pkg: CustomerCardCatalogItem) {
  detailPackage.value = pkg;
  error.value = null;
  try {
    const res = await fetchCustomerCardDetail(props.authToken, pkg.package_id);
    if (res?.card) detailPackage.value = res.card;
  } catch (err) {
    if (err instanceof ApiRequestError && (err.status === 401 || err.status === 403)) {
      handleApiError(err, 'غير مصرح.', 'Unauthorized.');
    }
  }
}

async function openPurchaseDetail(item: CustomerPurchaseItem) {
  selectedPurchaseDetail.value = item;
  revealedVoucherIds.value = {
    ...revealedVoucherIds.value,
    [item.card.voucher_id]: true,
  };
  error.value = null;
  try {
    const res = await fetchCustomerPurchaseDetail(props.authToken, item.id);
    if (res?.purchase) selectedPurchaseDetail.value = res.purchase;
  } catch (err) {
    if (err instanceof ApiRequestError && (err.status === 401 || err.status === 403)) {
      handleApiError(err, 'غير مصرح.', 'Unauthorized.');
    }
  }
}

async function copyCardCode(code: string) {
  try {
    if (typeof navigator !== 'undefined' && navigator.clipboard?.writeText) {
      await navigator.clipboard.writeText(code);
      notice.value = t('تم نسخ رمز الكرت بأمان.', 'Card code copied securely.');
    }
  } catch {
    // Ignore clipboard restrictions in non-secure contexts
  }
}

function openPurchaseConfirm(pkg: CustomerCardCatalogItem) {
  if (!isPackageAvailable(pkg)) return;
  const validation = getPackageQtyValidation(pkg);
  if (!validation.valid || validation.value === null) return;

  selectedPackage.value = pkg;
  selectedQuantity.value = validation.value;
  detailPackage.value = null;
  purchaseFailureMessage.value = null;
  error.value = null;
  notice.value = null;
  checkoutOpen.value = true;
}

async function handlePurchaseCompleted(result: CustomerPurchaseResult) {
  checkoutOpen.value = false;
  selectedPackage.value = null;
  latestPurchaseResult.value = result;
  revealedVoucherIds.value = {};
  const count = result.cards?.length ?? result.purchases?.length ?? 1;
  notice.value = t(
    `تم شراء وتخصيص ${count} كرت إنترنت بنجاح وخصم القيمة من محفظتك.`,
    `Successfully purchased and allocated ${count} internet card(s) from your wallet.`,
  );
  await syncAll();
}

function handleCheckoutUnauthorized(payload: { status: number; message: string }) {
  unauthorizedError.value = payload.message;
  error.value = payload.message;
}

function handleRequestRechargeFromCheckout() {
  checkoutOpen.value = false;
  selectedPackage.value = null;
  activeTab.value = 'recharges';
}

async function handleSubmitRecharge() {
  if (busy.value) return;
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    await submitCustomerRechargeRequest(
      props.authToken,
      {
        requested_amount: rechargeAmount.value.trim(),
        payment_method: rechargeMethod.value,
        payment_reference: rechargeReference.value.trim(),
        customer_notes: rechargeNotes.value.trim() || undefined,
      },
      rechargeFiles.value,
    );
    rechargeFiles.value = [];
    if (rechargeFileInput.value) rechargeFileInput.value.value = '';
    rechargeAmount.value = '';
    rechargeReference.value = '';
    rechargeNotes.value = '';
    notice.value = t(
      'تم إرسال طلب شحن المحفظة بنجاح. لن يزداد الرصيد إلا بعد مراجعة واعتماد الإدارة.',
      'Wallet recharge request submitted. Your balance updates only after administrative verification and approval.',
    );
    await syncAll();
  } catch (err) {
    handleApiError(err, 'تعذر إرسال طلب الشحن.', 'Failed to submit recharge request.');
  } finally {
    busy.value = false;
  }
}

function setRechargeFiles(event: Event) {
  const input = event.target as HTMLInputElement;
  rechargeFiles.value = Array.from(input.files ?? []);
}
async function uploadRechargeFiles(requestId: number, event: Event) {
  const input = event.target as HTMLInputElement;
  const files = Array.from(input.files ?? []);
  if (busy.value || files.length === 0) return;
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    await uploadCustomerRechargeEvidence(props.authToken, requestId, files);
    notice.value = t('تم رفع إثبات الدفع.', 'Payment evidence uploaded.');
    await syncAll();
  } catch (err) {
    handleApiError(err, 'تعذر رفع الإثبات.', 'Unable to upload evidence.');
  } finally {
    input.value = '';
    busy.value = false;
  }
}
async function downloadCustomerEvidence(requestId: number, evidence: RechargeEvidenceItem) {
  if (busy.value) return;
  busy.value = true;
  error.value = null;
  try {
    await downloadRechargeEvidence(props.authToken, requestId, evidence, 'customer');
  } catch (err) {
    handleApiError(err, 'تعذر تنزيل الإثبات.', 'Unable to download evidence.');
  } finally {
    busy.value = false;
  }
}
async function confirmRechargeAction() {
  const action = pendingRechargeAction.value;
  if (!action || busy.value) return;
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    if (action.evidence) {
      await deleteCustomerRechargeEvidence(props.authToken, action.requestId, action.evidence.uuid);
      notice.value = t('تم حذف الإثبات.', 'Evidence removed.');
    } else {
      await cancelCustomerRechargeRequest(props.authToken, action.requestId);
      notice.value = t('تم إلغاء الطلب.', 'Recharge request cancelled.');
    }
    pendingRechargeAction.value = null;
    await syncAll();
  } catch (err) {
    handleApiError(err, 'تعذر تعديل طلب الشحن.', 'Unable to update recharge request.');
  } finally {
    busy.value = false;
  }
}

async function sendEmailVerification() {
  if (busy.value) return;
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    const result = await requestCustomerEmailVerification(props.authToken);
    if (!result.sent) throw new Error('EMAIL_DELIVERY_FAILED');
    emailVerificationToken.value = '';
    notice.value = t(
      'تم إرسال رمز التحقق إلى بريدك. صالح لمدة 30 دقيقة.',
      'Verification token sent to your email. It expires in 30 minutes.',
    );
  } catch {
    error.value = t(
      'تعذر إرسال رمز البريد. تحقق من إعدادات الإرسال مع الإدارة.',
      'Unable to send the token. Contact administration about email delivery.',
    );
  } finally {
    busy.value = false;
  }
}

async function verifyEmail() {
  if (busy.value) return;
  busy.value = true;
  notice.value = null;
  error.value = null;
  try {
    const result = await confirmCustomerEmailVerification(
      props.authToken,
      emailVerificationToken.value.trim(),
    );
    if (!result.verified) throw new Error('EMAIL_VERIFICATION_FAILED');
    emailVerificationToken.value = '';
    await syncAll();
    notice.value = t('تم التحقق من بريدك الإلكتروني.', 'Your email address has been verified.');
  } catch {
    error.value = t(
      'رمز التحقق غير صالح أو منتهي الصلاحية.',
      'Verification failed. The token may be invalid or expired.',
    );
  } finally {
    busy.value = false;
  }
}

async function handleSubmitModification() {
  if (busy.value) return;
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    await submitCustomerModificationRequest(props.authToken, {
      requested_name: modName.value.trim() || undefined,
      requested_email: modEmail.value.trim() || undefined,
      requested_phone: modPhone.value.trim() || undefined,
      requested_address: modAddress.value.trim() || undefined,
      reason: modReason.value.trim(),
    });
    modName.value = '';
    modEmail.value = '';
    modPhone.value = '';
    modAddress.value = '';
    modReason.value = '';
    notice.value = t(
      'تم إرسال طلب تعديل بيانات الحساب للمراجعة الإدارية.',
      'Account modification request submitted for administrative review.',
    );
    await syncAll();
  } catch (err) {
    handleApiError(err, 'تعذر إرسال طلب التعديل.', 'Failed to submit modification request.');
  } finally {
    busy.value = false;
  }
}

async function handleChangePassword() {
  if (busy.value) return;
  if (!meetsAccountPasswordPolicy(newPassword.value, 12)) {
    error.value = t(
      'يجب أن تكون كلمة المرور الجديدة من 12 إلى 128 حرفًا وتتضمن رقمًا ورمزًا خاصًا.',
      'Use 12–128 characters, including a number and a symbol.',
    );
    return;
  }
  if (newPassword.value !== confirmPassword.value) {
    error.value = t('كلمتا المرور الجديدتان غير متطابقتين.', 'New passwords do not match.');
    return;
  }
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    await changeCustomerPassword(props.authToken, {
      current_password: currentPassword.value,
      new_password: newPassword.value,
    });
    currentPassword.value = '';
    newPassword.value = '';
    confirmPassword.value = '';
    notice.value = t('تم تحديث كلمة المرور بنجاح.', 'Password updated successfully.');
  } catch (err) {
    handleApiError(err, 'تعذر تحديث كلمة المرور.', 'Failed to update password.');
  } finally {
    busy.value = false;
  }
}

onMounted(() => {
  void syncAll();
});
</script>

<template>
  <section
    class="space-y-6"
    :dir="props.locale === 'ar' ? 'rtl' : 'ltr'"
    data-testid="customer-portal"
  >
    <div
      class="relative overflow-hidden rounded-2xl border border-slate-200 p-5 shadow-sm"
      data-testid="customer-brand-banner"
    >
      <img
        :src="themeBackgroundUrl"
        :alt="t('خلفية تجوال واي فاي', 'Wi-Fi Roam backdrop')"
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
      <div class="relative z-10 flex flex-wrap items-center justify-between gap-3">
        <div class="flex items-center gap-3">
          <div
            class="wr-logo-frame hidden h-12 w-12 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-teal-200 p-1 shadow-xs sm:flex"
          >
            <img
              :src="BRANDING_ASSETS.logo"
              :alt="t('شعار تجوال واي فاي', 'Wi-Fi Roam Logo')"
              class="h-full w-full object-contain"
            />
          </div>
          <div>
            <h2 class="text-xl font-bold" :class="isNightMode ? 'text-white' : 'text-slate-900'">
              {{ t('بوابة العميل والمحفظة', 'Customer Portal & Wallet') }}
            </h2>
            <p class="mt-1 text-sm" :class="isNightMode ? 'text-slate-100' : 'text-slate-700'">
              {{
                t(
                  'اشحن محفظتك المقيدة عبر الإدارة واشترِ كروت تجوال واي فاي فورًا لاستخدامها عبر الشبكات المشاركة.',
                  'Fund your restricted internal wallet via administration and purchase roaming Wi-Fi cards instantly.',
                )
              }}
            </p>
          </div>
        </div>
        <UiButton variant="secondary" :disabled="loading" @click="syncAll">
          <RefreshCw class="h-4 w-4" :class="{ 'animate-spin': loading }" aria-hidden="true" />
          {{ t('تحديث البيانات', 'Refresh') }}
        </UiButton>
      </div>
    </div>

    <!-- Navigation Tabs -->
    <div class="flex flex-wrap gap-2 border-b border-slate-200 pb-3" role="tablist">
      <button
        v-for="tab in tabs"
        :key="tab.id"
        type="button"
        role="tab"
        :aria-selected="activeTab === tab.id"
        :data-testid="`customer-tab-${tab.id}`"
        class="inline-flex min-h-11 items-center gap-2 rounded-lg px-3.5 py-2 text-sm font-medium transition-colors"
        :class="
          activeTab === tab.id
            ? 'bg-wr-primary text-white shadow-xs'
            : 'border border-slate-200 bg-white text-slate-700 hover:bg-slate-50'
        "
        @click="activeTab = tab.id"
      >
        <component :is="tab.icon" class="h-4 w-4 shrink-0" aria-hidden="true" />
        <span>{{ tab.label }}</span>
      </button>
    </div>

    <!-- Dedicated Unauthorized Banner (401/403) -->
    <div
      v-if="unauthorizedError"
      data-testid="unauthorized-banner"
      class="flex items-start gap-3 rounded-xl border border-rose-300 bg-rose-50 p-4 text-sm text-rose-900"
      role="alert"
    >
      <ShieldAlert class="mt-0.5 h-5 w-5 shrink-0 text-rose-700" aria-hidden="true" />
      <div class="space-y-1">
        <div class="font-semibold">
          {{
            t(
              'مطلوب إعادة المصادقة أو صلاحية غير كافية',
              'Re-Authentication Required or Unauthorized',
            )
          }}
        </div>
        <p class="text-xs text-rose-800">{{ unauthorizedError }}</p>
      </div>
    </div>

    <UiAlert v-else-if="error" tone="danger" :message="error" />
    <UiAlert v-if="notice" tone="success" :message="notice" />

    <!-- TAB 1: DASHBOARD -->
    <div v-if="activeTab === 'dashboard'" class="space-y-6">
      <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <MetricTile
          :label="t('رصيد المحفظة المتاح', 'Available Wallet Balance')"
          :value="formatMoney(walletBalance, currencyCode)"
          tone="primary"
        />
        <MetricTile
          :label="t('الكروت المشتراة', 'Purchased Cards')"
          :value="String(dashboard?.counts.purchased_cards ?? purchases.length)"
          tone="neutral"
        />
        <MetricTile
          :label="t('طلبات الشحن المعلقة', 'Pending Recharges')"
          :value="String(dashboard?.counts.pending_recharge_requests ?? 0)"
          tone="warning"
        />
        <MetricTile
          :label="t('طلبات التعديل المعلقة', 'Pending Profile Requests')"
          :value="String(dashboard?.counts.pending_modification_requests ?? 0)"
          tone="neutral"
        />
      </div>

      <UiAlert
        tone="info"
        :title="t('سياسة المحفظة المقيدة', 'Restricted Wallet Policy')"
        :message="
          t(
            'المحفظة الداخلية مخصصة فقط لشراء كروت الإنترنت من منصة تجوال واي فاي، ولا تدعم السحب النقدي أو التحويل للآخرين.',
            'Your internal wallet is strictly restricted to purchasing WiFiRoam internet cards. Withdrawals and peer transfers are not permitted.',
          )
        "
      />

      <div class="flex flex-wrap gap-3">
        <UiButton variant="primary" @click="activeTab = 'catalog'">
          <ShoppingBag class="h-4 w-4" aria-hidden="true" />
          {{ t('تصفح وشراء كرت جديد', 'Browse & Buy Card') }}
        </UiButton>
        <UiButton variant="secondary" @click="activeTab = 'recharges'">
          <CreditCard class="h-4 w-4" aria-hidden="true" />
          {{ t('تقديم طلب شحن محفظة', 'Request Wallet Recharge') }}
        </UiButton>
      </div>
    </div>

    <!-- TAB 2: AVAILABLE CARDS CATALOG & PURCHASE -->
    <div v-else-if="activeTab === 'catalog'" class="space-y-6">
      <!-- Authoritative Validity Start Policy Banner -->
      <div
        data-testid="catalog-validity-notice"
        class="flex items-start gap-3 rounded-xl border border-teal-200 bg-teal-50/70 p-4 text-xs text-teal-900"
      >
        <Clock class="mt-0.5 h-4 w-4 shrink-0 text-teal-700" aria-hidden="true" />
        <div class="space-y-1">
          <div class="font-semibold">
            {{ t('ملاحظة مهمة حول صلاحية الكروت', 'Important Card Validity Policy') }}
          </div>
          <p>
            {{
              t(
                'تبدأ مدة صلاحية الكرت فقط عند أول مصادقة ناجحة ومصرح بها على إحدى الشبكات المشاركة، ولا تُحتسب منذ لحظة الشراء. كما يتصل كل كرت بجهاز واحد في نفس الوقت.',
                'Card validity starts only at the first successful authorized network authentication, never at purchase time. Each card supports one active device session at a time.',
              )
            }}
          </p>
        </div>
      </div>

      <!-- Purchase Result Banner (Multi-Card with Masked Credentials by Default) -->
      <BaseCard
        v-if="latestPurchaseResult && latestOrderCards.length > 0"
        :title="
          latestOrderCards.length > 1
            ? t(
                `تم تخصيص ${latestOrderCards.length} كروت إنترنت بنجاح`,
                `${latestOrderCards.length} Internet Cards Allocated Successfully`,
              )
            : t('تم تخصيص كرت الإنترنت بنجاح', 'Internet Card Allocated Successfully')
        "
        data-testid="purchase-success-card"
      >
        <div class="space-y-4">
          <div class="grid gap-3 text-xs sm:grid-cols-3">
            <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
              <div class="text-slate-500">{{ t('إجمالي المبلغ المخصوم', 'Total Charged') }}</div>
              <strong class="wr-num mt-1 block text-base text-slate-900" dir="ltr">
                {{
                  formatMoney(latestOrderTotalCharged, latestPurchaseResult.wallet.currency_code)
                }}
              </strong>
            </div>
            <div class="rounded-lg border border-slate-200 bg-slate-50 p-3">
              <div class="text-slate-500">{{ t('الرصيد قبل الشراء', 'Balance Before') }}</div>
              <strong class="wr-num mt-1 block text-base text-slate-900" dir="ltr">
                {{
                  formatMoney(
                    latestPurchaseResult.wallet.balance_before ?? walletBalance,
                    latestPurchaseResult.wallet.currency_code,
                  )
                }}
              </strong>
            </div>
            <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3">
              <div class="text-emerald-800">{{ t('الرصيد بعد الشراء', 'Balance After') }}</div>
              <strong class="wr-num mt-1 block text-base text-emerald-900" dir="ltr">
                {{
                  formatMoney(
                    latestPurchaseResult.wallet.balance_after ??
                      latestPurchaseResult.wallet.balance,
                    latestPurchaseResult.wallet.currency_code,
                  )
                }}
              </strong>
            </div>
          </div>

          <p class="text-xs text-slate-600">
            {{
              t(
                'تم إخفاء رموز الكروت افتراضيًا لحماية بيانات الدخول. اضغط «إظهار» لعرض الرمز أو «نسخ» لنسخه مباشرة.',
                'Card credentials are masked by default for your protection. Click Reveal to view or Copy to copy directly.',
              )
            }}
          </p>

          <div class="grid gap-3 sm:grid-cols-2" data-testid="allocated-cards-list">
            <div
              v-for="(card, idx) in latestOrderCards"
              :key="card.voucher_id"
              :data-testid="`allocated-card-${card.voucher_id}`"
              data-sensitive="true"
              class="rounded-xl border border-teal-200 bg-teal-50/50 p-4"
            >
              <div class="flex items-center justify-between gap-2">
                <span class="text-xs font-semibold text-teal-900">
                  {{ t(`كرت #${idx + 1}`, `Card #${idx + 1}`) }}
                </span>
                <StatusBadge :status="card.status" />
              </div>
              <div class="mt-2 space-y-2">
                <div>
                  <div class="text-xs text-slate-600">
                    {{ t('رمز / اسم مستخدم الكرت', 'Card Code / Username') }}
                  </div>
                  <div
                    class="wr-num mt-0.5 font-mono text-base font-bold text-slate-900"
                    dir="ltr"
                    :data-testid="`allocated-card-username-${card.voucher_id}`"
                  >
                    {{
                      revealedVoucherIds[card.voucher_id]
                        ? card.username
                        : maskCredential(card.username)
                    }}
                  </div>
                </div>
                <div v-if="card.password">
                  <div class="text-xs text-slate-600">{{ t('كلمة المرور', 'Password') }}</div>
                  <div
                    class="wr-num mt-0.5 font-mono text-base font-bold text-slate-900"
                    dir="ltr"
                    :data-testid="`allocated-card-password-${card.voucher_id}`"
                  >
                    {{ revealedVoucherIds[card.voucher_id] ? card.password : '••••••••' }}
                  </div>
                </div>
              </div>
              <div class="mt-3 flex flex-wrap gap-2">
                <UiButton
                  variant="secondary"
                  size="sm"
                  :data-testid="`reveal-card-${card.voucher_id}`"
                  @click="toggleRevealVoucher(card.voucher_id)"
                >
                  <EyeOff
                    v-if="revealedVoucherIds[card.voucher_id]"
                    class="h-3.5 w-3.5"
                    aria-hidden="true"
                  />
                  <Eye v-else class="h-3.5 w-3.5" aria-hidden="true" />
                  {{
                    revealedVoucherIds[card.voucher_id]
                      ? t('إخفاء', 'Hide')
                      : t('إظهار الرمز', 'Reveal Code')
                  }}
                </UiButton>
                <UiButton
                  variant="secondary"
                  size="sm"
                  :data-testid="`copy-card-${card.voucher_id}`"
                  @click="copyCardCode(card.username)"
                >
                  <Copy class="h-3.5 w-3.5" aria-hidden="true" />
                  {{ t('نسخ الرمز', 'Copy Code') }}
                </UiButton>
              </div>
            </div>
          </div>
        </div>
      </BaseCard>

      <!-- Purchase Failure State -->
      <BaseCard
        v-if="purchaseFailureMessage"
        :title="t('تعذر إتمام عملية الشراء', 'Card Purchase Could Not Be Completed')"
        data-testid="purchase-failure-card"
      >
        <div class="space-y-3">
          <p class="text-sm text-rose-700">{{ purchaseFailureMessage }}</p>
          <div class="flex flex-wrap gap-2">
            <UiButton variant="primary" size="sm" @click="activeTab = 'recharges'">
              <CreditCard class="h-4 w-4" aria-hidden="true" />
              {{ t('تقديم طلب شحن محفظة', 'Request Wallet Recharge') }}
            </UiButton>
            <UiButton variant="secondary" size="sm" @click="purchaseFailureMessage = null">
              {{ t('إغلاق', 'Dismiss') }}
            </UiButton>
          </div>
        </div>
      </BaseCard>

      <!-- Card Details View -->
      <BaseCard
        v-if="detailPackage"
        :title="`${t('تفاصيل باقة الكرت:', 'Card Package Details:')} ${props.locale === 'ar' ? detailPackage.name_ar : detailPackage.name_en}`"
        :subtitle="detailPackage.code"
        data-testid="card-detail-panel"
      >
        <div class="space-y-4">
          <p
            v-if="
              props.locale === 'ar' ? detailPackage.description_ar : detailPackage.description_en
            "
            class="text-sm text-slate-600"
          >
            {{
              props.locale === 'ar' ? detailPackage.description_ar : detailPackage.description_en
            }}
          </p>
          <div class="grid gap-3 text-xs sm:grid-cols-2 lg:grid-cols-5">
            <div class="rounded-lg bg-slate-50 p-3">
              <div class="text-slate-500">{{ t('السعر المعتمد', 'Authoritative Price') }}</div>
              <strong class="wr-num mt-1 block text-base text-wr-primary" dir="ltr">
                {{ formatMoney(detailPackage.price_amount, detailPackage.currency_code) }}
              </strong>
            </div>
            <div class="rounded-lg bg-slate-50 p-3">
              <div class="text-slate-500">{{ t('حصة البيانات', 'Data Quota') }}</div>
              <strong class="wr-num mt-1 block text-slate-900" dir="ltr">
                {{ formatDecimalGb(detailPackage.data_limit_bytes) }}
              </strong>
            </div>
            <div class="rounded-lg bg-slate-50 p-3">
              <div class="text-slate-500">{{ t('مدة الصلاحية', 'Validity Period') }}</div>
              <strong class="mt-1 block text-slate-900">
                {{ formatValidity(detailPackage.validity_duration_seconds) }}
              </strong>
            </div>
            <div class="rounded-lg bg-slate-50 p-3">
              <div class="text-slate-500">{{ t('السرعة', 'Speed') }}</div>
              <strong class="wr-num mt-1 block text-slate-900" dir="ltr">
                {{
                  formatSpeed(detailPackage.rate_limit_down_kbps, detailPackage.rate_limit_up_kbps)
                }}
              </strong>
            </div>
            <div class="rounded-lg bg-slate-50 p-3">
              <div class="text-slate-500">{{ t('حد الأجهزة / المخزون', 'Devices / Stock') }}</div>
              <strong class="mt-1 block text-slate-900">
                {{
                  t(
                    `جهاز واحد · متاح: ${detailPackage.available_inventory_count ?? 'نعم'}`,
                    `1 device · Stock: ${detailPackage.available_inventory_count ?? 'Available'}`,
                  )
                }}
              </strong>
            </div>
          </div>
          <div class="flex flex-wrap gap-2">
            <UiButton
              variant="primary"
              :disabled="!isPackageAvailable(detailPackage)"
              @click="openPurchaseConfirm(detailPackage)"
            >
              {{ t('شراء من المحفظة', 'Buy with Wallet') }}
            </UiButton>
            <UiButton variant="secondary" @click="detailPackage = null">
              {{ t('إغلاق التفاصيل', 'Close Details') }}
            </UiButton>
          </div>
        </div>
      </BaseCard>

      <!-- Catalog Search, Sort & Availability Toolbar -->
      <div
        data-testid="catalog-toolbar"
        class="grid gap-3 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-2 lg:grid-cols-4"
      >
        <div class="sm:col-span-2">
          <label for="catalog-search-input" class="mb-1 block text-xs font-medium text-slate-700">
            {{ t('البحث في الباقات', 'Search Packages') }}
          </label>
          <div class="relative">
            <Search
              class="pointer-events-none absolute top-1/2 h-4 w-4 -translate-y-1/2 text-slate-500 start-3"
              aria-hidden="true"
            />
            <input
              id="catalog-search-input"
              v-model="catalogSearch"
              type="search"
              data-testid="catalog-search-input"
              :placeholder="t('ابحث بالاسم أو الرمز…', 'Search by package name or code…')"
              class="min-h-11 w-full rounded-lg border border-slate-300 bg-white pe-3 ps-9 text-sm text-slate-900 placeholder:text-slate-500 focus:border-wr-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary/20"
            />
          </div>
        </div>
        <div>
          <UiSelect
            id="catalog-sort-select"
            v-model="catalogSort"
            :label="t('ترتيب حسب', 'Sort By')"
            :options="catalogSortOptions"
            data-testid="catalog-sort-select"
          />
        </div>
        <div>
          <UiSelect
            id="catalog-availability-filter"
            v-model="catalogAvailabilityFilter"
            :label="t('حالة التوفر', 'Availability')"
            :options="catalogAvailabilityOptions"
            data-testid="catalog-availability-filter"
          />
        </div>
      </div>

      <!-- Loading State -->
      <div
        v-if="loading && catalog.length === 0"
        data-testid="catalog-loading"
        class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3"
      >
        <div
          v-for="n in 3"
          :key="n"
          class="h-64 animate-pulse rounded-xl border border-slate-200 bg-slate-100"
        />
      </div>

      <!-- Catalog Grid -->
      <div v-else class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-testid="catalog-grid">
        <BaseCard
          v-for="pkg in filteredCatalog"
          :key="pkg.package_id"
          :title="props.locale === 'ar' ? pkg.name_ar : pkg.name_en"
          :subtitle="pkg.code"
          :data-testid="`catalog-card-${pkg.package_id}`"
        >
          <div class="space-y-3">
            <!-- Official Branded Tier Voucher Card Preview -->
            <BrandedVoucherCard
              :locale="props.locale"
              :code="pkg.code"
              :name-ar="pkg.name_ar"
              :name-en="pkg.name_en"
              :validity-seconds="pkg.validity_duration_seconds"
              :pill-text="formatDecimalGb(pkg.data_limit_bytes)"
              :primary-text="formatMoney(pkg.price_amount, pkg.currency_code)"
              :secondary-text="props.locale === 'ar' ? pkg.name_ar : pkg.name_en"
              :badge-text="formatValidity(pkg.validity_duration_seconds)"
              :serial-text="pkg.code"
            />
            <!-- Price + Availability Badge -->
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="wr-num text-2xl font-bold text-wr-primary" dir="ltr">
                {{ formatMoney(pkg.price_amount, pkg.currency_code) }}
              </div>
              <span
                :data-testid="`pkg-availability-${pkg.package_id}`"
                class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold"
                :class="
                  !isPackageAvailable(pkg)
                    ? 'bg-rose-100 text-rose-800'
                    : isPackageLowStock(pkg)
                      ? 'bg-amber-100 text-amber-900'
                      : 'bg-emerald-100 text-emerald-800'
                "
              >
                {{
                  !isPackageAvailable(pkg)
                    ? t('غير متاح', 'Unavailable')
                    : isPackageLowStock(pkg)
                      ? t(
                          `مخزون منخفض (${pkg.available_inventory_count})`,
                          `Low Stock (${pkg.available_inventory_count})`,
                        )
                      : typeof pkg.available_inventory_count === 'number'
                        ? t(
                            `متاح (${pkg.available_inventory_count})`,
                            `Available (${pkg.available_inventory_count})`,
                          )
                        : t('متاح للشراء', 'Available')
                }}
              </span>
            </div>

            <!-- Package Specs Grid -->
            <div class="grid grid-cols-2 gap-2 text-xs text-slate-600">
              <div class="rounded-lg bg-slate-50 p-2">
                <div>{{ t('البيانات', 'Data') }}</div>
                <strong class="wr-num text-slate-900" dir="ltr">
                  {{ formatDecimalGb(pkg.data_limit_bytes) }}
                </strong>
              </div>
              <div class="rounded-lg bg-slate-50 p-2">
                <div>{{ t('الصلاحية', 'Validity') }}</div>
                <strong class="text-slate-900">{{
                  formatValidity(pkg.validity_duration_seconds)
                }}</strong>
              </div>
              <div class="rounded-lg bg-slate-50 p-2">
                <div class="flex items-center gap-1">
                  <Gauge class="h-3.5 w-3.5 text-slate-500" aria-hidden="true" />
                  <span>{{ t('السرعة', 'Speed') }}</span>
                </div>
                <strong class="wr-num text-slate-900" dir="ltr">
                  {{ formatSpeed(pkg.rate_limit_down_kbps, pkg.rate_limit_up_kbps) }}
                </strong>
              </div>
              <div class="rounded-lg bg-slate-50 p-2">
                <div class="flex items-center gap-1">
                  <Smartphone class="h-3.5 w-3.5 text-slate-500" aria-hidden="true" />
                  <span>{{ t('الأجهزة', 'Devices') }}</span>
                </div>
                <strong class="text-slate-900">
                  {{
                    t(
                      `${pkg.max_concurrent_sessions ?? 1} جهاز نشط`,
                      `${pkg.max_concurrent_sessions ?? 1} active device`,
                    )
                  }}
                </strong>
              </div>
            </div>

            <!-- Quantity Selector & Live Total/Balance Preview -->
            <div class="space-y-2 rounded-lg border border-slate-200 bg-slate-50/60 p-2.5">
              <div class="flex items-center justify-between gap-2">
                <label
                  :for="`pkg-qty-input-${pkg.package_id}`"
                  class="text-xs font-medium text-slate-700"
                >
                  {{ t('الكمية', 'Quantity') }}
                </label>
                <div class="flex items-center gap-1.5" dir="ltr">
                  <button
                    type="button"
                    class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-md border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-40"
                    :disabled="!isPackageAvailable(pkg)"
                    :aria-label="t('تقليل الكمية', 'Decrease quantity')"
                    :data-testid="`pkg-qty-dec-${pkg.package_id}`"
                    @click="stepPackageQuantity(pkg, -1)"
                  >
                    <Minus class="h-3.5 w-3.5" aria-hidden="true" />
                  </button>
                  <input
                    :id="`pkg-qty-input-${pkg.package_id}`"
                    :value="getRawQuantity(pkg.package_id)"
                    type="text"
                    inputmode="numeric"
                    autocomplete="off"
                    :disabled="!isPackageAvailable(pkg)"
                    :aria-invalid="Boolean(getPackageQtyError(pkg))"
                    :data-testid="`pkg-qty-input-${pkg.package_id}`"
                    class="wr-num h-7 w-14 rounded-md border px-1.5 text-center text-xs font-semibold text-slate-900 focus:border-wr-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary/30"
                    :class="
                      getPackageQtyError(pkg)
                        ? 'border-rose-400 bg-rose-50'
                        : 'border-slate-300 bg-white'
                    "
                    @input="
                      setRawQuantity(pkg.package_id, ($event.target as HTMLInputElement).value)
                    "
                  />
                  <button
                    type="button"
                    class="inline-flex min-h-11 min-w-11 items-center justify-center rounded-md border border-slate-300 bg-white text-slate-700 hover:bg-slate-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-wr-primary focus-visible:ring-offset-1 disabled:opacity-40"
                    :disabled="!isPackageAvailable(pkg)"
                    :aria-label="t('زيادة الكمية', 'Increase quantity')"
                    :data-testid="`pkg-qty-inc-${pkg.package_id}`"
                    @click="stepPackageQuantity(pkg, 1)"
                  >
                    <Plus class="h-3.5 w-3.5" aria-hidden="true" />
                  </button>
                </div>
              </div>

              <p
                v-if="getPackageQtyError(pkg)"
                :data-testid="`pkg-qty-error-${pkg.package_id}`"
                class="text-xs font-medium text-rose-700"
                role="alert"
              >
                {{ getPackageQtyError(pkg) }}
              </p>

              <div v-else class="space-y-1 text-xs">
                <div class="flex items-center justify-between text-slate-600">
                  <span>{{ t('الإجمالي:', 'Total:') }}</span>
                  <strong
                    class="wr-num text-slate-900"
                    dir="ltr"
                    :data-testid="`pkg-total-${pkg.package_id}`"
                  >
                    {{ formatMoney(getPackageTotalPreview(pkg), pkg.currency_code) }}
                  </strong>
                </div>
                <div class="flex items-center justify-between text-slate-500">
                  <span>{{ t('الرصيد بعد الشراء:', 'Balance after:') }}</span>
                  <strong
                    class="wr-num"
                    :class="
                      compareDecimalMoney(walletBalance, getPackageTotalPreview(pkg)) < 0
                        ? 'text-rose-700'
                        : 'text-emerald-700'
                    "
                    dir="ltr"
                  >
                    {{ formatMoney(getPackageBalanceAfterPreview(pkg), currencyCode) }}
                  </strong>
                </div>
              </div>
            </div>

            <div class="flex gap-2">
              <UiButton
                variant="secondary"
                size="sm"
                :data-testid="`detail-pkg-${pkg.package_id}`"
                @click="openCardDetail(pkg)"
              >
                <Eye class="h-4 w-4" aria-hidden="true" />
                {{ t('التفاصيل', 'Details') }}
              </UiButton>
              <UiButton
                variant="primary"
                class="flex-1"
                :disabled="!isPackageAvailable(pkg) || Boolean(getPackageQtyError(pkg))"
                :data-testid="`buy-pkg-${pkg.package_id}`"
                @click="openPurchaseConfirm(pkg)"
              >
                {{ t('شراء من المحفظة', 'Buy with Wallet') }}
              </UiButton>
            </div>
          </div>
        </BaseCard>
      </div>

      <p
        v-if="!loading && filteredCatalog.length === 0"
        data-testid="catalog-empty-state"
        class="rounded-xl border border-dashed border-slate-300 bg-slate-50 p-6 text-center text-sm text-slate-500"
      >
        {{
          catalog.length === 0
            ? t(
                'لا توجد باقات كروت متاحة للشراء حاليًا.',
                'No internet card packages are currently available.',
              )
            : t(
                'لا توجد باقات مطابقة لمعايير البحث أو التصفية.',
                'No packages match your search or filter criteria.',
              )
        }}
      </p>
    </div>

    <!-- TAB 3: PURCHASED CARDS -->
    <div v-else-if="activeTab === 'cards'" class="space-y-4">
      <BaseCard
        v-if="selectedPurchaseDetail"
        :title="t('تفاصيل الكرت المشترى', 'Purchased Card Details')"
        :subtitle="
          props.locale === 'ar'
            ? selectedPurchaseDetail.package_name_ar
            : selectedPurchaseDetail.package_name_en
        "
        data-testid="purchased-card-detail-panel"
      >
        <div class="space-y-4">
          <div class="max-w-sm">
            <BrandedVoucherCard
              :locale="props.locale"
              :name-ar="selectedPurchaseDetail.package_name_ar"
              :name-en="selectedPurchaseDetail.package_name_en"
              :pill-text="formatDecimalGb(selectedPurchaseDetail.card.data_limit_bytes)"
              :primary-text="
                revealedVoucherIds[selectedPurchaseDetail.card.voucher_id]
                  ? selectedPurchaseDetail.card.username
                  : maskCredential(selectedPurchaseDetail.card.username)
              "
              :badge-text="selectedPurchaseDetail.card.status"
              :serial-text="`#${selectedPurchaseDetail.card.voucher_id}`"
              :mono-primary="true"
            />
          </div>
          <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-lg border border-teal-200 bg-teal-50 p-3" data-sensitive="true">
              <div class="text-xs text-teal-800">
                {{ t('رمز / اسم مستخدم الكرت', 'Card Code / Username') }}
              </div>
              <div class="wr-num mt-1 font-mono text-base font-bold text-slate-900" dir="ltr">
                {{
                  revealedVoucherIds[selectedPurchaseDetail.card.voucher_id]
                    ? selectedPurchaseDetail.card.username
                    : maskCredential(selectedPurchaseDetail.card.username)
                }}
              </div>
              <div class="mt-2 flex flex-wrap gap-1.5">
                <UiButton
                  variant="secondary"
                  size="sm"
                  @click="toggleRevealVoucher(selectedPurchaseDetail.card.voucher_id)"
                >
                  <EyeOff
                    v-if="revealedVoucherIds[selectedPurchaseDetail.card.voucher_id]"
                    class="h-3.5 w-3.5"
                    aria-hidden="true"
                  />
                  <Eye v-else class="h-3.5 w-3.5" aria-hidden="true" />
                  {{
                    revealedVoucherIds[selectedPurchaseDetail.card.voucher_id]
                      ? t('إخفاء', 'Hide')
                      : t('إظهار', 'Reveal')
                  }}
                </UiButton>
                <UiButton
                  variant="secondary"
                  size="sm"
                  @click="copyCardCode(selectedPurchaseDetail.card.username)"
                >
                  <Copy class="h-3.5 w-3.5" aria-hidden="true" />
                  {{ t('نسخ الرمز', 'Copy Code') }}
                </UiButton>
              </div>
            </div>
            <div
              v-if="selectedPurchaseDetail.card.password"
              class="rounded-lg bg-slate-50 p-3"
              data-sensitive="true"
            >
              <div class="text-xs text-slate-500">{{ t('كلمة المرور', 'Password') }}</div>
              <div class="wr-num mt-1 font-mono text-base font-bold text-slate-900" dir="ltr">
                {{
                  revealedVoucherIds[selectedPurchaseDetail.card.voucher_id]
                    ? selectedPurchaseDetail.card.password
                    : '••••••••'
                }}
              </div>
            </div>
            <div class="rounded-lg bg-slate-50 p-3">
              <div class="text-xs text-slate-500">
                {{ t('الرصيد المتبقي / الإجمالي', 'Remaining / Total Data') }}
              </div>
              <div class="wr-num mt-1 text-sm font-semibold text-slate-900" dir="ltr">
                {{ formatDecimalGb(selectedPurchaseDetail.card.remaining_bytes) }} /
                {{ formatDecimalGb(selectedPurchaseDetail.card.data_limit_bytes) }}
              </div>
              <div class="mt-1">
                <StatusBadge :status="selectedPurchaseDetail.card.status" />
              </div>
            </div>
            <div class="rounded-lg bg-slate-50 p-3">
              <div class="text-xs text-slate-500">{{ t('تفاصيل الشراء', 'Purchase Record') }}</div>
              <div class="wr-num mt-1 text-sm font-semibold text-slate-900" dir="ltr">
                {{ purchasePriceLabel(selectedPurchaseDetail) }}
              </div>
              <div
                v-if="selectedPurchaseDetail.wallet_transaction_id !== null"
                class="wr-num mt-1 text-xs text-slate-500"
                dir="ltr"
              >
                TX #{{ selectedPurchaseDetail.wallet_transaction_id }}
              </div>
            </div>
          </div>
          <UiButton variant="secondary" size="sm" @click="selectedPurchaseDetail = null">
            {{ t('إغلاق التفاصيل', 'Close Details') }}
          </UiButton>
        </div>
      </BaseCard>

      <BaseCard :title="t('سجل الكروت المشتراة', 'My Purchased Internet Cards')">
        <div v-if="purchases.length === 0" class="text-sm text-slate-500">
          {{
            t('لم تقم بشراء أي كروت إنترنت بعد.', 'You have not purchased any internet cards yet.')
          }}
        </div>
        <div v-else class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-start text-xs font-semibold text-slate-600">
              <tr>
                <th class="px-3 py-2 text-start">{{ t('الباقة', 'Package') }}</th>
                <th class="px-3 py-2 text-start">{{ t('رمز الكرت', 'Card Code') }}</th>
                <th class="px-3 py-2 text-start">{{ t('المتبقي', 'Remaining') }}</th>
                <th class="px-3 py-2 text-start">{{ t('السعر', 'Price') }}</th>
                <th class="px-3 py-2 text-start">{{ t('الحالة', 'Status') }}</th>
                <th class="px-3 py-2 text-start">{{ t('تاريخ الشراء', 'Purchased At') }}</th>
                <th class="px-3 py-2 text-start">{{ t('التفاصيل', 'Details') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="item in purchases" :key="item.id">
                <td class="px-3 py-2.5 font-medium text-slate-900">
                  {{ props.locale === 'ar' ? item.package_name_ar : item.package_name_en }}
                </td>
                <td
                  class="wr-num px-3 py-2.5 font-mono text-slate-900"
                  dir="ltr"
                  data-sensitive="true"
                >
                  {{
                    revealedVoucherIds[item.card.voucher_id]
                      ? item.card.username
                      : maskCredential(item.card.username)
                  }}
                </td>
                <td class="wr-num px-3 py-2.5 text-slate-700" dir="ltr">
                  {{ formatDecimalGb(item.card.remaining_bytes) }}
                </td>
                <td class="wr-num px-3 py-2.5 text-slate-700" dir="ltr">
                  {{ purchasePriceLabel(item) }}
                </td>
                <td class="px-3 py-2.5">
                  <StatusBadge :status="item.card.status" />
                </td>
                <td class="wr-num px-3 py-2.5 text-xs text-slate-500" dir="ltr">
                  {{
                    item.purchased_at_utc
                      ? formatDateTime(item.purchased_at_utc, props.locale)
                      : '—'
                  }}
                </td>
                <td class="px-3 py-2.5">
                  <UiButton
                    variant="secondary"
                    size="sm"
                    :data-testid="`view-purchase-${item.id}`"
                    @click="openPurchaseDetail(item)"
                  >
                    {{ t('عرض', 'View') }}
                  </UiButton>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </BaseCard>
    </div>

    <!-- TAB 4: WALLET & TRANSACTIONS -->
    <div v-else-if="activeTab === 'wallet'" class="space-y-4">
      <BaseCard :title="t('حركات المحفظة الداخلية', 'Wallet Transaction History')">
        <div
          class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-lg bg-slate-50 p-3"
        >
          <span class="text-sm text-slate-600">{{
            t('الرصيد المتاح حاليًا:', 'Current Available Balance:')
          }}</span>
          <span class="wr-num text-xl font-bold text-wr-primary" dir="ltr">
            {{ formatMoney(walletBalance, currencyCode) }}
          </span>
        </div>
        <div class="mb-4 max-w-xs">
          <UiSelect
            id="customerportal-tx-filter"
            v-model="txDirectionFilter"
            :label="t('تصفية الحركات', 'Filter Transactions')"
            :options="txDirectionOptions"
          />
        </div>
        <div v-if="filteredTransactions.length === 0" class="text-sm text-slate-500">
          {{ t('لا توجد حركات مالية على المحفظة بعد.', 'No wallet transactions recorded yet.') }}
        </div>
        <div v-else class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-xs font-semibold text-slate-600">
              <tr>
                <th class="px-3 py-2 text-start">{{ t('النوع', 'Type') }}</th>
                <th class="px-3 py-2 text-start">{{ t('المبلغ', 'Amount') }}</th>
                <th class="px-3 py-2 text-start">{{ t('الرصيد بعد', 'Balance After') }}</th>
                <th class="px-3 py-2 text-start">{{ t('المرجع', 'Reference') }}</th>
                <th class="px-3 py-2 text-start">{{ t('التاريخ', 'Date') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="tx in filteredTransactions" :key="tx.id">
                <td class="px-3 py-2.5 font-medium text-slate-800">{{ tx.transaction_type }}</td>
                <td
                  class="wr-num px-3 py-2.5 font-semibold"
                  :class="tx.direction === 'CREDIT' ? 'text-emerald-700' : 'text-rose-700'"
                  dir="ltr"
                >
                  {{ tx.direction === 'CREDIT' ? '+' : '-'
                  }}{{ formatMoney(tx.amount, tx.currency_code) }}
                </td>
                <td class="wr-num px-3 py-2.5 text-slate-700" dir="ltr">
                  {{ formatMoney(tx.balance_after, tx.currency_code) }}
                </td>
                <td class="px-3 py-2.5 text-xs text-slate-600">
                  {{ tx.reference_id || tx.id }}
                </td>
                <td class="wr-num px-3 py-2.5 text-xs text-slate-500" dir="ltr">
                  {{ formatDateTime(tx.created_at, props.locale) }}
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </BaseCard>
    </div>

    <!-- TAB 5: RECHARGE REQUESTS -->
    <div v-else-if="activeTab === 'recharges'" class="grid gap-6 lg:grid-cols-2">
      <BaseCard :title="t('تقديم طلب شحن محفظة', 'Submit Wallet Recharge Request')">
        <form class="space-y-4" @submit.prevent="handleSubmitRecharge">
          <UiInput
            id="customerportal-f-1"
            v-model="rechargeAmount"
            :label="t('المبلغ المطلوب', 'Requested Amount')"
            placeholder="2000"
            required
          />
          <UiSelect
            id="customerportal-f-2"
            v-model="rechargeMethod"
            :label="t('طريقة الدفع / التحويل', 'Payment Method')"
            :options="rechargeMethodOptions"
          />
          <UiInput
            id="customerportal-f-3"
            v-model="rechargeReference"
            :label="t('رقم المرجع أو السند', 'Transfer / Receipt Reference')"
            placeholder="REF-123456"
            required
          />
          <UiInput
            id="customerportal-f-4"
            v-model="rechargeNotes"
            :label="t('ملاحظات إضافية (اختياري)', 'Additional Notes (Optional)')"
          />
          <div class="space-y-1">
            <label for="recharge-evidence-files" class="block text-sm font-medium text-slate-700">
              {{ t('إثبات الدفع', 'Payment evidence') }}
            </label>
            <input
              id="recharge-evidence-files"
              ref="rechargeFileInput"
              type="file"
              multiple
              :accept="customerEvidenceAccept"
              :disabled="busy"
              data-testid="recharge-evidence-files"
              class="block w-full text-sm"
              @change="setRechargeFiles"
            />
            <p class="text-xs text-slate-500">
              {{
                t(
                  'ارفع صورة أو PDF لإثبات التحويل. يمكنك إضافة الملف للطلب المعلق لاحقاً. لا تتم إضافة الرصيد قبل اعتماد الإدارة.',
                  'Upload an image or PDF as proof of payment. You may attach it to a pending request later. Funds are credited only after administrative approval.',
                )
              }}
            </p>
          </div>
          <UiButton
            type="submit"
            variant="primary"
            :disabled="busy"
            data-testid="submit-recharge-btn"
          >
            {{
              busy
                ? t('جاري الإرسال…', 'Submitting…')
                : t('إرسال طلب الشحن', 'Submit Recharge Request')
            }}
          </UiButton>
        </form>
      </BaseCard>

      <BaseCard :title="t('سجل طلبات الشحن', 'Recharge Request History')">
        <div v-if="rechargeRequests.length === 0" class="text-sm text-slate-500">
          {{ t('لا توجد طلبات شحن سابقة.', 'No recharge requests submitted yet.') }}
        </div>
        <div v-else class="space-y-3">
          <div
            v-for="req in rechargeRequests"
            :key="req.id"
            class="rounded-lg border border-slate-200 p-3 text-sm"
          >
            <div class="flex items-center justify-between gap-2">
              <strong class="wr-num text-slate-900" dir="ltr">
                {{ formatMoney(req.requested_amount, req.currency_code) }}
              </strong>
              <StatusBadge :status="req.status" />
            </div>
            <div class="mt-1 text-xs text-slate-600">
              {{ req.payment_method }} ·
              <span class="wr-num" dir="ltr">{{ req.payment_reference }}</span>
            </div>
            <div v-if="req.approved_amount" class="mt-1 text-xs text-emerald-700">
              {{ t('المبلغ المعتمد:', 'Approved amount:') }}
              <strong class="wr-num" dir="ltr">{{
                formatMoney(req.approved_amount, req.currency_code)
              }}</strong>
              <span v-if="req.reviewed_at_utc" class="ms-1 text-slate-500" dir="ltr">
                ({{ formatDateTime(req.reviewed_at_utc, props.locale) }})
              </span>
            </div>
            <div v-if="req.review_notes" class="mt-1 text-xs text-slate-500">
              {{ t('ملاحظة المراجع:', 'Reviewer note:') }} {{ req.review_notes }}
            </div>
            <p
              v-if="req.evidence_required && !req.evidences?.length && req.status === 'PENDING'"
              class="mt-2 text-xs font-medium text-amber-700"
            >
              {{
                t(
                  'يتطلب هذا الطلب إثبات دفع قبل الاعتماد.',
                  'Evidence is required before approval.',
                )
              }}
            </p>
            <ul v-if="req.evidences?.length" class="mt-2 space-y-2">
              <li
                v-for="evidence in req.evidences"
                :key="evidence.uuid"
                class="flex flex-wrap items-center gap-2"
              >
                <span class="min-w-0 break-all">{{ evidence.original_filename }}</span>
                <UiButton
                  size="sm"
                  variant="secondary"
                  :disabled="busy"
                  @click="downloadCustomerEvidence(req.id, evidence)"
                >
                  {{ t('تنزيل', 'Download') }}
                </UiButton>
                <UiButton
                  v-if="req.status === 'PENDING' && !evidence.is_locked"
                  size="sm"
                  variant="danger"
                  :disabled="busy"
                  @click="pendingRechargeAction = { requestId: req.id, evidence }"
                >
                  {{ t('حذف الإثبات', 'Remove evidence') }}
                </UiButton>
              </li>
            </ul>
            <div v-if="req.status === 'PENDING'" class="mt-3 space-y-2">
              <label :for="`recharge-add-${req.id}`" class="block text-xs font-medium">
                {{ t('إضافة إثبات دفع', 'Add payment evidence') }}
              </label>
              <input
                :id="`recharge-add-${req.id}`"
                type="file"
                multiple
                :accept="customerEvidenceAccept"
                :disabled="busy"
                class="block w-full text-xs"
                @change="uploadRechargeFiles(req.id, $event)"
              />
              <UiButton
                variant="danger"
                size="sm"
                :disabled="busy"
                @click="pendingRechargeAction = { requestId: req.id }"
              >
                {{ t('إلغاء الطلب', 'Cancel request') }}
              </UiButton>
            </div>
          </div>
        </div>
      </BaseCard>
      <UiConfirmDialog
        :open="pendingRechargeAction !== null"
        :loading="busy"
        tone="danger"
        :error="error"
        :title="t('تأكيد الإجراء', 'Confirm action')"
        :message="
          pendingRechargeAction?.evidence
            ? t(
                'حذف إثبات الدفع من الطلب المعلق؟',
                'Remove this evidence from the pending request?',
              )
            : t('إلغاء طلب الشحن المعلق؟', 'Cancel this pending recharge request?')
        "
        :confirm-label="t('تأكيد', 'Confirm')"
        :cancel-label="t('رجوع', 'Back')"
        @confirm="confirmRechargeAction"
        @cancel="pendingRechargeAction = null"
      />
    </div>

    <!-- TAB 6: PROFILE & MODIFICATION REQUESTS -->
    <div v-else-if="activeTab === 'profile'" class="grid gap-6 lg:grid-cols-2">
      <BaseCard :title="t('بيانات حسابي وطلب التعديل', 'Account Profile & Modification Request')">
        <div v-if="dashboard?.profile" class="mb-4 space-y-1 rounded-lg bg-slate-50 p-3 text-sm">
          <div>
            <strong>{{ t('الاسم:', 'Name:') }}</strong> {{ dashboard.profile.name }}
          </div>
          <div v-if="dashboard.profile.username">
            <strong>{{ t('اسم المستخدم:', 'Username:') }}</strong>
            <span dir="ltr">{{ dashboard.profile.username }}</span>
          </div>
          <div>
            <strong>{{ t('البريد:', 'Email:') }}</strong>
            <span dir="ltr">{{ dashboard.profile.email || '—' }}</span>
          </div>
          <div>
            <strong>{{ t('الهاتف:', 'Phone:') }}</strong>
            <span dir="ltr">{{ dashboard.profile.phone || '—' }}</span>
            <p
              v-if="dashboard.profile.phone_status && dashboard.profile.phone_status !== 'RECORDED'"
              class="text-sm text-amber-700"
            >
              {{
                t(
                  'رقم الهاتف يحتاج مراجعة؛ أرسل طلب تعديل البيانات. لا يؤثر ذلك على رصيدك.',
                  'Phone needs review; submit an account modification request. Your balance is unaffected.',
                )
              }}
            </p>
          </div>
          <div>
            <strong>{{ t('العنوان:', 'Address:') }}</strong> {{ dashboard.profile.address || '—' }}
          </div>
        </div>
        <div
          v-if="dashboard?.profile.email && dashboard.profile.email_verification_status"
          class="mb-4 space-y-3"
        >
          <StatusBadge
            :tone="
              dashboard.profile.email_verification_status === 'VERIFIED' ? 'success' : 'warning'
            "
            :label="
              dashboard.profile.email_verification_status === 'VERIFIED'
                ? t('البريد موثق', 'Email verified')
                : t('البريد غير موثق', 'Email unverified')
            "
          />
          <form
            v-if="dashboard.profile.email_verification_status !== 'VERIFIED'"
            data-testid="email-verification-form"
            class="space-y-2"
            @submit.prevent="verifyEmail"
          >
            <UiButton
              type="button"
              variant="secondary"
              :disabled="busy"
              data-testid="send-email-verification"
              @click="sendEmailVerification"
            >
              {{ t('إرسال رمز التحقق', 'Send verification token') }}
            </UiButton>
            <UiInput
              id="customer-email-verification-token"
              v-model="emailVerificationToken"
              dir="ltr"
              :label="t('رمز التحقق من البريد', 'Email verification token')"
              required
              :disabled="busy"
            />
            <UiButton type="submit" :loading="busy">{{
              t('تحقق من البريد', 'Verify email')
            }}</UiButton>
          </form>
        </div>
        <form class="space-y-3" @submit.prevent="handleSubmitModification">
          <UiInput
            id="cust-portal-input-4"
            v-model="modName"
            :label="t('الاسم الجديد (اختياري)', 'New Name (Optional)')"
          />
          <UiInput
            id="cust-portal-input-email"
            v-model="modEmail"
            type="email"
            :label="t('البريد الإلكتروني الجديد (اختياري)', 'New Email (Optional)')"
          />
          <UiInput
            id="cust-portal-input-5"
            v-model="modPhone"
            :label="t('رقم الهاتف الجديد (اختياري)', 'New Phone (Optional)')"
          />
          <UiInput
            id="cust-portal-input-6"
            v-model="modAddress"
            :label="t('العنوان الجديد (اختياري)', 'New Address (Optional)')"
          />
          <UiInput
            id="cust-portal-input-7"
            v-model="modReason"
            :label="t('سبب التعديل', 'Reason for Modification')"
            required
          />
          <UiButton type="submit" variant="primary" :disabled="busy">
            {{ t('إرسال طلب التعديل', 'Submit Modification Request') }}
          </UiButton>
        </form>
      </BaseCard>

      <BaseCard :title="t('حالة طلبات التعديل', 'Modification Request Status')">
        <div v-if="modificationRequests.length === 0" class="text-sm text-slate-500">
          {{ t('لا توجد طلبات تعديل سابقة.', 'No modification requests yet.') }}
        </div>
        <div v-else class="space-y-3">
          <div
            v-for="m in modificationRequests"
            :key="m.id"
            class="rounded-lg border border-slate-200 p-3 text-sm"
          >
            <div class="flex items-center justify-between gap-2">
              <span class="font-medium text-slate-900">{{ m.reason }}</span>
              <StatusBadge :status="m.status" />
            </div>
            <div v-if="m.review_notes" class="mt-1 text-xs text-slate-500">
              {{ t('رد الإدارة:', 'Admin response:') }} {{ m.review_notes }}
            </div>
          </div>
        </div>
      </BaseCard>
    </div>

    <!-- TAB 7: SECURITY -->
    <div v-else-if="activeTab === 'security'" class="max-w-lg">
      <BaseCard :title="t('تغيير كلمة المرور', 'Change Password')">
        <p class="mb-4 text-xs text-slate-600">
          {{
            t(
              'يجب أن تتكون كلمة المرور الجديدة من 12 حرفًا على الأقل، وسيتم تسجيل الخروج من الجلسات الأخرى تلقائيًا.',
              'Use 12–128 characters, including a number and a symbol. Other active sessions will be revoked automatically.',
            )
          }}
        </p>
        <form class="space-y-4" @submit.prevent="handleChangePassword">
          <UiInput
            id="customerportal-f-9"
            v-model="currentPassword"
            type="password"
            :label="t('كلمة المرور الحالية', 'Current Password')"
            required
          />
          <UiInput
            id="customerportal-f-10"
            v-model="newPassword"
            type="password"
            :label="t('كلمة المرور الجديدة', 'New Password')"
            required
          />
          <UiInput
            id="customerportal-f-11"
            v-model="confirmPassword"
            type="password"
            :label="t('تأكيد كلمة المرور الجديدة', 'Confirm New Password')"
            required
          />
          <UiButton type="submit" variant="primary" :disabled="busy">
            <History class="h-4 w-4" aria-hidden="true" />
            {{ t('حفظ كلمة المرور الجديدة', 'Update Password') }}
          </UiButton>
        </form>
      </BaseCard>
    </div>

    <!-- Authoritative Checkout Confirmation Dialog -->
    <CustomerCheckoutDialog
      :open="checkoutOpen"
      :auth-token="props.authToken"
      :locale="props.locale"
      :initial-package="selectedPackage"
      :initial-quantity="selectedQuantity"
      :wallet-balance="walletBalance"
      :wallet-status="walletStatus"
      :account-status="accountStatus"
      :currency-code="currencyCode"
      @close="checkoutOpen = false"
      @purchase-completed="handlePurchaseCompleted"
      @unauthorized="handleCheckoutUnauthorized"
      @request-recharge="handleRequestRechargeFromCheckout"
    />
  </section>
</template>

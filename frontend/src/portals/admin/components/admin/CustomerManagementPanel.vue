<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { RefreshCw, Search, ShieldAlert, UserCheck, Wallet } from 'lucide-vue-next';
import {
  ApiRequestError,
  approveAdminRechargeRequest,
  fetchAdminCustomerDetail,
  fetchAdminCustomerPurchases,
  fetchAdminCustomers,
  fetchAdminModificationRequests,
  fetchAdminRechargeRequests,
  downloadRechargeEvidence,
  type RechargeEvidenceItem,
  fundAdminCustomerWallet,
  rejectAdminRechargeRequest,
  reviewAdminModificationRequest,
  updateAdminCustomerStatus,
  type AdminCustomerCapabilities,
  type AdminCustomerDetailResponse,
  type AdminCustomerListItem,
  type AdminCustomerPurchaseAuditItem,
  type CustomerModificationRequestItem,
  type CustomerRechargeRequestItem,
} from '../../../../api/customerPortal';
import BaseCard from '../../../../components/BaseCard.vue';
import StatusBadge from '../../../../components/StatusBadge.vue';
import {
  UiAlert,
  UiButton,
  UiConfirmDialog,
  UiInput,
  UiSelect,
  type SelectOption,
} from '../../../../components/ui';
import type { Locale } from '../../../../i18n/messages';
import { formatDateTime, formatMoney } from '../../../../utils/formatters';

const props = withDefaults(
  defineProps<{
    authToken?: string;
    locale?: Locale;
  }>(),
  {
    authToken: '',
    locale: 'ar',
  },
);

const t = (ar: string, en: string) => (props.locale === 'ar' ? ar : en);
const activeSubTab = ref<'directory' | 'recharges' | 'modifications' | 'purchases'>('directory');
const loading = ref(false);
const busy = ref(false);
const error = ref<string | null>(null);
const notice = ref<string | null>(null);

const searchQuery = ref('');
const statusFilter = ref('');
const customers = ref<AdminCustomerListItem[]>([]);
const capabilities = ref<AdminCustomerCapabilities | null>(null);
const canViewIdentity = computed(() => capabilities.value?.view_identity === true);
const canViewFinance = computed(() => capabilities.value?.view_financial === true);
const canViewAudit = computed(() => capabilities.value?.view_audit === true);
const canCloseAccount = computed(() => capabilities.value?.close_account === true);
const closeConfirmation = ref(false);
const canChangeStatus = computed(() => capabilities.value?.change_status === true);
const canReviewModifications = computed(() => capabilities.value?.review_modifications === true);
const canFundWallets = computed(() => capabilities.value?.fund_wallets === true);
const selectedCustomer = ref<AdminCustomerDetailResponse | null>(null);
const rechargeRequests = ref<CustomerRechargeRequestItem[]>([]);
const modificationRequests = ref<CustomerModificationRequestItem[]>([]);
const customerPurchases = ref<AdminCustomerPurchaseAuditItem[]>([]);

// Controlled funding form
const fundAmount = ref('');
const fundReference = ref('');
const fundNotes = ref('');
const statusReason = ref('');
const statusReviewDate = ref('');
const ownershipEvidenceReference = ref('');
const ownershipReviewConfirmed = ref(false);
const rechargeApprovedAmounts = ref<Record<number, string>>({});
const rechargeReviewNotes = ref<Record<number, string>>({});
const rechargeReceiptVerified = ref<Record<number, boolean>>({});
const rechargeFlagsAcknowledged = ref<Record<number, boolean>>({});
const modReviewNotes = ref<Record<number, string>>({});
const modEvidenceReferences = ref<Record<number, string>>({});
const modReviewerPasswords = ref<Record<number, string>>({});
const modReviewerTotp = ref<Record<number, string>>({});

const statusOptions = computed<SelectOption[]>(() => [
  { value: '', label: t('جميع الحالات', 'All statuses') },
  { value: 'ACTIVE', label: t('نشط', 'Active') },
  { value: 'SUSPENDED', label: t('معلق إدارياً', 'Administratively suspended') },
  { value: 'SECURITY_SUSPENDED', label: t('موقوف أمنياً', 'Security suspended') },
  { value: 'CLOSED', label: t('مغلق', 'Closed') },
]);

function customerStatusLabel(status: string): string {
  return status === 'ACTIVE'
    ? t('نشط', 'Active')
    : status === 'SUSPENDED'
      ? t('معلق إدارياً', 'Administratively suspended')
      : status === 'SECURITY_SUSPENDED'
        ? t('موقوف أمنياً', 'Security suspended')
        : status === 'CLOSED'
          ? t('مغلق', 'Closed')
          : status;
}

function makeKey(prefix: string): string {
  return `${prefix}-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

async function loadAll() {
  if (!props.authToken) return;
  loading.value = true;
  capabilities.value = null;
  error.value = null;
  try {
    const custRes = await fetchAdminCustomers(props.authToken, {
      search: searchQuery.value,
      status: statusFilter.value,
    });
    customers.value = custRes.customers;
    capabilities.value = custRes.capabilities ?? null;
    if (
      ((activeSubTab.value === 'recharges' || activeSubTab.value === 'purchases') &&
        !canViewFinance.value) ||
      (activeSubTab.value === 'modifications' && !canViewIdentity.value)
    ) {
      activeSubTab.value = 'directory';
    }
    const [rechRes, modRes, purchRes] = await Promise.all([
      canViewFinance.value
        ? fetchAdminRechargeRequests(props.authToken)
        : { recharge_requests: [] },
      canViewIdentity.value
        ? fetchAdminModificationRequests(props.authToken)
        : { modification_requests: [] },
      canViewFinance.value ? fetchAdminCustomerPurchases(props.authToken) : { purchases: [] },
    ]);
    rechargeReceiptVerified.value = {};
    rechargeFlagsAcknowledged.value = {};
    rechargeRequests.value = rechRes.recharge_requests;
    for (const r of rechRes.recharge_requests) {
      if (
        ['PENDING', 'UNDER_REVIEW'].includes(r.status) &&
        rechargeApprovedAmounts.value[r.id] === undefined
      ) {
        rechargeApprovedAmounts.value[r.id] = r.requested_amount;
      }
    }
    modificationRequests.value = modRes.modification_requests;
    customerPurchases.value = purchRes.purchases;
  } catch (err) {
    error.value =
      err instanceof ApiRequestError
        ? err.message
        : t('تعذر تحميل بيانات العملاء.', 'Failed to load customer management data.');
  } finally {
    loading.value = false;
  }
}

async function inspectCustomer(customerId: number) {
  if (!props.authToken) return;
  busy.value = true;
  error.value = null;
  try {
    if (selectedCustomer.value?.customer.id !== customerId) {
      statusReason.value = '';
      statusReviewDate.value = '';
      ownershipEvidenceReference.value = '';
      ownershipReviewConfirmed.value = false;
    }
    selectedCustomer.value = await fetchAdminCustomerDetail(props.authToken, customerId);
  } catch (err) {
    error.value =
      err instanceof ApiRequestError
        ? err.message
        : t('تعذر تحميل ملف العميل.', 'Failed to load customer detail.');
  } finally {
    busy.value = false;
  }
}

async function handleFundWallet() {
  if (!canFundWallets.value || !props.authToken || !selectedCustomer.value || busy.value) return;
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    const res = await fundAdminCustomerWallet(props.authToken, selectedCustomer.value.customer.id, {
      amount: fundAmount.value.trim(),
      reference: fundReference.value.trim(),
      notes: fundNotes.value.trim() || undefined,
      idempotency_key: makeKey(`admin-fund-${selectedCustomer.value.customer.id}`),
    });
    fundAmount.value = '';
    fundReference.value = '';
    fundNotes.value = '';
    notice.value = t(
      `تم شحن محفظة العميل بنجاح. الرصيد الجديد: ${formatMoney(res.wallet.balance, res.wallet.currency_code)}`,
      `Customer wallet funded. New balance: ${formatMoney(res.wallet.balance, res.wallet.currency_code)}`,
    );
    await Promise.all([loadAll(), inspectCustomer(selectedCustomer.value.customer.id)]);
  } catch (err) {
    error.value =
      err instanceof ApiRequestError
        ? err.message
        : t('تعذر شحن المحفظة.', 'Failed to fund wallet.');
  } finally {
    busy.value = false;
  }
}

async function handleToggleStatus(
  targetStatus: 'ACTIVE' | 'SUSPENDED' | 'SECURITY_SUSPENDED' | 'CLOSED',
) {
  if (!canChangeStatus.value || !props.authToken || !selectedCustomer.value || busy.value) return;
  if (targetStatus === 'CLOSED' && !canCloseAccount.value) return;
  if (!statusReason.value.trim()) {
    error.value = t(
      'يرجى إدخال سبب تغيير حالة الحساب.',
      'Please provide a reason for changing account status.',
    );
    return;
  }
  const securityReactivation =
    targetStatus === 'ACTIVE' && selectedCustomer.value.customer.status === 'SECURITY_SUSPENDED';
  if (
    securityReactivation &&
    (!ownershipReviewConfirmed.value || !ownershipEvidenceReference.value.trim())
  ) {
    error.value = t(
      'يلزم مراجعة إثبات الملكية وإدخال مرجعه.',
      'Review ownership proof and provide its reference.',
    );
    return;
  }
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    await updateAdminCustomerStatus(props.authToken, selectedCustomer.value.customer.id, {
      status: targetStatus,
      reason: statusReason.value.trim(),
      ...(securityReactivation
        ? {
            ownership_evidence_reference: ownershipEvidenceReference.value.trim(),
            ownership_review_confirmed: ownershipReviewConfirmed.value,
          }
        : {}),
      ...(['SUSPENDED', 'SECURITY_SUSPENDED'].includes(targetStatus) && statusReviewDate.value
        ? { review_at_utc: statusReviewDate.value + 'T00:00:00Z' }
        : {}),
    });
    closeConfirmation.value = false;
    statusReason.value = '';
    statusReviewDate.value = '';
    ownershipEvidenceReference.value = '';
    ownershipReviewConfirmed.value = false;
    notice.value = t('تم تحديث حالة حساب العميل بنجاح.', 'Customer account status updated.');
    await Promise.all([loadAll(), inspectCustomer(selectedCustomer.value.customer.id)]);
  } catch (err) {
    error.value =
      err instanceof ApiRequestError
        ? err.message
        : t('تعذر تحديث الحالة.', 'Failed to update status.');
  } finally {
    busy.value = false;
  }
}

function canApproveRecharge(req: CustomerRechargeRequestItem): boolean {
  return (
    (req.status === 'PENDING' || req.status === 'UNDER_REVIEW') &&
    !!rechargeReceiptVerified.value[req.id] &&
    (!req.evidence_required || !!req.evidences?.length) &&
    (!req.duplicate_flag_count || !!rechargeFlagsAcknowledged.value[req.id])
  );
}

async function downloadAdminEvidence(
  req: CustomerRechargeRequestItem,
  evidence: RechargeEvidenceItem,
) {
  if (!canViewFinance.value || busy.value) return;
  busy.value = true;
  error.value = null;
  try {
    await downloadRechargeEvidence(props.authToken, req.id, evidence, 'admin');
  } catch (err) {
    error.value =
      err instanceof ApiRequestError
        ? err.message
        : t('تعذر تنزيل الإثبات.', 'Unable to download evidence.');
  } finally {
    busy.value = false;
  }
}

async function handleApproveRecharge(req: CustomerRechargeRequestItem) {
  if (!canFundWallets.value || !props.authToken || busy.value || !canApproveRecharge(req)) return;
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    const approvedAmount = (rechargeApprovedAmounts.value[req.id] ?? req.requested_amount).trim();
    const notes = (rechargeReviewNotes.value[req.id] ?? '').trim();
    await approveAdminRechargeRequest(props.authToken, req.id, {
      approved_amount: approvedAmount || req.requested_amount,
      review_notes: notes || undefined,
      idempotency_key: makeKey(`approve-rech-${req.id}`),
      receipt_verified: true,
      ...(req.duplicate_flag_count ? { acknowledge_suspicious_flags: true } : {}),
    });
    notice.value = t(
      'تم اعتماد طلب الشحن وإضافة الرصيد للمحفظة.',
      'Recharge request approved and wallet credited.',
    );
    await loadAll();
  } catch (err) {
    error.value =
      err instanceof ApiRequestError
        ? err.message
        : t('تعذر اعتماد الطلب.', 'Failed to approve recharge request.');
  } finally {
    busy.value = false;
  }
}

async function handleRejectRecharge(req: CustomerRechargeRequestItem) {
  if (!canFundWallets.value || !props.authToken || busy.value) return;
  const notes = (rechargeReviewNotes.value[req.id] ?? '').trim();
  if (!notes) {
    error.value = t(
      'يرجى إدخال سبب رفض طلب الشحن في خانة ملاحظات المراجعة.',
      'Please enter a rejection reason in the review notes field.',
    );
    return;
  }
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    await rejectAdminRechargeRequest(props.authToken, req.id, {
      review_notes: notes,
    });
    notice.value = t('تم رفض طلب الشحن.', 'Recharge request rejected.');
    await loadAll();
  } catch (err) {
    error.value =
      err instanceof ApiRequestError
        ? err.message
        : t('تعذر رفض الطلب.', 'Failed to reject recharge request.');
  } finally {
    busy.value = false;
  }
}

async function handleReviewModification(
  req: CustomerModificationRequestItem,
  decision: 'APPROVED' | 'REJECTED',
) {
  if (!canReviewModifications.value || !props.authToken || busy.value) return;
  busy.value = true;
  error.value = null;
  notice.value = null;
  try {
    const notes = (modReviewNotes.value[req.id] ?? '').trim();
    if (decision === 'APPROVED' && (req.requested_email || req.requested_phone) && !notes) {
      error.value = t(
        'وثّق نتيجة التحقق من ملكية الحساب قبل اعتماد تعديل البريد أو الهاتف، دون تسجيل وثائق أو رموز سرية.',
        'Record the ownership review outcome before approving email or phone changes. Do not enter documents or secret codes.',
      );
      return;
    }
    const sensitiveApproval =
      decision === 'APPROVED' && !!(req.requested_email || req.requested_phone);
    const evidence = (modEvidenceReferences.value[req.id] ?? '').trim();
    const password = modReviewerPasswords.value[req.id] ?? '';
    const totp = (modReviewerTotp.value[req.id] ?? '').trim();
    if (sensitiveApproval && (!evidence || !password)) {
      error.value = t(
        'أدخل مرجع إثبات الملكية وكلمة مرور المراجع الحالية.',
        'Enter the ownership evidence reference and the reviewer’s current password.',
      );
      return;
    }
    await reviewAdminModificationRequest(props.authToken, req.id, {
      decision,
      review_notes: notes || undefined,
      ...(sensitiveApproval
        ? {
            evidence_reference: evidence,
            current_password: password,
            totp_code: totp || undefined,
          }
        : {}),
    });
    notice.value = t('تم تحديث حالة طلب تعديل الحساب.', 'Modification request reviewed.');
    await loadAll();
  } catch (err) {
    error.value =
      err instanceof ApiRequestError
        ? err.message
        : t('تعذر مراجعة الطلب.', 'Failed to review request.');
  } finally {
    delete modReviewerPasswords.value[req.id];
    delete modReviewerTotp.value[req.id];
    busy.value = false;
  }
}

onMounted(() => {
  void loadAll();
});
</script>

<template>
  <div class="space-y-6" data-testid="admin-customer-management">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h3 class="text-lg font-bold text-slate-900">
          {{ t('إدارة حسابات العملاء والمحافظ', 'Customer Accounts & Wallets Management') }}
        </h3>
        <p class="text-sm text-slate-600">
          {{
            t(
              'مراجعة العملاء، شحن المحافظ بشكل محكوم، اعتماد طلبات الشحن والتعديل، ومراقبة مشتريات الكروت.',
              'Manage customers, execute controlled wallet funding, review recharge/modification requests, and audit purchases.',
            )
          }}
        </p>
      </div>
      <UiButton variant="secondary" :disabled="loading" @click="loadAll">
        <RefreshCw class="h-4 w-4" :class="{ 'animate-spin': loading }" aria-hidden="true" />
        {{ t('تحديث', 'Refresh') }}
      </UiButton>
    </div>

    <div class="flex flex-wrap gap-2">
      <UiButton
        :variant="activeSubTab === 'directory' ? 'primary' : 'secondary'"
        @click="activeSubTab = 'directory'"
      >
        {{ t('دليل العملاء', 'Customer Directory') }} ({{ customers.length }})
      </UiButton>
      <UiButton
        v-if="canViewFinance"
        :variant="activeSubTab === 'recharges' ? 'primary' : 'secondary'"
        @click="activeSubTab = 'recharges'"
      >
        {{ t('طلبات الشحن', 'Recharge Requests') }}
        ({{ rechargeRequests.filter((r) => r.status === 'PENDING').length }})
      </UiButton>
      <UiButton
        v-if="canViewIdentity"
        :variant="activeSubTab === 'modifications' ? 'primary' : 'secondary'"
        @click="activeSubTab = 'modifications'"
      >
        {{ t('طلبات التعديل', 'Modification Requests') }}
        ({{ modificationRequests.filter((r) => r.status === 'PENDING').length }})
      </UiButton>
      <UiButton
        v-if="canViewFinance"
        :variant="activeSubTab === 'purchases' ? 'primary' : 'secondary'"
        @click="activeSubTab = 'purchases'"
      >
        {{ t('سجل المشتريات', 'Card Purchases') }} ({{ customerPurchases.length }})
      </UiButton>
    </div>

    <UiAlert v-if="error" tone="danger" :message="error" />
    <UiAlert v-if="notice" tone="success" :message="notice" />

    <!-- SUB-TAB 1: DIRECTORY + DETAIL -->
    <div v-if="activeSubTab === 'directory'" class="space-y-4">
      <div class="flex flex-wrap items-end gap-3">
        <div class="min-w-64 flex-1">
          <UiInput
            id="customermanagementpanel-f-1"
            v-model="searchQuery"
            :label="
              canViewIdentity
                ? t(
                    'بحث بالاسم أو اسم المستخدم أو البريد أو الهاتف',
                    'Search by name, username, email, or phone',
                  )
                : t('بحث بالاسم أو اسم المستخدم', 'Search by name or username')
            "
          />
        </div>
        <div class="w-48">
          <UiSelect
            id="admin-cust-select-6"
            v-model="statusFilter"
            :label="t('الحالة', 'Status')"
            :options="statusOptions"
          />
        </div>
        <UiButton variant="secondary" @click="loadAll">
          <Search class="h-4 w-4" aria-hidden="true" />
          {{ t('تصفية', 'Filter') }}
        </UiButton>
      </div>

      <BaseCard :title="t('قائمة العملاء المسجلين', 'Registered Customers')">
        <div v-if="customers.length === 0" class="text-sm text-slate-500">
          {{ t('لا توجد حسابات عملاء مطابقة.', 'No matching customer accounts found.') }}
        </div>
        <div v-else class="overflow-x-auto">
          <table class="min-w-full divide-y divide-slate-200 text-sm">
            <thead class="bg-slate-50 text-xs font-semibold text-slate-600">
              <tr>
                <th class="px-3 py-2 text-start">{{ t('العميل', 'Customer') }}</th>
                <th v-if="canViewFinance" class="px-3 py-2 text-start">
                  {{ t('رصيد المحفظة', 'Wallet Balance') }}
                </th>
                <th v-if="canViewFinance" class="px-3 py-2 text-start">
                  {{ t('المشتريات', 'Purchases') }}
                </th>
                <th class="px-3 py-2 text-start">{{ t('الحالة', 'Status') }}</th>
                <th class="px-3 py-2 text-start">{{ t('إجراء', 'Action') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="c in customers" :key="c.id">
                <td class="px-3 py-2.5">
                  <div class="font-medium text-slate-900">{{ c.name }}</div>
                  <div class="text-xs text-slate-500" dir="ltr">
                    {{ c.username || (canViewIdentity ? c.email : null) || '—' }}
                  </div>
                  <div
                    v-if="canViewIdentity && c.phone_status && c.phone_status !== 'RECORDED'"
                    class="text-xs text-amber-700"
                  >
                    {{ t('الهاتف يحتاج مراجعة', 'Phone needs review') }}
                  </div>
                </td>
                <td
                  v-if="canViewFinance"
                  class="wr-num px-3 py-2.5 font-semibold text-wr-primary"
                  dir="ltr"
                >
                  {{
                    c.wallet_balance !== null && c.currency_code !== null
                      ? formatMoney(c.wallet_balance, c.currency_code)
                      : '—'
                  }}
                </td>
                <td v-if="canViewFinance" class="wr-num px-3 py-2.5 text-slate-700" dir="ltr">
                  {{ c.purchases_count }}
                </td>
                <td class="px-3 py-2.5">
                  <StatusBadge
                    :label="customerStatusLabel(c.status)"
                    :tone="c.status === 'ACTIVE' ? 'success' : 'warning'"
                  />
                </td>
                <td class="px-3 py-2.5">
                  <UiButton variant="secondary" size="sm" @click="inspectCustomer(c.id)">
                    {{ t('عرض وإدارة', 'Inspect') }}
                  </UiButton>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </BaseCard>

      <!-- Selected Customer Detail & Controlled Funding -->
      <BaseCard
        v-if="selectedCustomer"
        :title="`${t('ملف العميل:', 'Customer Detail:')} ${selectedCustomer.customer.name}`"
      >
        <div class="grid gap-6 lg:grid-cols-2">
          <div class="space-y-3">
            <div class="rounded-lg bg-slate-50 p-3 text-sm">
              <div v-if="canViewIdentity">
                <strong>{{ t('البريد:', 'Email:') }}</strong>
                <span dir="ltr">{{ selectedCustomer.customer.email || '—' }}</span>
              </div>
              <div>
                <strong>{{ t('اسم المستخدم:', 'Username:') }}</strong>
                <span dir="ltr">{{ selectedCustomer.customer.username || '—' }}</span>
              </div>
              <div v-if="canViewIdentity">
                <strong>{{ t('الهاتف:', 'Phone:') }}</strong>
                <span dir="ltr">{{ selectedCustomer.customer.phone || '—' }}</span>
                <p
                  v-if="
                    selectedCustomer.customer.phone_status &&
                    selectedCustomer.customer.phone_status !== 'RECORDED'
                  "
                  class="text-sm text-amber-700"
                >
                  {{
                    t(
                      'الهاتف يحتاج مراجعة ملكية أو تصحيحًا.',
                      'Phone requires ownership review or correction.',
                    )
                  }}
                </p>
              </div>
              <div>
                <strong>{{ t('حالة الحساب:', 'Account status:') }}</strong>
                {{ customerStatusLabel(selectedCustomer.customer.status) }}
              </div>
              <div v-if="canViewFinance && selectedCustomer.wallet">
                <strong>{{ t('الرصيد المتاح:', 'Wallet Balance:') }}</strong>
                <span class="wr-num ms-1 font-bold text-wr-primary" dir="ltr">
                  {{
                    formatMoney(
                      selectedCustomer.wallet.balance,
                      selectedCustomer.wallet.currency_code,
                    )
                  }}
                </span>
              </div>
            </div>

            <div
              v-if="canChangeStatus && selectedCustomer.customer.status !== 'CLOSED'"
              class="space-y-2 rounded-lg border border-slate-200 p-3"
            >
              <div class="text-xs font-semibold text-slate-700">
                {{ t('تغيير حالة حساب العميل', 'Account Status Control') }}
              </div>
              <UiInput
                id="admin-cust-input-2"
                v-model="statusReason"
                :label="t('السبب (إلزامي للتدقيق)', 'Audit Reason (Required)')"
              />
              <p v-if="selectedCustomer.customer.review_at_utc" class="text-xs text-slate-600">
                {{ t('موعد المراجعة:', 'Review date:') }}
                {{ formatDateTime(selectedCustomer.customer.review_at_utc, props.locale) }}
              </p>
              <UiInput
                v-if="selectedCustomer.customer.status === 'ACTIVE'"
                id="admin-customer-review-date"
                v-model="statusReviewDate"
                type="date"
                :label="t('موعد المراجعة (UTC، اختياري)', 'Review date (UTC, optional)')"
                :hint="
                  t('إعادة التفعيل تتطلب مراجعة صريحة.', 'Reactivation requires explicit review.')
                "
              />
              <div
                v-if="selectedCustomer.customer.status === 'SECURITY_SUSPENDED'"
                class="space-y-2"
              >
                <UiInput
                  id="admin-customer-ownership-evidence"
                  v-model="ownershipEvidenceReference"
                  :label="t('مرجع إثبات الملكية', 'Ownership evidence reference')"
                />
                <label class="flex items-center gap-2 text-xs text-slate-700">
                  <input
                    id="admin-customer-ownership-reviewed"
                    v-model="ownershipReviewConfirmed"
                    type="checkbox"
                  />
                  {{
                    t(
                      'راجعت إثبات الملكية وأعتمد إعادة التفعيل',
                      'I reviewed ownership proof and approve reactivation',
                    )
                  }}
                </label>
              </div>
              <div class="flex flex-wrap gap-2">
                <UiButton
                  v-if="selectedCustomer.customer.status === 'ACTIVE'"
                  variant="danger"
                  size="sm"
                  :disabled="busy"
                  @click="handleToggleStatus('SUSPENDED')"
                >
                  <ShieldAlert class="h-4 w-4" aria-hidden="true" />
                  {{ t('تعليق إداري', 'Administrative suspension') }}
                </UiButton>
                <UiButton
                  v-if="selectedCustomer.customer.status === 'ACTIVE'"
                  variant="danger"
                  size="sm"
                  :disabled="busy"
                  data-testid="admin-customer-security-suspend"
                  @click="handleToggleStatus('SECURITY_SUSPENDED')"
                >
                  {{ t('إيقاف أمني', 'Security suspension') }}
                </UiButton>
                <UiButton
                  v-if="
                    ['SUSPENDED', 'SECURITY_SUSPENDED'].includes(selectedCustomer.customer.status)
                  "
                  variant="primary"
                  size="sm"
                  :disabled="busy"
                  @click="handleToggleStatus('ACTIVE')"
                >
                  <UserCheck class="h-4 w-4" aria-hidden="true" />
                  {{ t('إعادة التفعيل', 'Reactivate Account') }}
                </UiButton>
                <UiButton
                  v-if="canCloseAccount"
                  variant="danger"
                  size="sm"
                  :disabled="busy || !statusReason.trim()"
                  @click="closeConfirmation = true"
                >
                  {{ t('إغلاق الحساب نهائياً', 'Close account permanently') }}
                </UiButton>
              </div>
            </div>
          </div>

          <div
            v-if="canFundWallets && selectedCustomer.customer.status !== 'CLOSED'"
            class="rounded-lg border border-teal-200 bg-teal-50/40 p-4"
          >
            <h4 class="mb-3 flex items-center gap-2 text-sm font-bold text-slate-900">
              <Wallet class="h-4 w-4 text-wr-primary" aria-hidden="true" />
              {{ t('شحن محفظة العميل (عملية مالية محكومة)', 'Controlled Direct Wallet Funding') }}
            </h4>
            <form class="space-y-3" @submit.prevent="handleFundWallet">
              <UiInput
                id="admin-cust-input-3"
                v-model="fundAmount"
                :label="t('المبلغ', 'Amount')"
                placeholder="1500"
                required
              />
              <UiInput
                id="admin-cust-input-4"
                v-model="fundReference"
                :label="t('المرجع / السند', 'Receipt / Reference')"
                required
              />
              <UiInput id="admin-cust-input-5" v-model="fundNotes" :label="t('ملاحظات', 'Notes')" />
              <UiButton
                type="submit"
                variant="primary"
                :disabled="busy"
                data-testid="admin-fund-wallet-btn"
              >
                {{ t('اعتماد شحن المحفظة', 'Credit Customer Wallet') }}
              </UiButton>
            </form>
          </div>
        </div>

        <!-- Customer Wallet Transactions, Purchases & Audit Events -->
        <div class="mt-6 grid gap-4 lg:grid-cols-2">
          <div v-if="canViewFinance" class="rounded-lg border border-slate-200 p-3">
            <h5 class="mb-2 text-xs font-bold text-slate-800">
              {{ t('حركات المحفظة الأخيرة', 'Recent Wallet Transactions') }}
            </h5>
            <div
              v-if="
                (selectedCustomer.wallet_transactions ?? selectedCustomer.transactions ?? [])
                  .length === 0
              "
              class="text-xs text-slate-500"
            >
              {{ t('لا توجد حركات بعد.', 'No transactions yet.') }}
            </div>
            <ul v-else class="divide-y divide-slate-100 text-xs">
              <li
                v-for="tx in (
                  selectedCustomer.wallet_transactions ??
                  selectedCustomer.transactions ??
                  []
                ).slice(0, 8)"
                :key="tx.id"
                class="flex items-center justify-between gap-2 py-1.5"
              >
                <span>{{ tx.transaction_type }} · {{ tx.reference_id || tx.notes || '—' }}</span>
                <strong
                  class="wr-num"
                  :class="tx.direction === 'CREDIT' ? 'text-emerald-700' : 'text-rose-700'"
                  dir="ltr"
                >
                  {{ tx.direction === 'CREDIT' ? '+' : '-'
                  }}{{ formatMoney(tx.amount, tx.currency_code) }}
                </strong>
              </li>
            </ul>
          </div>

          <div v-if="canViewAudit" class="rounded-lg border border-slate-200 p-3">
            <h5 class="mb-2 text-xs font-bold text-slate-800">
              {{ t('سجل الأمان والتدقيق', 'Security & Audit Events') }}
            </h5>
            <div
              v-if="(selectedCustomer.audit_events ?? []).length === 0"
              class="text-xs text-slate-500"
            >
              {{ t('لا توجد أحداث تدقيق.', 'No audit events recorded.') }}
            </div>
            <ul v-else class="divide-y divide-slate-100 text-xs">
              <li
                v-for="ev in (selectedCustomer.audit_events ?? []).slice(0, 8)"
                :key="ev.id"
                class="flex items-center justify-between gap-2 py-1.5"
              >
                <span class="font-mono text-slate-700" dir="ltr">{{ ev.action }}</span>
                <span class="wr-num text-slate-500" dir="ltr">{{
                  formatDateTime(ev.created_at, props.locale)
                }}</span>
              </li>
            </ul>
          </div>
        </div>
      </BaseCard>
    </div>

    <!-- SUB-TAB 2: RECHARGE REQUESTS -->
    <BaseCard
      v-else-if="activeSubTab === 'recharges' && canViewFinance"
      :title="t('طلبات شحن المحافظ', 'Wallet Recharge Requests')"
    >
      <div v-if="rechargeRequests.length === 0" class="text-sm text-slate-500">
        {{ t('لا توجد طلبات شحن.', 'No recharge requests found.') }}
      </div>
      <div v-else class="space-y-3">
        <div
          v-for="req in rechargeRequests"
          :key="req.id"
          class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 p-3 text-sm"
        >
          <div>
            <div class="font-semibold text-slate-900">
              {{ req.customer_name || `#${req.user_id}` }} —
              <span class="wr-num text-wr-primary" dir="ltr">
                {{ formatMoney(req.requested_amount, req.currency_code) }}
              </span>
            </div>
            <div class="text-xs text-slate-600">
              {{ req.payment_method }} ·
              <span class="wr-num" dir="ltr">{{ req.payment_reference }}</span> ·
              <span class="wr-num" dir="ltr">{{
                formatDateTime(req.created_at, props.locale)
              }}</span>
            </div>
          </div>
          <div class="flex flex-col items-end gap-2">
            <div class="flex items-center gap-2">
              <span
                v-if="req.approved_amount"
                class="wr-num text-xs font-semibold text-emerald-700"
                dir="ltr"
              >
                {{ t('المعتمد:', 'Approved:') }}
                {{ formatMoney(req.approved_amount, req.currency_code) }}
              </span>
              <StatusBadge :status="req.status" />
            </div>
            <div v-if="req.review_notes && req.status !== 'PENDING'" class="text-xs text-slate-500">
              {{ req.review_notes }}
            </div>
            <p
              v-if="req.evidence_required && !req.evidences?.length"
              class="text-xs text-amber-700"
            >
              {{ t('إثبات الدفع المطلوب غير مرفق.', 'Required payment evidence is missing.') }}
            </p>
            <ul v-if="req.evidences?.length" class="space-y-2">
              <li
                v-for="evidence in req.evidences"
                :key="evidence.uuid"
                class="flex flex-wrap items-center gap-2"
              >
                <span class="break-all">{{ evidence.original_filename }}</span>
                <span class="text-xs">{{ evidence.malware_scan_status }}</span>
                <span v-if="evidence.rescan_clean_at_utc" class="text-xs text-slate-600">
                  {{ t('أعيد فحص الإثبات', 'Evidence rescanned') }} —
                  {{ evidence.rescan_clean_at_utc }} UTC
                </span>
                <UiButton
                  variant="secondary"
                  size="sm"
                  :disabled="busy"
                  @click="downloadAdminEvidence(req, evidence)"
                >
                  {{ t('تنزيل الإثبات', 'Download evidence') }}
                </UiButton>
              </li>
            </ul>
            <div
              v-if="(req.status === 'PENDING' || req.status === 'UNDER_REVIEW') && canFundWallets"
              class="flex flex-wrap items-end gap-2"
            >
              <input
                v-model="rechargeApprovedAmounts[req.id]"
                type="text"
                dir="ltr"
                :data-testid="`recharge-approved-amount-${req.id}`"
                :aria-label="t('المبلغ المعتمد', 'Approved amount')"
                :placeholder="req.requested_amount"
                class="w-28 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs text-slate-900"
              />
              <input
                v-model="rechargeReviewNotes[req.id]"
                type="text"
                :data-testid="`recharge-review-notes-${req.id}`"
                :aria-label="t('ملاحظة المراجعة / سبب الرفض', 'Review note / rejection reason')"
                :placeholder="t('ملاحظة المراجعة / سبب الرفض', 'Review note / rejection reason')"
                class="w-52 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs text-slate-900"
              />
              <label class="flex items-center gap-2 text-xs text-slate-700">
                <input
                  v-model="rechargeReceiptVerified[req.id]"
                  type="checkbox"
                  :data-testid="`recharge-receipt-verified-${req.id}`"
                />
                {{ t('أقر باستلام المبلغ فعلياً', 'I confirm actual receipt of funds') }}
              </label>
              <label
                v-if="req.duplicate_flag_count"
                class="flex flex-wrap items-center gap-2 text-xs text-amber-800"
              >
                <input
                  v-model="rechargeFlagsAcknowledged[req.id]"
                  type="checkbox"
                  :data-testid="`recharge-flags-ack-${req.id}`"
                />
                {{
                  t(
                    'تمت مراجعة تنبيهات إثبات الدفع المكرر',
                    'I reviewed the duplicate payment evidence warnings',
                  )
                }}
                ({{ req.duplicate_flag_count }})
              </label>
              <UiButton
                variant="primary"
                size="sm"
                :disabled="busy || !canApproveRecharge(req)"
                :data-testid="`approve-recharge-${req.id}`"
                @click="handleApproveRecharge(req)"
              >
                {{ t('اعتماد وشحن', 'Approve & Credit') }}
              </UiButton>
              <UiButton
                variant="danger"
                size="sm"
                :disabled="busy"
                :data-testid="`reject-recharge-${req.id}`"
                @click="handleRejectRecharge(req)"
              >
                {{ t('رفض', 'Reject') }}
              </UiButton>
            </div>
          </div>
        </div>
      </div>
    </BaseCard>

    <!-- SUB-TAB 3: MODIFICATION REQUESTS -->
    <BaseCard
      v-else-if="activeSubTab === 'modifications' && canViewIdentity"
      :title="t('طلبات تعديل بيانات العملاء', 'Customer Account Modification Requests')"
    >
      <div v-if="modificationRequests.length === 0" class="text-sm text-slate-500">
        {{ t('لا توجد طلبات تعديل.', 'No modification requests found.') }}
      </div>
      <div v-else class="space-y-3">
        <div
          v-for="req in modificationRequests"
          :key="req.id"
          class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-slate-200 p-3 text-sm"
        >
          <div>
            <div class="font-semibold text-slate-900">
              {{ req.customer_name || `#${req.user_id}` }}
            </div>
            <div class="text-xs text-slate-600">{{ req.reason }}</div>
            <div class="mt-1 text-xs text-slate-500">
              <span v-if="req.requested_name"
                >{{ t('الاسم:', 'Name:') }} {{ req.requested_name }} ·
              </span>
              <span v-if="req.requested_email"
                >{{ t('البريد:', 'Email:') }} <span dir="ltr">{{ req.requested_email }}</span> ·
              </span>
              <span v-if="req.requested_phone"
                >{{ t('الهاتف:', 'Phone:') }} {{ req.requested_phone }} ·
              </span>
              <span v-if="req.requested_address"
                >{{ t('العنوان:', 'Address:') }} {{ req.requested_address }}</span
              >
            </div>
          </div>
          <div class="flex flex-col items-end gap-2">
            <StatusBadge :status="req.status" />
            <div v-if="req.review_notes && req.status !== 'PENDING'" class="text-xs text-slate-500">
              {{ req.review_notes }}
            </div>
            <div
              v-if="req.status === 'PENDING' && canReviewModifications"
              class="flex flex-wrap items-end gap-2"
            >
              <input
                v-model="modReviewNotes[req.id]"
                type="text"
                :data-testid="`mod-review-notes-${req.id}`"
                :aria-label="t('ملاحظة المراجعة', 'Review note')"
                :placeholder="t('ملاحظة المراجعة', 'Review note')"
                class="w-48 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs text-slate-900"
              />
              <template v-if="req.requested_email || req.requested_phone">
                <input
                  v-model="modEvidenceReferences[req.id]"
                  type="text"
                  maxlength="100"
                  :data-testid="`mod-evidence-${req.id}`"
                  :aria-label="t('مرجع إثبات الملكية', 'Ownership evidence reference')"
                  :placeholder="t('مرجع إثبات الملكية', 'Ownership evidence reference')"
                  class="w-48 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs text-slate-900"
                />
                <input
                  v-model="modReviewerPasswords[req.id]"
                  type="password"
                  autocomplete="current-password"
                  maxlength="128"
                  :data-testid="`mod-password-${req.id}`"
                  :aria-label="t('كلمة مرور المراجع الحالية', 'Reviewer current password')"
                  :placeholder="t('كلمة مرور المراجع الحالية', 'Reviewer current password')"
                  class="w-48 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs text-slate-900"
                />
                <input
                  v-model="modReviewerTotp[req.id]"
                  type="password"
                  inputmode="numeric"
                  autocomplete="one-time-code"
                  maxlength="6"
                  :data-testid="`mod-totp-${req.id}`"
                  :aria-label="t('رمز MFA إن كان مفعلاً', 'MFA code if enabled')"
                  :placeholder="t('رمز MFA إن كان مفعلاً', 'MFA code if enabled')"
                  class="w-48 rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs text-slate-900"
                />
              </template>
              <UiButton
                variant="primary"
                size="sm"
                :disabled="busy"
                :data-testid="`approve-modification-${req.id}`"
                @click="handleReviewModification(req, 'APPROVED')"
              >
                {{ t('اعتماد', 'Approve') }}
              </UiButton>
              <UiButton
                variant="danger"
                size="sm"
                :disabled="busy"
                @click="handleReviewModification(req, 'REJECTED')"
              >
                {{ t('رفض', 'Reject') }}
              </UiButton>
            </div>
          </div>
        </div>
      </div>
    </BaseCard>

    <!-- SUB-TAB 4: CUSTOMER PURCHASES -->
    <BaseCard
      v-else-if="activeSubTab === 'purchases' && canViewFinance"
      :title="t('سجل مشتريات الكروت من المحافظ', 'Customer Card Purchases Ledger')"
    >
      <div v-if="customerPurchases.length === 0" class="text-sm text-slate-500">
        {{ t('لا توجد عمليات شراء كروت بعد.', 'No customer card purchases recorded yet.') }}
      </div>
      <div v-else class="overflow-x-auto">
        <table class="min-w-full divide-y divide-slate-200 text-sm">
          <thead class="bg-slate-50 text-xs font-semibold text-slate-600">
            <tr>
              <th class="px-3 py-2 text-start">{{ t('العميل', 'Customer') }}</th>
              <th class="px-3 py-2 text-start">{{ t('الباقة', 'Package') }}</th>
              <th class="px-3 py-2 text-start">{{ t('السعر المعتمد', 'Price') }}</th>
              <th class="px-3 py-2 text-start">{{ t('التاريخ', 'Purchased At') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-slate-100">
            <tr v-for="p in customerPurchases" :key="p.id">
              <td class="px-3 py-2.5">{{ p.customer_name || `#${p.user_id}` }}</td>
              <td class="px-3 py-2.5">
                {{ props.locale === 'ar' ? p.package_name_ar : p.package_name_en }}
              </td>
              <td class="wr-num px-3 py-2.5 font-semibold text-slate-900" dir="ltr">
                {{ formatMoney(p.price_amount, p.currency_code) }}
              </td>
              <td class="wr-num px-3 py-2.5 text-xs text-slate-500" dir="ltr">
                {{ formatDateTime(p.purchased_at_utc, props.locale) }}
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </BaseCard>
    <UiConfirmDialog
      :open="closeConfirmation"
      :title="t('إغلاق الحساب', 'Close account')"
      :message="
        t(
          'الإغلاق نهائي. سيتحقق الخادم من الرصيد والالتزامات، ولن يحذف السجلات أو الكروت.',
          'Closure is permanent. The server checks the balance and obligations and retains all records and cards.',
        )
      "
      :confirm-label="t('تأكيد الإغلاق', 'Confirm closure')"
      :cancel-label="t('إلغاء', 'Cancel')"
      tone="danger"
      :loading="busy"
      :error="error"
      @confirm="handleToggleStatus('CLOSED')"
      @cancel="closeConfirmation = false"
    />
  </div>
</template>

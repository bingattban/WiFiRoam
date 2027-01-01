import { jsonHeaders } from './headers';
import type { IdentityReadiness } from './client';
const API_BASE =
  (import.meta.env.VITE_API_BASE_URL as string | undefined)?.replace(/\/$/, '') || '/api/v1';

export class ApiRequestError extends Error {
  public readonly status: number;
  public readonly code: string;

  constructor(status: number, code: string, message: string) {
    super(message);
    this.status = status;
    this.code = code;
  }
}

async function apiRequest<T>(
  path: string,
  options: {
    method?: 'GET' | 'POST' | 'PATCH' | 'PUT' | 'DELETE';
    token?: string;
    body?: unknown;
  } = {},
): Promise<T> {
  const headers = jsonHeaders(options.token || undefined);

  const isMultipart = options.body instanceof FormData;
  if (isMultipart) delete headers['Content-Type'];
  const response = await fetch(`${API_BASE}${path}`, {
    method: options.method ?? 'GET',
    headers,
    ...(options.body !== undefined
      ? { body: isMultipart ? (options.body as FormData) : JSON.stringify(options.body) }
      : {}),
  });

  const payload = (await response.json().catch(() => null)) as {
    data?: T;
    error?: { code?: string; message?: string };
    message?: string;
  } | null;

  if (!response.ok) {
    const code = payload?.error?.code ?? `HTTP_${response.status}`;
    const msg =
      payload?.error?.message ?? payload?.message ?? `Request failed (${response.status})`;
    throw new ApiRequestError(response.status, code, msg);
  }

  return (payload?.data ?? payload) as T;
}

export interface CustomerWalletSummary {
  id: number;
  user_id: number;
  currency_code: string;
  balance: string;
  status: string;
  balance_before?: string;
  balance_after?: string;
}

export interface CustomerProfileSummary {
  email_verification_status?: 'VERIFIED' | 'PENDING' | 'NOT_REQUIRED';
  id: number;
  name: string;
  username?: string | null;
  email: string | null;
  status: string;
  review_at_utc?: string | null;
  phone: string | null;
  phone_status?: 'MISSING' | 'INVALID' | 'RECORDED' | 'REVIEW_REQUIRED';
  address: string | null;
  created_at_utc?: string | null;
}

export interface CustomerRegistrationResult {
  token: string;
  expires_at_utc: string;
  user: {
    id: number;
    name: string;
    username?: string | null;
    email: string | null;
    roles: string[];
    portal_layer: 'CUSTOMER';
    identity_readiness?: IdentityReadiness;
  };
  wallet: CustomerWalletSummary;
}

export interface CustomerDashboardResponse {
  profile: CustomerProfileSummary;
  wallet: CustomerWalletSummary;
  counts: {
    purchased_cards: number;
    pending_recharge_requests: number;
    pending_modification_requests: number;
  };
  recent_purchases: CustomerPurchaseItem[];
  recent_transactions: CustomerWalletTransactionItem[];
}

export interface CustomerCardCatalogItem {
  package_id: number;
  package_version_id: number;
  code: string;
  name_ar: string;
  name_en: string;
  version_number?: number;
  description_ar?: string | null;
  description_en?: string | null;
  price_amount: string;
  currency_code: string;
  data_limit_bytes: number;
  time_limit_seconds: number;
  validity_duration_seconds: number;
  rate_limit_up_kbps?: number | null;
  rate_limit_down_kbps?: number | null;
  credential_mode: string;
  package_model: string;
  available_inventory_count?: number;
  is_available?: boolean;
  min_purchase_quantity?: number;
  max_purchase_quantity?: number;
  max_concurrent_sessions?: number;
}

export interface CustomerPurchasedCardInfo {
  voucher_id: number;
  username: string;
  password: string | null;
  credential_mode: string;
  status: string;
  data_limit_bytes: number;
  consumed_bytes: number;
  remaining_bytes: number;
  validity_duration_seconds: number;
  activated_at_utc: string | null;
  expires_at_utc: string | null;
}

export interface CustomerPurchaseOrderSummary {
  id: number;
  user_id: number;
  package_id: number;
  package_version_id: number;
  quantity: number;
  unit_price_amount: string;
  total_amount: string;
  currency_code: string;
  status: string;
  idempotency_key: string;
  wallet_transaction_id: number;
  journal_entry_id: number;
  purchased_at_utc: string;
}

export interface CustomerPurchaseItem {
  id: number;
  order_id?: number;
  purchase_order_id?: number | null;
  line_number?: number | null;
  received_as_gift?: boolean;
  user_id: number;
  package_id: number;
  package_version_id: number;
  package_code: string;
  package_name_ar: string;
  package_name_en: string;
  package_visual_tier?: string;
  price_amount: string | null;
  currency_code: string;
  status: string;
  idempotency_key: string | null;
  wallet_transaction_id: number | null;
  journal_entry_id: number | null;
  purchased_at_utc: string | null;
  card: CustomerPurchasedCardInfo;
}

export interface CustomerPurchaseResult {
  idempotent_replay: boolean;
  order?: CustomerPurchaseOrderSummary;
  purchase: CustomerPurchaseItem;
  purchases?: CustomerPurchaseItem[];
  card?: CustomerPurchasedCardInfo;
  cards?: CustomerPurchasedCardInfo[];
  wallet: CustomerWalletSummary;
}

export interface CustomerWalletTransactionItem {
  id: number;
  wallet_id: number;
  user_id: number;
  transaction_type: string;
  direction: 'CREDIT' | 'DEBIT';
  amount: string;
  currency_code: string;
  balance_before: string;
  balance_after: string;
  reference_type: string | null;
  reference_id: string | number | null;
  external_reference?: string | null;
  notes?: string | null;
  journal_entry_id?: number | null;
  created_at: string;
}

export interface RechargeEvidenceItem {
  uuid: string;
  original_filename: string;
  mime_type: string;
  file_size_bytes: number;
  malware_scan_status: string;
  original_malware_scan_status?: string;
  rescan_clean_at_utc?: string | null;
  is_locked: boolean;
}

export interface CustomerRechargeRequestItem {
  id: number;
  user_id: number;
  customer_name?: string;
  customer_email?: string;
  wallet_id: number;
  requested_amount: string;
  approved_amount: string | null;
  currency_code: string;
  payment_method: string;
  payment_reference: string;
  customer_notes: string | null;
  status: 'PENDING' | 'UNDER_REVIEW' | 'APPROVED' | 'REJECTED' | 'CANCELLED';
  evidence_required?: boolean | number;
  duplicate_flag_count?: number;
  evidences?: RechargeEvidenceItem[];
  reviewed_by_user_id?: number | null;
  reviewed_at_utc: string | null;
  review_notes: string | null;
  created_at: string;
}

export interface CustomerModificationRequestItem {
  id: number;
  user_id: number;
  customer_name?: string;
  customer_email?: string;
  requested_name: string | null;
  requested_email: string | null;
  requested_phone: string | null;
  requested_address: string | null;
  reason: string;
  status: 'PENDING' | 'APPROVED' | 'REJECTED';
  reviewed_by_user_id?: number | null;
  reviewed_at_utc: string | null;
  review_notes: string | null;
  evidence_reference?: string | null;
  created_at: string;
}

export interface AdminCustomerListItem {
  id: number;
  name: string;
  email: string | null;
  username?: string | null;
  status: string;
  phone: string | null;
  phone_status?: 'MISSING' | 'INVALID' | 'RECORDED' | 'REVIEW_REQUIRED' | null;
  address: string | null;
  wallet_balance: string | null;
  currency_code: string | null;
  purchases_count: number | null;
  pending_recharge_requests_count: number | null;
  created_at: string;
}

export interface AdminCustomerAuditEvent {
  id: number;
  action: string;
  actor_user_id: number | null;
  target_type: string;
  target_id: string;
  created_at: string;
}

export type AdminCustomerDetailPurchaseItem = Omit<
  CustomerPurchaseItem,
  | 'card'
  | 'price_amount'
  | 'idempotency_key'
  | 'wallet_transaction_id'
  | 'journal_entry_id'
  | 'purchased_at_utc'
> & {
  price_amount: string;
  idempotency_key: string;
  wallet_transaction_id: number;
  journal_entry_id: number;
  purchased_at_utc: string;
  card: Omit<CustomerPurchasedCardInfo, 'username' | 'password'> & {
    username: null;
    password: null;
  };
};

export interface AdminCustomerPurchaseAuditItem {
  id: number;
  user_id: number;
  customer_name: string;
  customer_email: string | null;
  package_id: number;
  package_code: string;
  package_name_ar: string;
  package_name_en: string;
  voucher_id: number;
  voucher_uuid: string;
  voucher_status: string;
  price_amount: string;
  currency_code: string;
  status: string;
  journal_entry_id: number;
  purchased_at_utc: string;
}

export interface AdminCustomerDetailResponse {
  customer: Omit<CustomerProfileSummary, 'phone_status' | 'email_verification_status'> & {
    phone_status?: CustomerProfileSummary['phone_status'] | null;
    email_verification_status?: CustomerProfileSummary['email_verification_status'] | null;
  };
  wallet: CustomerWalletSummary | null;
  transactions?: CustomerWalletTransactionItem[];
  wallet_transactions?: CustomerWalletTransactionItem[];
  purchases: AdminCustomerDetailPurchaseItem[];
  recharge_requests: CustomerRechargeRequestItem[];
  modification_requests: CustomerModificationRequestItem[];
  audit_events?: AdminCustomerAuditEvent[];
}

export interface AdminAccountingDashboardResponse {
  currency_code: string;
  period_code: string | null;
  partner_id: number | null;
  accounting_basis: 'CONSUMPTION_ONLY_RECOGNITION';
  liabilities_and_non_revenue: {
    customer_wallet_funding_total: string;
    customer_wallet_available_balances_total: string;
    customer_card_purchases_total: string;
    customer_card_purchases_count: number;
    unconsumed_prepaid_obligations_balance: string;
    unconsumed_prepaid_obligations_review_required?: boolean;
    active_and_generated_cards_count: number;
    active_and_generated_cards_nominal_value_non_revenue: string;
  };
  recognized_consumption_revenue: {
    total_consumed_bytes: number;
    total_consumed_seconds: number;
    recognized_consumption_value: string;
    platform_commission_amount: string;
    network_owner_entitlements_amount: string;
  };
  settlements: {
    completed_settlements_amount: string;
    outstanding_obligations_amount: string;
    unallocated_legacy_paid_amount: string;
    legacy_reconciliation_required: boolean;
  };
  networks: Array<{
    network_id: number;
    partner_id: number;
    network_code: string;
    network_name: string;
    consumed_bytes: number;
    recognized_consumption_value: string;
    platform_commission_amount: string;
    net_network_entitlement: string;
    settled_amount: string;
    outstanding_amount: string;
  }>;
}

export interface PartnerFinancialDashboardResponse {
  currency_code: string;
  period_code: string | null;
  accounting_basis?: 'CONSUMPTION_ONLY_RECOGNITION';
  summary: {
    total_consumed_bytes: number;
    total_consumed_seconds: number;
    recognized_consumption_value: string;
    platform_commission_amount: string;
    net_earned_amount: string;
    settled_amount: string;
    outstanding_amount: string;
    effective_commission_rate_percent: string;
    unallocated_legacy_paid_amount?: string;
  };
  applicable_commission_rules?: Array<{
    id: number;
    partner_id: number | null;
    package_id: number | null;
    rate_percent: string;
    fixed_amount: string;
    currency_code: string;
    effective_from_utc: string;
    effective_to_utc: string | null;
  }>;
  networks: Array<{
    network_id: number;
    partner_id: number;
    network_code: string;
    network_name: string;
    network_status: string;
    consumed_bytes: number;
    consumed_seconds: number;
    recognized_consumption_value: string;
    platform_commission_amount: string;
    net_earned_amount: string;
    settled_amount: string;
    outstanding_amount: string;
    effective_commission_rate_percent: string;
    currency_code: string;
  }>;
  periods: Array<{
    period_code: string;
    period_status?: string;
    consumed_bytes: number;
    recognized_consumption_value: string;
    platform_commission_amount: string;
    net_earned_amount: string;
    settled_amount: string;
    outstanding_amount: string;
    statement_status?: string | null;
    payment_status?: string | null;
  }>;
  settlement_history: Array<{
    id?: number;
    payment_id: number;
    statement_id: number;
    period_code: string;
    amount: string;
    currency_code: string;
    payment_source: string;
    payment_reference: string;
    paid_at_utc: string;
  }>;
}

// Public Customer Registration
export function registerCustomerAccount(input: {
  name: string;
  username: string;
  email?: string | null;
  password: string;
  password_confirmation: string;
  phone: string;
  address?: string;
  terms_version_id?: number;
  accepted_terms?: boolean;
}): Promise<CustomerRegistrationResult> {
  return apiRequest<CustomerRegistrationResult>('/auth/customer/register', {
    method: 'POST',
    body: input,
  });
}

export function requestCustomerEmailVerification(
  token: string,
): Promise<{ sent: boolean; ttl_minutes: number }> {
  return apiRequest('/auth/email/verification/request', { method: 'POST', token });
}

export function confirmCustomerEmailVerification(
  token: string,
  verificationToken: string,
): Promise<{ verified: boolean }> {
  return apiRequest('/auth/email/verification/confirm', {
    method: 'POST',
    token,
    body: { token: verificationToken },
  });
}

// Customer Self-Service APIs
export function fetchCustomerDashboard(token: string): Promise<CustomerDashboardResponse> {
  return apiRequest<CustomerDashboardResponse>('/customer/dashboard', { token });
}

export function fetchCustomerProfile(token: string): Promise<{ profile: CustomerProfileSummary }> {
  return apiRequest<{ profile: CustomerProfileSummary }>('/customer/profile', { token });
}

export function fetchCustomerWallet(token: string): Promise<{ wallet: CustomerWalletSummary }> {
  return apiRequest<{ wallet: CustomerWalletSummary }>('/customer/wallet', { token });
}

export function fetchCustomerWalletTransactions(
  token: string,
): Promise<{ wallet: CustomerWalletSummary; transactions: CustomerWalletTransactionItem[] }> {
  return apiRequest('/customer/wallet/transactions', { token });
}

export function fetchCustomerRechargeRequests(
  token: string,
): Promise<{ recharge_requests: CustomerRechargeRequestItem[] }> {
  return apiRequest('/customer/wallet/recharge-requests', { token });
}

export function submitCustomerRechargeRequest(
  token: string,
  input: {
    requested_amount: string;
    payment_method: string;
    payment_reference: string;
    customer_notes?: string;
  },
  attachments: readonly File[] = [],
): Promise<{ recharge_request: CustomerRechargeRequestItem }> {
  if (attachments.length === 0) {
    return apiRequest('/customer/wallet/recharge-requests', {
      method: 'POST',
      token,
      body: input,
    });
  }
  const form = new FormData();
  for (const [key, value] of Object.entries(input)) {
    if (value !== undefined) form.append(key, value);
  }
  for (const file of attachments) form.append('attachments[]', file);
  return apiRequest('/customer/wallet/recharge-requests', { method: 'POST', token, body: form });
}

export function uploadCustomerRechargeEvidence(
  token: string,
  requestId: number,
  files: readonly File[],
) {
  const form = new FormData();
  for (const file of files) form.append('attachments[]', file);
  return apiRequest<{ evidences: RechargeEvidenceItem[] }>(
    `/customer/wallet/recharge-requests/${requestId}/evidences`,
    { method: 'POST', token, body: form },
  );
}

export function deleteCustomerRechargeEvidence(token: string, requestId: number, uuid: string) {
  return apiRequest<{ deleted: boolean; uuid: string }>(
    `/customer/wallet/recharge-requests/${requestId}/evidences/${encodeURIComponent(uuid)}`,
    { method: 'DELETE', token },
  );
}

export function cancelCustomerRechargeRequest(token: string, requestId: number) {
  return apiRequest<{ recharge_request: CustomerRechargeRequestItem }>(
    `/customer/wallet/recharge-requests/${requestId}/cancel`,
    { method: 'POST', token, body: {} },
  );
}

/** Download as an attachment, not HTML or a preview; token stays in the Authorization header. */
export async function downloadRechargeEvidence(
  token: string,
  requestId: number,
  evidence: RechargeEvidenceItem,
  scope: 'customer' | 'admin',
): Promise<void> {
  const prefix =
    scope === 'admin' ? '/admin/wallet-recharge-requests' : '/customer/wallet/recharge-requests';
  const response = await fetch(
    `${API_BASE}${prefix}/${requestId}/evidences/${encodeURIComponent(evidence.uuid)}/download`,
    {
      headers: { Authorization: `Bearer ${token}`, Accept: 'application/octet-stream' },
      cache: 'no-store',
    },
  );
  if (!response.ok) {
    throw new ApiRequestError(
      response.status,
      'EVIDENCE_DOWNLOAD_FAILED',
      'Evidence download failed.',
    );
  }
  const bytes = await response.blob();
  const url = URL.createObjectURL(new Blob([bytes], { type: 'application/octet-stream' }));
  const link = document.createElement('a');
  link.href = url;
  link.download = evidence.original_filename.replace(/[^\p{L}\p{N}._ -]/gu, '_') || 'receipt';
  try {
    document.body.appendChild(link);
    link.click();
  } finally {
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
  }
}

export function fetchCustomerCardsCatalog(
  token: string,
): Promise<{ cards: CustomerCardCatalogItem[] }> {
  return apiRequest('/customer/cards', { token });
}

export function fetchCustomerCardDetail(
  token: string,
  packageId: number,
): Promise<{ card: CustomerCardCatalogItem }> {
  return apiRequest(`/customer/cards/${packageId}`, { token });
}

export function purchaseCustomerCard(
  token: string,
  input: { package_id: number; quantity?: number; idempotency_key: string },
): Promise<CustomerPurchaseResult> {
  return apiRequest('/customer/purchases', {
    method: 'POST',
    token,
    body: input,
  });
}

export function fetchCustomerPurchases(
  token: string,
): Promise<{ purchases: CustomerPurchaseItem[] }> {
  return apiRequest('/customer/purchases', { token });
}

export function fetchCustomerPurchaseDetail(
  token: string,
  purchaseId: number,
): Promise<{ purchase: CustomerPurchaseItem }> {
  return apiRequest(`/customer/purchases/${purchaseId}`, { token });
}

export function fetchCustomerModificationRequests(
  token: string,
): Promise<{ modification_requests: CustomerModificationRequestItem[] }> {
  return apiRequest('/customer/modification-requests', { token });
}

export function submitCustomerModificationRequest(
  token: string,
  input: {
    requested_name?: string;
    requested_email?: string;
    requested_phone?: string;
    requested_address?: string;
    reason: string;
  },
): Promise<{ modification_request: CustomerModificationRequestItem }> {
  return apiRequest('/customer/modification-requests', {
    method: 'POST',
    token,
    body: input,
  });
}

export function changeCustomerPassword(
  token: string,
  input: { current_password: string; new_password: string },
): Promise<{ changed: boolean }> {
  return apiRequest('/auth/password', {
    method: 'POST',
    token,
    body: input,
  });
}

// Admin Customer Management APIs
export interface AdminCustomerCapabilities {
  view_identity: boolean;
  view_financial: boolean;
  view_audit: boolean;
  change_status: boolean;
  close_account: boolean;
  review_modifications: boolean;
  fund_wallets: boolean;
}

export function fetchAdminCustomers(
  token: string,
  params: { search?: string; status?: string } = {},
): Promise<{ customers: AdminCustomerListItem[]; capabilities: AdminCustomerCapabilities }> {
  const qs = new URLSearchParams();
  if (params.search?.trim()) qs.set('search', params.search.trim());
  if (params.status?.trim()) qs.set('status', params.status.trim());
  const suffix = qs.toString() ? `?${qs.toString()}` : '';
  return apiRequest(`/admin/customers${suffix}`, { token });
}

export function fetchAdminCustomerDetail(
  token: string,
  customerId: number,
): Promise<AdminCustomerDetailResponse> {
  return apiRequest(`/admin/customers/${customerId}`, { token });
}

export function updateAdminCustomerStatus(
  token: string,
  customerId: number,
  input: {
    status: 'ACTIVE' | 'SUSPENDED' | 'SECURITY_SUSPENDED' | 'CLOSED';
    reason: string;
    review_at_utc?: string;
    ownership_evidence_reference?: string;
    ownership_review_confirmed?: boolean;
  },
): Promise<{ customer: CustomerProfileSummary }> {
  return apiRequest(`/admin/customers/${customerId}/status`, {
    method: 'PATCH',
    token,
    body: input,
  });
}

export function fundAdminCustomerWallet(
  token: string,
  customerId: number,
  input: { amount: string; reference: string; idempotency_key: string; notes?: string },
): Promise<{ idempotent_replay: boolean; wallet: CustomerWalletSummary }> {
  return apiRequest(`/admin/customers/${customerId}/wallet/fund`, {
    method: 'POST',
    token,
    body: input,
  });
}

export function fetchAdminRechargeRequests(
  token: string,
  status?: string,
): Promise<{ recharge_requests: CustomerRechargeRequestItem[] }> {
  const suffix = status ? `?status=${encodeURIComponent(status)}` : '';
  return apiRequest(`/admin/wallet-recharge-requests${suffix}`, { token });
}

export function approveAdminRechargeRequest(
  token: string,
  requestId: number,
  input: {
    approved_amount?: string;
    review_notes?: string;
    idempotency_key: string;
    receipt_verified: true;
    acknowledge_suspicious_flags?: boolean;
  },
): Promise<{
  idempotent_replay: boolean;
  recharge_request: CustomerRechargeRequestItem;
  wallet: CustomerWalletSummary;
}> {
  return apiRequest(`/admin/wallet-recharge-requests/${requestId}/approve`, {
    method: 'POST',
    token,
    body: input,
  });
}

export function rejectAdminRechargeRequest(
  token: string,
  requestId: number,
  input: { review_notes: string },
): Promise<{ recharge_request: CustomerRechargeRequestItem }> {
  return apiRequest(`/admin/wallet-recharge-requests/${requestId}/reject`, {
    method: 'POST',
    token,
    body: input,
  });
}

export function fetchAdminModificationRequests(
  token: string,
  status?: string,
): Promise<{ modification_requests: CustomerModificationRequestItem[] }> {
  const suffix = status ? `?status=${encodeURIComponent(status)}` : '';
  return apiRequest(`/admin/customer-modification-requests${suffix}`, { token });
}

export function reviewAdminModificationRequest(
  token: string,
  requestId: number,
  input: {
    decision: 'APPROVED' | 'REJECTED';
    review_notes?: string;
    evidence_reference?: string;
    current_password?: string;
    totp_code?: string;
  },
): Promise<{ modification_request: CustomerModificationRequestItem }> {
  return apiRequest(`/admin/customer-modification-requests/${requestId}/review`, {
    method: 'POST',
    token,
    body: input,
  });
}

export function fetchAdminCustomerPurchases(token: string): Promise<{
  purchases: AdminCustomerPurchaseAuditItem[];
}> {
  return apiRequest('/admin/customer-purchases', { token });
}

// Authoritative Financial Accounting Dashboards
export function fetchAdminAccountingDashboard(
  token: string,
  params: { period_code?: string; partner_id?: number } = {},
): Promise<AdminAccountingDashboardResponse> {
  const qs = new URLSearchParams();
  if (params.period_code) qs.set('period_code', params.period_code);
  if (params.partner_id) qs.set('partner_id', String(params.partner_id));
  const suffix = qs.toString() ? `?${qs.toString()}` : '';
  return apiRequest(`/admin/finance/accounting-dashboard${suffix}`, { token });
}

export function fetchPartnerFinancialDashboard(
  token: string,
  params: { period_code?: string } = {},
): Promise<PartnerFinancialDashboardResponse> {
  const qs = new URLSearchParams();
  if (params.period_code) qs.set('period_code', params.period_code);
  const suffix = qs.toString() ? `?${qs.toString()}` : '';
  return apiRequest(`/partner/financial-dashboard${suffix}`, { token });
}

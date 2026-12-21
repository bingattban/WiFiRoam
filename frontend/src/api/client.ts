export interface GuestVoucherStatus {
  found: boolean;
  status?: string;
  credential_mode?: string;
  remaining_bytes?: number;
  remaining_seconds?: number;
  expires_at_utc?: string | null;
}

export interface HealthStatus {
  service: string;
  status: string;
  database: string;
  default_currency: string;
  accounting_timezone: string;
}

export interface AdminRole {
  id: number;
  slug: string;
  name_en: string;
  name_ar: string;
  requires_mfa: boolean;
}

export interface AdminUser {
  id: number;
  name: string;
  username?: string | null;
  email: string;
  status: 'ACTIVE' | 'SUSPENDED';
  mfa_enabled?: boolean;
  roles: string[];
}

export interface PartnerNetworkItem {
  id: number;
  partner_id: number;
  code: string;
  name: string;
  location_label: string | null;
  coexistence_mode: string;
  status: string;
}

export interface PartnerRouterItem {
  id: number;
  partner_id: number;
  network_id: number;
  nas_identifier: string;
  routeros_generation: string;
  vpn_transport_type: string;
  status: string;
  availability_state: string;
  last_verified_contact_utc: string | null;
}

export interface SessionStats {
  scope: string;
  local_only_vouchers_excluded: boolean;
  partner_id: number | null;
  network_id: number | null;
  total_sessions_count: number;
  active_sessions_count: number;
  uncertain_sessions_count: number;
  historical_sessions_count: number;
  distinct_unified_vouchers_count: number;
  verified_optional_account_customers_count: number;
  guest_vouchers_unknown_holders_count: number;
}

export interface RoamingSessionItem {
  id: number;
  voucher_id: number;
  partner_id: number;
  network_id: number;
  state: string;
  framed_ip_address?: string | null;
  acct_session_id?: string | null;
  total_bytes?: number;
  connected_seconds?: number;
  started_at_utc?: string | null;
}

export interface PartnerStatementItem {
  id: number;
  partner_id: number;
  period_code: string;
  lifecycle_status: string;
  payment_status: string;
  currency: string;
  net_payable_amount: string;
  held_amount?: string;
  paid_amount?: string;
  outstanding_amount?: string;
}

export interface ArchiveRecordItem {
  id: number;
  partner_id: number;
  period_code: string;
  checksum_sha256: string;
  archived_at_utc: string;
}

export interface AdminPartnerItem {
  id: number;
  code: string;
  name: string;
  status: string;
}

export interface AdminVoucherItem {
  id: number;
  uuid: string;
  status: string;
  credential_mode: string;
  funding_type?: string;
  expires_at_utc?: string | null;
}

export interface EntitlementItem {
  id: number;
  partner_id: number;
  network_id?: number;
  currency: string;
  gross_amount?: string;
  net_payable_amount?: string;
  status?: string;
}

export interface BoundCustomerVoucherItem {
  uuid: string;
  status: string;
  credential_mode: string;
  activated_at_utc: string | null;
  expires_at_utc: string | null;
  linked_at_utc: string;
}

export async function checkGuestVoucherStatus(
  voucherCode: string,
  voucherPassword?: string,
): Promise<GuestVoucherStatus> {
  const body: Record<string, string> = { voucher_code: voucherCode };
  if (voucherPassword && voucherPassword.trim() !== '') {
    body.voucher_password = voucherPassword.trim();
  }

  const res = await fetch('/api/v1/public/vouchers/status', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(body),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: GuestVoucherStatus };
  return payload.data;
}

export async function fetchServiceHealth(): Promise<HealthStatus> {
  const res = await fetch('/api/v1/health', { headers: { Accept: 'application/json' } });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: HealthStatus };
  return payload.data;
}

function authHeaders(token: string): Record<string, string> {
  return {
    Accept: 'application/json',
    'Content-Type': 'application/json',
    Authorization: `Bearer ${token}`,
  };
}

export async function fetchAdminRoles(token: string): Promise<AdminRole[]> {
  const res = await fetch('/api/v1/admin/roles', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { roles: AdminRole[] } };
  return payload.data.roles;
}

export async function fetchAdminUsers(token: string): Promise<AdminUser[]> {
  const res = await fetch('/api/v1/admin/users', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { users: AdminUser[] } };
  return payload.data.users;
}

export async function createAdminUser(
  token: string,
  input: { name: string; email: string; password: string; role_slug: string; partner_id?: number },
): Promise<AdminUser> {
  const res = await fetch('/api/v1/admin/users', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: AdminUser };
  return payload.data;
}

export async function updateAdminUser(
  token: string,
  userId: number,
  input: { role_slug?: string; status?: 'ACTIVE' | 'SUSPENDED' },
): Promise<AdminUser> {
  const res = await fetch(`/api/v1/admin/users/${userId}`, {
    method: 'PATCH',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: AdminUser };
  return payload.data;
}

export async function fetchAdminPartners(token: string): Promise<AdminPartnerItem[]> {
  const res = await fetch('/api/v1/admin/partners', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { partners?: AdminPartnerItem[] } };
  return payload.data.partners ?? [];
}

export async function createAdminNetwork(
  token: string,
  input: { partner_id: number; code: string; name: string; location_label?: string },
): Promise<PartnerNetworkItem> {
  const res = await fetch('/api/v1/admin/networks', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: PartnerNetworkItem };
  return payload.data;
}

export async function createAdminVoucherBatch(
  token: string,
  input: {
    package_version_id: number;
    quantity: number;
    credential_mode?: 'CODE_ONLY' | 'EQUAL_CREDENTIALS' | 'DISTINCT_CREDENTIALS';
  },
): Promise<{ batch_id: number; generated_count: number }> {
  const res = await fetch('/api/v1/admin/voucher-batches', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({ ...input, funding_type: 'COMMERCIAL_PREPAID' }),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as {
    data: { batch_id: number; generated_count: number };
  };
  return payload.data;
}

export async function fetchAdminVouchers(token: string): Promise<AdminVoucherItem[]> {
  const res = await fetch('/api/v1/admin/vouchers', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { vouchers?: AdminVoucherItem[] } };
  return payload.data.vouchers ?? [];
}

export async function fetchAdminSessions(token: string): Promise<RoamingSessionItem[]> {
  const res = await fetch('/api/v1/admin/sessions', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { sessions?: RoamingSessionItem[] } };
  return payload.data.sessions ?? [];
}

export async function fetchAdminSessionStats(token: string): Promise<SessionStats> {
  const res = await fetch('/api/v1/admin/sessions/stats', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: SessionStats };
  return payload.data;
}

export async function disconnectAdminSession(
  token: string,
  sessionId: number,
  reason: string,
): Promise<{ status: string }> {
  const res = await fetch(`/api/v1/admin/sessions/${sessionId}/disconnect`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({ reason }),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { status: string } };
  return payload.data;
}

export async function fetchAdminEntitlements(token: string): Promise<EntitlementItem[]> {
  const res = await fetch('/api/v1/admin/billing/entitlements', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { entitlements?: EntitlementItem[] } };
  return payload.data.entitlements ?? [];
}

export async function fetchAdminArchives(token: string): Promise<ArchiveRecordItem[]> {
  const res = await fetch('/api/v1/admin/archives', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { archives?: ArchiveRecordItem[] } };
  return payload.data.archives ?? [];
}

export async function fetchPartnerNetworks(token: string): Promise<PartnerNetworkItem[]> {
  const res = await fetch('/api/v1/partner/networks', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { networks: PartnerNetworkItem[] } };
  return payload.data.networks;
}

export async function fetchPartnerRouters(token: string): Promise<PartnerRouterItem[]> {
  const res = await fetch('/api/v1/partner/routers', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { routers: PartnerRouterItem[] } };
  return payload.data.routers;
}

export async function fetchPartnerSessionStats(token: string): Promise<SessionStats> {
  const res = await fetch('/api/v1/partner/sessions/stats', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: SessionStats };
  return payload.data;
}

export async function fetchPartnerSessions(token: string): Promise<RoamingSessionItem[]> {
  const res = await fetch('/api/v1/partner/sessions', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { sessions?: RoamingSessionItem[] } };
  return payload.data.sessions ?? [];
}

export async function fetchPartnerStatements(token: string): Promise<PartnerStatementItem[]> {
  const res = await fetch('/api/v1/partner/statements', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { statements?: PartnerStatementItem[] } };
  return payload.data.statements ?? [];
}

export async function fetchPartnerArchives(token: string): Promise<ArchiveRecordItem[]> {
  const res = await fetch('/api/v1/partner/archives', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { archives?: ArchiveRecordItem[] } };
  return payload.data.archives ?? [];
}

export async function fetchCustomerBoundVouchers(
  token: string,
): Promise<BoundCustomerVoucherItem[]> {
  const res = await fetch('/api/v1/customer/vouchers', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { vouchers?: BoundCustomerVoucherItem[] } };
  return payload.data.vouchers ?? [];
}

export async function bindCustomerVoucher(
  token: string,
  voucherCode: string,
  voucherPassword?: string,
): Promise<{ linked: boolean }> {
  const body: Record<string, string> = { voucher_code: voucherCode };
  if (voucherPassword && voucherPassword.trim() !== '') {
    body.voucher_password = voucherPassword.trim();
  }

  const res = await fetch('/api/v1/customer/vouchers/bind', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  return { linked: true };
}

export interface AgentInventoryItem {
  id: number;
  voucher_id: number;
  batch_id: number;
  allocation_reference: string;
  status: string;
  allocated_at_utc: string;
  sold_at_utc: string | null;
}

export interface AgentSalesOrderItem {
  id: number;
  voucher_id: number;
  sale_reference: string | null;
  external_source_reference: string | null;
  payment_reference: string | null;
  payment_method: string;
  batch_sale_reference: string | null;
  gross_amount: string;
  commission_amount: string;
  currency_code: string;
  journal_entry_id: number;
  sold_at_utc: string;
}

export interface AgentOverviewResponse {
  agent: {
    id: number;
    agent_code: string | null;
    display_name: string;
    status: string;
    currency_code: string;
  };
  inventory_summary: {
    allocated_count: number;
    sold_count: number;
    cancelled_count: number;
  };
  sales_summary?: {
    orders_count: number;
    gross_sales_total: string;
  };
  commission_summary?: {
    earned_unpaid_total: string;
    paid_total: string;
    reversed_total: string;
  };
  inventory: AgentInventoryItem[];
  sales_orders: AgentSalesOrderItem[];
}

export interface FinanceAccountItem {
  id: number;
  code: string;
  name: string;
  account_type: string;
  currency_code: string;
  owner_type: string;
}

export interface FinanceTrialBalance {
  currency_code: string;
  total_debits: string;
  total_credits: string;
  is_balanced: boolean;
}

export interface FinanceJournalEntryItem {
  id: number;
  event_type: string;
  reference_type: string;
  reference_id: string;
  currency_code: string;
  posted_at_utc: string;
  status?: string;
}

export interface FinanceTariffItem {
  id: number;
  code: string;
  currency_code: string;
  rate_per_gb: string;
  status: string;
}

export async function fetchAgentOverview(token: string): Promise<AgentOverviewResponse> {
  const res = await fetch('/api/v1/agent/sales/overview', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: AgentOverviewResponse };
  return payload.data;
}

export async function fetchFinanceAccounts(token: string): Promise<FinanceAccountItem[]> {
  const res = await fetch('/api/v1/admin/ledger/accounts', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { accounts?: FinanceAccountItem[] } };
  return payload.data.accounts ?? [];
}

export async function fetchFinanceTrialBalance(
  token: string,
  currencyCode = 'YER',
): Promise<FinanceTrialBalance> {
  const res = await fetch(
    `/api/v1/admin/ledger/trial-balance?currency_code=${encodeURIComponent(currencyCode)}`,
    { headers: authHeaders(token) },
  );
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { trial_balance: FinanceTrialBalance } };
  return payload.data.trial_balance;
}

export async function fetchFinanceJournalEntries(
  token: string,
): Promise<FinanceJournalEntryItem[]> {
  const res = await fetch('/api/v1/admin/ledger/entries', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { entries?: FinanceJournalEntryItem[] } };
  return payload.data.entries ?? [];
}

export async function reverseFinanceJournalEntry(
  token: string,
  entryId: number,
  reason: string,
): Promise<{ reversed_entry_id: number }> {
  const res = await fetch(`/api/v1/admin/ledger/entries/${entryId}/reverse`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({ reason }),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { reversed_entry_id: number } };
  return payload.data;
}

export async function fetchFinanceTariffs(token: string): Promise<FinanceTariffItem[]> {
  const res = await fetch('/api/v1/admin/billing/tariffs', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { tariffs?: FinanceTariffItem[] } };
  return payload.data.tariffs ?? [];
}

export async function transitionStatementLifecycle(
  token: string,
  statementId: number,
  targetStatus: 'UNDER_REVIEW' | 'RECONCILED' | 'ARCHIVED',
  reason: string,
): Promise<{ lifecycle_status: string }> {
  const res = await fetch(`/api/v1/admin/statements/${statementId}/transition`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({ target_status: targetStatus, reason }),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { lifecycle_status: string } };
  return payload.data;
}

export async function recordStatementPayment(
  token: string,
  statementId: number,
  input: {
    amount: string;
    currency_code: string;
    payment_reference: string;
    payment_method: string;
  },
): Promise<{ payment_status: string }> {
  const res = await fetch(`/api/v1/admin/statements/${statementId}/payments`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { payment_status: string } };
  return payload.data;
}

export async function verifyFinanceArchive(
  token: string,
  archiveId: number,
): Promise<{ verified: boolean; checksum_sha256: string }> {
  const res = await fetch(`/api/v1/admin/archives/${archiveId}/verify`, {
    headers: authHeaders(token),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as {
    data: { verified: boolean; checksum_sha256: string };
  };
  return payload.data;
}

export interface RouterDiagnosticsResponse {
  router_id: number;
  nas_identifier: string;
  availability_state: string;
  last_verified_contact_utc: string | null;
  status: string;
}

export interface AccountingDiagnosticsResponse {
  uncertain_sessions_count?: number;
  missing_stop_count?: number;
  stale_interim_count?: number;
  alerts?: Array<{ code: string; severity: string; message: string }>;
}

export async function fetchAdminRouters(token: string): Promise<PartnerRouterItem[]> {
  const res = await fetch('/api/v1/admin/routers', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { routers?: PartnerRouterItem[] } };
  return payload.data.routers ?? [];
}

export async function fetchAdminRouterDiagnostics(
  token: string,
  routerId: number,
): Promise<RouterDiagnosticsResponse> {
  const res = await fetch(`/api/v1/admin/routers/${routerId}/diagnostics`, {
    headers: authHeaders(token),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: RouterDiagnosticsResponse };
  return payload.data;
}

export async function fetchAdminAccountingDiagnostics(
  token: string,
): Promise<AccountingDiagnosticsResponse> {
  const res = await fetch('/api/v1/admin/accounting/diagnostics', {
    headers: authHeaders(token),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: AccountingDiagnosticsResponse };
  return payload.data;
}

export async function reconcileAdminSession(
  token: string,
  sessionId: number,
  reason: string,
): Promise<{ state: string }> {
  const res = await fetch(`/api/v1/admin/sessions/${sessionId}/reconcile`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({ reason }),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { state: string } };
  return payload.data;
}

export interface AuthUserProfile {
  id: number;
  name: string;
  email: string;
  roles: string[];
  portal_layer?: 'ADMINISTRATION' | 'PARTNER_READ_ONLY' | 'DEFERRED_AGENT' | 'DEFERRED_CUSTOMER';
  partner_ids?: number[];
  mfa_enabled?: boolean;
  requires_mfa?: boolean;
  mfa_enrollment_required?: boolean;
}

export async function loginWithCredentials(
  identifier: string,
  password: string,
  totpCode?: string,
): Promise<{ token: string; mfa_enrollment_required?: boolean; user: AuthUserProfile }> {
  const trimmed = identifier.trim();
  const body: Record<string, string> = { login: trimmed, email: trimmed, password };
  if (totpCode && totpCode.trim() !== '') {
    body.totp_code = totpCode.trim();
  }
  const res = await fetch('/api/v1/auth/login', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(body),
  });
  if (!res.ok) {
    let code = '';
    try {
      const errBody = (await res.json()) as { error?: { code?: string; message?: string } };
      code = errBody?.error?.code ?? '';
    } catch {
      // ignore non-JSON error body
    }
    throw new Error(code ? `${code} (HTTP_${res.status})` : `HTTP_${res.status}`);
  }
  const payload = (await res.json()) as {
    data: { token: string; mfa_enrollment_required?: boolean; user: AuthUserProfile };
  };
  return payload.data;
}

export async function logoutPortal(token: string): Promise<void> {
  const res = await fetch('/api/v1/auth/logout', { method: 'POST', headers: authHeaders(token) });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
}

export async function enrollPortalMfa(token: string): Promise<string> {
  const res = await fetch('/api/v1/auth/mfa/enroll', {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: { provisioning_secret: string } };
  return payload.data.provisioning_secret;
}

export async function confirmPortalMfa(token: string, code: string): Promise<void> {
  const res = await fetch('/api/v1/auth/mfa/confirm', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({ totp_code: code }),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
}

export async function requestPasswordRecovery(
  email: string,
): Promise<{ accepted: boolean; ttl_minutes: number }> {
  const res = await fetch('/api/v1/auth/recovery/request', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify({ email }),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { accepted: boolean; ttl_minutes: number } };
  return payload.data;
}

export async function resetPasswordWithToken(input: {
  email: string;
  token: string;
  new_password: string;
}): Promise<{ password_reset: boolean; sessions_revoked: boolean }> {
  const res = await fetch('/api/v1/auth/recovery/reset', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(input),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as {
    data: { password_reset: boolean; sessions_revoked: boolean };
  };
  return payload.data;
}

export async function changeAccountPassword(
  token: string,
  input: { current_password: string; new_password: string },
): Promise<{ password_changed: boolean; other_sessions_revoked: boolean }> {
  const res = await fetch('/api/v1/auth/password', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as {
    data: { password_changed: boolean; other_sessions_revoked: boolean };
  };
  return payload.data;
}

export async function recordAgentVoucherSale(
  token: string,
  input: {
    voucher_id: number;
    idempotency_key: string;
    sale_reference?: string;
    external_source_reference: string;
    external_sale_confirmed: true;
    payment_reference?: string;
    payment_method: 'CASH' | 'BANK_TRANSFER' | 'MOBILE_MONEY' | 'WALLET';
  },
): Promise<{ sales_order_id: number; order: AgentSalesOrderItem }> {
  const res = await fetch('/api/v1/agent/sales/orders', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as {
    data: { sales_order_id: number; order: AgentSalesOrderItem };
  };
  return payload.data;
}

export async function fetchAuthenticatedProfile(token: string): Promise<AuthUserProfile> {
  const res = await fetch('/api/v1/auth/me', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: AuthUserProfile };
  return payload.data;
}

export interface SystemUpdateRunSummary {
  run_uuid: string;
  operation_type: 'UPDATE' | 'IMAGE_ROLLBACK' | 'SCHEMA_RECOVERY';
  status: string;
  from_version: string;
  target_version: string;
  release_tag: string;
  backup_encrypted: boolean;
  backup_verified: boolean;
  post_update_health_passed: boolean;
  schema_compatible: boolean;
  failure_code: string | null;
  failure_summary: string | null;
  started_at_utc: string | null;
  completed_at_utc: string | null;
}

export interface SystemUpdaterStatus {
  current_version: string;
  trusted_provenance_issuers: string[];
  update_in_progress: boolean;
  recovery_grant_hold_active: boolean;
  pending_outbox_count: number;
  recent_runs: SystemUpdateRunSummary[];
}

export async function getSystemUpdaterStatus(token: string): Promise<SystemUpdaterStatus> {
  const res = await fetch('/api/v1/admin/system/updates/status', {
    headers: authHeaders(token),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: SystemUpdaterStatus };
  return payload.data;
}

export async function applySystemUpdate(
  token: string,
  body: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  const res = await fetch('/api/v1/admin/system/updates/apply', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  const payload = (await res.json()) as {
    data?: Record<string, unknown>;
    error?: { code?: string };
  };
  if (!res.ok) {
    throw new Error(
      String(payload.data?.failure_code ?? payload.error?.code ?? `HTTP_${res.status}`),
    );
  }
  return payload.data ?? {};
}

export async function executeSystemRollback(
  token: string,
  body: Record<string, unknown>,
): Promise<Record<string, unknown>> {
  const res = await fetch('/api/v1/admin/system/updates/rollback', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  const payload = (await res.json()) as {
    data?: Record<string, unknown>;
    error?: { code?: string };
  };
  if (!res.ok) {
    throw new Error(
      String(payload.data?.failure_code ?? payload.error?.code ?? `HTTP_${res.status}`),
    );
  }
  return payload.data ?? {};
}

export async function releaseRecoveryGrantHold(
  token: string,
): Promise<{ released: boolean; recovery_grant_hold_active: boolean }> {
  const res = await fetch('/api/v1/admin/system/updates/reconcile-release-hold', {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as {
    data: { released: boolean; recovery_grant_hold_active: boolean };
  };
  return payload.data;
}

// =========================================================================
// Phase 22: Notifications, Scoped/Async Exports, Voucher Print/QR,
// Operations Anomalies & Public Discovery
// =========================================================================

export interface NotificationItem {
  id: number;
  category: string;
  event_type?: string;
  title_ar: string;
  title_en: string;
  body_ar?: string;
  body_en?: string;
  delivery_status: string;
  read_at_utc: string | null;
  created_at?: string;
}

export interface NotificationsListResponse {
  notifications: NotificationItem[];
  unread_count: number;
  pagination?: Record<string, unknown>;
}

export interface ScopedExportResponse {
  job_id: number;
  job_uuid: string;
  report_type: string;
  format: string;
  row_count: number;
  content_sha256: string;
  file_name: string;
  mime_type: string;
  expires_at_utc: string;
  download_token: string;
  download_path: string;
  totals: Record<string, unknown>;
}

export interface AsyncExportEnqueueResponse {
  job_id: number;
  job_uuid: string;
  status: string;
  queue_name: string;
  attempt_count: number;
  deduplicated: boolean;
}

export interface ExportJobStatusResponse {
  job_id: number;
  job_uuid: string;
  report_type: string;
  format: string;
  queue_name: string;
  status: string;
  attempt_count: number;
  row_count: number;
  content_sha256: string | null;
  completed_at_utc?: string | null;
  expires_at_utc?: string | null;
  retention_until_utc?: string | null;
}

export interface VoucherPrintCard {
  voucher_uuid: string;
  credential_mode: string;
  username_display: string;
  password_display: string | null;
  qr_payload: string;
  qr_svg: string;
}

export interface VoucherPrintResponse {
  batch_id: number;
  batch_code: string;
  template: string;
  credential_mode: string;
  voucher_count: number;
  cards: VoucherPrintCard[];
  html: string;
  pdf_base64: string | null;
  content_sha256: string;
}

export interface AnomalyHoldItem {
  id: number;
  partner_id: number;
  partner_name: string;
  partner_entitlement_id?: number;
  reason_code: string;
  held_net_partner_amount: string;
  status: string;
}

export interface AnomalyVisibilityResponse {
  source_engine: string;
  duplicate_engine_created: boolean;
  automatic_payout_release_permitted: boolean;
  can_review_and_release: boolean;
  summary: {
    active_holds_count: number;
    active_held_partner_amount: string;
    released_holds_count: number;
    corrected_holds_count: number;
    operational_flagged_signals_count: number;
  };
  holds: AnomalyHoldItem[];
  pagination?: Record<string, unknown>;
}

export interface PublicDiscoveryNetwork {
  network_code: string;
  network_name: string;
  location_label: string | null;
  partner_name_ar: string;
  partner_name_en: string;
}

export interface PublicDiscoveryResponse {
  release_scope: string;
  networks_count: number;
  networks: PublicDiscoveryNetwork[];
}

export async function fetchNotifications(
  token: string,
  params?: { unread_only?: boolean; category?: string },
): Promise<NotificationsListResponse> {
  const qs = new URLSearchParams();
  if (params?.unread_only) {
    qs.set('unread_only', '1');
  }
  if (params?.category) {
    qs.set('category', params.category);
  }
  const suffix = qs.toString() ? `?${qs.toString()}` : '';
  const res = await fetch(`/api/v1/notifications${suffix}`, {
    method: 'GET',
    headers: authHeaders(token),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: NotificationsListResponse };
  return payload.data;
}

export async function markNotificationRead(
  token: string,
  notificationId: number,
): Promise<{ id: number; read: boolean }> {
  const res = await fetch(`/api/v1/notifications/${notificationId}/read`, {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { id: number; read: boolean } };
  return payload.data;
}

export async function exportScopedReport(
  token: string,
  reportType: string,
  body: { format: 'PDF' | 'XLSX'; ttl_minutes?: number; [key: string]: unknown },
): Promise<ScopedExportResponse> {
  const res = await fetch(`/api/v1/exports/reports/${encodeURIComponent(reportType)}`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: ScopedExportResponse };
  return payload.data;
}

export async function enqueueAsyncReport(
  token: string,
  reportType: string,
  body: { format: 'PDF' | 'XLSX'; idempotency_key: string; retention_days?: number },
): Promise<AsyncExportEnqueueResponse> {
  const res = await fetch(`/api/v1/exports/reports/${encodeURIComponent(reportType)}/async`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: AsyncExportEnqueueResponse };
  return payload.data;
}

export async function fetchExportJobStatus(
  token: string,
  jobUuid: string,
): Promise<ExportJobStatusResponse> {
  const res = await fetch(`/api/v1/exports/jobs/${encodeURIComponent(jobUuid)}`, {
    method: 'GET',
    headers: authHeaders(token),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: ExportJobStatusResponse };
  return payload.data;
}

export function buildExportDownloadUrl(jobUuid: string, downloadToken: string): string {
  return `/api/v1/exports/jobs/${encodeURIComponent(jobUuid)}/download?token=${encodeURIComponent(downloadToken)}`;
}

export async function printVoucherBatch(
  token: string,
  body: {
    batch_id: number;
    template?: 'STANDARD_GRID_A4' | 'THERMAL_80MM' | 'COMPACT_CARD';
    include_pdf?: boolean;
    limit?: number;
  },
): Promise<VoucherPrintResponse> {
  const res = await fetch('/api/v1/vouchers/print', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: VoucherPrintResponse };
  return payload.data;
}

export async function fetchOperationsAnomalies(
  token: string,
  params?: { partner_id?: number; status?: string },
): Promise<AnomalyVisibilityResponse> {
  const qs = new URLSearchParams();
  if (params?.partner_id) {
    qs.set('partner_id', String(params.partner_id));
  }
  if (params?.status) {
    qs.set('status', params.status);
  }
  const suffix = qs.toString() ? `?${qs.toString()}` : '';
  const res = await fetch(`/api/v1/operations/anomalies${suffix}`, {
    method: 'GET',
    headers: authHeaders(token),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: AnomalyVisibilityResponse };
  return payload.data;
}

export async function fetchPublicDiscovery(search?: string): Promise<PublicDiscoveryResponse> {
  const qs = new URLSearchParams();
  if (search && search.trim() !== '') {
    qs.set('search', search.trim());
  }
  const suffix = qs.toString() ? `?${qs.toString()}` : '';
  const res = await fetch(`/api/v1/public/discovery${suffix}`, {
    method: 'GET',
    headers: { Accept: 'application/json' },
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: PublicDiscoveryResponse };
  return payload.data;
}

export interface LoginPageDesignItem {
  id: number;
  name: string;
  status: string;
  release_tag: string | null;
  button_label_ar: string;
  button_label_en: string;
  placement_slot: string;
  accent_color: string;
}

export interface LoginPageProfileItem {
  id: number;
  network_id: number;
  network_name: string;
  router_id: number;
  router_name: string;
  profile_name: string;
  deployment_status: string;
  desired_release_tag: string | null;
  observed_release_tag: string | null;
  button_visible: boolean;
  last_verified_at_utc: string | null;
}

export interface LoginPageReleaseItem {
  id: number;
  design_id: number;
  release_tag: string;
  content_sha256?: string;
  approved_at_utc?: string;
}

export interface LoginPageOverviewResponse {
  designs: LoginPageDesignItem[];
  releases?: LoginPageReleaseItem[];
  profiles: LoginPageProfileItem[];
  recent_jobs?: Record<string, unknown>[];
}

export async function fetchLoginPagesOverview(token: string): Promise<LoginPageOverviewResponse> {
  const res = await fetch('/api/v1/admin/login-pages', {
    method: 'GET',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: LoginPageOverviewResponse };
  return payload.data;
}

export async function saveLoginPageDesign(
  token: string,
  body: {
    name: string;
    button_label_ar: string;
    button_label_en: string;
    placement_slot: string;
    accent_color: string;
  },
): Promise<LoginPageDesignItem> {
  const res = await fetch('/api/v1/admin/login-pages/designs', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: LoginPageDesignItem };
  return payload.data;
}

export async function approveLoginPageRelease(
  token: string,
  designId: number,
): Promise<LoginPageDesignItem> {
  const res = await fetch(`/api/v1/admin/login-pages/designs/${designId}/approve`, {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: LoginPageDesignItem };
  return payload.data;
}

export async function qualifyLoginPageProfile(
  token: string,
  body: {
    router_id: number;
    profile_name: string;
    original_login_html: string;
    placement_anchor?: string;
    target_consent_recorded?: boolean;
  },
): Promise<Record<string, unknown>> {
  const res = await fetch('/api/v1/admin/login-pages/profiles/qualify', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export async function previewLoginPageProfile(
  token: string,
  profileId: number,
  releaseId: number,
  placementAnchor?: string,
  visible = true,
): Promise<{ diff_preview: string; unified_page_html: string; patched_original_html?: string }> {
  const res = await fetch(`/api/v1/admin/login-pages/profiles/${profileId}/preview`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({
      release_id: releaseId,
      placement_anchor: placementAnchor,
      visible,
    }),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: { diff_preview: string; unified_page_html: string; patched_original_html?: string };
  };
  return payload.data;
}

export async function executeLoginPageOperation(
  token: string,
  profileId: number,
  body: {
    operation_type: string;
    release_id?: number;
    placement_anchor?: string;
    idempotency_key?: string;
  },
): Promise<Record<string, unknown>> {
  const res = await fetch(`/api/v1/admin/login-pages/profiles/${profileId}/operations`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export async function publishLoginPageBatch(
  token: string,
  body: {
    release_id: number;
    profile_ids: number[];
    idempotency_key: string;
    verified_on_device?: boolean;
  },
): Promise<{
  succeeded_count?: number;
  failed_count?: number;
  results?: Record<string, unknown>[];
}> {
  const res = await fetch('/api/v1/admin/login-pages/publish-batch', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: { succeeded_count?: number; failed_count?: number; results?: Record<string, unknown>[] };
  };
  return payload.data;
}

export async function fetchRouterLoginPageDetail(
  token: string,
  routerId: number,
): Promise<{
  router_id: number;
  profiles: LoginPageProfileItem[];
  history: Record<string, unknown>[];
}> {
  const res = await fetch(`/api/v1/admin/routers/${routerId}/login-page`, {
    method: 'GET',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: {
      router_id: number;
      profiles: LoginPageProfileItem[];
      history: Record<string, unknown>[];
    };
  };
  return payload.data;
}

export interface PartnerLoginPageStatusItem {
  profile_id: number;
  network_id: number;
  network_name: string;
  router_id: number;
  router_name: string;
  profile_name: string;
  deployment_status: string;
  observed_release_tag: string | null;
  button_visible: boolean;
  last_verified_at_utc: string | null;
}

export async function fetchPartnerLoginPagesStatus(
  token: string,
): Promise<PartnerLoginPageStatusItem[]> {
  const res = await fetch('/api/v1/partner/login-pages/status', {
    method: 'GET',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: { profiles: PartnerLoginPageStatusItem[] } };
  return payload.data.profiles ?? [];
}

export async function cancelVoucherAccess(
  token: string,
  voucherId: number,
  body: { reason_code: string; idempotency_key: string },
): Promise<Record<string, unknown>> {
  const res = await fetch(`/api/v1/admin/sales/vouchers/${voucherId}/cancel`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export interface BackupSnapshotItem {
  id: number;
  snapshot_uuid: string;
  filename: string;
  local_status: string;
  local_sha256: string | null;
  external_status: string;
  size_bytes: number;
  is_retained: boolean;
  started_at_utc: string;
}

export interface BackupStatusResponse {
  policy: {
    auto_enabled: boolean;
    interval_hours: number;
    max_retained_snapshots: number;
    hard_max_retained_cap: number;
    naming_timezone: string;
    binlog_shipping_interval_minutes: number;
    rpo_target_minutes: number;
    rto_target_minutes: number;
  };
  google_drive: {
    provider: string;
    oauth_app_configured: boolean;
    status: string;
    account_email_masked: string | null;
    quota_used_bytes: number | null;
    quota_available_bytes: number | null;
    quota_unknown: boolean;
  };
  retained_verified_count: number;
  snapshots: BackupSnapshotItem[];
}

export async function fetchBackupStatus(token: string): Promise<BackupStatusResponse> {
  const res = await fetch('/api/v1/admin/backups/status', {
    method: 'GET',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: BackupStatusResponse };
  return payload.data;
}

export async function updateBackupPolicy(
  token: string,
  body: {
    auto_enabled: boolean;
    interval_hours: number;
    max_retained_snapshots: number;
    binlog_shipping_interval_minutes: number;
  },
): Promise<Record<string, unknown>> {
  const res = await fetch('/api/v1/admin/backups/policy', {
    method: 'PUT',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export async function initiateGoogleDriveOAuth(
  token: string,
): Promise<{ authorization_url: string; state: string; scope: string }> {
  const res = await fetch('/api/v1/admin/backups/google-drive/oauth/initiate', {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: { authorization_url: string; state: string; scope: string };
  };
  return payload.data;
}

export async function completeGoogleDriveOAuth(
  token: string,
  body: { code: string; state: string; folder_id?: string | null },
): Promise<Record<string, unknown>> {
  const res = await fetch('/api/v1/admin/backups/google-drive/oauth/complete', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export async function disconnectGoogleDrive(token: string): Promise<Record<string, unknown>> {
  const res = await fetch('/api/v1/admin/backups/google-drive/disconnect', {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export async function refreshGoogleDriveQuota(token: string): Promise<Record<string, unknown>> {
  const res = await fetch('/api/v1/admin/backups/google-drive/quota/refresh', {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export async function triggerManualBackup(token: string): Promise<BackupSnapshotItem> {
  const res = await fetch('/api/v1/admin/backups/snapshots', {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: BackupSnapshotItem };
  return payload.data;
}

export async function shipBinlogCheckpoint(
  token: string,
): Promise<{ binlog_file: string; binlog_position: number }> {
  const res = await fetch('/api/v1/admin/backups/binlogs/ship', {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: { binlog_file: string; binlog_position: number } };
  return payload.data;
}

export async function verifyBackupSnapshot(
  token: string,
  snapshotId: number,
): Promise<Record<string, unknown>> {
  const res = await fetch(`/api/v1/admin/backups/snapshots/${snapshotId}/verify`, {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export async function runBackupRecoveryDrill(
  token: string,
  snapshotId: number,
): Promise<{ status: string; measured_rpo_seconds: number; measured_rto_seconds: number }> {
  const res = await fetch(`/api/v1/admin/backups/snapshots/${snapshotId}/recovery-drill`, {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: { status: string; measured_rpo_seconds: number; measured_rto_seconds: number };
  };
  return payload.data;
}

export type VoucherStockState =
  | 'PENDING_APPROVAL'
  | 'READY_UNUSED'
  | 'ACTIVATED_UNUSED'
  | 'USED'
  | 'EXPIRED'
  | 'EXHAUSTED'
  | 'SUSPENDED'
  | 'CANCELLED'
  | 'FUNDING_REVIEW';

export interface VoucherStock {
  total: number;
  activated: number;
  used: number;
  expiring_soon_7d?: number;
  low_stock_alert?: {
    threshold: number;
    ready_unused_count: number;
    is_low: boolean;
  };
  counts: Partial<Record<VoucherStockState, number>>;
  batches: {
    id: number;
    batch_code: string;
    package_version_id: number;
    quantity: number;
    currency_code: string;
    total_amount: string | null;
    approved_at_utc: string | null;
    valid_approval: number | null;
    counts: Partial<Record<VoucherStockState, number>>;
  }[];
  vouchers: {
    id: number;
    batch_id: number;
    inventory_state: VoucherStockState;
    activated_at_utc: string | null;
    expires_at_utc: string | null;
    confirmed_bytes_consumed: number | null;
    confirmed_seconds_consumed: number | null;
  }[];
  page: number;
  last_page: number;
}

export async function fetchVoucherStock(
  token: string,
  batchId: string,
  state: string,
  page: number,
  expiringWithinDays = '',
): Promise<VoucherStock> {
  const params = new URLSearchParams({ page: String(page) });
  if (batchId) params.set('batch_id', batchId);
  if (state) params.set('state', state);
  if (expiringWithinDays) params.set('expiring_within_days', String(expiringWithinDays));
  const response = await fetch(`/api/v1/admin/voucher-stock?${params}`, {
    headers: authHeaders(token),
  });
  if (!response.ok) throw new Error(`HTTP_${response.status}`);
  const result = ((await response.json()) as { data: VoucherStock }).data;
  if (
    !result ||
    !result.counts ||
    !Array.isArray(result.batches) ||
    !Array.isArray(result.vouchers)
  ) {
    throw new Error('INVALID_STOCK_RESPONSE');
  }
  return result;
}

export type VoucherPrintTemplate =
  'A4_10_PER_PAGE' | 'A4_20_PER_PAGE' | 'STANDARD_GRID_A4' | 'THERMAL_80MM' | 'COMPACT_CARD';

export interface VoucherBatchPrintPayload {
  batch_id: number;
  batch_code: string;
  template: VoucherPrintTemplate;
  voucher_count: number;
  html: string;
  content_sha256: string;
}

export async function printVoucherBatch(
  token: string,
  batchId: number,
  template: VoucherPrintTemplate = 'A4_10_PER_PAGE',
  limit = 100,
): Promise<VoucherBatchPrintPayload> {
  const response = await fetch('/api/v1/vouchers/print', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({
      batch_id: batchId,
      template,
      include_pdf: false,
      limit,
    }),
  });
  if (!response.ok) {
    const payload = (await response.json().catch(() => null)) as {
      message?: string;
      error?: { message?: string };
    } | null;
    throw new Error(payload?.error?.message ?? payload?.message ?? `HTTP_${response.status}`);
  }
  return ((await response.json()) as { data: VoucherBatchPrintPayload }).data;
}

export async function approveVoucherStock(
  token: string,
  batchId: number,
  externalReference: string,
  verifiedTotal: string,
): Promise<void> {
  const response = await fetch(`/api/v1/admin/voucher-batches/${batchId}/funding-approval`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({
      external_reference: externalReference,
      verified_total_amount: verifiedTotal,
      funds_received_and_not_previously_recorded: true,
    }),
  });
  if (!response.ok) {
    const payload = (await response.json().catch(() => null)) as {
      message?: string;
      error?: { message?: string };
    } | null;
    throw new Error(payload?.error?.message ?? payload?.message ?? `HTTP_${response.status}`);
  }
}

export interface PartnerRegistrationPayload {
  owner_name: string;
  network_name: string;
  coverage_areas: string;
  username: string;
  password: string;
  password_confirmation: string;
  email: string;
  alomqi_account_number: string;
  accepted_terms: boolean;
  locale: 'ar' | 'en';
}

export interface PartnerRegistrationSubmitResponse {
  registration_uuid: string;
  status: string;
  email_masked: string;
  otp_expires_in_seconds: number;
  email_provider_configured: boolean;
  otp_delivered: boolean;
  otp_channel: string;
}

export interface PartnerOtpVerifyResponse {
  registration_uuid: string;
  status: string;
  message_ar: string;
  message_en: string;
}

export interface AdminPartnerRegistrationItem {
  id: number;
  registration_uuid: string;
  owner_name: string;
  network_name: string;
  coverage_areas: string;
  username: string;
  email: string;
  alomqi_account_number: string;
  status: string;
  email_verified_at_utc: string | null;
  rejection_reason: string | null;
  internal_review_notes?: string | null;
  created_at: string | null;
}

export async function fetchLandingTheme(): Promise<LandingThemeResponse> {
  const res = await fetch('/api/v1/public/landing-theme', {
    method: 'GET',
    headers: { Accept: 'application/json' },
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: LandingThemeResponse };
  return payload.data;
}

export async function submitPartnerRegistration(
  body: PartnerRegistrationPayload,
): Promise<PartnerRegistrationSubmitResponse> {
  const res = await fetch('/api/v1/public/partner-registrations', {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
  const payload = (await res.json()) as {
    data?: PartnerRegistrationSubmitResponse;
    error?: { code?: string; message?: string };
    message?: string;
  };
  if (!res.ok || !payload.data) {
    throw new Error(payload.error?.message || payload.message || `HTTP_${res.status}`);
  }
  return payload.data;
}

export async function verifyPartnerEmailOtp(
  registrationUuid: string,
  otpCode: string,
): Promise<PartnerOtpVerifyResponse> {
  const res = await fetch(
    `/api/v1/public/partner-registrations/${encodeURIComponent(registrationUuid)}/verify-email`,
    {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ otp_code: otpCode }),
    },
  );
  const payload = (await res.json()) as {
    data?: PartnerOtpVerifyResponse;
    error?: { code?: string; message?: string };
    message?: string;
  };
  if (!res.ok || !payload.data) {
    throw new Error(payload.error?.message || payload.message || `HTTP_${res.status}`);
  }
  return payload.data;
}

export async function resendPartnerEmailOtp(
  registrationUuid: string,
  locale: 'ar' | 'en',
): Promise<PartnerRegistrationSubmitResponse> {
  const res = await fetch(
    `/api/v1/public/partner-registrations/${encodeURIComponent(registrationUuid)}/resend-otp`,
    {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ locale }),
    },
  );
  const payload = (await res.json()) as {
    data?: PartnerRegistrationSubmitResponse;
    error?: { code?: string; message?: string };
    message?: string;
  };
  if (!res.ok || !payload.data) {
    throw new Error(payload.error?.message || payload.message || `HTTP_${res.status}`);
  }
  return payload.data;
}

export async function fetchAdminPartnerRegistrations(
  token: string,
  status?: string,
): Promise<AdminPartnerRegistrationItem[]> {
  const q = status ? `?status=${encodeURIComponent(status)}` : '';
  const res = await fetch(`/api/v1/admin/partner-registrations${q}`, {
    method: 'GET',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: { registrations: AdminPartnerRegistrationItem[] };
  };
  return payload.data.registrations;
}

export async function approvePartnerRegistration(
  token: string,
  registrationId: number,
): Promise<Record<string, unknown>> {
  const res = await fetch(`/api/v1/admin/partner-registrations/${registrationId}/approve`, {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export async function rejectPartnerRegistration(
  token: string,
  registrationId: number,
  reason: string,
): Promise<Record<string, unknown>> {
  const res = await fetch(`/api/v1/admin/partner-registrations/${registrationId}/reject`, {
    method: 'POST',
    headers: { ...authHeaders(token), 'Content-Type': 'application/json' },
    body: JSON.stringify({ reason }),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export interface ScreenDesignUploadItem {
  id: number;
  upload_uuid: string;
  screen_key: string;
  file_name: string;
  file_type: string;
  content_sha256: string;
  size_bytes: number;
  status: string;
  validation?: { valid?: boolean; zero_cdn_verified?: boolean; warnings?: string[] } | null;
  activated_at_utc: string | null;
  created_at: string | null;
}

export async function fetchAdminScreenDesigns(
  token: string,
  screenKey?: string,
): Promise<{
  catalog: Record<
    string,
    {
      label_ar: string;
      label_en: string;
      allowed_types: string[];
      require_hotspot_markers: boolean;
    }
  >;
  uploads: ScreenDesignUploadItem[];
}> {
  const q = screenKey ? `?screen_key=${encodeURIComponent(screenKey)}` : '';
  const res = await fetch(`/api/v1/admin/screen-designs${q}`, {
    method: 'GET',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: {
      catalog: Record<
        string,
        {
          label_ar: string;
          label_en: string;
          allowed_types: string[];
          require_hotspot_markers: boolean;
        }
      >;
      uploads: ScreenDesignUploadItem[];
    };
  };
  return payload.data;
}

export async function uploadAdminScreenDesign(
  token: string,
  screenKey: string,
  fileName: string,
  content: string,
): Promise<ScreenDesignUploadItem & { preview_html?: string | null }> {
  const res = await fetch('/api/v1/admin/screen-designs/upload', {
    method: 'POST',
    headers: { ...authHeaders(token), 'Content-Type': 'application/json' },
    body: JSON.stringify({ screen_key: screenKey, file_name: fileName, content }),
  });
  const payload = (await res.json()) as {
    data?: ScreenDesignUploadItem & { preview_html?: string | null };
    error?: { message?: string };
    message?: string;
  };
  if (!res.ok || !payload.data) {
    throw new Error(payload.error?.message || payload.message || `HTTP_${res.status}`);
  }
  return payload.data;
}

export async function activateAdminScreenDesign(
  token: string,
  uploadId: number,
): Promise<{
  id: number;
  screen_key: string;
  status: string;
  requires_separate_router_deploy: boolean;
}> {
  const res = await fetch(`/api/v1/admin/screen-designs/${uploadId}/activate`, {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: {
      id: number;
      screen_key: string;
      status: string;
      requires_separate_router_deploy: boolean;
    };
  };
  return payload.data;
}

export async function resetAdminScreenDesignDefault(
  token: string,
  screenKey: string,
): Promise<{ screen_key: string; status: string }> {
  const res = await fetch(
    `/api/v1/admin/screen-designs/${encodeURIComponent(screenKey)}/reset-default`,
    {
      method: 'POST',
      headers: authHeaders(token),
    },
  );
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: { screen_key: string; status: string } };
  return payload.data;
}

export interface ActivePublicScreenDesign {
  upload_uuid: string;
  screen_key: string;
  file_name: string;
  file_type: 'html' | 'css' | 'json' | string;
  content_sha256: string;
  content_body: string;
  activated_at_utc: string | null;
}

export async function fetchPublicActiveScreenDesign(
  screenKey: string,
): Promise<ActivePublicScreenDesign | null> {
  const res = await fetch(`/api/v1/public/screen-designs/${encodeURIComponent(screenKey)}/active`, {
    method: 'GET',
    headers: { Accept: 'application/json' },
  });
  if (!res.ok) return null;
  const payload = (await res.json()) as {
    data?: { screen_key: string; active_design: ActivePublicScreenDesign | null };
  };
  return payload.data?.active_design ?? null;
}

export async function promoteHotspotScreenDesignRelease(
  token: string,
  uploadId: number,
): Promise<{
  upload_id: number;
  release_id: number;
  release_tag: string;
  content_sha256: string;
  status: string;
  router_mutated: boolean;
}> {
  const res = await fetch(`/api/v1/admin/screen-designs/${uploadId}/promote-hotspot-release`, {
    method: 'POST',
    headers: authHeaders(token),
  });
  const payload = (await res.json()) as {
    data?: {
      upload_id: number;
      release_id: number;
      release_tag: string;
      content_sha256: string;
      status: string;
      router_mutated: boolean;
    };
    error?: { message?: string };
    message?: string;
  };
  if (!res.ok || !payload.data) {
    throw new Error(payload.error?.message || payload.message || `HTTP_${res.status}`);
  }
  return payload.data;
}

export interface PartnerTermsDocument {
  version: number;
  content_ar: string;
  content_en: string;
  updated_at: string | null;
}

export async function fetchPublicPartnerTerms(): Promise<PartnerTermsDocument | null> {
  const res = await fetch('/api/v1/public/partner-terms', {
    method: 'GET',
    headers: { Accept: 'application/json' },
  });
  if (!res.ok) return null;
  const payload = (await res.json()) as { data?: { terms?: PartnerTermsDocument } };
  return payload.data?.terms ?? null;
}

export async function updateAdminPartnerTerms(
  token: string,
  contentAr: string,
  contentEn?: string,
): Promise<PartnerTermsDocument> {
  const res = await fetch('/api/v1/admin/portal-settings/partner-terms', {
    method: 'PUT',
    headers: { ...authHeaders(token), 'Content-Type': 'application/json' },
    body: JSON.stringify({ content_ar: contentAr, content_en: contentEn ?? '' }),
  });
  const payload = (await res.json()) as {
    data?: { terms: PartnerTermsDocument };
    error?: { message?: string };
    message?: string;
  };
  if (!res.ok || !payload.data?.terms) {
    throw new Error(payload.error?.message || payload.message || `HTTP_${res.status}`);
  }
  return payload.data.terms;
}

export async function updateAdminLandingTheme(
  token: string,
  body: LandingThemeApiPayload,
): Promise<LandingThemeApiPayload> {
  const res = await fetch('/api/v1/admin/portal-settings/landing-theme', {
    method: 'PUT',
    headers: { ...authHeaders(token), 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
  });
  const payload = (await res.json()) as {
    data?: { theme: LandingThemeApiPayload };
    error?: { message?: string };
    message?: string;
  };
  if (!res.ok || !payload.data?.theme) {
    throw new Error(payload.error?.message || payload.message || `HTTP_${res.status}`);
  }
  return payload.data.theme;
}

export interface ActiveAuthSessionItem {
  id: number;
  name: string;
  abilities: string[];
  last_used_at_utc: string | null;
  expires_at_utc: string | null;
  created_at_utc: string | null;
  is_current: boolean;
}

export async function fetchActiveSessions(token: string): Promise<ActiveAuthSessionItem[]> {
  const res = await fetch('/api/v1/auth/sessions', {
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data?: { sessions?: ActiveAuthSessionItem[] } };
  return payload.data?.sessions ?? [];
}

export async function revokeActiveSession(token: string, tokenId: number): Promise<void> {
  const res = await fetch(`/api/v1/auth/sessions/${tokenId}`, {
    method: 'DELETE',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
}

export async function resendPartnerRegistrationNotification(
  token: string,
  registrationId: number,
): Promise<{ registration_id: number; status: string; notification_sent: boolean }> {
  const res = await fetch(
    `/api/v1/admin/partner-registrations/${registrationId}/resend-notification`,
    {
      method: 'POST',
      headers: authHeaders(token),
    },
  );
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: { registration_id: number; status: string; notification_sent: boolean };
  };
  return payload.data;
}

export interface PartnerHoldItem {
  id: string;
  source: 'PAYOUT_HOLD' | 'ANOMALY_HOLD';
  partner_id: number;
  monthly_statement_id: number | null;
  reason_code: string;
  classification?: string;
  summary: string;
  held_amount: string;
  currency_code: string;
  created_at: string;
}

export async function fetchPartnerHolds(token: string): Promise<PartnerHoldItem[]> {
  const response = await fetch('/api/v1/partner/holds', {
    headers: authHeaders(token),
  });
  if (!response.ok) return [];
  const payload = (await response.json()) as { data?: { holds?: PartnerHoldItem[] } };
  return payload.data?.holds ?? [];
}

export interface AlOmqiPayoutBatchRow {
  statement_id: number;
  partner_id: number;
  partner_name_ar: string;
  partner_name_en: string;
  alomqi_account_number: string | null;
  currency_code: string;
  net_payable_exact: string;
  net_payable_display: string;
  accounting_reference: string;
  exclusion_reasons?: string[];
}

export interface AlOmqiPayoutBatchResponse {
  period_code: string;
  eligible_count: number;
  excluded_count: number;
  total_payout_exact: string;
  total_payout_display: string;
  eligible_rows: AlOmqiPayoutBatchRow[];
  excluded_rows: AlOmqiPayoutBatchRow[];
  csv_content: string;
}

export async function fetchAlOmqiPayoutBatch(
  token: string,
  periodCode: string,
): Promise<AlOmqiPayoutBatchResponse> {
  const params = new URLSearchParams({ period_code: periodCode });
  const response = await fetch(`/api/v1/admin/settlements/alomqi-payout-batch?${params}`, {
    headers: authHeaders(token),
  });
  if (!response.ok) throw new Error(`HTTP_${response.status}`);
  return ((await response.json()) as { data: AlOmqiPayoutBatchResponse }).data;
}

export interface NetworkUsageMomItem {
  network_id: number;
  partner_id: number;
  network_code: string;
  network_name: string;
  current_bytes: number;
  previous_bytes: number;
  current_gb: string;
  previous_gb: string;
  delta_percent: number | null;
  anomaly_flag: 'NORMAL' | 'SPIKE' | 'DROP';
  current_entitlement_amount: string;
  currency_code: string;
}

export interface NetworkUsageMomResponse {
  period_code: string;
  previous_period_code: string;
  anomaly_count: number;
  networks: NetworkUsageMomItem[];
}

export async function fetchNetworkUsageMom(
  token: string,
  periodCode: string,
  partnerId?: number,
): Promise<NetworkUsageMomResponse> {
  const params = new URLSearchParams({ period_code: periodCode });
  if (partnerId) params.set('partner_id', String(partnerId));
  const response = await fetch(`/api/v1/admin/settlements/network-usage-mom?${params}`, {
    headers: authHeaders(token),
  });
  if (!response.ok) throw new Error(`HTTP_${response.status}`);
  return ((await response.json()) as { data: NetworkUsageMomResponse }).data;
}

export interface LaunchReadinessIndicator {
  key: string;
  status: 'READY' | 'WARN' | 'BLOCKED';
  label_ar: string;
  label_en: string;
  detail_ar: string;
  detail_en: string;
}

export interface LaunchReadinessResponse {
  overall_ready: boolean;
  observed_at_utc: string;
  indicators: LaunchReadinessIndicator[];
}

export async function fetchLaunchReadiness(token: string): Promise<LaunchReadinessResponse> {
  const response = await fetch('/api/v1/admin/monitoring/launch-readiness', {
    headers: authHeaders(token),
  });
  if (!response.ok) throw new Error(`HTTP_${response.status}`);
  return ((await response.json()) as { data: LaunchReadinessResponse }).data;
}

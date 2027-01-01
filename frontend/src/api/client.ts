import { jsonHeaders as authHeaders } from './headers';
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
  email: string | null;
  status: 'ACTIVE' | 'SUSPENDED' | 'SECURITY_SUSPENDED' | 'CLOSED';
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
  nas_vpn_ip?: string;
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
  partner_id: number;
  network_id: number;
  state: string;
  session_uuid?: string;
  network_code?: string;
  network_name?: string;
  router_id?: number;
  nas_identifier?: string;
  voucher_uuid?: string;
  holder_type?: string;
  last_accepted_octets?: number;
  last_accepted_seconds?: number;
  started_at_utc?: string | null;
  last_interim_at_utc?: string | null;
  stopped_at_utc?: string | null;
  terminate_cause?: string | null;
  // Optional compatibility fields in older test fixtures.
  voucher_id?: number;
}

export interface PartnerStatementItem {
  id: number;
  partner_id: number;
  period_code: string;
  lifecycle_status: string;
  payment_status: string;
  currency_code: string;
  net_payable_amount: string;
  held_amount?: string;
  paid_amount?: string;
  outstanding_balance?: string;
}

export interface ArchiveRecordItem {
  id: number;
  partner_id: number;
  period_code: string;
  snapshot_sha256: string;
  archived_at_utc: string;
}

export interface AdminPartnerItem {
  id: number;
  uuid?: string;
  legal_name?: string;
  display_name_ar?: string;
  display_name_en?: string;
  default_currency?: string;
  status: string;
  // Compatibility with older displays; current backend returns legal/localized names.
  code?: string;
  name?: string;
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
  network_id: number | null;
  currency_code: string;
  gross_amount: string;
  net_partner_amount: string;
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

export async function fetchAdminRoles(token: string): Promise<AdminRole[]> {
  const res = await fetch('/api/v1/admin/roles', { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { roles: AdminRole[] } };
  return payload.data.roles;
}

export interface AdminUsersPage {
  users: AdminUser[];
  next_after_id?: number | null;
}

export async function fetchAdminUsersPage(
  token: string,
  afterId?: number,
): Promise<AdminUsersPage> {
  const query = afterId === undefined ? '' : `?after_id=${afterId}`;
  const res = await fetch(`/api/v1/admin/users${query}`, { headers: authHeaders(token) });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: AdminUsersPage };
  return payload.data;
}

export async function fetchAdminUsers(token: string): Promise<AdminUser[]> {
  return (await fetchAdminUsersPage(token)).users;
}

export async function createAdminUser(
  token: string,
  input: {
    name: string;
    username: string;
    email: string;
    password: string;
    role_slug: string;
    phone?: string;
    partner_id?: number;
  },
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
  input: {
    partner_id: number;
    code: string;
    name: string;
    location_label?: string;
    coexistence_mode?: string;
  },
): Promise<{ id: number; code: string }> {
  const res = await fetch('/api/v1/admin/networks', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { id: number; code: string } };
  return payload.data;
}

export async function updateAdminNetwork(
  token: string,
  networkId: number,
  input: { name: string; location_label: string | null; coexistence_mode: string },
): Promise<PartnerNetworkItem> {
  const res = await fetch(`/api/v1/admin/networks/${networkId}`, {
    method: 'PATCH',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: { network: PartnerNetworkItem } };
  return payload.data.network;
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
): Promise<{ status: string; session_state: string; coa_request_id: number }> {
  const res = await fetch(`/api/v1/admin/sessions/${sessionId}/disconnect`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({ reason_code: reason }),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as {
    data: { status: string; session_state: string; coa_request_id: number };
  };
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
  network_id?: number | null;
  partner_id?: number | null;
  package_id?: number | null;
  version_number: number;
  currency_code: string;
  rate_per_gb: string;
  approval_status: string;
  effective_from_utc: string;
  effective_to_utc: string | null;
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
  idempotencyKey: string,
): Promise<FinanceJournalEntryItem> {
  const res = await fetch(`/api/v1/admin/ledger/entries/${entryId}/reverse`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({ reason, idempotency_key: idempotencyKey }),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { reversal_entry: FinanceJournalEntryItem } };
  if (!payload.data?.reversal_entry?.id) throw new Error('REVERSAL_RESPONSE_MISSING');
  return payload.data.reversal_entry;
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
): Promise<{ lifecycle_status: string }> {
  const res = await fetch(`/api/v1/admin/statements/${statementId}/transition`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({ target_status: targetStatus }),
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as { data: { statement: { lifecycle_status: string } } };
  if (!payload.data?.statement?.lifecycle_status) throw new Error('STATEMENT_RESPONSE_MISSING');
  return payload.data.statement;
}

export interface NetworkSettlementLine {
  network_id: number;
  network_code: string;
  network_name: string;
  confirmed_entitlement_amount: string;
  allocated_paid_amount: string;
  remaining_payable_balance: string | null;
  allocation_status: 'EXACT' | 'REVIEW_REQUIRED';
  currency_code: string;
  accepted_bytes?: number;
}

export interface PartnerStatementDetail {
  statement: PartnerStatementItem;
  outstanding_balance: string;
  networks: NetworkSettlementLine[];
  unallocated_legacy_paid_amount: string;
  network_allocation_review_required: boolean;
}

export async function fetchPartnerStatementDetail(
  token: string,
  statementId: number,
): Promise<PartnerStatementDetail> {
  const res = await fetch(`/api/v1/partner/statements/${statementId}`, {
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const result = ((await res.json()) as { data: PartnerStatementDetail }).data;
  if (result?.statement?.id !== statementId || !Array.isArray(result.networks))
    throw new Error('STATEMENT_DETAIL_MISSING');
  return result;
}

export interface StatementPayable {
  statement_id: number;
  partner_id: number;
  lifecycle_status: string;
  currency_code: string;
  statement_is_stale: boolean;
  net_payable_amount: string;
  allocated_paid_amount: string;
  remaining_payable_balance: string;
  total_held_amount: string;
  derived_payment_status: string;
  reconciled_snapshot_hash?: string | null;
  network_allocations: NetworkSettlementLine[];
  unallocated_legacy_paid_amount: string;
  network_allocation_review_required: boolean;
}

export async function fetchStatementPayable(
  token: string,
  statementId: number,
): Promise<StatementPayable> {
  const res = await fetch(`/api/v1/admin/statements/${statementId}/payable`, {
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: { payable: StatementPayable } };
  if (
    payload.data?.payable?.statement_id !== statementId ||
    !Array.isArray(payload.data.payable.network_allocations)
  )
    throw new Error('PAYABLE_RESPONSE_MISSING');
  return payload.data.payable;
}

export async function recordStatementPayment(
  token: string,
  statementId: number,
  input: {
    amount: string;
    payment_reference: string;
    idempotency_key: string;
    payment_source: string;
    expected_snapshot_hash?: string;
    network_allocations: { network_id: number; amount: string }[];
  },
): Promise<{ payment_id: number; payable: StatementPayable }> {
  const res = await fetch(`/api/v1/admin/statements/${statementId}/payments`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: { payment_id: number; payable: StatementPayable } };
  if (
    !payload.data?.payment_id ||
    payload.data.payable?.statement_id !== statementId ||
    !Array.isArray(payload.data.payable.network_allocations)
  )
    throw new Error('PAYMENT_RESPONSE_MISSING');
  return payload.data;
}

export async function verifyFinanceArchive(
  token: string,
  archiveId: number,
): Promise<{ verified: boolean; stored_sha256: string; computed_sha256: string }> {
  const res = await fetch(`/api/v1/admin/archives/${archiveId}/verify`, {
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: { verification: { verified: boolean; stored_sha256: string; computed_sha256: string } };
  };
  if (!payload.data?.verification || typeof payload.data.verification.verified !== 'boolean')
    throw new Error('ARCHIVE_VERIFICATION_MISSING');
  return payload.data.verification;
}

export interface RouterDiagnosticsResponse {
  router_id: number;
  nas_identifier: string;
  availability_state: string;
  last_verified_contact_utc: string | null;
  status: string;
}

export interface AccountingDiagnosticsResponse {
  unresolved_sessions: Array<{ session_id: number; state: string; reason_code: string }>;
  suspicious_observations: Array<{ reason_code: string }>;
  reconciliation: { discrepancy_bytes: number; is_consistent: boolean };
}

export interface RouterProvisionInput {
  network_id: number;
  nas_identifier: string;
  nas_vpn_ip: string;
  routeros_generation: 'V6' | 'V7';
  vpn_transport_type: 'WIREGUARD' | 'IPSEC_IKEV2';
}

export async function provisionAdminRouter(
  token: string,
  input: RouterProvisionInput,
): Promise<{ id: number; nas_identifier: string; routeros_generation: string }> {
  const response = await fetch('/api/v1/admin/routers', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!response.ok) throw new Error(`HTTP_${response.status}`);
  const payload = (await response.json()) as {
    data: { id: number; nas_identifier: string; routeros_generation: string };
  };
  if (!payload.data?.id) throw new Error('ROUTER_PROVISION_RESPONSE_MISSING');
  return payload.data;
}

export interface RouterConnectorPreview {
  configuration_ready: boolean;
  hardware_verification_required: boolean;
  secret_included: boolean;
  requires_operator_review: boolean;
  missing_inputs: string[];
  global_listener_review_reasons: string[];
  onboarding_script: string;
  rollback_script: string;
}

export async function fetchRouterConnector(
  token: string,
  routerId: number,
  inputs: {
    hotspot_profile_name: string;
    vpn_endpoint_host: string;
    vpn_server_public_key?: string;
    ipsec_identity_ref?: string;
  },
  includeSecret = false,
): Promise<RouterConnectorPreview> {
  if (!includeSecret && inputs.ipsec_identity_ref) throw new Error('SECRET_IN_PREVIEW_REJECTED');
  const path = `/api/v1/admin/routers/${routerId}/connector-script`;
  const response = includeSecret
    ? await fetch(path, {
        method: 'POST',
        headers: authHeaders(token),
        cache: 'no-store',
        body: JSON.stringify({ ...inputs, include_secret: true }),
      })
    : await fetch(`${path}?${new URLSearchParams({ include_secret: '0', ...inputs })}`, {
        headers: authHeaders(token),
        cache: 'no-store',
      });
  if (!response.ok) throw new Error(`HTTP_${response.status}`);
  const payload = (await response.json()) as { data: RouterConnectorPreview };
  if (
    !payload.data ||
    payload.data.secret_included !== includeSecret ||
    (includeSecret && !payload.data.configuration_ready) ||
    typeof payload.data.onboarding_script !== 'string'
  )
    throw new Error('UNSAFE_CONNECTOR_RESPONSE');
  return payload.data;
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
  const payload = (await res.json()) as { data: { diagnostics: AccountingDiagnosticsResponse } };
  if (!Array.isArray(payload.data?.diagnostics?.unresolved_sessions))
    throw new Error('DIAGNOSTICS_PAYLOAD_MISSING');
  return payload.data.diagnostics;
}

export interface SessionReconciliationInput {
  confirmed_additional_bytes: number;
  confirmed_additional_seconds: number;
  reason_code: string;
  evidence_type: 'COA_DISCONNECT_ACK' | 'VERIFIED_STOP_OBSERVATION' | 'DEVICE_RETURN_ABSENCE';
  evidence_reference: string;
}
export async function reconcileAdminSession(
  token: string,
  sessionId: number,
  input: SessionReconciliationInput,
): Promise<Record<string, unknown>> {
  const res = await fetch(`/api/v1/admin/sessions/${sessionId}/reconcile`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(input),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as { data: Record<string, unknown> };
  return payload.data;
}

export interface IdentityReadiness {
  enforced: boolean;
  email_required: boolean;
  terms_required: boolean;
  terms_version_id: number | null;
}

export interface PortalCapabilities {
  finance_access: boolean;
  settlement_payment_execute: boolean;
  monitoring_access?: boolean;
  monitoring_metrics?: boolean;
  monitoring_backups?: boolean;
}

export interface AuthUserProfile {
  id: number;
  name: string;
  email: string | null;
  username?: string | null;
  roles: string[];
  capabilities?: PortalCapabilities;
  portal_layer?:
    'ADMINISTRATION' | 'PARTNER_READ_ONLY' | 'CUSTOMER' | 'DEFERRED_AGENT' | 'DEFERRED_CUSTOMER';
  partner_ids?: number[];
  mfa_enabled?: boolean;
  requires_mfa?: boolean;
  mfa_enrollment_required?: boolean;
  identity_readiness?: IdentityReadiness;
}

function parseRetryAfterSeconds(raw: string | null | undefined): number | null {
  const trimmed = raw?.trim() ?? '';
  if (!trimmed) return null;
  if (/^\d+$/.test(trimmed)) {
    const seconds = Number.parseInt(trimmed, 10);
    return Number.isFinite(seconds) && seconds > 0 ? seconds : null;
  }
  const parsedMs = Date.parse(trimmed);
  if (!Number.isFinite(parsedMs)) return null;
  const deltaSeconds = Math.ceil((parsedMs - Date.now()) / 1000);
  return deltaSeconds > 0 ? deltaSeconds : null;
}

export async function loginWithCredentials(
  identifier: string,
  password: string,
  totpCode?: string,
  newUsername?: string,
): Promise<{ token: string; mfa_enrollment_required?: boolean; user: AuthUserProfile }> {
  const body: Record<string, string> = identifier.includes('@')
    ? { email: identifier, password }
    : { username: identifier, password };
  if (newUsername) body.new_username = newUsername;
  if (totpCode && totpCode.trim() !== '') {
    body.totp_code = totpCode.trim();
  }
  const res = await fetch('/api/v1/auth/login', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
    body: JSON.stringify(body),
  });
  if (!res.ok) {
    if (res.status === 429) {
      const retrySeconds = parseRetryAfterSeconds(res.headers?.get?.('Retry-After'));
      if (retrySeconds !== null) {
        throw new Error(`MFA_LOCKED:${retrySeconds}`);
      }
    }
    const failure = await res.json().catch(() => null);
    const code = failure?.error?.code;
    if (code === 'USERNAME_SETUP_REQUIRED' || code === 'USERNAME_ALREADY_IN_USE') {
      throw new Error(code);
    }
    throw new Error(`HTTP_${res.status}`);
  }
  const payload = (await res.json()) as {
    data: { token: string; mfa_enrollment_required?: boolean; user: AuthUserProfile };
  };
  return payload.data;
}

export async function fetchIdentityReadiness(token: string): Promise<IdentityReadiness> {
  const res = await fetch('/api/v1/auth/me', { headers: authHeaders(token) });
  if (!res.ok) throw new Error('HTTP_' + res.status);
  const payload = (await res.json()) as { data: AuthUserProfile };
  if (!payload.data.identity_readiness) throw new Error('IDENTITY_STATUS_UNAVAILABLE');
  return payload.data.identity_readiness;
}

export async function acceptAccountTerms(token: string, versionId: number): Promise<void> {
  const res = await fetch('/api/v1/auth/legal/accept', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify({ terms_version_id: versionId, accepted_terms: true }),
  });
  if (!res.ok) throw new Error('HTTP_' + res.status);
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
  if (!res.ok) {
    if (res.status === 429) {
      const retrySeconds = parseRetryAfterSeconds(res.headers?.get?.('Retry-After'));
      if (retrySeconds !== null) {
        throw new Error(`MFA_LOCKED:${retrySeconds}`);
      }
    }
    throw new Error(`HTTP_${res.status}`);
  }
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

export interface HostRelease {
  version: string;
  source_sha: string;
  artifact_sha256: string;
}

export interface SystemUpdaterStatus {
  current_version: string;
  host_execution_available: boolean;
  host_releases?: {
    active?: HostRelease;
    candidate?: HostRelease | null;
    previous?: HostRelease | null;
  };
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
  currency_code?: string | null;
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
  body: {
    format: 'PDF' | 'XLSX';
    idempotency_key: string;
    retention_days?: number;
    date_from?: string;
    date_to?: string;
    currency_code?: string;
  },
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

/**
 * Download via the authenticated API, not navigation to a signed URL.
 * The server rechecks the report capability and tenant scope; the browser also
 * verifies that bytes match the digest displayed in the export receipt.
 */
export type ExportDownloadReceipt = Pick<
  ScopedExportResponse,
  'job_uuid' | 'download_token' | 'content_sha256' | 'file_name' | 'mime_type' | 'expires_at_utc'
>;

export async function issueExportDownloadTicket(
  token: string,
  jobUuid: string,
): Promise<ExportDownloadReceipt> {
  const response = await fetch(
    `/api/v1/exports/jobs/${encodeURIComponent(jobUuid)}/download-ticket`,
    {
      method: 'POST',
      headers: authHeaders(token),
      cache: 'no-store',
      redirect: 'error',
      referrerPolicy: 'no-referrer',
    },
  );
  if (!response.ok) throw new Error(`HTTP_${response.status}`);
  const result = (await response.json()) as { data: ExportDownloadReceipt };
  if (result.data.job_uuid !== jobUuid) throw new Error('EXPORT_JOB_MISMATCH');
  return result.data;
}

export async function fetchVerifiedExportFile(
  token: string,
  receipt: ExportDownloadReceipt,
): Promise<Blob> {
  const expected = receipt.content_sha256.toLowerCase();
  if (!/^[a-f0-9]{64}$/.test(expected)) throw new Error('INVALID_EXPORT_DIGEST');
  const response = await fetch(
    `/api/v1/exports/jobs/${encodeURIComponent(receipt.job_uuid)}/download`,
    {
      method: 'GET',
      headers: {
        Authorization: `Bearer ${token}`,
        Accept: receipt.mime_type,
        'X-Export-Download-Token': receipt.download_token,
      },
      cache: 'no-store',
      redirect: 'error',
      referrerPolicy: 'no-referrer',
    },
  );
  if (!response.ok) throw new Error(`HTTP_${response.status}`);
  if (
    response.headers.get('X-Content-SHA256')?.toLowerCase() !== expected ||
    response.headers.get('Content-Type')?.split(';')[0]?.trim().toLowerCase() !==
      receipt.mime_type.split(';')[0]?.trim().toLowerCase()
  ) {
    throw new Error('EXPORT_RECEIPT_MISMATCH');
  }
  const bytes = await response.arrayBuffer();
  const digest = Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256', bytes)))
    .map((byte) => byte.toString(16).padStart(2, '0'))
    .join('');
  if (digest !== expected) throw new Error('EXPORT_INTEGRITY_MISMATCH');
  return new Blob([bytes], { type: receipt.mime_type });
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
  unresolved_deployment_status?: string | null;
  desired_release_tag: string | null;
  observed_release_tag: string | null;
  desired_release_id?: number | null;
  observed_release_id?: number | null;
  observed_content_hash?: string | null;
  placement_anchor?: string;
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

export interface ObservedHotspotDiscoveryFile {
  path: string;
  content: string;
  sha256?: string;
}

export interface ObservedHotspotDiscoveryPayload {
  observed_router_id?: number;
  observed_router_identity: string;
  observed_routeros_version: string;
  observed_storage_path: string;
  local_auth_mode: string;
  enumeration_complete: true;
  files: ObservedHotspotDiscoveryFile[];
}

export async function qualifyLoginPageProfile(
  token: string,
  body: {
    router_id: number;
    profile_name: string;
    observed_discovery?: ObservedHotspotDiscoveryPayload;
    persistent_storage_path?: string;
    html_directory?: string;
    placement_anchor?: string;
    target_consent_recorded?: boolean;
    consent_recorded?: boolean;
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
  releaseId: number | undefined,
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
    expected_observed_content_hash?: string;
    expected_observed_release_id?: number;
  },
): Promise<{ job: { status: string }; profile: LoginPageProfileItem }> {
  const res = await fetch(`/api/v1/admin/login-pages/profiles/${profileId}/operations`, {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: { job: { status: string }; profile: LoginPageProfileItem };
  };
  if (!payload.data?.job?.status) throw new Error('OPERATION_RESULT_MISSING');
  return payload.data;
}

export async function publishLoginPageBatch(
  token: string,
  body: {
    release_id: number;
    profile_ids: number[];
    idempotency_key: string;
  },
): Promise<{
  overall_status: string;
  canary_status: string;
  counts: {
    verified: number;
    awaiting_verification: number;
    skipped_or_failed: number;
    total: number;
  };
}> {
  const res = await fetch('/api/v1/admin/login-pages/publish-batch', {
    method: 'POST',
    headers: authHeaders(token),
    body: JSON.stringify(body),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: {
      overall_status: string;
      canary_status: string;
      counts: {
        verified: number;
        awaiting_verification: number;
        skipped_or_failed: number;
        total: number;
      };
    };
  };
  if (!payload.data?.counts || !payload.data.overall_status)
    throw new Error('BATCH_RESULT_MISSING');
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

export interface OperationsAlertItem {
  code: string;
  severity: 'critical' | 'warning' | 'info' | string;
  category?: string;
  state?: string;
  message: string;
  message_ar?: string;
  dedup_key?: string;
}

export interface OperationsMetricsResponse {
  observed_at_utc: string;
  source: string;
  database?: { status: string; latency_ms?: number };
  freeradius?: {
    status: string;
    token_configured?: boolean;
    last_packet_received_at_utc?: string | null;
  };
  accounting?: {
    status?: string;
    open_billing_anomaly_holds?: number;
    outbox_pending?: number;
    outbox_failed?: number;
  };
  sessions?: {
    status?: string;
    active?: number;
    uncertain?: number;
    unresolved_grants?: number;
  };
  queue?: {
    status?: string;
    pending_jobs?: number;
    failed_jobs?: number;
  };
  backup?: {
    status: string;
    local_status?: string;
    external_status?: string;
    binlog_rpo_state?: string;
    binlog_chain_broken_count?: number;
    rpo_rto_certified?: boolean;
  };
  alerts: OperationsAlertItem[];
}

export async function fetchAdminOperationsMetrics(
  token: string,
): Promise<OperationsMetricsResponse> {
  const res = await fetch('/api/v1/admin/monitoring/metrics', {
    headers: { Accept: 'application/json', Authorization: `Bearer ${token}` },
  });
  if (!res.ok) {
    throw new Error(`HTTP_${res.status}`);
  }
  const json = (await res.json()) as { data?: OperationsMetricsResponse };
  if (!json.data) {
    throw new Error('METRICS_PAYLOAD_MISSING');
  }
  return json.data;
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
): Promise<{
  status: string;
  measured_rpo_seconds: number | null;
  measured_rto_seconds: number | null;
}> {
  const res = await fetch(`/api/v1/admin/backups/snapshots/${snapshotId}/recovery-drill`, {
    method: 'POST',
    headers: authHeaders(token),
  });
  if (!res.ok) throw new Error(`HTTP_${res.status}`);
  const payload = (await res.json()) as {
    data: {
      status: string;
      measured_rpo_seconds: number | null;
      measured_rto_seconds: number | null;
    };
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
): Promise<VoucherStock> {
  const params = new URLSearchParams({ page: String(page) });
  if (batchId) params.set('batch_id', batchId);
  if (state) params.set('state', state);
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

async function requestJson<T>(
  path: string,
  options: { token: string; method?: string; body?: string },
): Promise<T> {
  const response = await fetch(path, {
    method: options.method ?? 'GET',
    headers: authHeaders(options.token),
    body: options.body,
  });
  const payload = (await response.json().catch(() => null)) as {
    data?: T;
    message?: string;
    error?: { message?: string };
  } | null;
  if (!response.ok) {
    throw new Error(payload?.error?.message ?? payload?.message ?? `HTTP_${response.status}`);
  }
  if (!payload || payload.data === undefined) throw new Error('INVALID_API_RESPONSE');
  return payload.data;
}

export interface AdminPackageVersionItem {
  id: number;
  version_number: number;
  package_model: string;
  data_limit_bytes: number | null;
  time_limit_seconds: number | null;
  validity_duration_seconds: number;
  rate_limit_up_kbps: number;
  rate_limit_down_kbps: number;
  unlimited_speed?: boolean;
  credential_mode: string;
  list_price: string;
  currency_code: string;
}

export interface AdminPackageItem {
  id: number;
  code: string;
  name_ar: string;
  name_en: string;
  visual_tier: string;
  status: string;
  versions: AdminPackageVersionItem[];
}

function isAdminPackageItem(value: unknown): value is AdminPackageItem {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) return false;
  const item = value as Partial<AdminPackageItem>;
  return (
    typeof item.id === 'number' &&
    Number.isSafeInteger(item.id) &&
    item.id > 0 &&
    typeof item.code === 'string' &&
    typeof item.name_ar === 'string' &&
    typeof item.name_en === 'string' &&
    typeof item.visual_tier === 'string' &&
    typeof item.status === 'string' &&
    Array.isArray(item.versions)
  );
}

export async function fetchAdminPackages(token: string): Promise<AdminPackageItem[]> {
  const data = await requestJson<{ packages?: unknown } | null>('/api/v1/admin/packages', {
    token,
  });
  if (!Array.isArray(data?.packages) || !data.packages.every(isAdminPackageItem)) {
    throw new Error('INVALID_PACKAGES_RESPONSE');
  }
  return data.packages;
}

export async function createAdminPackage(
  token: string,
  payload: {
    code: string;
    name_ar: string;
    name_en: string;
    visual_tier: string;
    data_limit_bytes: number;
    validity_duration_seconds: number;
    rate_limit_up_kbps: number;
    rate_limit_down_kbps: number;
    credential_mode: 'CODE_ONLY' | 'EQUAL_CREDENTIALS' | 'DISTINCT_CREDENTIALS';
    list_price: string;
    currency_code?: string;
  },
): Promise<{ package_id: number; version_id: number; visual_tier: string }> {
  return requestJson<{ package_id: number; version_id: number; visual_tier: string }>(
    '/api/v1/admin/packages',
    {
      method: 'POST',
      token,
      body: JSON.stringify(payload),
    },
  );
}

export async function updateAdminPackageVisualTier(
  token: string,
  packageId: number,
  visualTier: string,
): Promise<{ id: number; status: string; visual_tier: string }> {
  return requestJson<{ id: number; status: string; visual_tier: string }>(
    `/api/v1/admin/packages/${packageId}`,
    {
      method: 'PATCH',
      token,
      body: JSON.stringify({ visual_tier: visualTier }),
    },
  );
}

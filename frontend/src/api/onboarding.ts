type Page = { page: number; last_page: number };
export type LegalVersion = {
  id: number;
  version: string;
  terms_ar: string;
  terms_en: string;
  privacy_ar: string;
  privacy_en: string;
  published_at: string | null;
  approval_reference?: string | null;
};
export type Receipt = { reference: string; receipt_token: string };
export type ApplicationStatus =
  'PENDING_RECEIPT' | 'PENDING_REVIEW' | 'NEEDS_CLARIFICATION' | 'APPROVED' | 'REJECTED';
export type Decision = Extract<ApplicationStatus, 'NEEDS_CLARIFICATION' | 'APPROVED' | 'REJECTED'>;
export type Application = {
  id: number;
  reference: string;
  legal_name: string;
  network_name: string;
  coverage: string;
  contact_name: string;
  contact_email: string;
  contact_phone: string | null;
  terms_version_id: number;
  consented_at: string;
  receipt_confirmed_at: string | null;
  status: ApplicationStatus;
  review_reason: string | null;
  reviewed_at: string | null;
  owner_user_id?: number | null;
  owner_partner_id?: number | null;
  owner_provisioned_at?: string | null;
};
export type ApplicationInput = Pick<
  Application,
  | 'legal_name'
  | 'network_name'
  | 'coverage'
  | 'contact_name'
  | 'contact_email'
  | 'contact_phone'
  | 'terms_version_id'
> & { request_id: string; accepted_terms: boolean };
export type SaleLocation = {
  id: number;
  label_ar: string;
  label_en: string;
  address_ar: string;
  address_en: string;
  network_code: string;
  network_name: string;
};
export type ManagedLocation = Omit<SaleLocation, 'network_code' | 'network_name'> & {
  network_id: number;
  active: boolean | number;
};
export type NetworkChoice = { id: number; code: string; name: string; status: string };
export type ChangeField = 'display_name_ar' | 'display_name_en' | 'name' | 'location_label';
export type Change = {
  id: number;
  partner_id: number;
  network_id: number | null;
  field: ChangeField;
  old_value: string | null;
  proposed_value: string;
  reason: string;
  status: ApplicationStatus;
  review_reason?: string | null;
};
export type ChangeInput = Pick<
  Change,
  'partner_id' | 'network_id' | 'field' | 'proposed_value' | 'reason'
> & { request_id: string };
type PartnerChoices = {
  partners: Array<{ id: number; display_name_ar: string; display_name_en: string }>;
  networks: Array<{ id: number; partner_id: number; name: string }>;
};

async function call<T>(path: string, token?: string, method = 'GET', body?: object): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (token) headers.Authorization = 'Bearer ' + token;
  if (body) headers['Content-Type'] = 'application/json';
  const response = await fetch('/api/v1' + path, {
    method,
    headers,
    ...(body ? { body: JSON.stringify(body) } : {}),
    cache: 'no-store',
  });
  // Never propagate a raw server error that could include a receipt or contact data.
  if (!response.ok) throw new Error(String(response.status));
  return ((await response.json()) as { data: T }).data;
}

export const legalPublic = () =>
  call<{ version: LegalVersion | null; identity_gate_enabled?: boolean }>('/public/legal');
export const submitApplication = (body: ApplicationInput) =>
  call<Receipt & { receipt_expires_at: string; status: ApplicationStatus }>(
    '/public/partner-applications',
    undefined,
    'POST',
    body,
  );
export const receiptAction = (action: 'verify' | 'status', body: Receipt) =>
  call<{ reference: string; status: ApplicationStatus }>(
    '/public/partner-applications/' + action,
    undefined,
    'POST',
    body,
  );
export const publicLocations = (page = 1, networkCode = '') =>
  call<Page & { locations: SaleLocation[] }>(
    '/public/sales-locations?' +
      new URLSearchParams({ page: String(page), network_code: networkCode }),
  );
export const adminLegal = (token: string, page = 1) =>
  call<Page & { versions: LegalVersion[] }>('/admin/legal?page=' + page, token);
export const createLegal = (token: string, body: Omit<LegalVersion, 'id' | 'published_at'>) =>
  call<{ id: number }>('/admin/legal', token, 'POST', body);
export const publishLegal = (token: string, id: number, approvalReference: string) =>
  call<{ id: number }>('/admin/legal/' + id + '/publish', token, 'POST', {
    confirm_publication: true,
    approval_reference: approvalReference,
  });
export const adminApplications = (token: string, page = 1) =>
  call<Page & { applications: Application[]; can_provision_owner?: boolean }>(
    '/admin/partner-applications?page=' + page,
    token,
  );
export const reviewApplication = (
  token: string,
  id: number,
  body: { status: Decision; reason: string; external_review_confirmed: boolean },
) =>
  call<{ id: number; status: Decision }>(
    '/admin/partner-applications/' + id + '/review',
    token,
    'POST',
    body,
  );
export type ApprovedOwnerInput = {
  approved_application_id: number;
  partner_id: number;
  username: string;
  email: string;
  password: string;
  phone?: string;
  ownership_confirmed: boolean;
  handoff_reference: string;
  current_password: string;
  totp_code: string;
};
export const provisionApprovedOwner = (token: string, body: ApprovedOwnerInput) =>
  call<{ id: number; partner_id: number; already_provisioned: boolean }>(
    '/admin/users',
    token,
    'POST',
    {
      ...body,
      role_slug: 'partner_owner',
    },
  );
export const adminLocations = (token: string, page = 1, networkPage = 1) =>
  call<
    Page & {
      locations: ManagedLocation[];
      networks: NetworkChoice[];
      network_page: number;
      network_last_page: number;
    }
  >('/admin/sales-locations?page=' + page + '&network_page=' + networkPage, token);
export const createLocation = (token: string, body: Omit<ManagedLocation, 'id' | 'active'>) =>
  call<{ id: number }>('/admin/sales-locations', token, 'POST', body);
export const updateLocation = (
  token: string,
  id: number,
  body: Partial<Omit<ManagedLocation, 'id' | 'network_id'>>,
) => call<{ id: number }>('/admin/sales-locations/' + id, token, 'PATCH', body);
export const partnerChanges = (token: string, page = 1) =>
  call<Page & PartnerChoices & { requests: Change[] }>(
    '/partner/change-requests?page=' + page,
    token,
  );
export const submitChange = (token: string, body: ChangeInput) =>
  call<{ id: number; status: ApplicationStatus }>('/partner/change-requests', token, 'POST', body);
export const adminChanges = (token: string, page = 1) =>
  call<Page & { requests: Change[] }>('/admin/change-requests?page=' + page, token);
export const reviewChange = (
  token: string,
  id: number,
  body: { status: Decision; reason: string },
) =>
  call<{ id: number; status: Decision }>(
    '/admin/change-requests/' + id + '/review',
    token,
    'POST',
    body,
  );

export function statusText(status: ApplicationStatus, ar: boolean) {
  const labels: Record<ApplicationStatus, [string, string]> = {
    PENDING_RECEIPT: ['بانتظار تأكيد الإيصال', 'Pending receipt confirmation'],
    PENDING_REVIEW: ['بانتظار المراجعة', 'Pending review'],
    NEEDS_CLARIFICATION: ['يلزم توضيح', 'Needs clarification'],
    APPROVED: ['تمت الموافقة', 'Approved'],
    REJECTED: ['مرفوض', 'Rejected'],
  };
  return labels[status]?.[ar ? 0 : 1] ?? status;
}

export function changeFieldText(field: ChangeField, ar: boolean) {
  const labels: Record<ChangeField, [string, string]> = {
    display_name_ar: ['اسم الشريك بالعربية', 'Arabic partner name'],
    display_name_en: ['اسم الشريك بالإنجليزية', 'English partner name'],
    name: ['اسم الشبكة', 'Network name'],
    location_label: ['موقع الشبكة', 'Network location'],
  };
  return labels[field]?.[ar ? 0 : 1] ?? field;
}

// Compatible with secure contexts and WebView environments that only implement getRandomValues.
export function requestUuid(): string {
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6]! & 0x0f) | 0x40;
  bytes[8] = (bytes[8]! & 0x3f) | 0x80;
  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  return [
    hex.slice(0, 8),
    hex.slice(8, 12),
    hex.slice(12, 16),
    hex.slice(16, 20),
    hex.slice(20),
  ].join('-');
}

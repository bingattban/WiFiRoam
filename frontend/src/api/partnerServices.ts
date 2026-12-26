import type { NotificationItem } from './client';

export interface PartnerProfile {
  account: { name: string; email: string; mfa_enabled: boolean };
  partners: {
    id: number;
    uuid: string;
    legal_name: string;
    display_name_ar: string;
    display_name_en: string;
    default_currency: string;
    status: string;
  }[];
  memberships: { partner_id: number; role: string }[];
}

interface Rule {
  id: number;
  partner_id: number | null;
  package_id: number | null;
  package_code: string | null;
  package_name_ar: string | null;
  package_name_en: string | null;
  currency_code: string;
  effective_from_utc: string;
  effective_to_utc: string | null;
}
export interface Tariff extends Rule {
  version_number: number;
  pricing_basis: string;
  rate_per_gb: string;
  rate_per_hour: string | null;
}
export interface Commission extends Rule {
  commission_basis: string;
  liable_party: string;
  rate_percent: string;
  fixed_amount: string;
}
export interface TariffProjection {
  partner_id: number;
  as_of_utc: string;
  tariffs: Tariff[];
  tariff_total: number;
  commissions: Commission[];
  commission_total: number;
}
export type TicketStatus = 'OPEN' | 'IN_PROGRESS' | 'RESOLVED';
export interface SupportTicket {
  id: number;
  partner_id: number;
  network_id: number | null;
  subject: string;
  description: string;
  status: TicketStatus;
  revision: number;
  response: string | null;
  created_at: string;
  reviewed_at_utc: string | null;
}
export interface SupportInput {
  partner_id: number;
  network_id: number | null;
  request_key: string;
  subject: string;
  description: string;
}
export interface SupportReview {
  revision: number;
  status: 'IN_PROGRESS' | 'RESOLVED';
  response: string;
}
export interface SupportList {
  tickets: SupportTicket[];
  total: number;
}
export interface PartnerNotifications {
  notifications: (NotificationItem & { partner_id: number | null })[];
  unread_count: number;
  pagination: { page: number; per_page: number; total: number; total_pages: number };
}
type Query = Record<string, string | number | boolean | undefined>;
export class PartnerHttpError extends Error {
  constructor(public readonly status: number) {
    super(`HTTP_${status}`);
  }
}
async function request<T>(
  token: string,
  path: string,
  method: 'GET' | 'POST' | 'PATCH' = 'GET',
  body?: unknown,
  query?: Query,
): Promise<T> {
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query ?? {})) {
    if (value !== undefined && value !== '') params.set(key, String(value));
  }
  const qs = params.toString();
  const res = await fetch(`/api/v1/${path}${qs ? '?' + qs : ''}`, {
    method,
    headers: {
      Authorization: `Bearer ${token}`,
      Accept: 'application/json',
      ...(body !== undefined ? { 'Content-Type': 'application/json' } : {}),
    },
    ...(body !== undefined ? { body: JSON.stringify(body) } : {}),
  });
  if (!res.ok) throw new PartnerHttpError(res.status);
  const envelope = (await res.json()) as { data?: T };
  if (!envelope.data) throw new Error('INVALID_RESPONSE');
  return envelope.data;
}
export const getProfile = (token: string) => request<PartnerProfile>(token, 'partner/profile');
export const getTariffs = (token: string, query: Query) =>
  request<TariffProjection>(token, 'partner/tariffs-and-commissions', 'GET', undefined, query);
export const getPartnerNotifications = (token: string, query: Query) =>
  request<PartnerNotifications>(token, 'notifications', 'GET', undefined, query);
export const getSupportTickets = (token: string, admin: boolean, query: Query) =>
  request<SupportList>(
    token,
    admin ? 'admin/support-tickets' : 'partner/support-tickets',
    'GET',
    undefined,
    query,
  );
export const submitSupportTicket = (token: string, input: SupportInput) =>
  request<{ ticket: SupportTicket }>(token, 'partner/support-tickets', 'POST', input);
export const reviewSupportTicket = (token: string, id: number, review: SupportReview) =>
  request<{ ticket: SupportTicket }>(token, `admin/support-tickets/${id}`, 'PATCH', review);
export const changePartnerPassword = (token: string, current: string, next: string) =>
  request<{ password_changed: boolean }>(token, 'auth/password', 'POST', {
    current_password: current,
    new_password: next,
  });

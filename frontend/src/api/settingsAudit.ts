import type { Locale } from '../i18n/messages';

export interface SystemSettings {
  default_locale: Locale;
  commercial_policy: {
    default_currency: string;
    accounting_timezone: string;
    rounding_scale: number;
    yer_display_decimals: number;
    allow_direct_customer_checkout: boolean;
    allow_customer_refunds: boolean;
    allow_unused_balance_refunds: boolean;
    recognize_expired_breakage_as_revenue: boolean;
    time_only_and_open_plan_enabled: boolean;
    promotional_campaigns_enabled: boolean;
  };
}

export interface DisplayPreferences {
  locale: Locale;
  locale_override: Locale | null;
  audit_rows_per_page: number;
  audit_show_partner: boolean;
  audit_show_target: boolean;
}

export interface AuditEvent {
  id: number;
  correlation_id: string | null;
  actor_user_id: number | null;
  actor_role: string | null;
  partner_id: number | null;
  action: string;
  target_type: string | null;
  target_id: string | null;
  reason_code: string | null;
  created_at_utc: string;
}

export interface AuditFilters {
  action?: string;
  partner_id?: number;
  actor_user_id?: number;
  target_type?: string;
  target_id?: string;
  correlation_id?: string;
  date_from?: string;
  date_to?: string;
}

export interface AuditPage {
  events: AuditEvent[];
  pagination: { page: number; per_page: number; has_more: boolean };
}

export interface AuditDetail extends AuditEvent {
  metadata: Record<string, unknown>;
}

export type AlertRuleType = 'QUOTA_DATA_PERCENT' | 'QUOTA_TIME_PERCENT' | 'EXPIRY_HOURS_BEFORE';

export interface AlertThreshold {
  rule_type: AlertRuleType;
  threshold_value: number;
}

export interface AlertRuleInput extends AlertThreshold {
  in_app_enabled: boolean;
  email_enabled: boolean;
  webhook_enabled: boolean;
  is_active: boolean;
}

export interface AlertRule extends AlertRuleInput {
  id: number;
  user_id: number | null;
  partner_id: number | null;
}

export interface AlertRules {
  user_rules: AlertRule[];
  default_thresholds: AlertThreshold[];
}

async function request<T>(
  token: string,
  path: string,
  signal?: AbortSignal,
  input?: object,
): Promise<T> {
  const response = await fetch(`/api/v1${path}`, {
    method: input === undefined ? 'GET' : 'PUT',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      Authorization: `Bearer ${token}`,
    },
    ...(input === undefined ? {} : { body: JSON.stringify(input) }),
    signal,
  });
  if (!response.ok) throw new Error(`HTTP_${response.status}`);
  const payload = (await response.json()) as { data: T };
  return payload.data;
}

export function getSystemSettings(token: string, signal?: AbortSignal): Promise<SystemSettings> {
  return request(token, '/admin/settings', signal);
}

export function saveSystemSettings(
  token: string,
  input: Pick<SystemSettings, 'default_locale'> & { reason_code: string },
  signal?: AbortSignal,
): Promise<SystemSettings> {
  return request(token, '/admin/settings', signal, input);
}

export function getDisplayPreferences(
  token: string,
  signal?: AbortSignal,
): Promise<DisplayPreferences> {
  return request(token, '/admin/display-preferences', signal);
}

export function saveDisplayPreferences(
  token: string,
  input: Omit<DisplayPreferences, 'locale'>,
  signal?: AbortSignal,
): Promise<DisplayPreferences> {
  return request(token, '/admin/display-preferences', signal, input);
}

export function getAuditPage(
  token: string,
  input: { page: number; per_page: number } & AuditFilters,
  signal?: AbortSignal,
): Promise<AuditPage> {
  const query = new URLSearchParams({
    page: String(input.page),
    per_page: String(input.per_page),
  });
  const keys = [
    'action',
    'partner_id',
    'actor_user_id',
    'target_type',
    'target_id',
    'correlation_id',
    'date_from',
    'date_to',
  ] as const;
  for (const key of keys) {
    if (input[key] !== undefined && input[key] !== '') query.set(key, String(input[key]));
  }
  return request(token, `/admin/audit-logs?${query.toString()}`, signal);
}

export async function getAuditDetail(
  token: string,
  id: number,
  signal?: AbortSignal,
): Promise<AuditDetail> {
  const result = await request<{ event: AuditDetail }>(token, `/admin/audit-logs/${id}`, signal);
  return result.event;
}

export function getAlertRules(token: string, signal?: AbortSignal): Promise<AlertRules> {
  return request(token, '/notifications/rules', signal);
}

export async function saveAlertRule(
  token: string,
  input: AlertRuleInput,
  signal?: AbortSignal,
): Promise<AlertRule> {
  const result = await request<{ rule: AlertRule }>(token, '/notifications/rules', signal, input);
  return result.rule;
}

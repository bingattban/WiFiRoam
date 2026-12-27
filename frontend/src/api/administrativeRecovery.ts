interface RecoveryReview {
  reference: string;
  user_id: number;
  name: string;
  username: string | null;
  status: string;
  expires_at: string;
}

async function call<T>(path: string, body?: object, auth?: string): Promise<T> {
  const res = await fetch('/api/v1' + path, {
    method: body ? 'POST' : 'GET',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(auth ? { Authorization: 'Bearer ' + auth } : {}),
    },
    ...(body ? { body: JSON.stringify(body) } : {}),
  });
  if (!res.ok) throw new Error('HTTP_' + res.status);
  return ((await res.json()) as { data: T }).data;
}

export async function createRecoveryReview(identifier: string) {
  const secret = Array.from(crypto.getRandomValues(new Uint8Array(32)), (value) =>
    value.toString(16).padStart(2, '0'),
  ).join('');
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(secret));
  const claim_digest = Array.from(new Uint8Array(digest), (value) =>
    value.toString(16).padStart(2, '0'),
  ).join('');
  const response = await call<{ accepted: boolean; reference: string }>(
    '/auth/recovery/review/request',
    {
      identifier,
      claim_digest,
    },
  );
  if (!response.accepted) throw new Error('RECOVERY_NOT_ACCEPTED');
  return { reference: response.reference, secret };
}

export function resetReviewedAccount(reference: string, token: string, new_password: string) {
  return call<{ password_reset: boolean; sessions_revoked: boolean }>(
    '/auth/recovery/review/reset',
    {
      reference,
      token,
      new_password,
    },
  );
}

export function getRecoveryReview(auth: string, reference: string) {
  return call<RecoveryReview>(
    '/admin/recovery-reviews/' + encodeURIComponent(reference),
    undefined,
    auth,
  );
}

export function decideRecoveryReview(
  auth: string,
  reference: string,
  input: {
    decision: 'APPROVED' | 'REJECTED';
    evidence_reference: string;
    current_password: string;
    totp_code: string;
  },
) {
  return call<{ status: string }>(
    '/admin/recovery-reviews/' + encodeURIComponent(reference),
    input,
    auth,
  );
}

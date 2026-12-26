import {
  hydrateBrandingManifest,
  type PublicBrandingManifest,
} from '../config/brandingAssets';

export interface BrandingSlotContract {
  asset_key: string;
  category: string;
  canonical_filename: string;
  approved_extensions: string[];
  aspect_ratio: string;
  recommended_width: number;
  recommended_height: number;
  max_bytes: number;
  theme: string;
  screens: string[];
  focal_point: string;
  alt_ar: string;
  alt_en: string;
}

export interface BrandingDraftItem {
  asset_key: string;
  canonical_filename: string;
  mime_type: string | null;
  file_size_bytes: number;
  width_px: number | null;
  height_px: number | null;
  sha256: string | null;
  is_restored_default: boolean;
  preview_url: string | null;
  updated_at_utc: string;
}

export interface BrandingRevisionItem {
  id: number;
  revision_number: number;
  status: string;
  reason_code: string | null;
  notes: string | null;
  created_by_user_id: number | null;
  published_by_user_id: number | null;
  published_at_utc: string | null;
  created_at_utc: string;
}

export interface BrandingAuditEntry {
  id: number;
  correlation_id: string | null;
  actor_user_id: number | null;
  actor_role: string | null;
  action: string;
  target_id: string | null;
  reason_code: string | null;
  metadata: Record<string, unknown>;
  created_at_utc: string;
}

export interface AdminBrandingOverview {
  active: PublicBrandingManifest;
  draft: {
    id: number;
    revision_number: number;
    status: string;
    updated_at_utc: string;
    changes: Record<string, BrandingDraftItem>;
  } | null;
  slots: BrandingSlotContract[];
  revisions: BrandingRevisionItem[];
  history: BrandingAuditEntry[];
}

async function parseJsonOrThrow<T>(response: Response): Promise<T> {
  const payload = await response.json().catch(() => ({}));
  if (!response.ok) {
    const message =
      (payload as { error?: { message?: string }; message?: string })?.error?.message ||
      (payload as { message?: string })?.message ||
      `HTTP ${response.status}`;
    throw new Error(message);
  }
  return (payload as { data: T }).data;
}

export async function fetchPublicBrandingManifest(): Promise<PublicBrandingManifest | null> {
  try {
    const res = await fetch('/api/v1/public/branding', {
      headers: { Accept: 'application/json' },
    });
    if (!res.ok) return null;
    const data = await parseJsonOrThrow<PublicBrandingManifest>(res);
    hydrateBrandingManifest(data);
    return data;
  } catch {
    return null;
  }
}

export async function fetchAdminBrandingOverview(token: string): Promise<AdminBrandingOverview> {
  const res = await fetch('/api/v1/admin/branding', {
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${token}`,
    },
  });
  return parseJsonOrThrow<AdminBrandingOverview>(res);
}

/**
 * Fetch an unpublished General Manager draft preview binary with Sanctum Bearer authorization
 * and return an ephemeral object URL (caller must revoke via URL.revokeObjectURL).
 */
export async function fetchBrandingDraftPreviewObjectUrl(
  token: string,
  previewUrl: string,
): Promise<string> {
  const res = await fetch(previewUrl, {
    headers: {
      Authorization: `Bearer ${token}`,
    },
  });
  if (!res.ok) {
    throw new Error(`HTTP ${res.status}`);
  }
  const blob = await res.blob();
  return URL.createObjectURL(blob);
}

export async function uploadBrandingDraftAsset(
  token: string,
  assetKey: string,
  file: File,
): Promise<BrandingDraftItem> {
  const form = new FormData();
  form.append('asset_key', assetKey);
  form.append('file', file);

  const res = await fetch('/api/v1/admin/branding/draft/assets', {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${token}`,
    },
    body: form,
  });
  return parseJsonOrThrow<BrandingDraftItem>(res);
}

export async function restoreBrandingDraftSlot(
  token: string,
  assetKey: string,
): Promise<{ asset_key: string; is_restored_default: boolean }> {
  const res = await fetch(`/api/v1/admin/branding/draft/assets/${encodeURIComponent(assetKey)}`, {
    method: 'DELETE',
    headers: {
      Accept: 'application/json',
      Authorization: `Bearer ${token}`,
    },
  });
  return parseJsonOrThrow<{ asset_key: string; is_restored_default: boolean }>(res);
}

export async function publishBrandingDraft(
  token: string,
  expectedRevisionNumber: number,
  reasonCode: string,
  notes?: string,
): Promise<{ active_revision_number: number }> {
  const res = await fetch('/api/v1/admin/branding/publish', {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      Authorization: `Bearer ${token}`,
    },
    body: JSON.stringify({
      expected_revision_number: expectedRevisionNumber,
      reason_code: reasonCode,
      notes: notes || null,
    }),
  });
  return parseJsonOrThrow<{ active_revision_number: number }>(res);
}

export async function rollbackBrandingRevision(
  token: string,
  targetRevisionNumber: number,
  expectedRevisionNumber: number,
  reasonCode: string,
): Promise<{ active_revision_number: number }> {
  const res = await fetch('/api/v1/admin/branding/rollback', {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      Authorization: `Bearer ${token}`,
    },
    body: JSON.stringify({
      target_revision_number: targetRevisionNumber,
      expected_revision_number: expectedRevisionNumber,
      reason_code: reasonCode,
    }),
  });
  return parseJsonOrThrow<{ active_revision_number: number }>(res);
}

export async function restoreAllBrandingDefaults(
  token: string,
  expectedRevisionNumber: number,
  reasonCode: string,
): Promise<{ active_revision_number: number }> {
  const res = await fetch('/api/v1/admin/branding/restore-defaults', {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      Authorization: `Bearer ${token}`,
    },
    body: JSON.stringify({
      expected_revision_number: expectedRevisionNumber,
      reason_code: reasonCode,
    }),
  });
  return parseJsonOrThrow<{ active_revision_number: number }>(res);
}

export async function revalidateBrandingCache(
  token: string,
  reasonCode: string,
): Promise<{ cache_epoch: number }> {
  const res = await fetch('/api/v1/admin/branding/cache/revalidate', {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      Authorization: `Bearer ${token}`,
    },
    body: JSON.stringify({ reason_code: reasonCode }),
  });
  return parseJsonOrThrow<{ cache_epoch: number }>(res);
}

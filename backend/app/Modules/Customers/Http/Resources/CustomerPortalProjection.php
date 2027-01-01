<?php

declare(strict_types=1);

namespace App\Modules\Customers\Http\Resources;

/**
 * Allowlisted customer-facing responses. Administrative review and audit
 * records must never be serialized wholesale into the customer portal.
 */
final class CustomerPortalProjection
{
    /**
     * @param  array<string, mixed>  $row
     *
     * @return array<string, mixed>
     */
    public static function walletTransaction(array $row): array
    {
        $result = array_intersect_key($row, array_flip([
            'id', 'wallet_id', 'user_id', 'transaction_type', 'direction',
            'amount', 'currency_code', 'balance_before', 'balance_after',
            'reference_type', 'reference_id', 'created_at',
        ]));
        if (($row['reference_type'] ?? null) === 'wallet_funding_reversal') {
            $result['reference_id'] = null;
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $row
     *
     * @return array<string, mixed>
     */
    public static function rechargeRequest(array $row): array
    {
        $result = array_intersect_key($row, array_flip([
            'id', 'user_id', 'wallet_id', 'requested_amount', 'approved_amount',
            'currency_code', 'payment_method', 'payment_reference', 'payment_date',
            'provider_name', 'provider_account_masked', 'customer_notes', 'status',
            'decision', 'evidence_required', 'evidence_count', 'reviewed_at_utc',
            'review_notes', 'rejection_reason', 'under_review_at_utc', 'cancelled_at_utc',
            'created_at', 'updated_at', 'normalized_provider_namespace',
            'normalized_payment_reference', 'internal_receipt_id', 'receipt_verified_by_admin',
        ]));

        if (is_array($row['evidences'] ?? null)) {
            $result['evidences'] = array_values(array_map(self::evidence(...), $row['evidences']));
        }

        if (is_array($row['state_history'] ?? null)) {
            $result['state_history'] = array_values(array_map(
                static fn (array $entry): array => array_intersect_key($entry, array_flip([
                    'from_status', 'to_status', 'transitioned_at_utc',
                ])),
                $row['state_history'],
            ));
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $row
     *
     * @return array<string, mixed>
     */
    public static function evidence(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'id', 'uuid', 'recharge_request_id', 'original_filename', 'mime_type',
            'extension', 'file_size_bytes', 'sha256_checksum', 'malware_scan_status',
            'original_malware_scan_status', 'rescan_clean_at_utc', 'is_locked',
            'locked_at_utc', 'created_at',
        ]));
    }

    /**
     * @param  array<string, mixed>  $row
     *
     * @return array<string, mixed>
     */
    public static function modificationRequest(array $row): array
    {
        return array_intersect_key($row, array_flip([
            'id', 'user_id', 'requested_name', 'requested_email', 'requested_phone',
            'requested_address', 'reason', 'status', 'reviewed_at_utc', 'review_notes',
            'created_at', 'updated_at',
        ]));
    }
}

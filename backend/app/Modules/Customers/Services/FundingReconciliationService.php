<?php

declare(strict_types=1);

namespace App\Modules\Customers\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Read-Only Historical Duplicate Wallet Funding & Evidence Reuse Reconciliation Service.
 *
 * Strictly read-only: NEVER modifies historical wallet balances, ledger entries, or recharge requests.
 * Surfaces all suspicious historical duplicates for authorized administrative investigation and
 * explicit compensating reversal approval.
 */
final class FundingReconciliationService
{
    public function __construct(
        private readonly FundingEvidenceRegistryService $registry,
    ) {}

    /**
     * Produce a comprehensive, non-destructive reconciliation report of historical funding records.
     *
     * @return array<string, mixed>
     */
    public function generateReconciliationReport(): array
    {
        $approvedRequests = DB::table('customer_wallet_recharge_requests')
            ->where('status', 'APPROVED')
            ->orderBy('id')
            ->get();

        // 1. Group approved requests by normalized funding identity (catching pre-Stage-04 duplicates)
        /** @var array<string, list<array<string, mixed>>> $byNormalizedIdentity */
        $byNormalizedIdentity = [];
        /** @var array<string, list<array<string, mixed>>> $byRawRef */
        $byRawRef = [];
        $unregisteredApproved = [];

        foreach ($approvedRequests as $req) {
            $effectiveRef = trim((string) ($req->financial_transaction_reference ?: $req->payment_reference));
            $identity = $this->registry->buildFundingIdentity(
                paymentMethod: (string) $req->payment_method,
                providerName: $req->provider_name !== null ? (string) $req->provider_name : null,
                receivingAccount: $req->provider_account_masked !== null ? (string) $req->provider_account_masked : null,
                externalReference: $effectiveRef !== '' ? $effectiveRef : (string) $req->payment_reference,
            );

            $entry = [
                'recharge_request_id' => (int) $req->id,
                'customer_user_id' => (int) $req->user_id,
                'wallet_id' => (int) $req->wallet_id,
                'payment_method' => (string) $req->payment_method,
                'provider_namespace' => $identity['provider_namespace'],
                'payment_reference_normalized' => $identity['external_reference_normalized'],
                'approved_amount' => bcadd((string) ($req->approved_amount ?? $req->requested_amount), '0', 4),
                'currency_code' => (string) $req->currency_code,
                'wallet_transaction_id' => $req->wallet_transaction_id !== null ? (int) $req->wallet_transaction_id : null,
                'journal_entry_id' => $req->journal_entry_id !== null ? (int) $req->journal_entry_id : null,
                'funding_registry_id' => $req->funding_registry_id !== null ? (int) $req->funding_registry_id : null,
                'reviewed_at_utc' => $req->reviewed_at_utc !== null ? (string) $req->reviewed_at_utc : null,
            ];

            $byNormalizedIdentity[$identity['funding_identity_hash']][] = $entry;

            $rawKey = strtoupper(trim((string) $req->payment_reference));
            if ($rawKey !== '') {
                $byRawRef[$rawKey][] = $entry;
            }

            if ($req->funding_registry_id === null) {
                $unregisteredApproved[] = $entry;
            }
        }

        $duplicateIdentityAnomalies = [];
        $totalExcessExposureYer = '0.0000';

        foreach ($byNormalizedIdentity as $identityHash => $items) {
            if (count($items) < 2) {
                continue;
            }

            $distinctCustomers = array_values(array_unique(array_column($items, 'customer_user_id')));
            $sumAmount = '0.0000';
            $firstAmount = $items[0]['approved_amount'];
            foreach ($items as $it) {
                $sumAmount = bcadd($sumAmount, $it['approved_amount'], 4);
            }
            $excessAmount = bcsub($sumAmount, $firstAmount, 4);
            $totalExcessExposureYer = bcadd($totalExcessExposureYer, $excessAmount, 4);

            $duplicateIdentityAnomalies[] = [
                'anomaly_type' => count($distinctCustomers) > 1
                    ? 'HISTORICAL_CROSS_CUSTOMER_DUPLICATE_FUNDING'
                    : 'HISTORICAL_SAME_CUSTOMER_DUPLICATE_FUNDING',
                'funding_identity_hash' => $identityHash,
                'payment_method' => $items[0]['payment_method'],
                'provider_namespace' => $items[0]['provider_namespace'],
                'occurrence_count' => count($items),
                'distinct_customer_count' => count($distinctCustomers),
                'customer_user_ids' => $distinctCustomers,
                'total_credited_amount' => $sumAmount,
                'estimated_duplicate_excess_amount' => $excessAmount,
                'currency_code' => $items[0]['currency_code'],
                'requests' => $items,
            ];
        }

        // 2. Supplementary check: identical raw payment_reference across different providers/methods (informational review)
        $crossNamespaceReferenceMatches = [];
        foreach ($byRawRef as $rawRef => $items) {
            if (count($items) < 2) {
                continue;
            }
            $distinctProviders = array_values(array_unique(array_column($items, 'provider_namespace')));
            $distinctMethods = array_values(array_unique(array_column($items, 'payment_method')));
            if (count($distinctProviders) > 1 || count($distinctMethods) > 1) {
                $crossNamespaceReferenceMatches[] = [
                    'anomaly_type' => 'CROSS_NAMESPACE_SAME_RAW_REFERENCE_INFO',
                    'occurrence_count' => count($items),
                    'distinct_providers' => $distinctProviders,
                    'distinct_methods' => $distinctMethods,
                    'recharge_request_ids' => array_column($items, 'recharge_request_id'),
                ];
            }
        }

        // 3. Reused attachment SHA-256 hashes across distinct recharge requests
        $duplicateHashes = DB::table('customer_wallet_recharge_evidences')
            ->selectRaw('sha256_checksum, COUNT(DISTINCT recharge_request_id) AS req_count, COUNT(DISTINCT user_id) AS user_count')
            ->groupBy('sha256_checksum')
            ->havingRaw('COUNT(DISTINCT recharge_request_id) > 1')
            ->get();

        $duplicateAttachmentAnomalies = [];
        foreach ($duplicateHashes as $dh) {
            $rows = DB::table('customer_wallet_recharge_evidences AS e')
                ->join('customer_wallet_recharge_requests AS rr', 'rr.id', '=', 'e.recharge_request_id')
                ->where('e.sha256_checksum', (string) $dh->sha256_checksum)
                ->select([
                    'e.recharge_request_id',
                    'e.user_id',
                    'e.storage_uuid',
                    'e.original_filename_sanitized',
                    'rr.status',
                    'rr.approved_amount',
                ])
                ->orderBy('e.id')
                ->get()
                ->map(static fn (object $r): array => [
                    'recharge_request_id' => (int) $r->recharge_request_id,
                    'customer_user_id' => (int) $r->user_id,
                    'evidence_uuid' => (string) $r->storage_uuid,
                    'original_filename' => (string) $r->original_filename_sanitized,
                    'request_status' => (string) $r->status,
                    'approved_amount' => $r->approved_amount !== null ? bcadd((string) $r->approved_amount, '0', 4) : null,
                ])
                ->all();

            $duplicateAttachmentAnomalies[] = [
                'anomaly_type' => (int) $dh->user_count > 1
                    ? 'CROSS_CUSTOMER_REUSED_ATTACHMENT_HASH'
                    : 'SAME_CUSTOMER_REUSED_ATTACHMENT_HASH',
                'sha256_checksum' => (string) $dh->sha256_checksum,
                'distinct_request_count' => (int) $dh->req_count,
                'distinct_customer_count' => (int) $dh->user_count,
                'attachments' => $rows,
            ];
        }

        // 4. Open duplicate flags
        $openFlags = DB::table('wallet_funding_duplicate_flags')
            ->where('status', 'OPEN')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->map(static fn (object $f): array => (array) $f)
            ->all();

        $totalAnomalies = count($duplicateIdentityAnomalies) + count($duplicateAttachmentAnomalies);

        return [
            'generated_at_utc' => Carbon::now('UTC')->toIso8601String(),
            'read_only_audit' => true,
            'balances_modified' => false,
            'summary' => [
                'approved_recharge_requests_inspected' => $approvedRequests->count(),
                'duplicate_funding_identity_groups' => count($duplicateIdentityAnomalies),
                'duplicate_attachment_hash_groups' => count($duplicateAttachmentAnomalies),
                'cross_namespace_reference_info_groups' => count($crossNamespaceReferenceMatches),
                'unregistered_historical_approved_count' => count($unregisteredApproved),
                'open_duplicate_flags_count' => count($openFlags),
                'estimated_duplicate_excess_amount_yer' => $totalExcessExposureYer,
                'requires_manual_reconciliation' => $totalAnomalies > 0 || count($openFlags) > 0,
            ],
            'duplicate_funding_identities' => $duplicateIdentityAnomalies,
            'duplicate_attachment_hashes' => $duplicateAttachmentAnomalies,
            'cross_namespace_reference_info' => $crossNamespaceReferenceMatches,
            'unregistered_historical_approved' => $unregisteredApproved,
            'open_duplicate_flags' => $openFlags,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Sales\Services;

use App\Modules\Audit\Services\AuditLogger;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Atomic Agent Voucher Inventory Allocation Service (Phase 18.2 / A16).
 * Assigns GENERATED COMMERCIAL_PREPAID vouchers exclusively to an authorized active agent so two agents
 * can never hold or sell the same voucher concurrently.
 */
final class AgentInventoryService
{
    public function __construct(
        private readonly AgentManagerService $agents,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Atomically allocate unassigned GENERATED commercial vouchers from a batch to an authorized agent.
     *
     * @return array{allocation_reference: string, agent_id: int, batch_id: int, allocated_voucher_ids: list<int>}
     */
    public function allocateBatchToAgent(
        int $batchId,
        int $agentId,
        string $allocationReference,
        int $actorUserId,
        ?int $quantityLimit = null,
    ): array {
        $ref = trim($allocationReference);
        if ($ref === '') {
            throw new DomainException('Allocation reference is required.');
        }

        return DB::transaction(function () use ($batchId, $agentId, $ref, $actorUserId, $quantityLimit): array {
            $batch = DB::table('voucher_batches')->where('id', $batchId)->first();
            if (! $batch) {
                throw new DomainException("Voucher batch #{$batchId} not found.");
            }
            if ((string) $batch->funding_type !== 'COMMERCIAL_PREPAID') {
                throw new DomainException("Only COMMERCIAL_PREPAID batches may be allocated to agent sales inventory (got {$batch->funding_type}).");
            }

            $version = DB::table('package_versions')->where('id', (int) $batch->package_version_id)->first();
            if (! $version) {
                throw new DomainException('Package version not found for voucher batch.');
            }

            $this->agents->assertCanSellPackage($agentId, (int) $version->package_id);

            $query = DB::table('vouchers as v')
                ->leftJoin('agent_voucher_inventory as inv', 'inv.voucher_id', '=', 'v.id')
                ->where('v.batch_id', $batchId)
                ->where('v.status', 'GENERATED')
                ->where('v.customer_purchase_approved', false)
                ->whereNull('v.customer_allocated_at_utc')
                ->whereNull('v.sold_at_utc')
                ->whereNull('inv.id')
                ->whereNotExists(function ($q): void {
                    $q->selectRaw('1')
                        ->from('customer_card_purchases as ccp')
                        ->whereColumn('ccp.voucher_id', 'v.id');
                })
                ->orderBy('v.id')
                ->select(['v.id'])
                ->lockForUpdate();

            if ($quantityLimit !== null && $quantityLimit > 0) {
                $query->limit($quantityLimit);
            }

            $voucherIds = $query->pluck('v.id')->map(static fn ($id): int => (int) $id)->all();
            if ($voucherIds === []) {
                throw new DomainException("No unassigned GENERATED vouchers available in batch #{$batchId}.");
            }

            $now = now('UTC');
            $nowTs = $now->format('Y-m-d H:i:s.u');
            $rows = [];
            foreach ($voucherIds as $voucherId) {
                $rows[] = [
                    'voucher_id' => $voucherId,
                    'agent_id' => $agentId,
                    'batch_id' => $batchId,
                    'allocation_reference' => $ref,
                    'status' => 'ALLOCATED',
                    'allocated_by_user_id' => $actorUserId,
                    'allocated_at_utc' => $nowTs,
                    'sold_at_utc' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('agent_voucher_inventory')->insert($rows);

            $this->audit->record(
                action: 'agent.inventory.allocated',
                actorUserId: $actorUserId,
                partnerId: null,
                targetType: 'voucher_batch',
                targetId: (string) $batchId,
                metadata: [
                    'agent_id' => $agentId,
                    'allocation_reference' => $ref,
                    'voucher_count' => count($voucherIds),
                ],
            );

            return [
                'allocation_reference' => $ref,
                'agent_id' => $agentId,
                'batch_id' => $batchId,
                'allocated_voucher_ids' => $voucherIds,
            ];
        });
    }

    /**
     * Return an unsold ALLOCATED voucher from an agent's inventory back to central stock.
     */
    public function returnUnsoldVoucher(int $voucherId, int $agentId, int $actorUserId): void
    {
        DB::transaction(function () use ($voucherId, $agentId, $actorUserId): void {
            $inv = DB::table('agent_voucher_inventory')
                ->where('voucher_id', $voucherId)
                ->where('agent_id', $agentId)
                ->lockForUpdate()
                ->first();

            if (! $inv) {
                throw new DomainException("Voucher #{$voucherId} is not allocated to agent #{$agentId}.");
            }
            if ((string) $inv->status !== 'ALLOCATED') {
                throw new DomainException("Only ALLOCATED (unsold) inventory may be returned (current: {$inv->status}).");
            }

            DB::table('agent_voucher_inventory')->where('id', (int) $inv->id)->delete();

            $this->audit->record(
                action: 'agent.inventory.returned',
                actorUserId: $actorUserId,
                partnerId: null,
                targetType: 'voucher',
                targetId: (string) $voucherId,
                metadata: ['agent_id' => $agentId, 'allocation_reference' => (string) $inv->allocation_reference],
            );
        });
    }
}

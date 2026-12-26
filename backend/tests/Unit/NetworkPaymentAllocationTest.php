<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Settlement\Services\NetworkPaymentAllocationService;
use DomainException;
use PHPUnit\Framework\TestCase;

final class NetworkPaymentAllocationTest extends TestCase
{
    public function test_exact_four_decimal_split_is_sorted_and_conserves_payment(): void
    {
        $service = new NetworkPaymentAllocationService;
        $this->assertSame([1 => '10.1234', 2 => '2.0001'], $service->normalize([
            ['network_id' => 2, 'amount' => '2.0001'],
            ['network_id' => 1, 'amount' => '10.1234'],
        ], '12.1235'));
    }

    public function test_missing_duplicate_out_of_precision_or_mismatched_network_amounts_are_rejected(): void
    {
        $service = new NetworkPaymentAllocationService;
        $cases = [
            [],
            [['network_id' => 1, 'amount' => '0.0000']],
            [['network_id' => 1, 'amount' => '10.00001']],
            [['network_id' => 1, 'amount' => '-1.0000']],
            [['network_id' => 1, 'amount' => '5'], ['network_id' => 1, 'amount' => '5']],
            [['network_id' => 1, 'amount' => '9.0000']],
            [['network_id' => 0, 'amount' => '10.0000']],
        ];
        foreach ($cases as $case) {
            try {
                $service->normalize($case, '10.0000');
                $this->fail('Expected invalid allocation to be rejected.');
            } catch (DomainException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }
}

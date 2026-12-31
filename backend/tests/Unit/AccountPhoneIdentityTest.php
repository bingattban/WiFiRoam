<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Identity\Services\AccountPhoneIdentity;
use DomainException;
use PHPUnit\Framework\TestCase;

/**
 * Independent unit tests for Step 020: AccountPhoneIdentity canonical normalization
 * (Yemeni local, bare 967, Arabic/Persian digits, international 00/+ E.164) and status classification.
 */
final class AccountPhoneIdentityTest extends TestCase
{
    public function test_normalizes_yemeni_arabic_persian_and_international_numbers(): void
    {
        $this->assertSame('+967771234567', AccountPhoneIdentity::normalize('771234567'));
        $this->assertSame('+967771234567', AccountPhoneIdentity::normalize('967 771-234-567'));
        $this->assertSame('+967771234567', AccountPhoneIdentity::normalize('٧٧١٢٣٤٥٦٧'));
        $this->assertSame('+967771234567', AccountPhoneIdentity::normalize('00967 (771) 234 567'));
        $this->assertSame('+966501234567', AccountPhoneIdentity::normalize('+966 50 123 4567'));
    }

    public function test_rejects_invalid_or_empty_phone_numbers(): void
    {
        $this->assertNull(AccountPhoneIdentity::normalize(null));
        $this->assertNull(AccountPhoneIdentity::normalize('   '));
        $this->assertNull(AccountPhoneIdentity::normalize('12345'));
        $this->assertNull(AccountPhoneIdentity::normalize('+0123456789'));

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('INVALID_PHONE');
        AccountPhoneIdentity::requireValid('not-a-phone');
    }

    public function test_classifies_legacy_phone_status_accurately(): void
    {
        $this->assertSame('MISSING', AccountPhoneIdentity::status(null, null, null, 10));
        $this->assertSame('INVALID', AccountPhoneIdentity::status('bad-phone', null, null, 10));
        $this->assertSame('RECORDED', AccountPhoneIdentity::status('771234567', '+967771234567', 10, 10));
        $this->assertSame('REVIEW_REQUIRED', AccountPhoneIdentity::status('771234567', '+967771234567', null, 10));
        $this->assertSame('REVIEW_REQUIRED', AccountPhoneIdentity::status('771234567', '+967771234567', 99, 10));
    }
}

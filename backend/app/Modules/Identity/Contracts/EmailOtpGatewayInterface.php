<?php

declare(strict_types=1);

namespace App\Modules\Identity\Contracts;

interface EmailOtpGatewayInterface
{
    /**
     * Whether a live outbound mail transport (SMTP/SES/Mailgun/Postmark/Resend/Sendmail) is configured.
     */
    public function isLiveDeliveryConfigured(): bool;

    /**
     * Dispatch a 6-digit verification OTP code to the network owner's email address.
     *
     * @return array{delivered: bool, channel: string, provider_reference: ?string}
     */
    public function sendOtp(string $email, string $otpCode, string $locale = 'ar'): array;

    /**
     * Send best-effort email notification when an admin approves or rejects a network owner registration.
     */
    public function sendStatusNotification(
        string $email,
        string $networkName,
        string $status,
        ?string $reason = null,
        string $locale = 'ar',
    ): bool;
}

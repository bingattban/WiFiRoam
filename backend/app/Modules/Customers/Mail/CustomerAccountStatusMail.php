<?php

declare(strict_types=1);

namespace App\Modules\Customers\Mail;

use Illuminate\Mail\Mailable;

final class CustomerAccountStatusMail extends Mailable
{
    public function __construct(
        public readonly string $messageAr,
        public readonly string $messageEn,
        public readonly string $eventUtc,
    ) {}

    public function build(): self
    {
        return $this->subject('Wi-Fi Roam | Account status update / تحديث حالة الحساب')
            ->text('emails.customer-account-status');
    }
}

<?php

declare(strict_types=1);

namespace App\Modules\Identity\Mail;

use Illuminate\Mail\Mailable;

final class RecoverAccountPassword extends Mailable
{
    public function __construct(public readonly string $recoveryToken, public readonly int $ttlMinutes) {}

    public function build(): self
    {
        return $this->subject('Wi-Fi Roam | Account recovery / استرداد الحساب')
            ->text('emails.recover-account-password');
    }
}

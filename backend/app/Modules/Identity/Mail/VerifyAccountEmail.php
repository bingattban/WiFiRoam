<?php

declare(strict_types=1);

namespace App\Modules\Identity\Mail;

use Illuminate\Mail\Mailable;

final class VerifyAccountEmail extends Mailable
{
    public function __construct(public readonly string $verificationToken) {}

    public function build(): self
    {
        return $this->subject('Wi-Fi Roam | Verify your email / تحقق من بريدك')
            ->text('emails.verify-account-email');
    }
}

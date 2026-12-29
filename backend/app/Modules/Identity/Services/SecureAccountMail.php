<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

final class SecureAccountMail
{
    public static function configured(): bool
    {
        return config('mail.default') === 'smtp'
            && config('mail.mailers.smtp.scheme') === 'smtps'
            && ! config('mail.mailers.smtp.url')
            && (bool) config('mail.mailers.smtp.host')
            && filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL) !== false;
    }
}

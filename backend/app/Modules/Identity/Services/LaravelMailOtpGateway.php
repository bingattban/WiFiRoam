<?php

declare(strict_types=1);

namespace App\Modules\Identity\Services;

use App\Modules\Core\Support\SecretRedactor;
use App\Modules\Identity\Contracts\EmailOtpGatewayInterface;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

final class LaravelMailOtpGateway implements EmailOtpGatewayInterface
{
    public function isLiveDeliveryConfigured(): bool
    {
        $mailer = strtolower(trim((string) config('mail.default', 'log')));
        if (in_array($mailer, ['', 'log', 'array'], true)) {
            return false;
        }

        if ($mailer === 'smtp') {
            $host = trim((string) config('mail.mailers.smtp.host', ''));

            return $host !== '' && ! in_array($host, ['127.0.0.1', 'localhost', 'mailpit', 'mailhog'], true);
        }

        return true;
    }

    /**
     * @return array{delivered: bool, channel: string, provider_reference: ?string}
     */
    public function sendOtp(string $email, string $otpCode, string $locale = 'ar'): array
    {
        $mailer = strtolower(trim((string) config('mail.default', 'log')));

        if (! $this->isLiveDeliveryConfigured()) {
            Log::info('Email OTP generated in unconfigured mail transport mode (SMTP pending configuration)', [
                'email_masked' => self::maskEmail($email),
                'mailer' => $mailer,
            ]);

            return [
                'delivered' => false,
                'channel' => 'email_pending_configuration',
                'provider_reference' => null,
            ];
        }

        $subject = $locale === 'en'
            ? 'Wi-Fi Roam — Network Owner Verification Code'
            : 'تجوال واي فاي — رمز التحقق لتسجيل مالك الشبكة';

        $body = $locale === 'en'
            ? "Hello,\n\nYour Wi-Fi Roam network owner verification code is: {$otpCode}\nThis code expires in 5 minutes.\n\nIf you did not request this registration, please ignore this email."
            : "مرحباً،\n\nرمز التحقق لتسجيل شبكتك في منصة تجوال واي فاي هو: {$otpCode}\nصلاحية الرمز 5 دقائق.\n\nإذا لم تقم بطلب إنشاء هذا الحساب، يرجى تجاهل هذه الرسالة.";

        try {
            Mail::raw($body, static function ($message) use ($email, $subject): void {
                $message->to($email)->subject($subject);
            });

            return [
                'delivered' => true,
                'channel' => 'email_'.$mailer,
                'provider_reference' => null,
            ];
        } catch (Throwable $e) {
            Log::warning('Email OTP dispatch failed', [
                'email_masked' => self::maskEmail($email),
                'mailer' => $mailer,
                'error' => SecretRedactor::redactText($e->getMessage()),
            ]);

            return [
                'delivered' => false,
                'channel' => 'email_delivery_error',
                'provider_reference' => null,
            ];
        }
    }

    public function sendStatusNotification(
        string $email,
        string $networkName,
        string $status,
        ?string $reason = null,
        string $locale = 'ar',
    ): bool {
        if (! $this->isLiveDeliveryConfigured()) {
            Log::info('Partner registration status email skipped (SMTP pending configuration)', [
                'email_masked' => self::maskEmail($email),
                'status' => $status,
            ]);

            return false;
        }

        $approved = strtoupper($status) === 'APPROVED';
        $subject = $approved
            ? ($locale === 'en' ? 'Wi-Fi Roam — Your Network Account Is Approved' : 'تجوال واي فاي — تم تأكيد انضمام شبكتك وتفعيل حسابك')
            : ($locale === 'en' ? 'Wi-Fi Roam — Network Registration Update' : 'تجوال واي فاي — تحديث بخصوص طلب انضمام الشبكة');

        if ($approved) {
            $body = $locale === 'en'
                ? "Hello,\n\nYour network ({$networkName}) has been approved by Wi-Fi Roam administration. You can now sign in using your username or email address."
                : "مرحباً،\n\nتم تأكيد انضمام شبكتك ({$networkName}) وتفعيل حسابك بنجاح في منصة تجوال واي فاي. يمكنك الآن تسجيل الدخول باستخدام اسم المستخدم أو البريد الإلكتروني.";
        } else {
            $reasonLine = $reason ? ($locale === 'en' ? "\nReason: {$reason}" : "\nالسبب: {$reason}") : '';
            $body = $locale === 'en'
                ? "Hello,\n\nWe could not approve your network registration ({$networkName}) at this time.{$reasonLine}"
                : "مرحباً،\n\nنعتذر، لم يتم اعتماد طلب انضمام شبكتك ({$networkName}) في الوقت الحالي.{$reasonLine}";
        }

        try {
            Mail::raw($body, static function ($message) use ($email, $subject): void {
                $message->to($email)->subject($subject);
            });

            return true;
        } catch (Throwable $e) {
            Log::warning('Partner registration status email dispatch failed', [
                'email_masked' => self::maskEmail($email),
                'status' => $status,
                'error' => SecretRedactor::redactText($e->getMessage()),
            ]);

            return false;
        }
    }

    public static function maskEmail(string $email): string
    {
        $parts = explode('@', trim($email), 2);
        if (count($parts) !== 2) {
            return '***';
        }

        [$local, $domain] = $parts;
        $visible = mb_substr($local, 0, min(2, mb_strlen($local)));

        return $visible.'***@'.$domain;
    }
}

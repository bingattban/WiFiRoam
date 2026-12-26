<?php

declare(strict_types=1);

namespace App\Modules\Core\Logging;

use App\Modules\Core\Support\SecretRedactor;
use Illuminate\Log\Logger;
use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\FormattableHandlerInterface;
use Monolog\LogRecord;

final class StructuredJsonLogTap
{
    /**
     * Configure Monolog handlers with JSON formatting, secret redaction,
     * correlation ID propagation, and safe NAS identification (Step 08.6 / Phase 24.2 / A38).
     */
    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();

        if (method_exists($monolog, 'pushProcessor')) {
            $monolog->pushProcessor(static function (LogRecord $record): LogRecord {
                /** @var array<string, mixed> $context */
                $context = SecretRedactor::redact($record->context);
                /** @var array<string, mixed> $extra */
                $extra = SecretRedactor::redact($record->extra);

                $correlationId = null;
                if (app()->bound('request')) {
                    $req = request();
                    $attrId = $req->attributes->get('correlation_id');
                    $headerId = $req->headers->get('X-Correlation-ID');
                    if (is_string($attrId) && $attrId !== '') {
                        $correlationId = $attrId;
                    } elseif (is_string($headerId) && $headerId !== '') {
                        $correlationId = $headerId;
                    }
                }

                if ($correlationId !== null && ! isset($extra['correlation_id'])) {
                    $extra['correlation_id'] = $correlationId;
                }

                if (isset($context['nas_id']) && is_string($context['nas_id'])) {
                    $extra['nas_id'] = preg_replace('/[^A-Za-z0-9._-]/', '', $context['nas_id']) ?? '';
                }

                $extra['service'] = 'wifi-roam';

                $safeMessage = SecretRedactor::redactText($record->message) ?? $record->message;

                return $record->with(message: $safeMessage, context: $context, extra: $extra);
            });
        }

        if (method_exists($monolog, 'getHandlers')) {
            foreach ($monolog->getHandlers() as $handler) {
                if ($handler instanceof FormattableHandlerInterface) {
                    $handler->setFormatter(new JsonFormatter(
                        batchMode: JsonFormatter::BATCH_MODE_NEWLINES,
                        appendNewline: true,
                    ));
                }
            }
        }
    }
}

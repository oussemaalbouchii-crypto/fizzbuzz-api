<?php

declare(strict_types=1);

namespace App\Http;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Adds the id of the current request to every log record, as "extra.request_id".
 *
 * The id is kept here rather than read from the request stack, which is already empty when
 * "kernel.terminate" logs.
 */
final class RequestIdProcessor implements ProcessorInterface, ResetInterface
{
    public ?string $requestId = null;

    public function __invoke(LogRecord $record): LogRecord
    {
        if (null !== $this->requestId) {
            $record->extra['request_id'] = $this->requestId;
        }

        return $record;
    }

    public function reset(): void
    {
        $this->requestId = null;
    }
}

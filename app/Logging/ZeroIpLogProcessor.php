<?php

namespace App\Logging;

use App\Support\AnonymousPublicRequest;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

class ZeroIpLogProcessor implements ProcessorInterface
{
    public function __invoke(LogRecord $record): LogRecord
    {
        if (! AnonymousPublicRequest::active() && AnonymousPublicRequest::strippedValues() === []) {
            return $record;
        }

        return $record->with(
            message: AnonymousPublicRequest::redact($record->message),
            context: AnonymousPublicRequest::redactArray($record->context),
            extra: AnonymousPublicRequest::redactArray($record->extra),
        );
    }
}

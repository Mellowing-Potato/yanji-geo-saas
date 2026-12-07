<?php

namespace App\Services\Geo\PublicationCheck;

use RuntimeException;

/**
 * GEO-08：发布后公开链接复核被安全出站策略或业务边界拦截时的受控异常。
 */
final class PublicationCheckBlockedException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly ?string $upstreamReason = null,
    ) {
        parent::__construct($message);
    }
}

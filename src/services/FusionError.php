<?php
declare(strict_types=1);

namespace Freellmapi\Services;

/** A fusion request that cannot be served; carries the wire HTTP status. */
final class FusionError extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status,
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message, $status);
    }
}

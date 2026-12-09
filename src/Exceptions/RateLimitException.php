<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Exceptions;

use GraphQL\Error\ClientAware;
use GraphQL\Error\ProvidesExtensions;

/**
 * Thrown when the user has reached the rate limit for a field.
 */
class RateLimitException extends \RuntimeException implements ClientAware, ProvidesExtensions
{
    public const RETRY_AFTER = 'retryAfter';

    public function __construct(
        string $fieldReference,
        /** The number of seconds until the field can be accessed again, if known. */
        protected ?int $retryAfter = null,
    ) {
        parent::__construct("Rate limit for {$fieldReference} exceeded. Try again later.");
    }

    public function isClientSafe(): bool
    {
        return true;
    }

    /** @return array{retryAfter?: int} */
    public function getExtensions(): array
    {
        if ($this->retryAfter === null) {
            return [];
        }

        return [
            self::RETRY_AFTER => $this->retryAfter,
        ];
    }
}

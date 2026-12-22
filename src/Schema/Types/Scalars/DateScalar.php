<?php declare(strict_types=1);

namespace Nuwave\Lighthouse\Schema\Types\Scalars;

use GraphQL\Error\Error;
use GraphQL\Error\InvariantViolation;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\StringValueNode;
use GraphQL\Type\Definition\ScalarType;
use Illuminate\Support\Carbon as IlluminateCarbon;

abstract class DateScalar extends ScalarType
{
    /**
     * Serialize an internal value, ensuring it is a valid date object or string.
     *
     * @param  \DateTimeInterface|string  $value
     */
    public function serialize($value): string
    {
        $carbonValue = $this->tryParsingDate($value, InvariantViolation::class);

        return $this->format($carbonValue);
    }

    /** Parse an externally provided variable value into a Carbon instance. */
    public function parseValue(mixed $value): IlluminateCarbon
    {
        if (is_string($value)) {
            try {
                return $this->parseStrictly($value);
            } catch (\Exception $exception) {
                throw new Error($exception->getMessage());
            }
        }

        return $this->tryParsingDate($value, Error::class);
    }

    /**
     * Parse a literal provided as part of a GraphQL query string into a Carbon instance.
     *
     * @param  array<string, mixed>|null  $variables
     */
    public function parseLiteral(Node $valueNode, ?array $variables = null): IlluminateCarbon
    {
        if (! $valueNode instanceof StringValueNode) {
            throw new Error("Query error: Can only parse strings, got {$valueNode->kind}.", $valueNode);
        }

        $value = $valueNode->value;

        try {
            return $this->parseStrictly($value);
        } catch (\Exception $exception) {
            throw new Error($exception->getMessage(), $valueNode);
        }
    }

    /**
     * Try to parse the given value into a Carbon instance, throw if it does not work.
     *
     * @param  mixed  $value  Any value that might be a Date
     * @param  class-string<\Exception>  $exceptionClass
     */
    protected function tryParsingDate(mixed $value, string $exceptionClass): IlluminateCarbon
    {
        try {
            if (is_object($value)) {
                if ($value instanceof IlluminateCarbon) {
                    return $value;
                }

                if ($value instanceof \DateTimeInterface) {
                    return IlluminateCarbon::instance($value);
                }
            }

            if (! is_string($value)) {
                throw new $exceptionClass('Query error: Can only parse strings.');
            }

            return $this->parse($value);
        } catch (\Exception $exception) {
            throw new $exceptionClass($exception->getMessage());
        }
    }

    /**
     * Parse the given value, rejecting dates that PHP would silently roll over.
     *
     * For example, `2024-02-30` would otherwise be accepted as `2024-03-01`.
     */
    protected function parseStrictly(string $value): IlluminateCarbon
    {
        $parsed = $this->parse($value);

        $lastErrors = IlluminateCarbon::getLastErrors();
        if (is_array($lastErrors) && ($lastErrors['warning_count'] > 0 || $lastErrors['error_count'] > 0)) {
            $messages = array_merge($lastErrors['warnings'], $lastErrors['errors']);

            throw new \InvalidArgumentException(implode(' ', $messages));
        }

        return $parsed;
    }

    /** Serialize the Carbon instance. */
    abstract protected function format(IlluminateCarbon $carbon): string;

    /**
     * Try turning a client value into a Carbon instance.
     *
     * @param  string  $value a possibly faulty client value
     */
    abstract protected function parse(string $value): IlluminateCarbon;
}

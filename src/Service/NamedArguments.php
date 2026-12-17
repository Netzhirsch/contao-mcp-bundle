<?php

declare(strict_types=1);

namespace Netzhirsch\ContaoMcpBundle\Service;

/**
 * Brings values in their stored form into the type an update tool's
 * parameter declares, before they are spread into it.
 *
 * {@see AuditedUpdater} hands the older update tools one named argument per
 * column. Its callers read those values from the database or patch them as
 * text, so a checkbox arrives as '1' or '0' and a sorting as '128'. Under
 * strict_types a string into `?bool $published` is a TypeError, and the caller
 * saw nothing but an opaque `save_failed` (AK-421: entity_field_patch on
 * tl_article.published at akquinet.com, four times).
 *
 * Only unambiguous forms are converted. Anything else is refused by name,
 * which tells the caller what to send instead of failing after the fact.
 */
final class NamedArguments
{
    private const TRUE_WORDS = ['1', 'true'];
    private const FALSE_WORDS = ['0', '', 'false'];

    /**
     * @param array<string, mixed> $arguments parameter name => value
     *
     * @return array<string, mixed> the same keys, values in the declared types
     *
     * @throws \InvalidArgumentException naming the parameter whose value cannot be read as its type
     */
    public static function coerce(\ReflectionMethod $method, array $arguments): array
    {
        $types = [];
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && $type->isBuiltin()) {
                $types[$parameter->getName()] = $type->getName();
            }
        }

        foreach ($arguments as $name => $value) {
            if ($value === null || !isset($types[$name])) {
                continue;
            }

            $arguments[$name] = self::toType($name, $types[$name], $value);
        }

        return $arguments;
    }

    private static function toType(string $name, string $type, mixed $value): mixed
    {
        switch ($type) {
            case 'bool':
                if (\is_bool($value)) {
                    return $value;
                }
                if ($value === 0 || $value === 1) {
                    return $value === 1;
                }
                if (\is_string($value)) {
                    $word = strtolower(trim($value));
                    if (\in_array($word, self::TRUE_WORDS, true)) {
                        return true;
                    }
                    if (\in_array($word, self::FALSE_WORDS, true)) {
                        return false;
                    }
                }

                throw self::refuse($name, 'true or false (stored as 1 or 0)', $value);

            case 'int':
                if (\is_int($value)) {
                    return $value;
                }
                if (\is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value) === 1) {
                    return (int) trim($value);
                }
                if (\is_float($value) && floor($value) === $value) {
                    return (int) $value;
                }

                throw self::refuse($name, 'a whole number', $value);

            case 'float':
                if (\is_int($value) || \is_float($value)) {
                    return (float) $value;
                }
                if (\is_string($value) && is_numeric(trim($value))) {
                    return (float) trim($value);
                }

                throw self::refuse($name, 'a number', $value);

            case 'string':
                if (\is_string($value)) {
                    return $value;
                }
                if (\is_int($value) || \is_float($value)) {
                    return (string) $value;
                }
                if (\is_bool($value)) {
                    return $value ? '1' : '';
                }

                throw self::refuse($name, 'text', $value);

            case 'array':
                if (\is_array($value)) {
                    return $value;
                }

                throw self::refuse($name, 'a list or object, not its stored form', $value);

            default:
                return $value; // mixed, object, …: the tool decides
        }
    }

    private static function refuse(string $name, string $expected, mixed $value): \InvalidArgumentException
    {
        $shown = \is_scalar($value) ? var_export($value, true) : get_debug_type($value);
        if (\strlen($shown) > 60) {
            $shown = substr($shown, 0, 57).'...';
        }

        return new \InvalidArgumentException(sprintf(
            '"%s" takes %s; %s cannot be read as that. Nothing was written.',
            $name,
            $expected,
            $shown,
        ));
    }
}

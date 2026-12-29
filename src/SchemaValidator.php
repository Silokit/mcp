<?php

declare(strict_types=1);

namespace SiloKit\Mcp;

/**
 * The JSON Schema (2020-12) a tool's input may use, and the check of each call's arguments against it. A small,
 * closed subset, so nothing a tool declares goes unchecked: a schema with any other keyword is refused when the tool
 * is registered, not ignored at a call.
 */
final class SchemaValidator
{
    private const KEYWORDS = ['type', 'properties', 'required', 'additionalProperties', 'items', 'enum', 'const', 'pattern',
        'minLength', 'maxLength', 'minimum', 'maximum', 'minItems', 'maxItems', 'format', 'title', 'description', 'default', 'examples',
        '$schema', 'x-mcp-header'];
    private const TYPES = ['object', 'array', 'string', 'integer', 'number', 'boolean', 'null'];

    private function __construct()
    {
    }

    /**
     * Throws when the schema uses a keyword outside the subset (or a malformed one).
     *
     * @param array<string, mixed> $schema
     */
    public static function supported(array $schema, string $where = '$'): void
    {
        if (($bad = array_diff(array_keys($schema), self::KEYWORDS)) !== []) {
            throw new \InvalidArgumentException("{$where}: silokit/mcp checks only " . implode(', ', self::KEYWORDS) . '; not ' . implode(', ', $bad) . '.');
        }
        $types = (array) ($schema['type'] ?? []);
        if (array_diff($types, self::TYPES) !== []) {
            throw new \InvalidArgumentException("{$where}: unknown type.");
        }
        if (isset($schema['pattern']) && @preg_match('/' . str_replace('/', '\/', (string) $schema['pattern']) . '/u', '') === false) {
            throw new \InvalidArgumentException("{$where}: pattern is not a valid regular expression.");
        }
        foreach ((array) ($schema['properties'] ?? []) as $name => $sub) {
            \is_array($sub) ? self::supported($sub, "{$where}.{$name}") : throw new \InvalidArgumentException("{$where}.{$name}: a property is a schema.");
        }
        foreach (['items', 'additionalProperties'] as $k) {
            if (\is_array($schema[$k] ?? null)) {
                self::supported($schema[$k], "{$where}.{$k}");
            }
        }
    }

    /**
     * The first reason $value does not match, or null when it does.
     *
     * @param array<string, mixed> $schema
     */
    public static function check(array $schema, mixed $value, string $where = 'arguments'): ?string
    {
        $type = self::typeOf($value);
        if ($value === [] && (\in_array('object', (array) ($schema['type'] ?? []), true) || isset($schema['properties']))) {
            $type = 'object'; // {} decodes to [] in PHP
        }
        if (isset($schema['type']) && !\in_array($type, self::accepting((array) $schema['type']), true)) {
            return "{$where} is " . implode(' or ', (array) $schema['type']) . '.';
        }
        if (\array_key_exists('const', $schema) && $value !== $schema['const']) {
            return "{$where} is " . json_encode($schema['const']) . '.';
        }
        if (isset($schema['enum']) && !\in_array($value, $schema['enum'], true)) {
            return "{$where} is one of " . json_encode($schema['enum']) . '.';
        }
        if (\is_string($value)) {
            $len = mb_strlen($value);
            if ((isset($schema['minLength']) && $len < $schema['minLength']) || (isset($schema['maxLength']) && $len > $schema['maxLength'])) {
                return "{$where} has " . ($schema['minLength'] ?? 0) . ' to ' . ($schema['maxLength'] ?? '∞') . ' characters.';
            }
            if (isset($schema['pattern']) && preg_match('/' . str_replace('/', '\/', (string) $schema['pattern']) . '/u', $value) !== 1) {
                return "{$where} does not match its pattern.";
            }
        }
        if ((\is_int($value) || \is_float($value)) && ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum']))) {
            return "{$where} is from " . ($schema['minimum'] ?? '-∞') . ' to ' . ($schema['maximum'] ?? '∞') . '.';
        }
        if ($type === 'array') {
            if ((isset($schema['minItems']) && \count($value) < $schema['minItems']) || (isset($schema['maxItems']) && \count($value) > $schema['maxItems'])) {
                return "{$where} has " . ($schema['minItems'] ?? 0) . ' to ' . ($schema['maxItems'] ?? '∞') . ' items.';
            }
            foreach (\is_array($schema['items'] ?? null) ? $value : [] as $i => $item) {
                if (($why = self::check($schema['items'], $item, "{$where}[{$i}]")) !== null) {
                    return $why;
                }
            }
        }
        if ($type === 'object') {
            foreach ((array) ($schema['required'] ?? []) as $name) {
                if (!\array_key_exists($name, $value)) {
                    return "{$where}.{$name} is required.";
                }
            }
            $properties = (array) ($schema['properties'] ?? []);
            foreach ($value as $name => $item) {
                $sub = $properties[$name] ?? ($schema['additionalProperties'] ?? true);
                if ($sub === false) {
                    return "{$where}.{$name} is not an argument here.";
                }
                if (\is_array($sub) && ($why = self::check($sub, $item, "{$where}.{$name}")) !== null) {
                    return $why;
                }
            }
        }

        return null;
    }

    /** @param list<string> $types @return list<string> */
    private static function accepting(array $types): array
    {
        return \in_array('number', $types, true) ? [...$types, 'integer'] : $types;
    }

    private static function typeOf(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            \is_bool($value) => 'boolean',
            \is_int($value) => 'integer',
            \is_float($value) => 'number',
            \is_string($value) => 'string',
            $value instanceof \stdClass => 'object',
            \is_array($value) => $value === [] || array_is_list($value) ? 'array' : 'object',
            default => 'unknown',
        };
    }
}

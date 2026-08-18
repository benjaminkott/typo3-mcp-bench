<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

use TYPO3\McpBench\Support\BenchException;

/**
 * Typed, validating access to one node of the parsed YAML.
 *
 * Configuration mistakes are the most common way a benchmark produces a
 * confident wrong number, so every reader here is strict: wrong type is an
 * error, and {@see rejectUnknownKeys()} makes a typo in a key name fail loudly
 * instead of being silently ignored.
 *
 * @internal
 */
final readonly class Definition
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public string $path,
        public array $data,
    ) {}

    /** @param array<string, mixed>|mixed $value */
    public static function of(string $path, mixed $value): self
    {
        if (!\is_array($value)) {
            throw new BenchException(sprintf('%s must be a mapping, %s given', $path, get_debug_type($value)));
        }

        /** @var array<string, mixed> $value */
        return new self($path, $value);
    }

    public function has(string $key): bool
    {
        return \array_key_exists($key, $this->data);
    }

    public function string(string $key, ?string $default = null): string
    {
        $value = $this->data[$key] ?? $default;
        if ($value === null) {
            throw new BenchException(sprintf('%s.%s is required', $this->path, $key));
        }
        if (!\is_string($value)) {
            throw new BenchException(sprintf('%s.%s must be a string, %s given', $this->path, $key, get_debug_type($value)));
        }

        return $value;
    }

    public function stringOrNull(string $key): ?string
    {
        return $this->has($key) && $this->data[$key] !== null ? $this->string($key) : null;
    }

    public function int(string $key, ?int $default = null): int
    {
        $value = $this->data[$key] ?? $default;
        if ($value === null) {
            throw new BenchException(sprintf('%s.%s is required', $this->path, $key));
        }
        if (!\is_int($value)) {
            throw new BenchException(sprintf('%s.%s must be an integer, %s given', $this->path, $key, get_debug_type($value)));
        }

        return $value;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->data[$key] ?? $default;
        if (!\is_bool($value)) {
            throw new BenchException(sprintf('%s.%s must be a boolean, %s given', $this->path, $key, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * A list of strings, accepting a bare string as a one-element list —
     * `harness: opencode` and `harness: [opencode, claude]` both read naturally.
     *
     * @param list<string> $default
     *
     * @return list<string>
     */
    public function stringList(string $key, array $default = []): array
    {
        $value = $this->data[$key] ?? $default;
        if (\is_string($value)) {
            return [$value];
        }
        if (!\is_array($value)) {
            throw new BenchException(sprintf('%s.%s must be a string or a list of strings', $this->path, $key));
        }
        $out = [];
        foreach ($value as $item) {
            if (!\is_string($item)) {
                throw new BenchException(sprintf('%s.%s must contain only strings', $this->path, $key));
            }
            $out[] = $item;
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function map(string $key): array
    {
        $value = $this->data[$key] ?? [];
        if (!\is_array($value)) {
            throw new BenchException(sprintf('%s.%s must be a mapping', $this->path, $key));
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /** @return array<string, string> */
    public function stringMap(string $key): array
    {
        $out = [];
        foreach ($this->map($key) as $k => $v) {
            if (!\is_string($v)) {
                throw new BenchException(sprintf('%s.%s.%s must be a string', $this->path, $key, (string)$k));
            }
            $out[(string)$k] = $v;
        }

        return $out;
    }

    public function child(string $key): self
    {
        return self::of($this->path . '.' . $key, $this->data[$key] ?? []);
    }

    /** @return array<string, self> */
    public function children(string $key): array
    {
        $out = [];
        foreach ($this->map($key) as $name => $value) {
            $out[(string)$name] = self::of(sprintf('%s.%s.%s', $this->path, $key, (string)$name), $value);
        }

        return $out;
    }

    /** @param list<string> $allowed */
    public function rejectUnknownKeys(array $allowed): void
    {
        $unknown = array_diff(array_keys($this->data), $allowed);
        if ($unknown !== []) {
            throw new BenchException(sprintf(
                'unknown key(s) in %s: %s (known: %s)',
                $this->path,
                implode(', ', $unknown),
                implode(', ', $allowed),
            ));
        }
    }
}

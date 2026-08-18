<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Cases;

/**
 * A shell snippet a case carries: oracle, setup or check.
 *
 * Always executed with the target workspace as the working directory, so a case
 * reads the same whether the target is a DDEV project or a plain directory.
 */
final readonly class Script
{
    public function __construct(
        public string $shell,
        public int $timeoutSeconds = 120,
    ) {}

    public static function fromValue(mixed $value, int $defaultTimeout = 120): ?self
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (\is_string($value)) {
            return new self($value, $defaultTimeout);
        }
        if (\is_array($value) && isset($value['shell']) && \is_string($value['shell'])) {
            $timeout = $value['timeout'] ?? $defaultTimeout;

            return new self($value['shell'], \is_int($timeout) ? $timeout : $defaultTimeout);
        }

        return null;
    }
}

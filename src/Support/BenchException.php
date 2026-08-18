<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Support;

/**
 * Every failure the benchmark raises on purpose. Console commands render these
 * as a message; anything else escaping is a bug and keeps its stack trace.
 */
class BenchException extends \RuntimeException {}

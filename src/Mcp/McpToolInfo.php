<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Mcp;

/** One registered tool and the context it occupies. */
final readonly class McpToolInfo
{
    public function __construct(
        public string $name,
        public string $description,
        public int $schemaBytes,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'description' => mb_substr($this->description, 0, 200),
            'schema_bytes' => $this->schemaBytes,
            'estimated_tokens' => (int)ceil($this->schemaBytes / 4),
        ];
    }
}

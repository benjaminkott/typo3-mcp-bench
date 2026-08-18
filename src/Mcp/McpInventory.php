<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Mcp;

/**
 * What a server registers, and what that costs before anyone uses it.
 *
 * Schema bytes are measured on the wire format the server actually sends, not
 * on a re-encoded copy, so the number is comparable between servers regardless
 * of how verbose their descriptions are.
 */
final readonly class McpInventory
{
    /** @param list<McpToolInfo> $tools */
    public function __construct(
        public string $server,
        public array $tools,
    ) {}

    /** @param list<array<string, mixed>> $rawTools */
    public static function fromToolList(string $server, array $rawTools): self
    {
        $tools = [];
        foreach ($rawTools as $tool) {
            $name = (string)($tool['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $tools[] = new McpToolInfo(
                name: $name,
                description: (string)($tool['description'] ?? ''),
                schemaBytes: \strlen(json_encode($tool) ?: ''),
            );
        }
        usort($tools, static fn (McpToolInfo $a, McpToolInfo $b): int => $a->name <=> $b->name);

        return new self($server, $tools);
    }

    public function toolCount(): int
    {
        return \count($this->tools);
    }

    public function totalSchemaBytes(): int
    {
        return array_sum(array_map(static fn (McpToolInfo $t): int => $t->schemaBytes, $this->tools));
    }

    /**
     * A crude upper bound on the context cost of the tool definitions.
     *
     * Bytes are what this class can know; tokens are what a request is billed
     * in, and the ratio depends on the tokeniser and on how much of a schema the
     * client actually forwards — measured, those disagree by a factor of three
     * for this server. Treat this as an order of magnitude and take the real
     * number from `bench tax`, which measures what a request actually carries.
     */
    public function estimatedSchemaTokens(): int
    {
        return (int)ceil($this->totalSchemaBytes() / 4);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'server' => $this->server,
            'tool_count' => $this->toolCount(),
            'schema_bytes' => $this->totalSchemaBytes(),
            'estimated_schema_tokens' => $this->estimatedSchemaTokens(),
            'tools' => array_map(static fn (McpToolInfo $t): array => $t->toArray(), $this->tools),
        ];
    }
}

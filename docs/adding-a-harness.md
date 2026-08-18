# Adding a harness

A harness is an agent CLI the benchmark can drive. Supporting a new one is one
class and one line; nothing else in the benchmark learns that it exists.

## The contract

`TYPO3\McpBench\Harness\HarnessAdapter`, four methods:

```php
public function name(): string;
public function unavailableReason(HarnessConfig $harness): ?string;
public function artefactPaths(): array;
public function provision(ProvisionPlan $plan, HarnessConfig $harness, string $workspace): array;
public function invoke(AgentRequest $request, HarnessConfig $harness): AgentResult;
public function attachedMcpServers(string $workspace, Sandbox $sandbox, HarnessConfig $harness): array;
```

`provision()` translates the neutral plan — MCP servers, skill sets, instruction
files — into that CLI's native configuration. `invoke()` runs one prompt and
normalises whatever the CLI emits into `AgentResult`. `attachedMcpServers()`
reads the configuration back so provisioning can be verified rather than assumed.

Then add it to `AdapterRegistry::defaults()` and declare it in `bench.yaml`:

```yaml
harnesses:
  codex:
    adapter: codex
    bin: codex
    sandbox:
      inherit_env: [OPENAI_API_KEY]
      link:
        .codex/auth.json: ~/.codex/auth.json
```

## Four things to get right

**Isolation.** Use every flag the CLI has for it. Claude has the strongest set —
`--mcp-config` with `--strict-mcp-config`, `--setting-sources project`,
`--no-session-persistence` — and the adapter uses all of them. Where a CLI has
none, the sandboxed `HOME` is the only defence, which makes it more important,
not less. Write down in the adapter's docblock which one applies.

**An explicitly empty configuration for the control arm.** Write
`{"mcpServers": {}}`, not nothing at all: "zero servers, asserted" rather than
"zero servers, hopefully". Watch the encoding — an empty PHP array serialises as
`[]`, and at least one CLI rejects that against its schema and refuses to start,
which reads as a model failure.

**Never throw for an unsuccessful run.** A timeout or a non-zero exit is a
measurement to record and move on from, not an exception that takes the sweep
with it. `AgentResult::failure()` exists for exactly this.

**Normalise usage honestly.** Report cache reads and writes separately but always
alongside plain input tokens: a harness with a warm cache reports near-zero
`input` and would otherwise look dramatically cheaper in context terms than the
identical request on a cold one.

## Reading the event stream

The two supported harnesses are structural opposites, and the parsers document
why:

| | opencode | claude |
|---|---|---|
| Totals | summed from `step_finish` events | one authoritative `result` event |
| The answer | text parts of the last assistant message, joined by `messageID` | `result.result` |
| Tool calls | call and result share one `tool_use` event | `tool_use` and `tool_result` in different messages, paired by id |
| MCP naming | server name as a prefix, separator not contractual | `mcp__<server>__<tool>`, exact |

Put the parser in its own class and test it against captured fixtures. Both
existing parsers have tests covering a truncated stream, a multi-part answer and
a tool call with no result — the three cases a real sweep produces and a happy
path never does.

## Before trusting it

```bash
bench doctor                                            # is the binary found
bench run --target smoke --case smoke --reps 1 --harness <name>
bench tax --provision mcp-only                          # did the server attach
```

The tax measurement is the real test. A provision whose tax comes out near zero
did not attach, however green everything else looks — the tools would be
configured, verified, and silently absent from every request.

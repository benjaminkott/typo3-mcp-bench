<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Cases;

use TYPO3\McpBench\Target\Target;

/**
 * Facts about the target a case is allowed to refer to.
 *
 * A case that hard-codes a hostname stops being true the moment a second target
 * exists, and the failure is silent: the agent politely reports that the URL is
 * unreachable and the run is graded as a wrong answer. So a prompt writes
 * `${site_url}` and the runner binds it to whatever the target actually is.
 *
 * Substitution covers the prompt, the oracle, the setup and the script check, so
 * a case reads the same on every target it applies to. An unknown placeholder is
 * left untouched rather than blanked — `${GLOBALS}` in a TYPO3 prompt is text,
 * not a mistake.
 */
final readonly class CaseContext
{
    /** @param array<string, string> $values */
    private function __construct(
        public array $values,
    ) {}

    public static function fromTarget(Target $target): self
    {
        $values = [
            'target' => $target->name(),
            'workspace' => $target->workspace(),
        ];

        foreach ($target->describe() as $key => $value) {
            if (\is_scalar($value)) {
                $values[(string)$key] = (string)$value;
            }
        }

        return new self($values);
    }

    public function apply(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        return preg_replace_callback(
            '/\$\{([a-z_][a-z0-9_]*)\}/',
            fn (array $m): string => $this->values[$m[1]] ?? $m[0],
            $text,
        ) ?? $text;
    }

    /** A case with every placeholder bound to this target. */
    public function bind(BenchCase $case): BenchCase
    {
        return new BenchCase(
            id: $case->id,
            file: $case->file,
            family: $case->family,
            prompt: (string)$this->apply($case->prompt),
            expect: new Expectation(
                contains: array_map(fn (string $v): string => (string)$this->apply($v), $case->expect->contains),
                matches: $case->expect->matches,
                notContains: array_map(fn (string $v): string => (string)$this->apply($v), $case->expect->notContains),
                anyOf: $case->expect->anyOf,
                script: $case->expect->script !== null
                    ? new Script((string)$this->apply($case->expect->script->shell), $case->expect->script->timeoutSeconds)
                    : null,
                judgeRubric: $this->apply($case->expect->judgeRubric),
            ),
            title: $case->title,
            tags: $case->tags,
            targets: $case->targets,
            mutates: $case->mutates,
            timeoutSeconds: $case->timeoutSeconds,
            oracle: $case->oracle !== null
                ? new Script((string)$this->apply($case->oracle->shell), $case->oracle->timeoutSeconds)
                : null,
            precondition: $case->precondition !== null
                ? new Script((string)$this->apply($case->precondition->shell), $case->precondition->timeoutSeconds)
                : null,
            trap: $case->trap,
            notes: $case->notes,
        );
    }
}

<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

/**
 * One fully resolved measurement variant: this harness, this model, equipped
 * this way, against this target.
 *
 * The id is deterministic and stable across runs — it is the join key that lets
 * a run from today be compared against the pinned baseline from three weeks
 * ago, so it is built from names rather than positions and never shortened.
 */
final readonly class Arm
{
    public function __construct(
        public HarnessConfig $harness,
        public ModelConfig $model,
        public ProvisionConfig $provision,
        public TargetConfig $target,
    ) {}

    public function id(): string
    {
        return implode('.', [$this->harness->name, $this->model->name, $this->provision->name, $this->target->name]);
    }

    /** Short label for tables; the id remains the identity. */
    public function label(): string
    {
        return sprintf('%s/%s', $this->provision->name, $this->model->name);
    }

    public function isControl(): bool
    {
        return $this->provision->isControl();
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'id' => $this->id(),
            'label' => $this->label(),
            'harness' => $this->harness->name,
            'adapter' => $this->harness->adapter,
            'model' => $this->model->name,
            'model_id' => $this->model->id,
            'provision' => $this->provision->name,
            'target' => $this->target->name,
        ];
    }
}

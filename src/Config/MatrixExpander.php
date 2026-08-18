<?php

declare(strict_types=1);

namespace TYPO3\McpBench\Config;

use TYPO3\McpBench\Support\BenchException;

/**
 * Turns the matrix axes into the concrete list of arms a sweep will measure.
 *
 * Two rules keep the cross product honest. A model that declares it runs only
 * under certain harnesses silently drops the invalid pairs, so widening the
 * harness axis never produces arms that cannot start. And `exclude` removes
 * named combinations after expansion, which is how you keep a matrix readable
 * when one provision happens not to apply to one harness.
 */
final readonly class MatrixExpander
{
    /**
     * @param list<string>     $onlyArms restrict to these arm ids
     * @param MatrixConfig|null $override axes replaced from the command line;
     *                                    an axis given here wins over the file,
     *                                    so `--target smoke` can reach a target
     *                                    the committed matrix does not include
     *
     * @return list<Arm>
     */
    public function expand(BenchConfig $config, array $onlyArms = [], ?MatrixConfig $override = null): array
    {
        $matrix = $config->matrix;
        $harnesses = $override?->harnesses ?: ($matrix->harnesses ?: array_keys($config->harnesses));
        $models = $override?->models ?: ($matrix->models ?: array_keys($config->models));
        $provisions = $override?->provisions ?: ($matrix->provisions ?: array_keys($config->provisions));
        $targets = $override?->targets ?: ($matrix->targets ?: array_keys($config->targets));

        if ($harnesses === [] || $models === [] || $provisions === [] || $targets === []) {
            throw new BenchException(
                'the matrix is empty — harness, model, provision and target each need at least one entry',
            );
        }

        $arms = [];
        foreach ($harnesses as $harnessName) {
            $harness = $config->harness($harnessName);
            foreach ($models as $modelName) {
                $model = $config->model($modelName);
                if (!$model->runsOn($harnessName)) {
                    continue;
                }
                foreach ($provisions as $provisionName) {
                    foreach ($targets as $targetName) {
                        $arm = new Arm(
                            harness: $harness,
                            model: $model,
                            provision: $config->provision($provisionName),
                            target: $config->target($targetName),
                        );
                        if ($this->isExcluded($matrix, $arm)) {
                            continue;
                        }
                        if ($onlyArms !== [] && !\in_array($arm->id(), $onlyArms, true)) {
                            continue;
                        }
                        $arms[$arm->id()] = $arm;
                    }
                }
            }
        }

        if ($arms === []) {
            throw new BenchException(
                'the matrix expanded to zero arms — check model/harness constraints, `exclude:` and any --arm filter',
            );
        }

        return array_values($arms);
    }

    /**
     * An exclude entry matches when every key it names matches; keys it omits
     * are wildcards.
     */
    private function isExcluded(MatrixConfig $matrix, Arm $arm): bool
    {
        $values = [
            'harness' => $arm->harness->name,
            'model' => $arm->model->name,
            'provision' => $arm->provision->name,
            'target' => $arm->target->name,
        ];

        foreach ($matrix->exclude as $rule) {
            $matches = true;
            foreach ($rule as $key => $expected) {
                if (($values[$key] ?? null) !== $expected) {
                    $matches = false;
                    break;
                }
            }
            if ($matches && $rule !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The arm every other arm is measured against inside a run. Prefers a
     * control arm on the same harness/model/target, so the comparison isolates
     * the provision rather than mixing in a model change.
     *
     * @param list<Arm> $arms
     */
    public function controlFor(Arm $arm, array $arms): ?Arm
    {
        foreach ($arms as $candidate) {
            if (!$candidate->isControl()) {
                continue;
            }
            if ($candidate->harness->name === $arm->harness->name
                && $candidate->model->name === $arm->model->name
                && $candidate->target->name === $arm->target->name
            ) {
                return $candidate;
            }
        }

        return null;
    }
}

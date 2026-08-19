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
    public function expand(BenchConfig $config, array $onlyArms = [], ?MatrixConfig $override = null, bool $pairWithControl = true): array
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

        return array_values($pairWithControl ? $this->withControls($config, $arms, $onlyArms) : $arms);
    }

    /**
     * A measured arm always gets the control it is measured against.
     *
     * `bench run -p dev-companion` is the natural way to ask "how does this tool
     * do", and on its own it produces eighty-five runs that compare against
     * nothing. The result looks complete — rows, pass rates, token counts — and
     * carries no delta, which is the whole claim.
     *
     * Borrowing someone else's control is not the fix either: a control from
     * another run is a different machine, a different day and possibly a
     * different target build, and the difference between the two arms would then
     * include all of that. So the pair is the unit of measurement, and the
     * runner completes it rather than letting a sweep spend an hour producing
     * half of one.
     *
     * Two ways out. `--arm` names exact arm ids, which is how a single failed
     * row gets re-run. And `--no-control` is for the case a shared baseline
     * already exists: suite reporting merges control rows from every submission that
     * shares the fingerprint, so a contributor adding a second tool does not
     * have to produce eighty-five control runs that already exist. What they
     * give up is that their delta is then measured against another machine on
     * another day, which the report says out loud.
     *
     * @param array<string, Arm> $arms
     * @param list<string>       $onlyArms
     *
     * @return array<string, Arm>
     */
    private function withControls(BenchConfig $config, array $arms, array $onlyArms): array
    {
        if ($onlyArms !== []) {
            return $arms;
        }

        $control = null;
        foreach ($config->provisions as $provision) {
            if ($provision->isControl()) {
                $control = $provision;
                break;
            }
        }
        if ($control === null) {
            return $arms;
        }

        foreach ($arms as $arm) {
            if ($arm->isControl()) {
                continue;
            }
            $paired = new Arm(
                harness: $arm->harness,
                model: $arm->model,
                provision: $control,
                target: $arm->target,
            );
            if (!isset($arms[$paired->id()]) && !$this->isExcluded($config->matrix, $paired)) {
                $arms[$paired->id()] = $paired;
            }
        }

        return $arms;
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

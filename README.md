# typo3-mcp-bench

A benchmark for MCP servers, skills and agent harnesses in the TYPO3 context.

It answers four questions with numbers instead of anecdote:

1. **Does installing this help?** — success rate against a control arm that has
   the same model and the same file access, but no server and no skills.
2. **Which half helps?** — tools or prompt engineering, separated by running
   skills without the MCP server and the server without the skills.
3. **What does it cost?** — per task, and as a fixed context tax paid on every
   request whether anything uses it or not.
4. **Which tools earn their place?** — calls, bytes returned, success rate of the
   runs that used them, and the list of tools that never fired at all.

Everything it writes stays inside this repository, and every agent process runs
with its own `HOME` so the machine's own configuration can neither influence a
measurement nor be changed by one.

---

## Quick start

```bash
composer install
cd web && npm install && npm run build && cd ..

# Point the MCP checkout at wherever yours lives (defaults to a sibling
# directory). bench.local.yaml is deep-merged over bench.yaml, never committed.
printf 'vars:\n  DEV_COMPANION_REPO: /path/to/dev-companion\n' > bench.local.yaml

./bin/bench doctor                     # what is configured, and what is missing
./bin/bench run --target smoke --case smoke --reps 1   # prove the pipeline, ~5s

./bin/bench target:setup typo3-13      # build the TYPO3 target (~5 min, once)
./bin/bench run --label pilot          # the sweep
./bin/bench judge                      # grade what checkers cannot
./bin/bench tax                        # what the provisions cost per request
./bin/bench report                     # claim table, per-case, tool ledger
./bin/bench serve                      # the results, in a browser
```

Host requirements: PHP 8.3, Composer, git. `ddev` for TYPO3 targets, Node for the
web app, and at least one agent CLI — `opencode` and `claude` are supported out
of the box.

## The idea

A measurement variant — an **arm** — is four things:

```
harness  ×  model  ×  provision  ×  target
opencode    deepseek   mcp-only     typo3-13
```

A **provision** is what the arm is equipped with: MCP servers, skill sets,
instruction files, or the package's real install command. A provision with all
of those empty is the **control arm**, which is why nothing in the runner needs a
special case for it — and why "MCP only", "skills only" and "both" are ordinary
arms rather than a separate mode.

`bench.yaml` declares what can be run; its `matrix:` section decides what does.
The cross product is expanded into arms, and a model that declares it only runs
under certain harnesses silently drops the impossible combinations.

## Why it is built this way

**The control arm is not blindfolded.** It is a normal agent session with read,
grep and shell access in a real TYPO3 project. It can grep `Configuration/TCA/`,
run `vendor/bin/typo3`, and read `settings.php` and `additional.php`. A control
that cannot do those things measures "tools versus nothing" and proves nothing.

**The target is host-mounted.** Agent CLIs run on the host, so a container-only
project would leave the control arm reaching files through `ddev exec cat` —
crippling the control and inflating everything else.

**The tools under test are never the oracle.** Ground truth comes from
`vendor/bin/typo3`, direct SQL and reading config files. The judge model runs
from an empty workspace with no provision at all.

**A mis-provisioned arm is refused, not measured.** Provisioning reads back which
MCP servers the harness configuration actually names, and a control arm with a
server attached — or an arm whose install silently failed — voids rather than
producing a null result that looks like a finding.

**One run per arm is noise.** Five repetitions by default, reported as medians:
agent runs have a long right tail, and one runaway run would otherwise swallow
the signal.

**The target is built once and copied per run.** A master is recorded before any
arm touches it; every run starts as an exact copy of it, database included. Git
tracks 43 of the target's 16,000 files, so a git-based reset would have left
`vendor/`, `var/` and the database exactly as the last agent left them.

**The agent cannot tell it is being measured.** The project it is dropped into is
an ordinary customer site called Riverside — package name, namespace, table
prefix, backend labels, page titles, extension icon, DDEV project and first git
commit all agree on that story. No `BENCH_*` variable reaches an agent process
and `$HOME` no longer ends in the arm's name, which had been telling the agent
not just that it was in an experiment but which side of it. An agent that
recognises a benchmark hedges and double-checks, and stops predicting the user
it stands in for.

**What a tool provides is measured, not declared.** A subject in `bench.yaml`
says only where its code comes from and which command switches it on. Every run
starts as an exact copy of a master, so what the install command wrote is simply
the difference afterwards, recorded per run. An earlier version listed each
package's servers and skills by hand; that list was already out of date, and it
had stopped describing the package and started describing the transcription.

**Every tool gets its own master.** The target is built once, then each subject
is installed into its own copy. A run restores the master for its arm — so the
control arm starts from a workspace where the package was never present, rather
than one where it sits in `composer.json` switched off. It also means a second
tool can be added without rebuilding anything the first one depends on.

**Cheap and wrong is not a win.** Every claim table carries cost-per-success next
to success, and the context tax next to the benefit.

## Layout

| | |
|---|---|
| `bench.yaml` | the experiment: harnesses, models, subjects, provisions, targets, matrix |
| `bench.local.yaml` | machine-specific overrides, deep-merged, never committed |
| `cases/<family>/<id>.yaml` | one question per file: prompt, ground truth, grading rule |
| `fixtures/<name>/` | `package/` (the TYPO3 extension), `seeder/` (build-time only) and `seed.sh` |
| `targets/` | built systems under test — rebuilt, never committed |
| `runs/<timestamp>--<label>/` | manifest, ledger, answers, summary — committed |
| `var/` | sandbox homes, raw event streams, scratch — never committed |
| `web/` | the results explorer; static files over the JSON in `runs/` |
| `src/` | the runner |

## Commands

| | |
|---|---|
| `bench doctor` | configuration, harnesses, targets, containment |
| `bench cases:list` / `cases:validate` / `cases:import` | curate the questions |
| `bench subject:list` / `subject:build` / `subject:inspect` | the tools under test: what is defined, install one into the target, report what it produced |
| `bench target:setup` / `target:status` / `target:reset` | the system under test |
| `bench run` | a sweep; `--case`, `--provision`, `--model`, `--target`, `--reps`, `--dry-run` |
| `bench judge` | grade the rows a checker could not decide |
| `bench report` | claim table, per-case deltas, tool ledger; `--json` for the raw summary |
| `bench runs:list` | the measurement history |
| `bench baseline:pin` / `baseline:show` | the reference every later run is read against |
| `bench mcp:inspect` | what a server registers, and what its schemas cost — no model involved |
| `bench tax` | the fixed context cost each provision adds |
| `bench web:export` / `bench serve` | publish and browse the results |

Options on `bench run` **replace** matrix axes rather than filtering the result,
so a one-off question can reach a target or provision the committed matrix leaves
out without editing it.

## Documentation

- [docs/architecture.md](docs/architecture.md) — how the pieces fit, and which
  invariants the design exists to protect
- [docs/case-format.md](docs/case-format.md) — writing a case
- [docs/adding-a-harness.md](docs/adding-a-harness.md) — supporting another agent CLI

## Predecessor

This replaces the single-purpose `dev-companion-benchmark`, which measured one
MCP server on one harness with two hard-coded arms, in bash. Its 17 tasks import
with `bench cases:import` and are the starting case set here. Its own numbers do
not carry over — that sweep never finished, and its report says so.

# Architecture

The runner is PHP; the results explorer is a static web app. They meet at one
place only: the JSON the runner writes into `runs/`. Nothing else is shared, and
there is no service between them.

```
bench.yaml ──▶ Config ──▶ MatrixExpander ──▶ list<Arm>
                                                │
                cases/*.yaml ──▶ CaseLoader ────┤
                                                ▼
                                            SweepPlan
                                                │
   ┌────────────────────────────────────────────┴───────────────┐
   │  for each (arm × case × rep), serial within a target:       │
   │                                                             │
   │   Target::reset()          pristine state                   │
   │   Provisioner::apply()     write the arm's configuration    │
   │        └─ verify           refuse a mis-provisioned arm     │
   │   case setup               seed the fault, if any           │
   │   oracle                   ground truth, from the target    │
   │   HarnessAdapter::invoke() run the agent in a sandbox       │
   │   Grader                   assertions + script check        │
   │   RunStore::append()       one JSONL row                    │
   └─────────────────────────────────────────────────────────────┘
                                                │
                     JudgeRunner ───────────────┤   (a second pass)
                                                ▼
                    Aggregator ──▶ summary.json ──▶ WebExporter ──▶ index.json
                                                                        │
                                                             web/ (static SPA)
```

## The layers

| Namespace | Responsibility |
|---|---|
| `Config` | bench.yaml → typed objects; matrix expansion into arms |
| `Cases` | the questions: prompt, oracle, expectation, trap |
| `Target` | the system under test: build, reset, execute |
| `Provision` | put a workspace into the state one arm describes, and verify it |
| `Harness` | drive an agent CLI and normalise whatever it emits |
| `Sandbox` | a private HOME per process, and a timeout around it |
| `Grading` | deterministic checks, then a judge for what they cannot reach |
| `Runner` | the plan, and the order the steps happen in |
| `Storage` | the run directory: manifest, ledger, answers, baseline |
| `Report` | aggregation into the three tables, and the web index |
| `Mcp` | talk to a server directly, with no model in the loop |
| `Console` | the CLI |

Wiring lives in `src/Bench.php`. A benchmark this size does not need a DI
container, but it does need the graph written down once instead of reassembled
in every command.

## The invariants

Everything below is a rule the design exists to protect. Each one, if broken,
produces a plausible number rather than an obvious failure — which is the only
kind of bug that really matters here.

### An arm is what its name says

Provisioning does not trust that writing a config file worked. It reads back
which MCP servers the harness configuration actually names and compares them to
the plan. A control arm with a server attached, or an installer arm whose install
failed, is refused before a single model call is spent.

The same rule at runtime: a control arm that *called* an MCP tool voids the run
rather than contributing to an average.

### Every run starts from a copy of the master

The target is built once. At the end of `target:setup` — and before any arm has
touched it — a master copy is recorded. `Target::reset()` then makes the
workspace identical to that master, so the previous arm's configuration is gone
before the next one is written, and no adapter has to guess what to strip.
`artefactPaths()` exists only as a fallback for targets that cannot reset.

Replacing rather than repairing is the point. `git reset` restores tracked files
and `git clean` removes untracked ones, which between them leave everything git
was told to ignore: `vendor/`, `var/`, the database, a `composer.json` an agent
edited. Git tracks 43 of this target's 16,000 files. Those other 15,957 are
exactly where a capable agent gets to, and nothing would have reported the
difference.

rsync gives the guarantee of a copy at the cost of the difference — about a
third of a second when the last run changed little. A code-change case that adds
a TCA field and a database column has to leave no trace, or the second
repetition is answering a different question than the first.

The order matters as much as the mechanism. A master recorded after an arm has
been provisioned carries that arm's configuration into every later run,
including the control arm — which would then hold the very server it exists to
be measured without.

The database travels with the workspace, because it is a file: `sqlite` is the
default for exactly this reason. A `mysql` target keeps a DDEV snapshot and
restores that as well, which is slower and is the reason it is not the default.

### The host cannot influence a measurement, and cannot be changed by one

Every agent process gets `HOME`, `XDG_CONFIG_HOME`, `XDG_DATA_HOME`,
`XDG_CACHE_HOME`, `XDG_STATE_HOME` and `TMPDIR` inside `var/sandbox/<run>/<arm>/`.
The environment is built from nothing rather than filtered from the parent: only
`PATH` and a few locale variables carry over by default, plus whatever a harness
explicitly declares in `sandbox.inherit_env` and `sandbox.link`.

`PWD` is set explicitly to the working directory. `proc_open`'s `cwd` changes the
working directory but leaves `PWD` pointing at the parent's, and a tool that
locates its project config from `PWD` then reads the wrong directory entirely —
which shows up as an MCP server that was configured, verified, and silently never
loaded. That failure mode cost a full debugging cycle to find; the explicit
assignment is the fix, and `bench tax` is how you would notice it again.

### The agent reaches only what the benchmark says it reaches

Agent CLIs ship with web search and fetch tools. Left on, they wreck a
knowledge-MCP benchmark three ways at once: the control arm gains a knowledge
source that is not under test, a correct answer from the equipped arm can no
longer be attributed to its tools, and no result reproduces, because the web
changes between runs.

A validation sweep caught all three happening — the control arm answering a
changelog question by searching the web, the equipped arm doing the same on a
system-extension question. Both are disabled in `bench.yaml`, for every arm
equally, and the harness's whole tool policy is recorded in the run manifest:
what the agent could reach is part of what a number means.

They are *disabled* rather than *denied*, so their schemas leave the context too
and the context-tax comparison measures only what is under test.

### The tools under test are never the oracle

Ground truth for a case is produced by the target — `vendor/bin/typo3`, SQL,
reading a config file — and cached per case per sweep, since reset makes it
identical across repetitions.

The judge runs from an empty workspace with an explicitly empty provision, and a
judge verdict can only ever *fail* a run that already passed its deterministic
checks. A lenient judge model can soften a ranking; it cannot invent a success.

### Void is not failure

A run that could not be measured — provisioning invalid, control arm reached an
MCP server — is recorded with its reason and excluded from every rate. Folding it
in would quietly move the number it was supposed to establish. The report shows
void runs in their own section so they are visible rather than merely absent.

### Medians, not means

Agent runs have a long right tail. One run that loops for five minutes before
answering is normal; a mean lets it swallow the signal from the other nine.

## Adding things

**A harness**: implement `HarnessAdapter` (four methods), add a line to
`AdapterRegistry`. The adapter owns the translation from the neutral
`ProvisionPlan` into that CLI's native config, and from its event stream into
`AgentResult`. Nothing else in the benchmark learns that a new CLI exists. See
[adding-a-harness.md](adding-a-harness.md).

**A target driver**: implement `Target`, add a branch to `TargetFactory`.

**An MCP server, a skill set, a provision, a model**: a block in `bench.yaml`.
No code.

**A case**: one YAML file. See [case-format.md](case-format.md).

## Concurrency

Serial within a target — reset restores shared state, so two runs against one
target would corrupt each other. Parallel across targets, via `pcntl_fork`, when
`run.target_concurrency` is raised and the matrix actually spans more than one.
Ledger appends are `O_APPEND` with an exclusive lock, so rows never interleave.

## What is not here yet

- **Codex.** The adapter is a straightforward third implementation of
  `HarnessAdapter`; it is absent because the CLI is not installed on the machine
  this was built on, and an untested adapter is worse than an absent one.
- **A preflight that asks the model what it can see.** `bench tax` measures it as
  a side effect — a provision whose tax is near zero did not attach — and warns.
  A dedicated check would be cheaper and should exist.
- **Per-run USD caps on opencode.** Claude enforces `--max-budget-usd`; opencode
  has no equivalent, so `run.max_usd_per_run` reaches one harness and not the
  other. It is passed where it works and ignored where it does not.

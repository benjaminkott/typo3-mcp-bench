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

### What a tool provides is observed, not declared

A subject — the tool under test — states two things in `bench.yaml`: where its
code comes from, and which command switches it on. It does not state what it
provides, and the omission is the point.

We do not know in advance. A TYPO3 MCP package may ship a server, skills, an
`AGENTS.md` block, a guidelines file under `.ai/`, a `CLAUDE.md` include, or
some combination that changes at the next release. Listing them by hand — say,
dev-companion's twelve published skills — is a reconstruction of what the
installer does, and an arm built from it measures the transcription rather than
the package.

The master architecture makes the declaration unnecessary. Every run begins as
an exact copy of a known state, so what the install command wrote is the
difference afterwards — `rsync -n --delete` against the master, recorded per run
as that arm's footprint. A package that starts shipping a skill is measured
correctly the first time the target is rebuilt, with nothing to update.

`bench subject:inspect <name>` is the same mechanism without a model: install,
diff, report, restore. It is how a new tool is added, and how an existing one is
re-checked after a release.

### One master per tool, so the control arm has never seen it

The target is built once. Then, for each subject the matrix can reach, the
package is installed with Composer and that state is recorded as its own master;
the state before any of them is the master the control arm starts from.

The split between Composer and the install command is deliberate. Composer is
the slow half and does not depend on the harness, so it is paid once per subject
at setup. The install command writes agent configuration and *does* depend on
the harness — `--agent=${harness}` — so it runs per arm, after the reset, and
costs a fraction of a second.

What this buys is a control arm that is genuinely a control. A target that
requires the package at build time so the install command has something to run
puts it in every arm's `composer.json`, including the arm defined by not having
it. It also means adding a second tool costs a Composer install and 136 MB
rather than a rebuild.

The harness baseline is written before the installer runs, not instead of it.
The policy that has to hold for every arm equally — web search and fetch off —
lives in the harness config, and an arm that kept them because its provisioning
took a different code path would be measured against a control that did not.

### A tool the harness cannot see is void, not zero

Several TYPO3 MCP packages write `.mcp.json`. That is Claude Code's format;
opencode reads `opencode.json`. An installer that writes the wrong one leaves an
agent that ran, answered, and never had the server — and the result reads as
"the tool did not help" when the tool was never connected.

Provisioning reads back which servers the harness configuration actually names
and voids the arm when a subject attached none. The same check catches an
install that failed quietly, and `subject:inspect` reports it before a sweep
spends anything.

### The host cannot influence a measurement, and cannot be changed by one

Every agent process gets `HOME`, `XDG_CONFIG_HOME`, `XDG_DATA_HOME`,
`XDG_CACHE_HOME`, `XDG_STATE_HOME` and `TMPDIR` inside
`../riverside/.sessions/<run>/<arm>/` — beside the targets rather than in `var/`,
and `HOME` one level deeper still at a directory called `home/dev`, both for the
reason in *The agent cannot tell it is being measured*.
The environment is built from nothing rather than filtered from the parent: only
`PATH` and a few locale variables carry over by default, plus whatever a harness
explicitly declares in `sandbox.inherit_env` and `sandbox.link`.

`PWD` is set explicitly to the working directory. `proc_open`'s `cwd` changes the
working directory but leaves `PWD` pointing at the parent's, and a tool that
locates its project config from `PWD` then reads the wrong directory entirely —
which shows up as an MCP server that was configured, verified, and silently never
loaded. That failure mode cost a full debugging cycle to find; the explicit
assignment is the fix, and `bench tax` is how you would notice it again.

### The agent may reach the internet, and may not reach you

Agent CLIs ship with web search and fetch. They are on, for every arm equally.

It costs something real. Agents do use it: a control arm will answer a TYPO3
changelog question by searching, and an equipped arm will do the same on a
system-extension question. So a correct answer cannot be attributed to the MCP
server alone, and no result reproduces exactly, because the web changes.

It is still the right setting. An agent without internet is not the agent anyone
uses, and a benchmark that beats that strawman says nothing about a working day.
Leaving it on narrows the claim to the one worth making: does the server help
*beyond* what the model can already look up. A server that only repeats what a
search returns should score near zero here, and that is information.

Two things carry the weight this gives up. Traps: a case with a plausible wrong
answer catches a search that landed on the wrong TYPO3 major, which is a failure
mode a search-free run could not produce and a real user meets constantly. And
`harness_policy` in the manifest, which records what the agent could reach — so
a number is never read as though the web were unavailable.

What the agent must *not* reach is the person running it. `HOME`, every `XDG_*`
directory and `TMPDIR` point inside a private per-run directory, so memory files, global
instructions, session history, installed MCP servers and CLI plugins are all
out of reach; only named credential files are symlinked in. That is not about
fairness. Those things differ per machine, and rows from different machines are
merged into one suite result — an arm carrying one contributor's personal TYPO3 notes
would be a different arm from everyone else's by the same name.

### The agent cannot tell it is being measured

An agent that recognises a benchmark is not the agent whose behaviour the
benchmark is trying to predict. It checks work it would otherwise have shipped,
hedges where it would otherwise have committed, and reaches for tools it would
otherwise have skipped. Evaluation awareness is a measurement error, and it is
one that inflates results in the flattering direction.

So nothing an agent can read names this repository or this experiment. The rule
applies to every surface it can reach:

| surface | what it says |
|---|---|
| extension key, table prefix, CType | `riverside_site`, `tx_riversidesite_*`, `riversidesite_card` |
| package name, namespace | `riverside/site-package`, `Riverside\SitePackage` |
| backend labels, page titles | "Riverside card", "Riverside caches", page "Catalogue" |
| code comments in the fixture | why the site package behaves as it does, never which tool a detail exercises |
| site URL, TYPO3 project name | `https://riverside.ddev.site`, `Riverside` |
| `git log` | `Initial project state` by `Riverside` |
| the environment | no `BENCH_*` variable of any kind |
| `$HOME` | `…/riverside/.sessions/…/home/dev` — nothing of the run or the arm |
| the working directory | `…/riverside/typo3-14` — a project checkout, never a path inside this one |
| staged build helpers | `.t3-import.sh`, `.t3-import`, `.t3-settings.php` |

The `$HOME` entry is the one worth dwelling on. An arm name contains the
provision, so an agent that could read its own home directory would learn not
merely that it is in an experiment but *which side of it* — the one leak that
biases the two arms against each other rather than both in the same direction.

The last two rows are why targets and sandbox homes are built beside this
repository rather than inside it. An agent reads `pwd` and `$HOME` for free, and
every path within this checkout says `typo3-mcp-bench` — no rename of a fixture
reaches an address. `Paths::targetPath()` therefore inverts the containment rule
that governs every other configured path: a target resolves against
`../riverside` and a path that lands back inside the repository is refused.

The same move settles a second problem. Claude Code collects `CLAUDE.md` from
the working directory upwards to the filesystem root, across git boundaries, so
a target below this checkout would receive this repository's conventions — a
description of the experiment being run on it — as project instructions. The
sweep still refuses to start when an instruction file sits above a target under
such a harness, because an ancestor outside this repository is not something the
benchmark controls.

Nothing in the base master names a subject either: each tool is installed into a
master of its own, so the control arm's workspace is a TYPO3 site that has never
heard of the package it is being measured without.

`BENCH_*` variables still exist — but only during `target:setup`, where the
benchmark talks to its own seed script and no agent is running.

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

### A rate says what came back, so the coverage is shown beside it

A success rate divides passes by verdicts, which is the only honest denominator
— a question with no verdict is not a failure of the thing under test, and
counting it as one would move the number the benchmark exists to establish.

But that denominator is also what makes an interrupted sweep flattering. An arm
holding one verdict of seventeen questions shows a perfect score, produced by
the least evidence on the page. So every arm carries what it was asked
(`cases_expected`, taken from the manifest and from the targets each case
applies to) against what it holds a verdict on, split into the two ways a
verdict goes missing: `cases_pending` was answered and is waiting on the judge,
`cases_missing` was never put to the agent or could not be measured. They are
named apart everywhere they are shown, because they are fixed by different
commands and because an arm that answered everything has not fallen short of
anything the agent was asked to do. `complete` is false while either is
non-zero, and both tables mark the row.

The delta against the control follows from the same fact. It is computed over
the cases *both* arms hold a verdict on, and reports how many that is.
Subtracting two rates taken over different sets of questions is not a
comparison: it lets an arm with a single verdict on an easy case beat a control
with all of them.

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

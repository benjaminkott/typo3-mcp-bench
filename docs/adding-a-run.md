# Adding a run to a suite

A suite is a named set of questions asked about one fixture on one target. It is
the thing that exists; a run is one contributor's coverage of it — a slice of the
arm grid, measured on one machine on one afternoon. Adding a run means measuring
some arms and having their rows land in the right table.

What decides which table is the fingerprint, never the label, the date or the
suite name. Read *Landing in the right suite* before spending an afternoon on a
sweep that ends up in a table of its own.

## Before you measure anything

```bash
./bin/bench doctor                    # harnesses, targets, containment
./bin/bench suite:list                # what can be asked, and how many questions each is
./bin/bench target:setup typo3-14     # ~20 min, once per machine
./bin/bench subject:build dev-mcp     # a tool that has no master yet
```

`subject:build` is how a tool is added or moved to a new release. Each subject is
installed from the base master rather than on top of another one, so the control
arm starts from a workspace where nothing was ever installed, and adding a second
tool does not disturb the first one's master or the TYPO3 install underneath both.

If the tool is not declared yet, declare it in `config/subjects.yaml` first: where
its code comes from, which command switches it on, and nothing about what it
provides — that is read back per run as the difference between the workspace and
the master it was copied from. Pin a ref or a version. A number measured against
"whatever was in my working tree that afternoon" is not one anybody can reproduce.

## The run

```bash
./bin/bench run --suite full --provision control,dev-mcp --dry-run
./bin/bench run --suite full --provision control,dev-mcp --label dev-mcp
./bin/bench judge
./bin/bench report --suite
```

The axis options — `--harness`, `--model`, `--provision`, `--target` — *replace*
matrix axes rather than filtering the expansion, so a run can reach a provision
the committed matrix leaves out without editing `bench.yaml`. `--suite` picks
which questions are asked and is recorded in the manifest either way.

Start with `--dry-run`. It prints arms × cases × reps, and that product is money
and hours: the full suite at five repetitions is around $35 and well over an hour
of wall clock per arm.

`bench run` and `bench judge` both refresh `runs/index.json` and the suite files
beside it, so the browser is current without a separate export. `bench web:export
--rebuild` recomputes every summary from its ledger, which is only needed after
editing something the summary is derived from.

## Landing in the right suite

The fingerprint hashes three things, and only these:

| part | what it covers |
|---|---|
| `cases` | every case file asked, by content |
| `fixtures` | every file of every fixture the target installs |
| `targets` | the target description without workspace path, git revision or site URL — so the TYPO3 version and the PHP version are in it |

Model, harness and subject are deliberately absent. Those are the axes
contributors are supposed to differ on: their rows belong in the same table
precisely because they differ there.

Three consequences worth knowing before, rather than after:

**A narrowed run is its own suite.** `--case` changes the set of case files
asked, which changes the `cases` digest. A run narrowed that way does not join the
suite it was narrowed from — it fingerprints as a different experiment, because it
is one. Narrow for debugging; submit the whole suite.

**Editing a case file starts a new suite.** By content, so a reworded prompt and a
changed whitespace both count. That is the point: rows from before and after the
edit would average two different questions.

**A different PHP or TYPO3 version is a different suite.** Not a bug — a target
that resolved other dependency versions is other ground. Check `bench doctor` and
compare against the suite you mean to join before you run.

To find out what happened, ask:

```bash
./bin/bench report <run> --suite
```

It names every run it excluded and which part differs. `differs in cases` is a
case diff to review; `differs in targets` is a rebuild.

## Keep the control arm

Every run pairs with a control arm unless told not to. The control is a normal
agent session with read, grep and shell access in the same project — no server,
no skills — and it is the thing the claim table subtracts. Without it a run
reports absolute numbers and no delta, which is the number the benchmark exists
to produce.

`--no-control` is right only when the suite already holds control rows for the
identical harness, model and target. It halves the cost of adding a second tool,
and what it buys the saving with is that the delta then rests on a control
measured on another machine on another day.

## One name, one thing

Three things are checked when submissions are merged, not when a run starts —
so a mistake here costs the whole sweep before it is noticed:

- **A model name must mean one definition.** Reasoning budget is a model property
  (`variant:` under opencode, `effort:` under claude) and is not part of the arm
  id, so two people submitting `deepseek-free` — one thinking hard, one not —
  merge into a single arm whose median covers two experiments.
- **A subject name must mean one revision.** A tool under active development moves
  weekly. To compare two refs, declare two subjects with two names; that is what
  puts them side by side rather than averaging them.
- **A suite has one judge.** It is the instrument that reads the answers a checker
  cannot, not an axis. Agree on `judge.model` before submitting.

`bench.local.yaml` is deep-merged and not committed, which is exactly how all
three break silently. Check what it overrides before a sweep — in particular that
no subject has been repointed at a local working tree with `path:`.

## Void is not failure

A run that could not be measured is recorded with its reason and excluded from
every rate. Do not re-run to make a void disappear and do not delete a void row:
that moves the number the run was supposed to establish.

An arm that voids wholesale is a finding rather than a broken run. A tool whose
installer writes configuration the harness does not read produces an agent that
was never connected to it, and voiding says so — where a null result would have
looked like the tool not helping.

## An unfinished run is a progress report

A success rate divides by the verdicts that came back, so a sweep that stopped
after three cases reports a rate over three cases — and a rate over three cases
that happened to go well is the highest number on the page. The claim table
therefore shows what each arm was asked next to what it holds a verdict on
(`13/17 !`), splits the rest into cases answered but not yet graded and cases
that never ran, and compares each arm to its control only over the questions
both of them have a verdict on.

That last part is why the Δ column on a partial table is not the difference
between the two rates beside it. It is the honest comparison; the difference of
two rates taken over two different sets of questions is not one.

The two shortfalls are answered by different commands: `bench judge` for the
ungraded ones, another `bench run` for the ones that never happened. So: finish
the sweep, run `bench judge` until nothing is pending, and only then submit. A run with `!` in the claim table is fine to look at and not fine to
merge into a suite as though it answered it.

## What lands in git

A run directory is the record: `manifest.json`, `ledger.jsonl`, `responses/`,
`oracles/`, `diffs/`, `summary.json`, plus the regenerated `runs/index.json` and
`runs/suite-<digest>.json`.

Commit the run that answers the suite. Do not commit throwaway diagnostic runs —
that directory is the measurement history and a suite report walks all of it.

Never hand-edit a ledger. `bench runs:migrate` exists for bringing older runs up
to what the format can say, and it only writes facts it can establish — a prompt
when the case digest proves the wording is unchanged, a suite name when a declared
suite selects exactly those cases. No number moves.

## Checklist

1. `bench doctor` clean, target built, `bench subject:build <name>` for a new tool
2. `bench.local.yaml` overrides nothing that changes what a name means
3. `bench run --dry-run` — the arm list and the cost are what you meant
4. `bench run --suite <name> --label <what-this-adds>`
5. `bench judge` — no rows left awaiting a verdict
6. `bench report --suite` — your run is in it, no arm is marked `!`, and nothing
   was excluded by surprise
7. `composer lint && composer test && ./bin/bench cases:validate`
8. commit the run directory, `runs/index.json` and the suite file

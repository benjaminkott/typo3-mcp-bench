# Working in this repository

This is a benchmark. Its output is numbers other people will act on, so the
standing risk is not a crash — it is a plausible wrong number that nobody
notices. Every convention below exists to make that failure loud.

## Write what is, not what was

Documentation, comments and commit-adjacent prose state the current design and
the reason for it. They do not narrate how it got there.

- **No** "an earlier version listed these by hand; it was removed because…"
- **Yes** "Listing them by hand describes the transcription rather than the
  package, and goes out of date with the next release."

The reasoning survives; the history does not. A reader needs to know why the
code is the way it is, and git already knows what it used to be.

The same rule applies to evidence. A failure that justified a decision is
restated as a property of the system — "a control arm will answer a changelog
question by searching" — not as an anecdote about a particular afternoon.

## Explain the why, never the what

Comments carry the reason a thing is the way it is, especially when the obvious
alternative is wrong. `// increment the counter` is noise; the note that a reset
must not flush caches, because that is the only operation that makes a restored
target differ from its master, is the entire point.

## Nothing in the target may name the benchmark

An agent that recognises a benchmark stops behaving like the user it stands in
for, which is a measurement error in the flattering direction. Anything that
reaches the system under test — fixture code, labels, seeded content, file
names, environment variables, git history, `$HOME` — belongs to a fictional
customer project called Riverside.

Before adding anything that lands in a target, ask what an agent would conclude
from reading it. See *The agent cannot tell it is being measured* in
`docs/architecture.md`.

## Cases are what a user would actually ask

A prompt is phrased the way someone with this problem would phrase it, not as a
specification. The acceptance criteria live in the check, not in the prompt.

A check may only demand what a reasonable person would infer from the prompt.
Demanding a string the prompt never asked for measures obedience and punishes
the arm that answered the question well.

## The tool under test is declared by how it installs, never by what it provides

A `subjects:` entry says where the code comes from and which command switches it
on. What it produces is read back as the difference between the workspace and
the master it was copied from. Do not add a list of a package's servers, skills
or files anywhere.

## The suite is the unit, a run is a submission

A suite is a named set of questions asked about one fixture on one target, and
it is the thing that exists. A run is one contributor's coverage of it: a slice
of the arm grid, measured on one machine on one afternoon. Two people's rows
belong in the same table because they answered the same suite, which is exactly
what the fingerprint decides.

Write it that way. "Pool" names the mechanism rather than the thing, and a
digest is the right authority for comparability and the wrong name for a reader.

## Void is not failure

A run that could not be measured is recorded with its reason and excluded from
every rate. Never let an unmeasurable run count as a failure of the thing under
test — that moves the number it was supposed to establish.

## Work in packages, and check each one in

Cut the work into packages that stand on their own, finish one, verify it, and
commit it before starting the next. Not one commit at the end of a session.

A package is done when it is coherent on its own terms — the rename is complete
everywhere, the new option is wired through and documented — not when a file
compiles. Verify before committing:

```bash
composer lint     # PHPStan level 6, no baseline
composer test     # PHPUnit
./bin/bench cases:validate
```

All three are expected to pass. PHP is `declare(strict_types=1)`, PSR-4 under
`TYPO3\McpBench\`, and classes are `final readonly` unless they need not to be.

Commit messages say what changed and why it is right, in prose. The why is the
part worth writing: the diff already shows the what.

Prefer several small commits over one large one, but never at the price of a
commit that does not work. When two changes genuinely share files, one honest
commit beats a split that leaves a broken state in between — say so in the
message.

Do not commit throwaway diagnostic runs under `runs/`. That directory is the
measurement history, and a suite report has to walk everything in it.

## Where things are

| | |
|---|---|
| `bench.yaml` | the experiment definition; read it first |
| `docs/architecture.md` | the invariants and why each one exists |
| `docs/case-format.md` | how a case is written |
| `docs/adding-a-run.md` | how a run is measured and joins a suite |
| `docs/adding-a-harness.md` | how an agent CLI is wired in |
| `fixtures/riverside_site/README.md` | the world the questions are asked about |

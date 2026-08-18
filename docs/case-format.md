# Writing a case

One file, `cases/<family>/<id>.yaml`. The directory supplies the family and the
filename supplies the id, so adding a question is one file and no registration
step anywhere.

Prompt, ground truth and grading rule live together on purpose. Split across
three files it becomes too easy to sharpen the prompt and leave the check
measuring the old question — a failure mode that looks like a result.

## The full shape

```yaml
id: trusted-hosts                 # optional; defaults to the filename
title: Effective trustedHostsPattern
family: lookup                    # optional; defaults to the directory
tags: [configuration, runtime-state]
targets: [typo3-13]               # optional; empty means every target
mutates: false                    # does answering this change the system?
timeout: 300                      # optional; overrides run.timeout

prompt: |
  Text handed to the agent verbatim.

oracle: |
  Shell producing ground truth on stdout.
  Runs on the host with the target workspace as cwd, after reset and setup,
  before the agent starts.

precondition: |
  Optional. Applied after reset, so every arm faces the identical fault.
  Deliberately not called `setup`: the fixture's seed builds the world once,
  at target build time; this breaks it for one case, on every run.

expect:
  contains: ["..."]               # all of these, case-insensitively
  matches: ["/pattern/i"]         # all of these
  not_contains: ["..."]           # none of these
  any_of:                         # each group: at least one member
    - ["additional.php", "AdditionalConfiguration"]
  script: |                       # exit 0 = pass
    # $RESPONSE_FILE and $ORACLE_FILE are set; cwd is the workspace
    grep -qF '.*' "$RESPONSE_FILE"
  judge: |                        # rubric for the judge model
    The answer is correct if it names both values and does not claim
    the pattern comes from settings.php.

trap:                             # the plausible-but-wrong answer
  contains: ["set in settings.php"]
  note: The default is what you get from reading the wrong file.
```

Every layer under `expect:` is optional, and every layer a case defines must
pass. A case with no layer at all is refused: an ungraded case costs money and
reports nothing.

## Choosing a grading layer

**Assertions** for anything whose answer is a value. Readable, reviewable, no
code.

**`script`** whenever the answer claims something about the system. It runs after
the agent, against the live installation — "I added the field" is worth nothing
if TYPO3 never picked it up, and a model that says it did is exactly the failure
worth catching. This is what makes `code-change` cases meaningful.

**`judge`** for diagnosis, where the right answer is an explanation. Give it a
rubric that names what must be present, not "is this good". A judge verdict can
only fail a run that already passed its deterministic checks, so assertions and
the judge can be combined without the judge being able to rescue a wrong answer.

## Traps, and why they matter

`trap:` is the plausible-but-wrong answer, written down *before* any run. It is
what makes the hallucination rate a measurement rather than an impression.

A good case is built so the trap is what you get from the obvious shortcut:

- `trustedHostsPattern` is set in `config/system/additional.php`, not
  `settings.php`, so an agent reading only `settings.php` reports the default.
- A backend module's `navigationComponent` is inherited from its parent, so
  reading `Modules.php` alone says "none".
- `content_blocks` is third-party, so a model that remembers it as core is wrong
  in a way that sounds authoritative.

Success and hallucination are recorded independently. An answer can satisfy every
assertion and still carry the trap, and that combination is worth seeing.

## Families

| | What it measures |
|---|---|
| `lookup` | knowledge and project-fact queries — where a knowledge MCP should dominate |
| `code-change` | real changes, graded against the live installation |
| `diagnosis` | seeded breakage; the answer is an explanation |
| `control` | the MCP is irrelevant by design, so any cost here is the tax showing up |

The control family is not padding. If an arm is slower and more expensive on
questions its tools cannot possibly help with, that is the fixed cost of being
installed, measured on the task where it has no upside.

## Checking your work

```bash
bench cases:validate                       # schema, regexes, and what is missing
bench run --case <id> --reps 1 --dry-run   # what would run
bench run --case <id> --reps 1             # actually run it
```

`cases:validate` warns about cases that are valid but weak: a script check with
no oracle to compare against, a judged case with no ground truth, and a lookup
case with no trap.

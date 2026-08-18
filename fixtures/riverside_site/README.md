# riverside_site

The live state the cases interrogate.

A vanilla TYPO3 install is the **floor**, not the average: with no TCA overrides,
no site set and no content, most lookup questions have a trivial answer that any
agent can grep its way to, and the benchmark would measure nothing. This fixture
gives the target enough shape for the questions to be real — a custom CType with
three non-core `tt_content` columns, a two-sheet FlexForm plugin, a site set with
settings definitions, page TSconfig with `TCEFORM` overrides, a backend module,
and a PSR-14 listener.

| | |
|---|---|
| `package/` | the TYPO3 extension, installed as a Composer path repository |
| `seeder/` | build-time only: creates the content through the DataHandler, then is uninstalled |
| `seed.sh` | runs inside the target after installation; writes site config, installs the seeder, removes it again |

Edit any of them, then rebuild the target:

```bash
bench target:setup typo3-14 --recreate
```

## Why it is called Riverside

Nothing an agent can read may say that it is being measured. An agent that
recognises a benchmark is a different agent: it checks its work more carefully,
hedges where it would otherwise commit, and stops behaving like the user whose
work this is supposed to predict. That makes evaluation awareness a measurement
error, not a curiosity.

So the fixture is the site package of a fictional company, and it is one all the
way down — package name, namespace, table prefix, backend labels, the seeded
page titles, the extension icon, the DDEV project name, and the commit the
target's git history starts from. `Riverside` is a name; `bench_fixture` was a
disclosure.

The same rule governs everything else in the target: no `BENCH_*` variable
reaches an agent process, `$HOME` no longer carries the arm name, and the
staged build helpers are named after TYPO3, not after this repository. What
remains is the checkout's own path — see `docs/architecture.md`.

Report the fixture's shape next to any number the benchmark produces, and frame
results as a conservative lower bound: the gap between arms will be wider on a
project with heavy TCA overrides, a sitepackage and real content, because there
is more for the tools to describe.

## The database fixture

`database/<target>.sqlite` is the live state as a file, and it is what
`target:setup` installs. A file cannot half-apply the way a script can — the
seed once skipped two of its nine statements and still reported success.

`seed.sh` remains the source. It is reviewable and diffable and says what the
state *means*; the database says only what it looks like. To change the state,
edit the seed, then:

```bash
bench target:setup <target> --recreate   # rebuild and seed
bench fixture:capture <target>           # write the database back out
git add fixtures/riverside_site/database  # and commit it
```

The file carries one TYPO3 major's schema, which is why it is stored per target.
A target with no committed database falls back to running the seed.

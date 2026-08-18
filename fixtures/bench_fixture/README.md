# bench_fixture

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
| `seed.sh` | runs inside the target after installation; writes site config, a page tree, a second language and content |

Edit either, then rebuild the target:

```bash
bench target:setup typo3-13 --recreate
```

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
git add fixtures/bench_fixture/database  # and commit it
```

The file carries one TYPO3 major's schema, which is why it is stored per target.
A target with no committed database falls back to running the seed.

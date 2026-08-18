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

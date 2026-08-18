#!/usr/bin/env bash
#
# Seeds the live state the lookup and diagnosis cases interrogate.
#
# Runs inside the target, with the project root as the working directory.
# Provided by the runner: BENCH_SITE_URL, BENCH_PROJECT_NAME, BENCH_TARGET,
# BENCH_FIXTURE, BENCH_SEEDER_SOURCE.
#
# The records are created by `benchfixture:seed`, a command the fixture
# extension ships, which goes through TYPO3's DataHandler. Two reasons, and the
# second one is the reason this file no longer contains SQL:
#
#   - Written directly, rows look right and are not what TYPO3 produces: no
#     reference index entry for the relations this fixture defines, no generated
#     slugs, no TCA defaults, no localisation bookkeeping. The tools under test
#     read exactly those derived structures.
#   - SQL names a DBMS. The target's database is a file by default and MySQL by
#     option, and a fixture that only prepares one of them is not a fixture.
#
# The site configuration is written here, because it is a file rather than a
# record — in two passes, because the 404 handler has to name a page whose
# identifier TYPO3 assigns rather than this script choosing it.

set -euo pipefail

SITE_CONFIG="config/sites/main/config.yaml"
mkdir -p "$(dirname "$SITE_CONFIG")"

# Pass one: languages and the site set. Both have to exist before the records
# do — the German page is created as a localisation, which needs language 1 to
# be configured, and the set carries the TypoScript the content renders through.
write_site_config() {
    local error_handling="$1"

    cat > "$SITE_CONFIG" <<EOF
base: '${BENCH_SITE_URL}'
dependencies:
  - typo3-mcp-bench/bench-fixture
${error_handling}languages:
  -
    title: English
    enabled: true
    languageId: 0
    base: /
    locale: en_US.UTF-8
    navigationTitle: English
    flag: us
  -
    title: German
    enabled: true
    languageId: 1
    base: /de/
    locale: de_DE.UTF-8
    navigationTitle: Deutsch
    flag: de
    fallbackType: strict
rootPageId: 1
routes: {  }
settings:
  benchFixture:
    itemsPerPage: 24
    headerColor: '#c0392b'
EOF
}

write_site_config ""
vendor/bin/typo3 cache:flush >/dev/null

# The seeder is installed for exactly as long as it takes to run, and removed
# again before anything is captured or measured.
#
# It has to be kept out of the fixture extension: it spells out the content
# element identifiers, the FlexForm payload and the page tree, which is what
# several cases ask an agent to find out. Left in the extension under test it
# would answer them by grep, lifting both arms and shrinking the gap being
# measured.
cleanup_seeder() {
    composer remove typo3-mcp-bench/bench-seeder --no-progress -n >/dev/null 2>&1 || true
    composer config --unset repositories.bench_seeder >/dev/null 2>&1 || true
    rm -rf packages/bench_seeder
    vendor/bin/typo3 extension:setup >/dev/null 2>&1 || true
}
trap cleanup_seeder EXIT

cp -R "$BENCH_SEEDER_SOURCE" packages/bench_seeder
composer config repositories.bench_seeder path packages/bench_seeder >/dev/null
composer req typo3-mcp-bench/bench-seeder:'*@dev' --no-progress -n >/dev/null
vendor/bin/typo3 extension:setup >/dev/null

# The command prints what it created, because the identifiers are assigned.
MAP=$(vendor/bin/typo3 benchfixture:seed)

NOT_FOUND_UID=$(printf '%s' "$MAP" | php -r '
    $map = json_decode(stream_get_contents(STDIN), true);
    echo $map["pages"]["notfound"] ?? "";
')

if [ -z "$NOT_FOUND_UID" ]; then
    echo "seed: the fixture did not report a 404 page" >&2
    exit 1
fi

# Pass two: now that the page exists, the 404 handler can point at it.
write_site_config "errorHandling:
  -
    errorCode: 404
    errorHandler: Page
    errorContentSource: 't3://page?uid=${NOT_FOUND_UID}'
"

vendor/bin/typo3 cache:flush >/dev/null

printf 'seeded via DataHandler: %s\n' "$(printf '%s' "$MAP" | tr -d '\n ' | head -c 200)"

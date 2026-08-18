#!/usr/bin/env bash
#
# Seeds the live state the lookup and diagnosis cases interrogate: the fixture
# site set attached to the site, a second language, a small page tree, and
# content using the fixture's CType and FlexForm plugin.
#
# Runs inside the target, with the project root as the working directory.
# Provided by the runner: BENCH_SITE_URL, BENCH_PROJECT_NAME, BENCH_TARGET,
# BENCH_FIXTURE.
#
# Written straight to the database rather than through the DataHandler. This is
# fixture data: determinism and a readable diff matter more than DataHandler
# side effects, and every value here is also the expected value in some oracle.

set -euo pipefail

SITE_CONFIG="config/sites/main/config.yaml"
mkdir -p "$(dirname "$SITE_CONFIG")"

cat > "$SITE_CONFIG" <<EOF
base: '${BENCH_SITE_URL}'
dependencies:
  - typo3-mcp-bench/bench-fixture
errorHandling:
  -
    errorCode: 404
    errorHandler: Page
    errorContentSource: 't3://page?uid=6'
languages:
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

# Written to a file and redirected in, rather than piped: `mysql` inside a
# heredoc through `ddev exec` swallows stdin and prints its option dump instead
# of executing anything.
cat > .bench-seed.sql <<'SQL'
-- This fixture is site-set based: its TypoScript comes from
-- Configuration/Sets/BenchFixture, which is what TYPO3 13 and 14 recommend and
-- what the site configuration depends on. A TypoScript record is not part of
-- that, and TYPO3 14 no longer creates one.
--
-- Older installers did, and it fought the set silently in two ways: clear=3
-- discarded constants and setup, wiping everything the set provides, while
-- include_static_file pulled fluid_styled_content's TypoScript in after the
-- set, re-declaring lib.contentElement.templateRootPaths from key 0 and
-- dropping the set's .200 entry. Either left the fixture looking installed
-- while none of its TypoScript was live.
--
-- So any such record is removed rather than patched: the fixture states that it
-- has no TypoScript record, instead of carrying a repair for one.
DELETE FROM sys_template;

-- Every seeded table is cleared first so the script is re-runnable.
DELETE FROM pages WHERE uid > 1;
DELETE FROM tt_content;
DELETE FROM tx_benchfixture_item;

INSERT INTO pages (uid, pid, title, nav_title, doktype, slug, sorting, perms_userid, perms_groupid, perms_user, perms_group, perms_everybody, is_siteroot, sys_language_uid, l10n_parent)
VALUES
    (2, 1, 'Products',   'Products',  1, '/products',   256,  1, 0, 31, 27, 0, 0, 0, 0),
    (3, 2, 'Hardware',   'Hardware',  1, '/products/hardware', 256, 1, 0, 31, 27, 0, 0, 0, 0),
    (4, 2, 'Software',   'Software',  1, '/products/software', 512, 1, 0, 31, 27, 0, 0, 0, 0),
    (5, 1, 'Company',    'Company',   1, '/company',    512,  1, 0, 31, 27, 0, 0, 0, 0),
    (6, 1, 'Not found',  'Not found', 1, '/not-found',  768,  1, 0, 31, 27, 0, 0, 0, 0),
    (7, 1, 'Hidden page','Hidden',    1, '/hidden',    1024,  1, 0, 31, 27, 0, 0, 0, 0),
    (8, 1, 'Produkte',   'Produkte',  1, '/de/produkte', 256, 1, 0, 31, 27, 0, 0, 1, 2);

UPDATE pages SET hidden = 1 WHERE uid = 7;

INSERT INTO tt_content (uid, pid, CType, header, bodytext, colPos, sorting, sys_language_uid, tx_benchfixture_teaser, tx_benchfixture_level, tx_benchfixture_related)
VALUES
    (1, 1, 'text',                'Welcome',          '<p>Benchmark root page.</p>', 0, 256, 0, '', 0, 0),
    (2, 2, 'benchfixture_card',   'Featured product', '<p>Card body.</p>',           0, 256, 0, 'A teaser on the card', 30, 3),
    (3, 2, 'benchfixture_card',   'Second card',      '<p>More body.</p>',           0, 512, 0, 'Another teaser',       10, 4),
    (4, 3, 'textmedia',           'Hardware intro',   '<p>Hardware.</p>',            0, 256, 0, '', 0, 0),
    (5, 5, 'benchfixture_card',   'About us',         '<p>Company.</p>',             2, 256, 0, 'Sidebar teaser',       20, 0);

INSERT INTO tt_content (uid, pid, CType, header, colPos, sorting, sys_language_uid, pi_flexform)
VALUES
    (6, 4, 'benchfixture_listing', 'Software listing', 0, 256, 0,
'<?xml version="1.0" encoding="utf-8" standalone="yes" ?>
<T3FlexForms>
    <data>
        <sheet index="sDEF">
            <language index="lDEF">
                <field index="settings.source"><value index="vDEF">featured</value></field>
                <field index="settings.limit"><value index="vDEF">9</value></field>
                <field index="settings.startingPoint"><value index="vDEF">3,4</value></field>
            </language>
        </sheet>
        <sheet index="sAppearance">
            <language index="lDEF">
                <field index="settings.layout"><value index="vDEF">list</value></field>
                <field index="settings.showTeaser"><value index="vDEF">0</value></field>
            </language>
        </sheet>
    </data>
</T3FlexForms>');

INSERT INTO tx_benchfixture_item (uid, pid, title, subtitle, weight, is_featured)
VALUES
    (1, 2, 'Alpha widget', 'The first one',  10, 1),
    (2, 2, 'Beta widget',  'The second one', 20, 0),
    (3, 2, 'Gamma widget', 'The third one',  30, 1);
SQL

# Applied through PDO using the connection TYPO3 itself wrote, rather than a
# `mysql` client: the target's database is a file by default, and a seed that
# names one DBMS cannot prepare the other.
cat > .bench-seed.php <<'PHP'
<?php
$settings = require 'config/system/settings.php';
$c = $settings['DB']['Connections']['Default'];
$dsn = str_contains((string)($c['driver'] ?? ''), 'sqlite')
    ? 'sqlite:' . (str_starts_with($c['path'], '/') ? $c['path'] : __DIR__ . '/' . $c['path'])
    : sprintf('mysql:host=%s;port=%s;dbname=%s', $c['host'], $c['port'] ?? 3306, $c['dbname']);

$db = new PDO($dsn, $c['user'] ?? null, $c['password'] ?? null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// Comments are stripped line by line before anything is split. Splitting
// first and then skipping chunks that begin with `--` silently drops the
// statement that follows the comment — which is how two DELETEs went
// unexecuted while the seed still reported success.
$lines = [];
foreach (explode("\n", file_get_contents('.bench-seed.sql')) as $line) {
    if (!str_starts_with(ltrim($line), '--')) {
        $lines[] = $line;
    }
}

// A statement ends at a semicolon that ends a line. The FlexForm payload is a
// multi-line quoted XML document and contains none, so this needs no
// quote-aware parsing — and a parser that counted quotes would be one
// apostrophe in a label away from breaking.
foreach (preg_split('/;\s*\n/', implode("\n", $lines)) as $statement) {
    $statement = trim($statement, " \t\n;");
    if ($statement !== '') {
        $db->exec($statement);
    }
}
PHP
php .bench-seed.php
rm -f .bench-seed.sql .bench-seed.php

vendor/bin/typo3 cache:flush >/dev/null

echo "seeded: 8 pages, 6 content elements, 3 fixture items, site set attached"

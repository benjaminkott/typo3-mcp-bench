<?php

declare(strict_types=1);

namespace Riverside\ContentImport\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use TYPO3\CMS\Core\Core\Bootstrap;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Creates the live state the benchmark's cases interrogate.
 *
 * Through the DataHandler, not through SQL. Written directly, the rows look
 * right and are not what TYPO3 produces: no reference index entry for the
 * relations this fixture defines, no generated slugs, no TCA defaults, no
 * localisation bookkeeping. A benchmark whose tools read exactly those derived
 * structures would then be measuring them against a state the CMS never makes.
 *
 * It runs once, when the database fixture is captured, so the DataHandler's
 * cost is paid at build time and never during a measurement.
 *
 * Prints a JSON map of the records it created, because their identifiers are
 * assigned rather than chosen and the site configuration has to name one.
 */
final class SeedCommand extends Command
{
    protected function configure(): void
    {
        $this->setDescription('Import the Riverside catalogue content through the DataHandler.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        Bootstrap::initializeBackendAuthentication();

        $this->clear();
        $map = $this->create();
        $this->localise($map);
        $this->rebuildReferenceIndex();

        $output->writeln(json_encode($map, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));

        return Command::SUCCESS;
    }

    /**
     * Removes anything a previous run created, so seeding is repeatable.
     *
     * Through the DataHandler as well: deleting rows directly would leave the
     * reference index pointing at records that no longer exist, which is the
     * same class of inconsistency this command exists to avoid.
     */
    private function clear(): void
    {
        $commands = [];
        // Deepest first: a page is deleted before its parent is, so no delete
        // ever has to reach through a tree. TYPO3 14 has no `deleteTree` flag,
        // and setting one would be a dynamic property — fatal in this context.
        $pages = $this->existingUids('pages', 'uid > 1');
        rsort($pages);
        foreach ($pages as $uid) {
            $commands['pages'][$uid]['delete'] = 1;
        }
        foreach ($this->existingUids('tt_content') as $uid) {
            $commands['tt_content'][$uid]['delete'] = 1;
        }
        foreach ($this->existingUids('tx_riversidesite_item') as $uid) {
            $commands['tx_riversidesite_item'][$uid]['delete'] = 1;
        }
        if ($commands === []) {
            return;
        }

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start([], $commands);
        $dataHandler->process_cmdmap();
    }

    /**
     * @return array<string, array<string, int>>
     */
    private function create(): array
    {
        $data = [];

        $data['pages']['NEW_products'] = $this->page('Products', 'Products', 1, '/products', 256);
        $data['pages']['NEW_hardware'] = $this->page('Hardware', 'Hardware', 'NEW_products', '/products/hardware', 256);
        $data['pages']['NEW_software'] = $this->page('Software', 'Software', 'NEW_products', '/products/software', 512);
        $data['pages']['NEW_company'] = $this->page('Company', 'Company', 1, '/company', 512);
        $data['pages']['NEW_notfound'] = $this->page('Not found', 'Not found', 1, '/not-found', 768);
        $data['pages']['NEW_hidden'] = ['hidden' => 1] + $this->page('Hidden page', 'Hidden', 1, '/hidden', 1024);
        // `+` keeps the left operand, so this one stays hidden on purpose.
        // A folder, because that is where TYPO3 keeps records that are not
        // content: the DataHandler refuses tx_riversidesite_item on a standard
        // page, which is a rule direct SQL simply wrote past.
        $data['pages']['NEW_records'] = [
            'pid' => 1,
            'title' => 'Catalogue',
            'nav_title' => 'Catalogue',
            'doktype' => 254,
            'slug' => '/catalogue',
            'sorting' => 1280,
            'hidden' => 0,
        ];

        $data['tt_content']['NEW_welcome'] = $this->content('text', 'Welcome', 1, [
            'bodytext' => '<p>Welcome to Riverside.</p>',
        ]);
        $data['tt_content']['NEW_card_featured'] = $this->content('riversidesite_card', 'Featured product', 'NEW_products', [
            'bodytext' => '<p>Card body.</p>',
            'tx_riversidesite_teaser' => 'A teaser on the card',
            'tx_riversidesite_level' => 30,
        ]);
        $data['tt_content']['NEW_card_second'] = $this->content('riversidesite_card', 'Second card', 'NEW_products', [
            'bodytext' => '<p>More body.</p>',
            'tx_riversidesite_teaser' => 'Another teaser',
            'tx_riversidesite_level' => 10,
        ]);
        $data['tt_content']['NEW_hardware_intro'] = $this->content('textmedia', 'Hardware intro', 'NEW_hardware', [
            'bodytext' => '<p>Hardware.</p>',
        ]);
        $data['tt_content']['NEW_about'] = $this->content('riversidesite_card', 'About us', 'NEW_company', [
            'bodytext' => '<p>Company.</p>',
            'colPos' => 2,
            'tx_riversidesite_teaser' => 'Sidebar teaser',
            'tx_riversidesite_level' => 20,
        ]);
        $data['tt_content']['NEW_listing'] = $this->content('riversidesite_listing', 'Software listing', 'NEW_software', [
            'pi_flexform' => $this->flexForm(),
        ]);

        foreach ([['Alpha widget', 'The first one', 10, 1], ['Beta widget', 'The second one', 20, 0], ['Gamma widget', 'The third one', 30, 1]] as $i => $item) {
            $data['tx_riversidesite_item']['NEW_item' . $i] = [
                'pid' => 'NEW_records',
                'title' => $item[0],
                'subtitle' => $item[1],
                'weight' => $item[2],
                'is_featured' => $item[3],
            ];
        }

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($data, []);
        $dataHandler->process_datamap();

        if ($dataHandler->errorLog !== []) {
            throw new \RuntimeException('DataHandler refused the fixture: ' . implode('; ', $dataHandler->errorLog));
        }

        $map = [];
        foreach ($dataHandler->substNEWwithIDs as $placeholder => $uid) {
            $table = $dataHandler->substNEWwithIDs_table[$placeholder] ?? 'unknown';
            $map[$table][substr($placeholder, \strlen('NEW_'))] = (int)$uid;
        }

        // The relation is set in a second pass: it points at a record that does
        // not exist yet while the first one is still being written.
        $this->relate($map);

        return $map;
    }

    /** @param array<string, array<string, int>> $map */
    private function relate(array $map): void
    {
        $data = ['tt_content' => []];
        $data['tt_content'][$map['tt_content']['card_featured']] = [
            'tx_riversidesite_related' => $map['tt_content']['card_second'],
        ];
        $data['tt_content'][$map['tt_content']['card_second']] = [
            'tx_riversidesite_related' => $map['tt_content']['hardware_intro'],
        ];

        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start($data, []);
        $dataHandler->process_datamap();
    }

    /**
     * The German pages, created the way an editor creates them: as
     * localisations of their originals, so TYPO3 writes the l10n bookkeeping
     * itself rather than having it asserted by hand.
     *
     * The error page is translated too. Without it a German 404 cannot render
     * its error page and the request fails with a 500 instead — a chain that
     * only appears once the translation exists, and that a fixture should not
     * leave lying around for a case to trip over.
     *
     * @param array<string, array<string, int>> $map
     */
    private function localise(array &$map): void
    {
        foreach ([
            'products' => ['title' => 'Produkte', 'slug' => '/produkte'],
            'notfound' => ['title' => 'Nicht gefunden', 'slug' => '/nicht-gefunden'],
        ] as $key => $german) {
            $original = $map['pages'][$key];

            $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
            $dataHandler->start([], ['pages' => [$original => ['localize' => 1]]]);
            $dataHandler->process_cmdmap();

            $translated = (int)($dataHandler->copyMappingArray['pages'][$original] ?? 0);
            if ($translated === 0) {
                throw new \RuntimeException(sprintf(
                    'the German version of "%s" was not created — is language 1 configured on the site?',
                    $key,
                ));
            }
            $map['pages'][$key . '_de'] = $translated;

            // A localisation starts as a hidden copy of its original. Giving it
            // German wording, its own slug and a publishing step is what an
            // editor does next — and all three are state the cases read.
            $publish = GeneralUtility::makeInstance(DataHandler::class);
            $publish->start([
                'pages' => [
                    $translated => [
                        'title' => $german['title'],
                        'nav_title' => $german['title'],
                        'slug' => $german['slug'],
                        'hidden' => 0,
                    ],
                ],
            ], []);
            $publish->process_datamap();
        }
    }

    /** Without this the relations above exist in the records and nowhere else. */
    private function rebuildReferenceIndex(): void
    {
        GeneralUtility::makeInstance(\TYPO3\CMS\Core\Database\ReferenceIndex::class)->updateIndex(false);
    }

    /** @return array<string, mixed> */
    /**
     * TYPO3 creates a page hidden and an editor publishes it, so every page
     * that is meant to be live says so. Written directly, the column default
     * made them visible and the publishing step never existed — the fixture
     * looked right for a reason that had nothing to do with how TYPO3 works.
     *
     * @return array<string, mixed>
     */
    private function page(string $title, string $navTitle, int|string $pid, string $slug, int $sorting): array
    {
        return [
            'pid' => $pid,
            'title' => $title,
            'nav_title' => $navTitle,
            'doktype' => 1,
            'slug' => $slug,
            'sorting' => $sorting,
            'hidden' => 0,
        ];
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function content(string $cType, string $header, int|string $pid, array $extra = []): array
    {
        return array_merge([
            'pid' => $pid,
            'CType' => $cType,
            'header' => $header,
            'colPos' => 0,
            'hidden' => 0,
        ], $extra);
    }

    private function flexForm(): string
    {
        return <<<'XML'
            <?xml version="1.0" encoding="utf-8" standalone="yes" ?>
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
            </T3FlexForms>
            XML;
    }

    /** @return list<int> */
    private function existingUids(string $table, string $where = '1=1'): array
    {
        $connection = GeneralUtility::makeInstance(\TYPO3\CMS\Core\Database\ConnectionPool::class)
            ->getConnectionForTable($table);

        /** @var list<array{uid: int}> $rows */
        $rows = $connection->executeQuery(sprintf('SELECT uid FROM %s WHERE %s', $table, $where))->fetchAllAssociative();

        return array_map(static fn (array $row): int => (int)$row['uid'], $rows);
    }
}

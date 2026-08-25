<?php

declare(strict_types=1);

defined('TYPO3') or die();

use TYPO3\CMS\Core\Utility\ExtensionManagementUtility;

// Editorial fields the Riverside layouts need and core does not provide. The
// tx_riversidesite_ prefix keeps them apart from core's own columns.
$GLOBALS['TCA']['tt_content']['columns'] += [
    'tx_riversidesite_teaser' => [
        'label' => 'Teaser',
        'description' => 'Short teaser rendered above the card body.',
        'config' => [
            'type' => 'input',
            'size' => 40,
            'max' => 255,
            'eval' => 'trim',
        ],
    ],
    'tx_riversidesite_level' => [
        'label' => 'Emphasis',
        'config' => [
            'type' => 'select',
            'renderType' => 'selectSingle',
            'items' => [
                ['label' => 'Muted', 'value' => 0],
                ['label' => 'Regular', 'value' => 10],
                ['label' => 'Prominent', 'value' => 20],
                ['label' => 'Hero', 'value' => 30],
            ],
            'default' => 10,
        ],
    ],
    'tx_riversidesite_related' => [
        'label' => 'Related page',
        'config' => [
            'type' => 'group',
            'allowed' => 'pages',
            'size' => 1,
            'maxitems' => 1,
        ],
    ],
];

ExtensionManagementUtility::addTcaSelectItem(
    'tt_content',
    'CType',
    [
        'label' => 'Riverside card',
        'value' => 'riversidesite_card',
        'group' => 'default',
    ],
);

$GLOBALS['TCA']['tt_content']['types']['riversidesite_card'] = [
    'showitem' => '
        --div--;General,
            --palette--;;general,
            header,
            tx_riversidesite_teaser,
            tx_riversidesite_level,
            tx_riversidesite_related,
            bodytext,
        --div--;Appearance,
            --palette--;;frames,
        --div--;Access,
            --palette--;;hidden,
            --palette--;;access,
    ',
    'columnsOverrides' => [
        'bodytext' => [
            'config' => [
                'enableRichtext' => true,
            ],
        ],
    ],
];

ExtensionManagementUtility::addTcaSelectItem(
    'tt_content',
    'CType',
    [
        'label' => 'Riverside listing',
        'value' => 'riversidesite_listing',
        'group' => 'plugins',
    ],
);

// Two sheets: what the listing selects, and how it renders.
ExtensionManagementUtility::addPiFlexFormValue(
    '*',
    'FILE:EXT:riverside_site/Configuration/FlexForms/Listing.xml',
    'riversidesite_listing',
);

// Assigned key by key, not as a fresh array: addPiFlexFormValue() above writes
// the data structure into this very types entry (as columnsOverrides on
// pi_flexform), and replacing the array would drop it. The record would then
// fall back to the core's example structure for pi_flexform, which declares one
// field named xmlTitle and nothing this fixture stores.
$GLOBALS['TCA']['tt_content']['types']['riversidesite_listing']['showitem'] = '
        --div--;General,
            --palette--;;general,
            header,
            pi_flexform,
        --div--;Access,
            --palette--;;hidden,
            --palette--;;access,
    ';

<?php

declare(strict_types=1);

/*
 * TCA for the fixture record table "tx_latchfixture_book".
 *
 * One row per Project Gutenberg catalogue entry. TYPO3 14's DefaultTcaSchema
 * synthesises the SQL column for every field declared below (both the
 * standard management fields implied by 'ctrl', and the business fields
 * declared under 'columns') - ext_tables.sql therefore only needs to add
 * what schema synthesis cannot express (here: one index).
 */

return [
    'ctrl' => [
        'title' => 'title',
        'label' => 'title',
        'label_alt' => 'author_primary',
        'label_alt_force' => true,
        'descriptionColumn' => 'subjects',
        'tstamp' => 'tstamp',
        'crdate' => 'crdate',
        'delete' => 'deleted',
        'sortby' => 'sorting',
        'default_sortby' => 'title ASC',
        'enablecolumns' => [
            'disabled' => 'hidden',
            'starttime' => 'starttime',
            'endtime' => 'endtime',
            'fe_group' => 'fe_group',
        ],
        'iconfile' => 'EXT:core/Resources/Public/Icons/T3Icons/mimetypes/mimetypes-x-content-text.svg',
        'security' => [
            'ignorePageTypeRestriction' => true,
        ],
    ],
    'columns' => [
        'hidden' => [
            'exclude' => true,
            'label' => 'LLL:EXT:core/Resources/Private/Language/locallang_general.xlf:LGL.hidden',
            'config' => [
                'type' => 'check',
                'renderType' => 'checkboxToggle',
                'default' => 0,
            ],
        ],
        'starttime' => [
            'exclude' => true,
            'label' => 'LLL:EXT:core/Resources/Private/Language/locallang_general.xlf:LGL.starttime',
            'config' => [
                'type' => 'datetime',
                'default' => 0,
            ],
        ],
        'endtime' => [
            'exclude' => true,
            'label' => 'LLL:EXT:core/Resources/Private/Language/locallang_general.xlf:LGL.endtime',
            'config' => [
                'type' => 'datetime',
                'default' => 0,
                'range' => [
                    'upper' => mktime(0, 0, 0, 1, 1, 2038),
                ],
            ],
        ],
        'fe_group' => [
            'exclude' => true,
            'label' => 'LLL:EXT:frontend/Resources/Private/Language/locallang_tca.xlf:pages.fe_group',
            'config' => [
                'type' => 'select',
                'renderType' => 'selectMultipleSideBySide',
                'foreign_table' => 'fe_groups',
                'items' => [
                    [
                        'label' => 'LLL:EXT:frontend/Resources/Private/Language/locallang_tca.xlf:pages.fe_group.I.1',
                        'value' => 0,
                    ],
                ],
                'size' => 5,
                'maxitems' => 20,
                'exclusiveKeys' => '-1,-2',
            ],
        ],
        'gutenberg_id' => [
            'exclude' => true,
            'label' => 'Gutenberg Text#',
            'config' => [
                'type' => 'number',
                'size' => 10,
                'default' => 0,
            ],
        ],
        'type' => [
            'exclude' => true,
            'label' => 'Type',
            'config' => [
                'type' => 'input',
                'size' => 20,
                'max' => 64,
                'eval' => 'trim',
            ],
        ],
        'issued' => [
            'exclude' => true,
            'label' => 'Issued',
            'config' => [
                'type' => 'datetime',
                'format' => 'date',
                'default' => 0,
            ],
        ],
        'title' => [
            'exclude' => true,
            'label' => 'Title',
            'config' => [
                'type' => 'text',
                'rows' => 2,
                'cols' => 40,
                'eval' => 'trim',
                'required' => true,
            ],
        ],
        'language' => [
            'exclude' => true,
            'label' => 'Language (primary)',
            'config' => [
                'type' => 'input',
                'size' => 8,
                'max' => 16,
                'eval' => 'trim',
            ],
        ],
        'languages' => [
            'exclude' => true,
            'label' => 'Languages (all)',
            'config' => [
                'type' => 'input',
                'size' => 20,
                'max' => 64,
                'eval' => 'trim',
            ],
        ],
        'authors' => [
            'exclude' => true,
            'label' => 'Authors (raw)',
            'config' => [
                'type' => 'text',
                'rows' => 3,
                'cols' => 40,
                'eval' => 'trim',
            ],
        ],
        'author_primary' => [
            'exclude' => true,
            'label' => 'Author (primary, dates stripped)',
            'config' => [
                'type' => 'input',
                'size' => 30,
                'max' => 191,
                'eval' => 'trim',
            ],
        ],
        'author_birth_year' => [
            'exclude' => true,
            'label' => 'Author birth year (0 = unknown, negative = BC)',
            'config' => [
                'type' => 'number',
                'size' => 10,
                'default' => 0,
            ],
        ],
        'subjects' => [
            'exclude' => true,
            'label' => 'Subjects',
            'config' => [
                'type' => 'text',
                'rows' => 3,
                'cols' => 40,
                'eval' => 'trim',
            ],
        ],
        'locc' => [
            'exclude' => true,
            'label' => 'LoCC (raw)',
            'config' => [
                'type' => 'input',
                'size' => 30,
                'max' => 191,
                'eval' => 'trim',
            ],
        ],
        'locc_class' => [
            'exclude' => true,
            'label' => 'LoCC class (first letter)',
            'config' => [
                'type' => 'input',
                'size' => 4,
                'max' => 4,
                'eval' => 'trim',
            ],
        ],
        'locc_path' => [
            'exclude' => true,
            'label' => 'LoCC hierarchy path (class/subclass, indexing helper)',
            'config' => [
                'type' => 'input',
                'size' => 30,
                'max' => 64,
                'eval' => 'trim',
            ],
        ],
        'bookshelves' => [
            'exclude' => true,
            'label' => 'Bookshelves',
            'config' => [
                'type' => 'text',
                'rows' => 3,
                'cols' => 40,
                'eval' => 'trim',
            ],
        ],
        'categories' => [
            'exclude' => true,
            'label' => 'Categories (Bookshelves "Category:" entries)',
            'config' => [
                'type' => 'text',
                'rows' => 2,
                'cols' => 40,
                'eval' => 'trim',
            ],
        ],
    ],
    'types' => [
        '1' => [
            'showitem' => '
                --div--;General,
                    title, author_primary, authors, author_birth_year,
                    type, language, languages, issued,
                --div--;Classification,
                    subjects, locc, locc_class, locc_path, bookshelves, categories,
                    gutenberg_id,
                --div--;Access,
                    --palette--;;hidden, --palette--;;access,
            ',
        ],
    ],
    'palettes' => [
        'hidden' => [
            'showitem' => 'hidden',
        ],
        'access' => [
            'showitem' => 'starttime, endtime, --linebreak--, fe_group',
        ],
    ],
];

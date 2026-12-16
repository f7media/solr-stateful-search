<?php

$EM_CONF[$_EXTKEY] = [
    'title' => 'Solr Stateful Search',
    'description' => 'Stateful faceted search for EXT:solr: facets, sorting and paging as POST forms instead of crawlable links, a closed legacy URL grammar, opt-in permalinks, result cache and client budget. Removes the crawlable facet link graph instead of policing it.',
    'category' => 'fe',
    'author' => 'F7 Media GmbH',
    'author_company' => 'F7 Media GmbH',
    'state' => 'stable',
    'version' => '1.0.0',
    'constraints' => [
        'depends' => [
            'php' => '8.4.0-8.5.99',
            'typo3' => '14.3.0-14.3.99',
            'solr' => '14.0.0-14.99.99',
        ],
        'conflicts' => [],
        'suggests' => [],
    ],
];

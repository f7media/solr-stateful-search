<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Functional\Middleware;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Http\MiddlewareStackResolver;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * The frontend stack resolves on this TYPO3 version with this extension's middlewares where
 * their correctness needs them (see Configuration/RequestMiddlewares.php for why each sits where
 * it does). The anchors are core identifiers marked @internal, so this test is the alarm for a
 * core release that moves or renames them.
 */
final class MiddlewareStackTest extends FunctionalTestCase
{
    protected array $coreExtensionsToLoad = ['backend', 'reports', 'scheduler', 'tstemplate'];

    protected array $testExtensionsToLoad = [
        'apache-solr-for-typo3/solr',
        'f7media/solr-stateful-search',
    ];

    #[Test]
    public function frontendStackPlacesTheMiddlewaresInTheirRequiredOrder(): void
    {
        // The resolver lists the innermost middleware first; reverse to read inbound order.
        $inbound = array_reverse(array_keys($this->get(MiddlewareStackResolver::class)->resolve('frontend')->getArrayCopy()));

        $expected = [
            'typo3/cms-frontend/page-resolver',
            'typo3/cms-frontend/prepare-tsfe-rendering',
            'f7media/solr-stateful-search/action-endpoint',
            'f7media/solr-stateful-search/range-argument-normalizer',
            'f7media/solr-stateful-search/legacy-argument-guard',
            'f7media/solr-stateful-search/argument-shape-guard',
            'f7media/solr-stateful-search/permalink-resolver',
            'f7media/solr-stateful-search/free-text-guard',
            'typo3/cms-frontend/csp-headers',
            'f7media/solr-stateful-search/result-cache',
            'typo3/cms-core/response-propagation',
        ];

        $positions = [];
        foreach ($expected as $identifier) {
            $position = array_search($identifier, $inbound, true);
            self::assertIsInt($position, $identifier . ' is missing from the frontend stack');
            $positions[] = $position;
        }

        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions, 'Inbound order: ' . implode(' → ', $inbound));
    }
}

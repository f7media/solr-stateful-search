<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\EventListener;

use F7Media\SolrStatefulSearch\Configuration\SearchSettings;
use F7Media\SolrStatefulSearch\Event\BeforeSearchRequestIsHandledEvent;
use F7Media\SolrStatefulSearch\Http\Protocol;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Attribute\AsEventListener;
use TYPO3\CMS\Core\Http\NormalizedParams;
use TYPO3\CMS\Core\RateLimiter\RateLimiterFactoryInterface;

/**
 * `settings.clientBudget`: at most `limit` searches per client address in `interval` seconds,
 * then 429 with `Retry-After`. Suggest requests are not counted.
 *
 * An address that is private, loopback or reserved is never limited: it is a proxy TYPO3 has not
 * been told about ([SYS][reverseProxyIP]), and one budget would be shared by every visitor.
 *
 * @internal
 */
final readonly class ClientBudgetListener
{
    public const string LIMITER_ID = 'solr-stateful-search-client-budget';

    public function __construct(
        private RateLimiterFactoryInterface $rateLimiterFactory,
        private ResponseFactoryInterface $responseFactory,
        private LoggerInterface $logger,
    ) {
    }

    #[AsEventListener('f7media/solr-stateful-search/client-budget')]
    public function __invoke(BeforeSearchRequestIsHandledEvent $event): void
    {
        if ($event->action === Protocol::ACTION_SUGGEST) {
            return;
        }

        $settings = SearchSettings::fromRequest($event->request);
        if (!$settings->clientBudgetEnabled) {
            return;
        }

        $params = $event->request->getAttribute('normalizedParams');
        $address = $params instanceof NormalizedParams ? $params->getRemoteAddress() : '';
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            $this->logger->warning('plugin.tx_solrstatefulsearch.settings.clientBudget is enabled, but the client address "{address}" is not a public one, so no request is limited. Behind a proxy, set [SYS][reverseProxyIP].', ['address' => $address]);

            return;
        }

        $limit = $this->rateLimiterFactory->createLimiter([
            'id' => self::LIMITER_ID,
            'policy' => 'sliding_window',
            'limit' => $settings->clientBudgetLimit,
            'interval' => $settings->clientBudgetInterval . ' seconds',
        ], $address)->consume();

        if (!$limit->isAccepted()) {
            $event->setResponse(
                $this->responseFactory->createResponse(429)
                    ->withHeader('Retry-After', (string)max(1, $limit->getRetryAfter()->getTimestamp() - time())),
            );
        }
    }
}

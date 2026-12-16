<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Tests\Unit\Support;

use TYPO3\CMS\Core\Session\UserSession;
use TYPO3\CMS\Frontend\Authentication\FrontendUserAuthentication;

/**
 * A frontend user with a fixed session and, optionally, a user record — without a database.
 */
final class FakeFrontendUser extends FrontendUserAuthentication
{
    private readonly UserSession $fixtureSession;

    /**
     * @param array<string, mixed> $sessionData
     * @param array<string, mixed>|null $record A user record makes the user logged in.
     */
    public function __construct(array $sessionData = [], ?array $record = null)
    {
        parent::__construct();
        $this->fixtureSession = UserSession::createNonFixated('session-id');
        $this->fixtureSession->overrideData($sessionData);
        $this->user = $record;
    }

    public function getSession(): UserSession
    {
        return $this->fixtureSession;
    }

    /**
     * @param string $type
     * @param string $key
     */
    public function getKey($type, $key): mixed
    {
        return $type === 'ses' ? $this->fixtureSession->get((string)$key) : null;
    }
}

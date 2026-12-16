<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\ViewHelpers;

use Psr\Http\Message\ServerRequestInterface;
use TYPO3\CMS\Frontend\ContentObject\ContentObjectRenderer;

/**
 * Resolves the PSR-7 request inside a ViewHelper.
 *
 * `$this->renderingContext->getRequest()` looks like the obvious way to do this and is what
 * TYPO3's own `RenderingContext` offers — but it is not on `RenderingContextInterface`, which is
 * what `AbstractViewHelper::$renderingContext` is typed as, so PHPStan rejects the call
 * (`method.notFound`) even though it works at runtime.
 *
 * `hasAttribute()` / `getAttribute()` *are* on the interface, and passing the request as an
 * attribute keyed by `ServerRequestInterface::class` is the pattern core's own ViewHelpers use
 * (see `TYPO3\CMS\Fluid\ViewHelpers\ImageViewHelper::getExceptionMessage()`). Same result, typed
 * correctly, and it survives a Fluid major version that drops the concrete method.
 *
 * No `instanceof` on the result: `getAttribute()` is declared
 * `@template T of object … @param class-string<T> … @return T`, so the returned type is already
 * `ServerRequestInterface` and a re-check is dead code PHPStan rejects. `hasAttribute()` is the
 * attribute guard needed — and it is needed, because `getAttribute()` throws when the key is absent.
 *
 * Fluid 5 types `AbstractViewHelper::$renderingContext` as nullable (it is set by the renderer,
 * not the constructor), so a ViewHelper invoked outside a render has no request either.
 *
 * @internal
 */
trait RequestAwareTrait
{
    private function resolveRequest(): ?ServerRequestInterface
    {
        $renderingContext = $this->renderingContext;

        if ($renderingContext === null || !$renderingContext->hasAttribute(ServerRequestInterface::class)) {
            return null;
        }

        return $renderingContext->getAttribute(ServerRequestInterface::class);
    }

    /**
     * The default-language tt_content uid of the plugin being rendered, 0 outside a plugin.
     *
     * Content on a translated page lives on the default-language record, and that record is also
     * where `pi_flexform` — the thing that scopes the search — is authoritative. So a translated
     * record hands back its `l10n_parent`, never its own uid.
     */
    private function pluginIdFromRequest(ServerRequestInterface $request): int
    {
        $contentObject = $request->getAttribute('currentContentObject');

        if (!$contentObject instanceof ContentObjectRenderer) {
            return 0;
        }

        $l10nParent = (int)($contentObject->data['l10n_parent'] ?? 0);

        return $l10nParent > 0 ? $l10nParent : (int)($contentObject->data['uid'] ?? 0);
    }
}

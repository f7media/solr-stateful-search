<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Permalink;

use TYPO3\CMS\Core\DataHandling\SlugHelper;
use TYPO3\CMS\Core\Utility\GeneralUtility;

/**
 * Turns one piece of text into a path-safe segment, by TYPO3's own slug rules.
 *
 * The core's SlugHelper lowercases, transliterates ("Größe" → "groesse"), and replaces whatever
 * is left over with the fallback character. It keeps letters of every script, though, and this
 * extension's permalink grammar is ASCII ({@see PermalinkKey}), so anything
 * else is stripped here: a segment is `[a-z0-9]` runs joined by single hyphens, or empty.
 *
 * A class of its own so that the text rules can be unit-tested with a stand-in; SlugHelper
 * needs the TCA schema factory, which only a functional test has.
 *
 * @internal Not final only because tests replace it with a double.
 */
class SlugSanitizer
{
    private ?SlugHelper $slugHelper = null;

    public function sanitize(string $value): string
    {
        $segment = strtolower($this->slugHelper()->sanitize($value));
        $segment = (string)preg_replace('/[^a-z0-9]+/', '-', $segment);

        return trim($segment, '-');
    }

    private function slugHelper(): SlugHelper
    {
        return $this->slugHelper ??= GeneralUtility::makeInstance(
            SlugHelper::class,
            PermalinkRepository::TABLE,
            'slug',
            ['generatorOptions' => ['fields' => []], 'fallbackCharacter' => '-'],
        );
    }
}

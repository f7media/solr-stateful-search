<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Exception;

/**
 * EXT:solr's plugin namespace was renamed, so every guard, the result cache and permalinks would
 * read an empty search state. The search page refuses to render instead.
 */
final class PluginNamespaceException extends SolrStatefulSearchException
{
}

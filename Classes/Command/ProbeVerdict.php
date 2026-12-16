<?php

declare(strict_types=1);

namespace F7Media\SolrStatefulSearch\Command;

/**
 * @internal
 */
enum ProbeVerdict
{
    case Pass;
    case Fail;
    case Skip;
}

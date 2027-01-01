<?php

namespace BCC\Core\Contracts;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read-only contract: which chain a validator page belongs to.
 *
 * bcc-search shows it on a result, so that one operator's pages on several
 * chains can be told apart. The chain is public on every validator page.
 */
interface ValidatorChainReadInterface
{
    /**
     * The chain name of each validator page, in one read for all of them.
     *
     * A page on several chains answers with the first, in the order its card
     * lists them. A page without a validator is not in the answer, and
     * neither is one that could not be read: the name is an extra, so a
     * caller leaves it out.
     *
     * @param list<int> $pageIds bounded by the caller (one page of results)
     * @return array<int, string> page id => chain name
     */
    public function chainNamesForPages(array $pageIds): array;
}

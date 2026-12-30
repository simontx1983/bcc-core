<?php

namespace BCC\Core\PeepSo;

use BCC\Core\ServiceLocator;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Adapter for PeepSo page data.
 *
 * Resolves page ownership via the PageOwnerResolverInterface contract
 * (provided by bcc-trust). Falls back to WP post author if no resolver
 * is registered.
 */
final class PeepSo
{
    /**
     * The owner (user ID) of a PeepSo page, as it is now.
     *
     * ⚠ Never kept between requests: {@see \BCC\Core\Permissions\Permissions::owns_page()}
     * decides on it, and a page changes hands in more places than this
     * plugin sees. bcc-trust's resolver remembers it for one request.
     *
     * @return int|null  Owner user ID, or null if nobody owns the page.
     */
    public static function get_page_owner(int $page_id): ?int
    {
        return ServiceLocator::resolvePageOwnerResolver()->getPageOwner($page_id) ?: null;
    }
}

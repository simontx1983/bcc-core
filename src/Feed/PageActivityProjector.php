<?php

declare(strict_types=1);

namespace BCC\Core\Feed;

use BCC\Core\Repositories\PeepSoActivityRepository;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A page-only adapter supplies already admitted, named projection parts.
 * Core never turns its private backing actor into a personal feed author.
 *
 * @phpstan-import-type ActivityRow from PeepSoActivityRepository
 * @phpstan-type PageFeedParts array{
 *   page:array{id:int,card_kind:'validator',name:string,handle:string,avatar_url:string},
 *   posted_by:array{
 *     user:array{user_id:int,handle:string,display_name:string,avatar_url:string|null}|null,
 *     role:'administrator'|'representative',role_label:string
 *   },
 *   body_links:list<array{url:string,interstitial:bool}>,
 *   body:array{text?:string,title?:string,summary?:string,published_at?:string},
 *   links:array{self:string}
 * }
 */
interface PageActivityProjector
{
    /**
     * One bounded invocation, never a per-row personal identity fallback.
     * Omitted activity IDs are refused. Viewer0 is a shared projection:
     * personal refs stay null and all body links require an interstitial.
     * Page visibility, actor safety and metadata proof belong to the adapter.
     *
     * @param list<ActivityRow> $rows at most51 page-classified rows
     * @return array<int,PageFeedParts> keyed by the requested activity ID
     */
    public function project(array $rows, int $viewerId): array;
}

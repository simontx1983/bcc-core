<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo;

if (!defined('ABSPATH')) {
    exit;
}

use BCC\Core\Feed\PostVisibilityLevel;
use BCC\Core\Repositories\UserMetaRepository;

/**
 * The member's DEFAULT POST AUDIENCE, for the writers that post on a member's
 * own profile: text and reposts, photos, GIFs.
 *
 * ⚠ ONE reader for all of them, so two kinds of post by the same member
 * cannot go out at different levels.
 *
 * The setting is stored under PeepSo's own "last used" key, which BCC's
 * profile preferences read and write as "default post audience". PeepSo also
 * writes it, after a post; {@see PeepSoAddPostGuard::around()} keeps it from
 * doing that during a BCC write, so only the member changes their choice.
 */
final class DefaultPostAudience
{
    public const META_KEY = 'peepso_last_used_post_privacy';

    /**
     * The `$extra` a writer hands to PeepSo's `add_post()`.
     *
     *  - a community post: nothing. The ROOM is the audience there (user
     *    decision, 2026-11-12), so a personal default does not apply.
     *  - the member never chose: nothing, and PeepSo uses their profile's
     *    level. Inventing a value would change every such member's next post.
     *  - a stored level: that level. A value between two levels counts as the
     *    stricter one ({@see PostVisibilityLevel::rung()}), and one that is no
     *    level at all as "only me": never more public than what was chosen.
     *  - the setting could not be read: null. ⚠ The writer must then write
     *    NOTHING and fail: "could not read" is not "never chose".
     *
     * @return array{act_access?: int}|null
     */
    public static function extraFor(int $authorId, int $groupId): ?array
    {
        if ($groupId > 0) {
            return [];
        }

        $read = UserMetaRepository::firstValuesOrUnknown([$authorId], [self::META_KEY]);
        if ($read === null) {
            return null;
        }

        $stored = trim($read[$authorId][self::META_KEY] ?? '');
        if ($stored === '' || $stored === '0') {
            return [];
        }

        return [
            'act_access' => ctype_digit($stored)
                ? PostVisibilityLevel::rung((int) $stored)
                : PostVisibilityLevel::ONLY_ME,
        ];
    }
}

<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Repositories\PeepSoHashtagRepository;
use PHPUnit\Framework\TestCase;

/**
 * The cached public trending ranking (F-168) counts only posts anyone can
 * see, and a group's privacy decides whether its posts are in that set. So
 * every write to a group's `peepso_group_privacy` meta (added, updated or
 * deleted) must drop the ranking, beside the non-open group cache it
 * depends on.
 *
 * bcc-core.php registers the listener at plugin load (WordPress hooks), which
 * the unit suite cannot boot, so this pins the wiring in its source; the
 * bust itself is driven in PublicTrendingHashtagsTest.
 */
final class TrendingCacheGroupPrivacyWiringTest extends TestCase
{
    public function testAGroupPrivacyWriteDropsTheTrendingCache(): void
    {
        $src = file_get_contents(__DIR__ . '/../bcc-core.php');
        self::assertIsString($src);
        $flat = (string) preg_replace('/\s+/', ' ', $src);

        $listener = "if (is_string(\$metaKey) && (\$metaKey === 'peepso_group_privacy' || \$metaKey === '_bcc_group_kind')) { "
            . '\BCC\Core\Repositories\PeepSoGroupRepository::bustNonOpenGroupIdsCache(); '
            . '\BCC\Core\Repositories\PeepSoHashtagRepository::bustPublicTrendingCache(); }';
        self::assertStringContainsString($listener, $flat, 'the privacy-meta listener drops the trending ranking too');

        $start = strpos($flat, '$bccBustNonOpenGroupCache = static function');
        self::assertNotFalse($start);
        self::assertSame($start + strpos(substr($flat, $start), $listener), strpos($flat, $listener), 'inside that listener');

        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            self::assertStringContainsString("add_action('{$hook}', \$bccBustNonOpenGroupCache, 10, 3);", $flat);
        }

        self::assertTrue(method_exists(PeepSoHashtagRepository::class, 'bustPublicTrendingCache'));

        // Topic Halls 3b: the deny list also holds every unpublished Hall,
        // so a group entering or leaving publish drops it (the listener's
        // behaviour is driven in GroupStatusChangeCacheBustTest).
        self::assertStringContainsString(
            "add_action('transition_post_status', [\\BCC\\Core\\Repositories\\PeepSoGroupRepository::class, 'bustOnGroupStatusChange'], 10, 3);",
            $flat
        );
    }

    /** The ranking leaves out what the feeds leave out, so these change events of bcc-trust drop it. */
    public function testAChangeInWhatTheFeedsLeaveOutDropsTheTrendingCache(): void
    {
        $src = file_get_contents(__DIR__ . '/../bcc-core.php');
        self::assertIsString($src);

        foreach (['bcc_trust_activity_visibility_changed', 'bcc_user_suspension_changed', 'bcc_public_exclusion_changed'] as $event) {
            self::assertStringContainsString(
                "\nadd_action('{$event}', [\\BCC\\Core\\Repositories\\PeepSoHashtagRepository::class, 'bustPublicTrendingCache'], 10, 0);",
                str_replace("\r\n", "\n", $src),
                $event
            );
        }
        // A profile's visibility follows with the next recount.
        self::assertStringNotContainsString("add_action('bcc_profile_visibility_changed'", $src);
    }
}

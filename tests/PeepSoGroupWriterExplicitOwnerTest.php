<?php

declare(strict_types=1);

namespace BCC\Core\PeepSo\Tests;

use BCC\Core\PeepSo\PeepSoGroupWriter;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Pure adapter controls; separate installed-SDK execution remains mandatory. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoGroupWriterExplicitOwnerTest extends TestCase
{
    protected function setUp(): void { require_once __DIR__ . '/Stubs/explicit-owner-group-stubs.php'; }

    private static function create(?callable $configure = null, int $owner = 51): array
    {
        return PeepSoGroupWriter::createClosedGroupForOwner(41, $owner, 'Example delegators', 'Example description', $configure ?? static function(int $id): bool {
            \ExplicitGroupWorld::$events[] = ['configure', $id, get_current_user_id()];
            return true;
        });
    }

    public function testVerifiedOwnerIsTheFirstPostOwnerAndOnlyMemberWhileActorNeverChanges(): void
    {
        $result = self::create();
        self::assertTrue($result['ok']);
        self::assertSame(51, \ExplicitGroupWorld::$posts[101]['post_author']);
        self::assertSame('publish', \ExplicitGroupWorld::$posts[101]['post_status']);
        self::assertSame([51 => 'member_owner'], \ExplicitGroupWorld::$members[101]);
        self::assertFalse(\ExplicitGroupWorld::$actorPromoted);
        self::assertSame(41, get_current_user_id());
        $insert = array_values(array_filter(\ExplicitGroupWorld::$events, static fn(array $e): bool => $e[0] === 'insert'))[0];
        self::assertSame(51, $insert[2]['post_author']);
        self::assertSame('draft', $insert[2]['post_status']);
        $types = array_column(\ExplicitGroupWorld::$events, 0);
        self::assertLessThan(array_search('update', $types, true), array_search('configure', $types, true));
        self::assertSame([['hook', 'peepso_action_group_create', 41]], array_values(array_filter(\ExplicitGroupWorld::$events, static fn(array $e): bool => $e[0] === 'hook')));
    }

    public function testOwnerAndTeamUseTheSameSafeCreationPath(): void
    {
        self::assertTrue(self::create(null, 41)['ok']);
        self::assertSame([41 => 'member_owner'], \ExplicitGroupWorld::$members[101]);
        self::assertFalse(\ExplicitGroupWorld::$actorPromoted);
    }

    public function testARejectedDraftConfigurationIsCompensatedOnlyWhileItsExactStateIsKnown(): void
    {
        $result = self::create(static fn(int $id): bool => false);
        self::assertFalse($result['ok']);
        self::assertFalse($result['committed']);
        self::assertSame([], \ExplicitGroupWorld::$posts);
        self::assertSame([], \ExplicitGroupWorld::$members[101]);
        self::assertNotContains('hook', array_column(\ExplicitGroupWorld::$events, 0));
    }

    public function testUnknownDraftStateIsRetainedAndNeverDeletedOrPublished(): void
    {
        \ExplicitGroupWorld::$unknownState = true;
        $result = self::create();
        self::assertFalse($result['ok']);
        self::assertTrue($result['committed']);
        self::assertSame('draft', \ExplicitGroupWorld::$posts[101]['post_status']);
        self::assertNotContains('delete', array_column(\ExplicitGroupWorld::$events, 0));
        self::assertNotContains('hook', array_column(\ExplicitGroupWorld::$events, 0));
    }

    public function testAPublishedResourceIsNeverDeletedAfterAHookFailure(): void
    {
        \ExplicitGroupWorld::$hookThrows = true;
        $result = self::create();
        self::assertFalse($result['ok']);
        self::assertTrue($result['committed']);
        self::assertSame('publish', \ExplicitGroupWorld::$posts[101]['post_status']);
        self::assertNotContains('delete', array_column(\ExplicitGroupWorld::$events, 0));
    }

    public function testAFalsePublicationResultCannotBeReportedAsCreated(): void
    {
        \ExplicitGroupWorld::$publishFails = true;
        $result = self::create();
        self::assertFalse($result['ok']);
        self::assertTrue($result['committed']);
        self::assertFalse($result['compensated']);
        self::assertNotContains('hook', array_column(\ExplicitGroupWorld::$events, 0));
        self::assertNotContains('delete', array_column(\ExplicitGroupWorld::$events, 0));
    }

    public function testAConfigurationCallbackCannotLeaveAChangedOwnerOrPromotedActorPublished(): void
    {
        $result = self::create(static function(int $id): bool {
            \ExplicitGroupWorld::$members[$id][41] = 'member_owner';
            return true;
        });
        self::assertFalse($result['ok']);
        self::assertTrue($result['committed']);
        self::assertSame('draft', \ExplicitGroupWorld::$posts[101]['post_status']);
        self::assertNotContains('delete', array_column(\ExplicitGroupWorld::$events, 0));
    }

    public function testMismatchedAuthenticatedActorIsRejectedBeforeInsertion(): void
    {
        \ExplicitGroupWorld::$actor = 42;
        self::assertFalse(self::create()['ok']);
        self::assertSame([], \ExplicitGroupWorld::$posts);
    }

    public function testUnknownInsertionIdRetainsTheResourceWithoutDestructiveGuessing(): void
    {
        \ExplicitGroupWorld::$insertThrowsAfterWrite = true;
        $result = self::create();
        self::assertSame(['ok' => false, 'group_id' => 0, 'committed' => true, 'compensated' => false], $result);
        self::assertArrayHasKey(101, \ExplicitGroupWorld::$posts);
        self::assertNotContains('delete', array_column(\ExplicitGroupWorld::$events, 0));
    }

    public function testBusyOwnerPairLockRetainsDraftWithoutAnyMembershipWrite(): void
    {
        \ExplicitGroupWorld::$lockBusy = true;
        $result = self::create();
        self::assertFalse($result['ok']);
        self::assertTrue($result['committed']);
        self::assertSame([], \ExplicitGroupWorld::$members);
        self::assertSame('draft', \ExplicitGroupWorld::$posts[101]['post_status']);
        self::assertNotContains('unlock', array_column(\ExplicitGroupWorld::$events, 0));
    }

    public function testKnownJoinFailureCanCompensateOnlyThisNewDraft(): void
    {
        \ExplicitGroupWorld::$joinFails = true;
        $result = self::create();
        self::assertFalse($result['ok']);
        self::assertFalse($result['committed']);
        self::assertTrue($result['compensated']);
        self::assertSame([], \ExplicitGroupWorld::$posts);
    }

    public function testATransientReadFaultIsNotRetriedIntoDestructiveCompensation(): void
    {
        \ExplicitGroupWorld::$unknownAt = [2];
        $result = self::create();
        self::assertFalse($result['ok']);
        self::assertTrue($result['committed']);
        self::assertFalse($result['compensated']);
        self::assertSame('draft', \ExplicitGroupWorld::$posts[101]['post_status']);
        self::assertNotContains('delete', array_column(\ExplicitGroupWorld::$events, 0));
    }

    public function testUnknownClosedPrivacyProofRetainsTheUnpublishedResource(): void
    {
        \ExplicitGroupWorld::$privacy = null;
        $result = self::create();
        self::assertFalse($result['ok']);
        self::assertTrue($result['committed']);
        self::assertSame('draft', \ExplicitGroupWorld::$posts[101]['post_status']);
        self::assertNotContains('delete', array_column(\ExplicitGroupWorld::$events, 0));
    }

    public function testFailedCompensationIsNeverReportedAsRolledBack(): void
    {
        \ExplicitGroupWorld::$deleteFails = true;
        $result = self::create(static fn(int $id): bool => false);
        self::assertFalse($result['ok']);
        self::assertTrue($result['committed']);
        self::assertFalse($result['compensated']);
        self::assertArrayHasKey(101, \ExplicitGroupWorld::$posts);
    }
}

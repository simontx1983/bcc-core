<?php

declare(strict_types=1);

namespace BCC\Core\Tests\PeepSo;

use BCC\Core\PeepSo\PeepSo;
use BCC\Core\Permissions\Permissions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * Who owns a page is the owner of this moment: a change of owner counts at the
 * next question, and nothing about it is kept for a later request.
 */
#[CoversClass(PeepSo::class)]
#[CoversClass(Permissions::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageOwnerFreshTest extends TestCase
{
    private const PAGE  = 48;
    private const ADA   = 7;
    private const BOB   = 9;

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/page-owner-stubs.php';
        \BccTestPersistentCache::reset();
        $GLOBALS['__owners'] = [];
    }

    public function testANewOwnerOwnsThePageAtOnce(): void
    {
        self::assertNull(PeepSo::get_page_owner(self::PAGE), 'nobody yet');
        self::assertFalse(Permissions::owns_page(self::PAGE, self::ADA));

        $GLOBALS['__owners'][self::PAGE] = self::ADA;

        self::assertSame(self::ADA, PeepSo::get_page_owner(self::PAGE));
        self::assertTrue(Permissions::owns_page(self::PAGE, self::ADA));
    }

    public function testAFormerOwnerOwnsNothingAnyMore(): void
    {
        $GLOBALS['__owners'][self::PAGE] = self::BOB;
        self::assertTrue(Permissions::owns_page(self::PAGE, self::BOB));

        $GLOBALS['__owners'][self::PAGE] = self::ADA;
        self::assertFalse(Permissions::owns_page(self::PAGE, self::BOB), 'the page went to somebody else');
        self::assertTrue(Permissions::owns_page(self::PAGE, self::ADA));

        unset($GLOBALS['__owners'][self::PAGE]);
        self::assertFalse(Permissions::owns_page(self::PAGE, self::ADA), 'nobody owns it now');
    }

    /** A value another version left in the cache is not used either. */
    public function testNothingIsKeptOrReadBetweenRequests(): void
    {
        $GLOBALS['__owners'][self::PAGE] = self::ADA;
        PeepSo::get_page_owner(self::PAGE);
        self::assertSame([], \BccTestPersistentCache::$store);

        \BccTestPersistentCache::$store['bcc_peepso:bcc_page_owner_' . self::PAGE] = self::BOB;
        self::assertSame(self::ADA, PeepSo::get_page_owner(self::PAGE));
    }

    public function testNobodyAndNoPageAreNeverAnOwner(): void
    {
        $GLOBALS['__current_user'] = 0;
        self::assertFalse(Permissions::owns_page(self::PAGE), 'signed out, on a page nobody owns');
        self::assertFalse(Permissions::owns_page(0, self::ADA));

        $GLOBALS['__current_user'] = self::ADA;
        $GLOBALS['__owners'][self::PAGE] = self::ADA;
        self::assertTrue(Permissions::owns_page(self::PAGE), 'without an id it is the signed-in member');
    }
}

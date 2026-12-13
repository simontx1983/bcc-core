<?php

declare(strict_types=1);

namespace BCC\Core\Tests\PageFeed;

use BCC\Core\Feed\ActivityFeedService;
use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\Feed\PageActivityProjector;
use BCC\Core\PeepSo\PeepSoGraphService;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PageFeedProjectionTest extends TestCase
{
    protected function setUp(): void { require_once __DIR__ . '/Stubs/page-feed-projection-stubs.php'; }

    public function testPageRowsReachTheProjectorBeforeAnyPersonalActorPrime(): void
    {
        $projector = $this->projector();
        $items = self::hydrate(self::service($projector), [self::row(1, 207, 41, 'page_status')], 0);
        self::assertCount(1, $items);
        self::assertSame('page', $items[0]['author_kind']);
        self::assertSame([], \PageProjectionWorld::$primedUsers);
        self::assertSame([], \PageProjectionWorld::$identityQueries);
        self::assertSame(1, $projector->calls);
    }

    public function testMissingProjectorAndMissingClassProofNeverFallBackToAPerson(): void
    {
        self::assertSame([], self::hydrate(self::service(), [self::row(1, 207, 41, 'page_status')], 0));
        $row = self::row(2, 205, 42, 'page_announcement');
        unset($row->bcc_page_class);
        self::assertSame([], self::hydrate(self::service($this->projector()), [$row], 0));
        self::assertSame([], \PageProjectionWorld::$primedUsers);
    }

    public function testMixedRowsKeepOrderAndOnlyLegacyAuthorsArePrimed(): void
    {
        $items = self::hydrate(self::service($this->projector()), [
            self::row(1, 207, 41, 'page_status'), self::row(2, 200, 23, 'personal'), self::row(3, 208, 42, 'page_announcement'),
        ], 0);
        self::assertSame(['feed_1', 'feed_2', 'feed_3'], array_column($items, 'id'));
        self::assertSame([23], \PageProjectionWorld::$primedUsers);
        self::assertSame([[23]], \PageProjectionWorld::$identityQueries);
        self::assertSame(23, $items[1]['author']['id']);
        self::assertArrayNotHasKey('author', $items[0]);
        self::assertArrayNotHasKey('author', $items[2]);
    }

    public function testUnusablePageProjectionDropsOnlyItsPageRows(): void
    {
        $projector = $this->projector();
        $projector->foreign = true;
        $items = self::hydrate(self::service($projector), [self::row(1, 207, 41, 'page_status'), self::row(2, 200, 23, 'personal')], 0);
        self::assertSame(['feed_2'], array_column($items, 'id'));
        self::assertSame([23], \PageProjectionWorld::$primedUsers);
    }

    public function testProjectorExceptionCannotPrimeOrDiscloseAPageActor(): void
    {
        $projector = $this->projector();
        $projector->throws = true;
        self::assertSame([], self::hydrate(self::service($projector), [self::row(1, 207, 41, 'page_status')], 0));
        self::assertSame([], \PageProjectionWorld::$primedUsers);
        self::assertSame([], \PageProjectionWorld::$identityQueries);
    }

    public function testMissingAndMalformedPartsDoNotDisplaceAdmittedRows(): void
    {
        $projector = $this->projector();
        $projector->partial = true;
        $items = self::hydrate(self::service($projector), [self::row(1, 207, 41, 'page_status'), self::row(3, 208, 42, 'page_announcement')], 0);
        self::assertSame(['feed_3'], array_column($items, 'id'));
        $projector->malformed = true;
        self::assertSame([], self::hydrate(self::service($projector), [self::row(1, 207, 41, 'page_status')], 0));
        self::assertSame([], \PageProjectionWorld::$primedUsers);
    }

    public function testEveryRequiredNamedPartIsValidatedBeforeProjection(): void
    {
        $invalid = [
            ['page', null], ['posted_by', null], ['body', null], ['links', null], ['body_links', null],
            ['page.id', '6.01e2'], ['page.card_kind', 'member'], ['page.name', null], ['page.handle', ''], ['page.avatar_url', null],
            ['posted_by.role', 'owner'], ['posted_by.role_label', null], ['posted_by.user', 'hidden'],
            ['posted_by.user.user_id', 0], ['posted_by.user.handle', null], ['posted_by.user.display_name', null], ['posted_by.user.avatar_url', false],
            ['body.text', null], ['links.self', '/u/private/status/1'], ['body_links.0.url', 'javascript:alert(1)'], ['body_links.0.interstitial', 0],
        ];
        foreach ($invalid as [$path, $value]) {
            $parts = self::parts(207);
            $cursor =& $parts;
            foreach (explode('.', $path) as $key) { $cursor =& $cursor[$key]; }
            $cursor = $value;
            unset($cursor);
            self::assertNull(FeedItemNormalizer::normalizePage(self::row(1, 207, 41, 'page_status'), $parts, 7), $path);
        }
        $parts = self::parts(207);
        unset($parts['posted_by']['user']);
        self::assertNull(FeedItemNormalizer::normalizePage(self::row(1, 207, 41, 'page_status'), $parts, 7));
        $parts = self::parts(207);
        $parts['body_links'][] = $parts['body_links'][0];
        self::assertNull(FeedItemNormalizer::normalizePage(self::row(1, 207, 41, 'page_status'), $parts, 7));
        $parts['body_links'] = array_fill(0, 101, ['url' => 'https://example.test/', 'interstitial' => true]);
        self::assertNull(FeedItemNormalizer::normalizePage(self::row(1, 207, 41, 'page_status'), $parts, 7));
    }

    public function testUnresolvedMismatchedAndOversizedPageBatchesNeverPrimePeople(): void
    {
        foreach (['invalid', '', 'personal', 'page_announcement'] as $class) {
            self::assertSame([], self::hydrate(self::service($this->projector()), [self::row(1, 207, 41, $class)], 0));
        }
        foreach (['0207', '207.0', '2.07e2', '207unknown', '0', '9999'] as $module) {
            $row = self::row(1, 207, 41, 'personal');
            $row->act_module_id = $module;
            self::assertSame([], self::hydrate(self::service($this->projector()), [$row], 0));
        }
        $rows = [];
        for ($i = 1; $i <= 52; ++$i) { $rows[] = self::row($i, 207, 41, 'page_status'); }
        $projector = $this->projector();
        self::assertSame([], self::hydrate(self::service($projector), $rows, 0));
        self::assertSame(0, $projector->calls);
        self::assertSame([], \PageProjectionWorld::$primedUsers);
    }

    public function testPageNormalizationUsesNamedNestedFieldsAndNoPersonalResiduals(): void
    {
        $parts = self::parts(207);
        $parts['author'] = ['handle' => 'secret'];
        $parts['body']['author_handle'] = 'secret';
        $parts['page']['email'] = 'secret';
        $parts['posted_by']['user']['email'] = 'secret';
        $parts['links']['author'] = '/u/secret';
        $item = FeedItemNormalizer::normalizePage(self::row(1, 207, 41, 'page_status'), $parts, 7);
        self::assertNotNull($item);
        self::assertSame(['for_you'], $item['scope_tags']);
        self::assertSame(['text' => 'Page text https://example.test/'], $item['body']);
        self::assertArrayNotHasKey('author', $item);
        self::assertArrayNotHasKey('author', $item['links']);
        self::assertStringNotContainsString('secret', json_encode($item, JSON_THROW_ON_ERROR));
    }

    public function testSharedPageNormalizationClampsUserAndUnrestrictedLinks(): void
    {
        $item = FeedItemNormalizer::normalizePage(self::row(1, 207, 41, 'page_status'), self::parts(207), 0);
        self::assertNotNull($item);
        self::assertNull($item['posted_by']['user']);
        self::assertTrue($item['body_links'][0]['interstitial']);
    }

    public function testAuthenticatedBylinesOnBothModulesBindOnlyThePrivateBackingActor(): void
    {
        foreach ([207 => 41, 208 => 42] as $module => $actor) {
            $row = self::row($module === 207 ? 1 : 3, $module, $actor, $module === 207 ? 'page_status' : 'page_announcement');
            $parts = self::parts($module);
            $item = FeedItemNormalizer::normalizePage($row, $parts, 7);
            self::assertNotNull($item);
            self::assertSame($actor, $item['posted_by']['user']['user_id']);
            self::assertFalse($item['body_links'][0]['interstitial']);
            self::assertArrayNotHasKey('author', $item);
            $parts['posted_by']['user']['user_id'] = $actor === 41 ? 42 : 41;
            self::assertNull(FeedItemNormalizer::normalizePage($row, $parts, 7), 'another row cannot donate a personal byline');
            self::assertNull(FeedItemNormalizer::normalizePage($row, $parts, 0), 'shared clamping is not proof of a mismatched adapter result');
        }
    }

    public function testAnnouncementBodyAndSelfLinkStayOnTheCanonicalAnnouncement(): void
    {
        $parts = self::parts(208);
        $parts['body']['body'] = 'secret full body';
        $item = FeedItemNormalizer::normalizePage(self::row(3, 208, 42, 'page_announcement'), $parts, 0);
        self::assertNotNull($item);
        self::assertSame(['title' => 'Notice', 'summary' => 'Page summary', 'published_at' => '2026-01-01T00:00:00Z'], $item['body']);
        self::assertSame('/v/example/a/103', $item['links']['self']);
        self::assertStringNotContainsString('secret', json_encode($item, JSON_THROW_ON_ERROR));
    }

    public function testPersonalNormalizerIndependentlyRefusesPageAndUnresolvedClassification(): void
    {
        foreach ([self::row(1, 207, 41, 'page_status'), self::row(2, 205, 41, 'invalid'), (object) ['act_module_id' => '205']] as $row) {
            try { FeedItemNormalizer::normalize($row, ['id' => 41]); self::fail('Page or unknown proof cannot become a person.'); }
            catch (\InvalidArgumentException) { self::assertTrue(true); }
        }
    }

    private static function service(?PageActivityProjector $projector = null): ActivityFeedService
    {
        $graph = (new ReflectionClass(PeepSoGraphService::class))->newInstanceWithoutConstructor();
        return new ActivityFeedService($graph, true, $projector);
    }
    private static function hydrate(ActivityFeedService $service, array $rows, int $viewer): array
    {
        return (new ReflectionMethod(ActivityFeedService::class, 'hydrateRows'))->invoke($service, $rows, $viewer);
    }
    private function projector(): object
    {
        return new class implements PageActivityProjector {
            public int $calls = 0;
            public bool $foreign = false;
            public bool $throws = false;
            public bool $partial = false;
            public bool $malformed = false;
            public function project(array $rows, int $viewerId): array
            {
                ++$this->calls;
                if ($this->throws) { throw new \RuntimeException('Required page facts are unavailable.'); }
                if ($this->foreign) { return [999 => PageFeedProjectionTest::parts(207)]; }
                if ($this->malformed) { return [1 => 'unreadable']; }
                $out = [];
                foreach ($rows as $row) {
                    if ($this->partial && (int) $row->act_id === 1) { continue; }
                    $out[(int) $row->act_id] = PageFeedProjectionTest::parts((int) $row->act_module_id);
                }
                return $out;
            }
        };
    }
    public static function parts(int $module): array
    {
        return ['page' => ['id' => 601, 'card_kind' => 'validator', 'name' => 'Example', 'handle' => 'example', 'avatar_url' => ''],
            'posted_by' => ['user' => ['user_id' => $module === 208 ? 42 : 41, 'handle' => 'admitted', 'display_name' => 'Admitted member', 'avatar_url' => null], 'role' => 'representative', 'role_label' => 'Representative'],
            'body_links' => [['url' => 'https://example.test/', 'interstitial' => false]],
            'body' => $module === 207 ? ['text' => 'Page text https://example.test/'] : ['title' => 'Notice', 'summary' => 'Page summary', 'published_at' => '2026-01-01T00:00:00Z'],
            'links' => ['self' => $module === 207 ? '/post/1' : '/v/example/a/103']];
    }
    private static function row(int $id, int $module, int $actor, string $class): object
    {
        return (object) ['act_id' => (string) $id, 'act_module_id' => (string) $module, 'act_user_id' => (string) $actor,
            'act_owner_id' => '0', 'act_external_id' => (string) (100 + $id), 'act_time' => '2026-01-01 00:00:00',
            'act_access' => '0', 'act_status' => 'publish', 'act_repost_id' => '0', 'bcc_page_class' => $class];
    }
}

<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\Feed\FeedItemNormalizer;
use BCC\Core\PeepSo\PeepSoMemberEraser as Eraser;
use BCC\Core\Repositories\PeepSoMemberErasureRepository as Repo;
use BCC\Core\Repositories\PeepSoMessageRepository;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * What PeepSo keeps about a deleted member goes, and nothing of anyone else goes with it.
 *
 * The statements really run: on SQLite (⚠ FAILS, not skips, in GitHub Actions without pdo_sqlite),
 * and on MySQL or MariaDB when BCC_TEST_DB_PORT is set (tables under a random prefix, dropped
 * afterwards). Ids are chosen so that a photo and a post share a number, as they do on a real site.
 */
#[CoversClass(Eraser::class)]
#[CoversClass(Repo::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoMemberEraserTest extends TestCase
{
    private const MEMBER = 41;
    private const OTHER  = 42;
    private const THIRD  = 410;

    private const POSTS   = 'peepso_activities';
    private const PEOPLE  = 'peepso_message_participants';
    private const INBOX   = 'peepso_message_recipients';
    private const PHOTOS  = 'peepso_photos';

    /** The columns the statements use; the types are the ones both engines know. */
    private const SCHEMA = [
        'users' => 'ID BIGINT',
        'posts' => "ID BIGINT, post_author BIGINT DEFAULT 0, post_type VARCHAR(20) DEFAULT 'peepso-post', post_status VARCHAR(20) DEFAULT 'publish', post_parent BIGINT DEFAULT 0, post_content VARCHAR(255) DEFAULT '', post_title VARCHAR(255) DEFAULT '', post_excerpt VARCHAR(255) DEFAULT '', post_name VARCHAR(200) DEFAULT '', post_content_filtered VARCHAR(255) DEFAULT '', guid VARCHAR(255) DEFAULT ''",
        'postmeta' => "meta_id BIGINT DEFAULT 0, post_id BIGINT, meta_key VARCHAR(255), meta_value VARCHAR(255)",
        self::POSTS => "act_id BIGINT, act_owner_id BIGINT, act_external_id BIGINT, act_module_id INT DEFAULT 1, act_ip VARCHAR(64) NOT NULL DEFAULT '', act_repost_id BIGINT NOT NULL DEFAULT 0, act_link VARCHAR(100) NULL, act_link_title VARCHAR(100) NULL, act_description VARCHAR(255) NULL, act_comment_object_id BIGINT NOT NULL DEFAULT 0",
        'peepso_activity_ranking' => 'rank_act_id BIGINT',
        self::PEOPLE => 'mpart_key BIGINT, mpart_msg_id BIGINT, mpart_user_id BIGINT, mpart_is_group INT DEFAULT 0',
        self::INBOX  => 'mrec_msg_id BIGINT, mrec_user_id BIGINT',
        self::PHOTOS => 'pho_id BIGINT, pho_owner_id BIGINT, pho_post_id BIGINT DEFAULT 0, pho_module_id INT DEFAULT 0',
        'peepso_photos_album' => 'pho_album_id BIGINT, pho_owner_id BIGINT, pho_module_id INT DEFAULT 0',
        'peepso_likes' => 'like_user_id BIGINT, like_external_id BIGINT DEFAULT 0, like_module_id INT DEFAULT 1',
        'peepso_reactions' => 'reaction_user_id BIGINT, reaction_act_id BIGINT DEFAULT 0',
        'peepso_notifications' => 'not_user_id BIGINT, not_from_user_id BIGINT DEFAULT 0, not_external_id BIGINT DEFAULT 0, not_module_id INT DEFAULT 1, not_act_id BIGINT DEFAULT 0',
        'peepso_superq_notifications' => 'last_user_id BIGINT DEFAULT 0, from_id BIGINT DEFAULT 0, actor_id BIGINT DEFAULT 0',
        'peepso_superq_mail' => 'last_user_id BIGINT DEFAULT 0, from_id BIGINT DEFAULT 0, actor_id BIGINT DEFAULT 0',
        'peepso_notifications_queue_log' => 'user_id BIGINT',
        'peepso_mail_queue' => 'mail_user_id BIGINT',
        'peepso_app_push' => '`user` BIGINT',
        'peepso_blocks' => 'blk_user_id BIGINT DEFAULT 0, blk_blocked_id BIGINT DEFAULT 0',
        'peepso_user_followers' => 'uf_active_user_id BIGINT DEFAULT 0, uf_passive_user_id BIGINT DEFAULT 0',
        'peepso_friends' => 'fnd_user_id BIGINT DEFAULT 0, fnd_friend_id BIGINT DEFAULT 0',
        'peepso_friends_cache' => 'user_id BIGINT DEFAULT 0, friend_id BIGINT DEFAULT 0',
        'peepso_friend_requests' => 'freq_user_id BIGINT DEFAULT 0, freq_friend_id BIGINT DEFAULT 0',
        'peepso_user_autofriends' => 'af_user_id BIGINT',
        'peepso_group_followers' => 'gf_user_id BIGINT',
        'peepso_page_followers' => 'pf_user_id BIGINT',
        'peepso_activity_views' => 'user_id BIGINT DEFAULT 0, act_id BIGINT DEFAULT 0',
        'peepso_activity_read' => 'user_id BIGINT DEFAULT 0, act_id BIGINT DEFAULT 0',
        'peepso_activity_followers' => 'user_id BIGINT DEFAULT 0, post_id BIGINT DEFAULT 0',
        'peepso_saved_posts' => 'user_id BIGINT DEFAULT 0, post_id BIGINT DEFAULT 0',
        'peepso_revisions' => "id BIGINT DEFAULT 0, user_id BIGINT DEFAULT 0, post_id BIGINT DEFAULT 0, content_before VARCHAR(255) DEFAULT '', content_after VARCHAR(255) DEFAULT ''",
        'peepso_polls_user_answers' => 'pu_user_id BIGINT DEFAULT 0, pu_poll_id BIGINT DEFAULT 0',
        'peepso_report' => 'rep_user_id BIGINT DEFAULT 0, rep_external_id BIGINT DEFAULT 0, rep_module_id INT DEFAULT 1',
        'peepso_gdpr_request_data' => 'request_user_id BIGINT',
        'peepso_users' => "usr_id BIGINT, usr_role VARCHAR(20) DEFAULT 'member'",
        'peepso_search_ranking' => 'user_id BIGINT',
        'peepso_brute_force_attempts_logs' => 'attempts_username VARCHAR(255)',
        'peepso_group_members' => "gm_group_id BIGINT, gm_user_id BIGINT, gm_user_status VARCHAR(20) DEFAULT 'member', gm_invited_by_id BIGINT NULL, gm_accepted_by_id BIGINT NULL",
        'peepso_page_members' => "pm_page_id BIGINT, pm_user_id BIGINT, pm_user_status VARCHAR(20) DEFAULT 'member', pm_invited_by_id BIGINT NULL, pm_accepted_by_id BIGINT NULL",
    ];

    private ?PDO $pdo = null;
    private PdoWpdb $db;
    private string $prefix = '';
    private string $files = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/member-eraser-stubs.php';
        $GLOBALS['__me_lookup_fails'] = false;
        $GLOBALS['__me_undeletable']  = [];
        $GLOBALS['__me_meta_fails']   = false;
        $GLOBALS['__me_seen']         = [];
        $GLOBALS['__me_cleaned']      = [];

        $this->pdo    = $this->connect();
        $this->prefix = 'me' . bin2hex(random_bytes(3)) . '_';
        $charset      = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' DEFAULT CHARSET=utf8mb4';
        foreach (self::SCHEMA as $table => $columns) {
            $this->pdo->exec("CREATE TABLE {$this->prefix}{$table} ({$columns}){$charset}");
        }
        $this->db        = new PdoWpdb($this->pdo, $this->prefix);
        $GLOBALS['wpdb'] = $this->db;

        // Every test runs in its own process, so the constant is this test's own.
        $this->files = str_replace('\\', '/', (string) realpath(sys_get_temp_dir())) . '/bcc-' . $this->prefix;
        mkdir($this->files . '/peepso/personaldata', 0777, true);
        define('WP_CONTENT_DIR', $this->files);

        // The member is gone; the other two are there. 410 starts with the same digits as 41.
        foreach ([self::OTHER, self::THIRD] as $id) {
            $this->add('users', ['ID' => $id]);
            $this->add('peepso_users', ['usr_id' => $id]);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::SCHEMA) as $table) {
            $this->pdo?->exec("DROP TABLE IF EXISTS {$this->prefix}{$table}");
        }
        $this->pdo = null;
        if ($this->files !== '' && is_dir($this->files)) {
            $inside = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->files, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($inside as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($this->files);
        }
    }

    // ── When nothing may be touched ──────────────────────────────────────

    /** @return array<string, array{int, bool, string}> */
    public static function refusals(): array
    {
        return [
            'id 0 (it means "deleted member")' => [0, false, Eraser::STEP_MESSAGES],
            'a negative id'                    => [-41, false, Eraser::STEP_POSTS],
            'a member who still has an account' => [self::OTHER, false, Eraser::STEP_OWN_ROWS],
            'an account lookup that failed'    => [self::MEMBER, true, Eraser::STEP_MESSAGES],
            'hiding a member who still has an account' => [self::THIRD, false, Eraser::STEP_HIDE],
            'hiding, and a lookup that failed' => [self::MEMBER, true, Eraser::STEP_HIDE],
            'mentions of a member who still has an account' => [self::OTHER, false, Eraser::STEP_MENTIONS],
            'mentions, and a lookup that failed'            => [self::MEMBER, true, Eraser::STEP_MENTIONS],
            'exports, and a lookup that failed'             => [self::MEMBER, true, Eraser::STEP_EXPORTS],
            'a step that does not exist'       => [self::MEMBER, false, 'everything'],
        ];
    }

    #[DataProvider('refusals')]
    public function testItRefusesAndTouchesNothing(int $userId, bool $lookupFails, string $step): void
    {
        $this->message(100, 0, 0, 'an erased message');
        $this->message(101, self::OTHER, 100, 'other');
        $this->message(102, self::MEMBER, 100, 'member');
        $this->add('peepso_likes', ['like_user_id' => self::OTHER]);
        $this->post(200, self::THIRD, '@peepso_user_41(Gone) and @peepso_user_42(Here)');
        $this->post(201, self::MEMBER, 'member');
        $this->export(self::MEMBER);
        $this->add('peepso_gdpr_request_data', ['request_user_id' => self::MEMBER]);
        $before = $this->dump();
        $GLOBALS['__me_lookup_fails'] = $lookupFails;

        self::assertSame(Eraser::REFUSED, Eraser::run($step, $userId));

        self::assertSame($before, $this->dump());
        self::assertFileExists($this->files . '/peepso/personaldata/41/export.zip');
    }

    /** Author 0, participant 0 and `act_repost_id` 0 all exist, so a statement built with 0 would find rows. */
    public function testTheRepositoryNeverActsOnIdZero(): void
    {
        $this->message(100, 0, 0, 'erased');
        $this->post(200, 0, 'nobody');
        $this->activity(1, 0, 200);
        $this->activity(2, 0, 200, ['act_module_id' => 209]);
        $this->thread(100, [0, self::OTHER]);
        $this->add('posts', ['ID' => 300, 'post_type' => 'peepso-page', 'post_author' => 0]);
        $this->add('peepso_page_members', ['pm_page_id' => 300, 'pm_user_id' => 0]);
        $this->add(self::PHOTOS, ['pho_id' => 0, 'pho_owner_id' => 0]);
        $this->add('peepso_likes', ['like_user_id' => 0]);
        $this->post(400, self::OTHER, '@peepso_user_10(Ten)');
        $before = $this->dump();

        self::assertSame([], Repo::postIdsBy(0, [Repo::TYPE_MESSAGE, Repo::TYPE_POST], 9));
        self::assertSame([], Repo::visiblePostIdsBy(0, 9));
        self::assertSame(0, Repo::hidePosts([200], 0));
        self::assertSame([], Repo::activitiesOf([200], 0));
        self::assertSame([], Repo::plainRepostsOf([0], 9));
        self::assertSame([], Repo::profilePostsOn(0, 9));
        self::assertSame([], Repo::threadsOf(0, 9));
        self::assertSame([], Repo::threadsWithSomeoneLeft([0]));
        self::assertSame([], Repo::threadPostIds(0, 9));
        self::assertSame([], Repo::photoIdsOf(0, 9));
        self::assertSame([], Repo::photoIdsOfPosts([200], 0));
        self::assertSame(0, Repo::forgetInviter(Repo::GROUPS, 0));
        self::assertTrue(Repo::deleteRowsOnProfile(0));
        self::assertSame([], Repo::photoActivitiesOf([200], 0));
        self::assertSame([], Repo::ownedIds(Repo::PAGES, 0, 9));
        self::assertSame([], Repo::membershipsOf(Repo::PAGES, 0, 9));
        self::assertNull(Repo::countWithout(Repo::PAGES, 300, 0, ''));
        self::assertSame(0, Repo::blankMessages([100], 0));
        self::assertSame(0, Repo::clearOwner(Repo::PAGES, [300], 0));
        self::assertSame(0, Repo::deleteMemberships(Repo::PAGES, [0, 300], 0));
        self::assertSame(0, Repo::deleteOwnRows('peepso_likes', 'like_user_id', 0));
        self::assertSame(0, Repo::deleteAlbumsOf(0));
        self::assertSame(0, Repo::deleteThreadParticipants(0));
        self::assertSame([], Repo::textsThatMayMention('posts', 0, 0, 9));
        self::assertCount(1, (array) Repo::textsThatMayMention('posts', 10, 0, 9), 'there is one to find');
        self::assertFalse(Repo::replaceTexts('posts', 0, ['post_content' => ''], ['post_content' => 'x']));
        foreach ([[], [0], [-1]] as $none) {
            self::assertSame(0, Repo::hidePosts($none, self::OTHER));
            self::assertSame(0, Repo::blankActivities($none));
            self::assertSame(0, Repo::deleteActivities($none));
            self::assertSame(0, Repo::deletePostMeta($none));
            self::assertSame(0, Repo::deleteMessageActivities($none));
            self::assertSame(0, Repo::deleteInboxRowsOf($none));
            self::assertSame(0, Repo::deletePhotos($none));
            self::assertSame(0, Repo::leaveThreads($none, true));
            self::assertSame(0, Repo::leaveThreads($none, false));
            self::assertTrue(Repo::deleteAttachedRows($none, $none));
            self::assertTrue(Repo::deleteRowsOnPhotos($none));
            self::assertSame(0, Repo::clearIpOfPhotoRows($none, true));
        }

        self::assertSame($before, $this->dump());
    }

    // ── Out of sight ─────────────────────────────────────────────────────

    /** Whatever its status was: a draft and a post waiting for approval can be seen by someone too. */
    public function testEverythingTheyWroteIsHiddenAndNothingElseChanges(): void
    {
        $this->post(200, self::MEMBER, 'post');
        $this->post(201, self::MEMBER, 'comment', Repo::TYPE_COMMENT);
        $this->post(202, self::MEMBER, 'draft', Repo::TYPE_POST, 'draft');
        $this->post(203, self::MEMBER, 'waiting', Repo::TYPE_POST, 'pending');
        $this->post(204, self::MEMBER, 'own delete', Repo::TYPE_POST, 'trash');
        $this->post(300, self::OTHER, 'post');
        $this->post(301, self::THIRD, 'comment', Repo::TYPE_COMMENT);
        $this->message(400, self::MEMBER, 0, 'message');
        $this->post(500, self::MEMBER, 'community', 'peepso-group');
        $this->post(501, self::MEMBER, 'page', 'peepso-page');
        $before = $this->dump();

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_HIDE, self::MEMBER));

        foreach ($before['posts'] as &$row) {
            if ((int) $row['ID'] < 300) {
                $row['post_status'] = 'trash';
            }
        }
        unset($row);
        self::assertSame($before, $this->dump());
        self::assertSame([203, 202, 201, 200], $GLOBALS['__me_cleaned'], 'the stored copies of what changed, and no other');
    }

    /** The write asks again whose it is and what it is, and does not rely on the list it is given. */
    public function testHidingNeverTouchesAnothersPostOrACommunity(): void
    {
        $this->post(200, self::MEMBER, 'post');
        $this->post(300, self::OTHER, 'post');
        $this->post(500, self::MEMBER, 'community', 'peepso-group');

        self::assertSame(1, Repo::hidePosts([200, 300, 500], self::MEMBER));

        self::assertSame(['200'], array_map('strval', array_column($this->rows('posts', "post_status = 'trash'"), 'ID')));
    }

    public function testManyPostsAreHiddenNewestFirstByCallingAgain(): void
    {
        for ($id = 1000; $id < 1201; $id++) {
            $this->post($id, self::MEMBER, 'post');
        }

        self::assertSame(Eraser::MORE, Eraser::run(Eraser::STEP_HIDE, self::MEMBER));
        self::assertSame(['1000'], array_map('strval', array_column($this->rows('posts', "post_status <> 'trash'"), 'ID')));
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_HIDE, self::MEMBER));
        self::assertSame([], $this->rows('posts', "post_status <> 'trash'"));
    }

    /** Hiding is only the first step: the posts step still finds and removes all of it. */
    public function testHiddenPostsAreStillErased(): void
    {
        self::assertSame(Eraser::STEP_HIDE, Eraser::STEPS[0]);
        $this->fullMember();

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_HIDE, self::MEMBER));
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));

        self::assertSame([], $this->rows('posts', 'post_author = ' . self::MEMBER . " AND post_type IN ('peepso-post', 'peepso-comment')"));
    }

    // ── Posts on a profile ───────────────────────────────────────────────

    /** On these rows, and only on these, the owner column says whose profile the post is on. */
    public function testWhatOthersWroteOnTheMembersProfileGoesAndNothingElseOfThem(): void
    {
        $this->post(200, self::OTHER, 'on this profile');
        $this->activity(20, self::MEMBER, 200, ['act_module_id' => 209]);
        $this->add('postmeta', ['post_id' => 200, 'meta_key' => 'k', 'meta_value' => 'v']);
        $this->add('peepso_reactions', ['reaction_user_id' => self::THIRD, 'reaction_act_id' => 20]);
        $this->add('peepso_report', ['rep_user_id' => self::THIRD, 'rep_external_id' => 200, 'rep_module_id' => 209]);
        $this->post(201, self::OTHER, 'on another profile');
        $this->activity(21, self::THIRD, 201, ['act_module_id' => 209]);
        $this->post(202, self::OTHER, 'an ordinary post');
        $this->activity(22, self::OTHER, 202);
        $this->post(203, self::OTHER, 'their comment on a post of the member', Repo::TYPE_COMMENT);
        $this->activity(23, self::MEMBER, 203, ['act_comment_object_id' => 900]);
        $this->add('posts', ['ID' => 204, 'post_type' => 'peepso-page', 'post_author' => self::OTHER]);
        $this->activity(24, self::MEMBER, 204, ['act_module_id' => 209]);
        $this->post(205, self::OTHER, 'an old post of theirs with the member as its owner, of another kind');
        $this->activity(25, self::MEMBER, 205);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_ON_PROFILE, self::MEMBER));

        self::assertSame(['201', '202', '203', '204', '205'], $this->column('posts', 'ID'), 'a page is never deleted, whatever a row says');
        self::assertSame(['21', '22', '23', '24', '25'], $this->column(self::POSTS, 'act_id'));
        foreach (['postmeta', 'peepso_reactions', 'peepso_report'] as $table) {
            self::assertSame([], $this->rows($table), $table);
        }
        self::assertSame([20], $GLOBALS['__me_seen'][200], 'WordPress\'s delete hooks can still look the activity up');
    }

    /** The row is on someone else's wall, so only the module says that its number is a post's. */
    public function testWhatTheMemberWroteOnAnotherProfileGoesWithItsRow(): void
    {
        $this->post(200, self::MEMBER, 'mine, on their profile');
        $this->activity(20, self::OTHER, 200, ['act_module_id' => 209]);
        $this->add('peepso_report', ['rep_user_id' => self::THIRD, 'rep_external_id' => 200, 'rep_module_id' => 209]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));

        self::assertSame([], $this->rows('posts'));
        self::assertSame([], $this->rows(self::POSTS));
        self::assertSame([], $this->rows('peepso_report'));
    }

    public function testManyPostsOnAProfileAreDoneInSteps(): void
    {
        for ($i = 0; $i < 51; $i++) {
            $this->post(1000 + $i, self::OTHER, 'theirs');
            $this->activity(100 + $i, self::MEMBER, 1000 + $i, ['act_module_id' => 209]);
        }

        self::assertSame(Eraser::MORE, Eraser::run(Eraser::STEP_ON_PROFILE, self::MEMBER));
        self::assertCount(1, $this->rows('posts'));
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_ON_PROFILE, self::MEMBER));
        self::assertSame([], $this->rows('posts'));
        self::assertSame([], $this->rows(self::POSTS));
    }

    /** A post that stays keeps its row, so it is found again; a row whose post is gone is found too. */
    public function testAPostOnAProfileThatCannotBeDeletedIsAFailureAndTheNextRunFinishesIt(): void
    {
        $this->post(200, self::OTHER, 'theirs');
        $this->activity(20, self::MEMBER, 200, ['act_module_id' => 209]);
        $this->activity(21, self::MEMBER, 201, ['act_module_id' => 209]);
        $GLOBALS['__me_undeletable'] = [200];

        self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_ON_PROFILE, self::MEMBER));
        self::assertSame(['20'], $this->column(self::POSTS, 'act_id'));

        $GLOBALS['__me_undeletable'] = [];
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_ON_PROFILE, self::MEMBER));
        self::assertSame([], $this->rows(self::POSTS));
        self::assertSame([], $this->rows('posts'));
    }

    /** A kind added to the feeds or to the kinds without credit must be known here too. Photos have a rule of their own. */
    public function testEveryKindOfPostWeWriteIsKnownHere(): void
    {
        $known = array_map('intval', explode(',', (string) (new \ReflectionClassConstant(Repo::class, 'POST_MODULES'))->getValue()));
        $ours  = array_diff([...FeedItemNormalizer::publicFeedModuleIds(), ...FeedItemNormalizer::NON_CONTRIBUTING_MODULE_IDS], [4]);

        self::assertSame([], array_values(array_diff($ours, $known)));
        self::assertNotContains(4, $known);
    }

    // ── Private messages ─────────────────────────────────────────────────

    public function testAMessageLosesItsTextItsAuthorAndItsIpButKeepsItsPlace(): void
    {
        $this->thread(100, [self::MEMBER, self::OTHER]);
        $this->message(100, self::MEMBER, 0, 'first secret');
        $this->message(101, self::OTHER, 100, 'their answer');
        $this->message(102, self::MEMBER, 100, 'second secret');
        $this->add('postmeta', ['post_id' => 102, 'meta_key' => 'peepso_media', 'meta_value' => 'secret link']);
        $this->add('postmeta', ['post_id' => 101, 'meta_key' => 'peepso_media', 'meta_value' => 'theirs']);
        $this->activity(50, self::OTHER, 102, ['act_module_id' => 4]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MESSAGES, self::MEMBER));

        foreach ([100 => 0, 102 => 100] as $id => $parent) {
            $row = $this->rows('posts', "ID = {$id}")[0];
            self::assertSame('0', (string) $row['post_author']);
            self::assertSame((string) $parent, (string) $row['post_parent']);
            self::assertSame('publish', $row['post_status'], 'the thread and inbox reads need it');
            foreach (['post_content', 'post_title', 'post_excerpt', 'post_name', 'post_content_filtered', 'guid'] as $column) {
                self::assertSame('', $row[$column], $column);
            }
        }
        self::assertSame('their answer', $this->rows('posts', 'ID = 101')[0]['post_content']);
        self::assertSame(['theirs'], array_column($this->rows('postmeta'), 'meta_value'));
        self::assertSame(['50', '1101'], $this->column(self::POSTS, 'act_id'), 'the other member\'s message, and a photo with the same number');
        self::assertEqualsCanonicalizing([100, 102], $GLOBALS['__me_cleaned']);
    }

    public function testInAOneToOneThreadThePlaceStaysAndInAGroupItGoes(): void
    {
        $this->thread(100, [self::MEMBER, self::OTHER]);
        $this->thread(200, [self::MEMBER, self::OTHER, self::THIRD], true);
        $this->thread(300, [self::OTHER, self::THIRD]);
        $this->message(200, self::MEMBER, 0, 'group');

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_THREADS, self::MEMBER));

        self::assertSame([0, self::OTHER], $this->people(100));
        self::assertSame([self::OTHER, self::THIRD], $this->people(200));
        self::assertSame([self::OTHER, self::THIRD], $this->people(300));
        self::assertCount(1, $this->rows('posts', 'ID = 200'), 'the group goes on');
    }

    public function testOnlyAOneToOneThreadSaysThatTheOtherMemberIsGone(): void
    {
        $this->thread(100, [0, self::OTHER]);
        $this->thread(200, [0, self::OTHER], true);
        $this->thread(300, [self::OTHER, self::THIRD]);

        self::assertSame([100], PeepSoMessageRepository::conversationsWithDeletedPeerOrUnknown([100, 200, 300, 0, -1]));
        self::assertSame([], PeepSoMessageRepository::conversationsWithDeletedPeerOrUnknown([0]));
        self::assertSame([100], PeepSoMessageRepository::conversationsWithDeletedPeerOrUnknown([...range(1000, 1120), 100]), 'also the last one of a long list');

        $this->db->failOn = '/peepso_message_participants/';
        self::assertNull(PeepSoMessageRepository::conversationsWithDeletedPeerOrUnknown([100]), 'a failed read is not "still here"');
    }

    public function testAGroupIsAGroupHoweverFewAreLeft(): void
    {
        $this->thread(100, [self::OTHER, self::THIRD], true);
        $this->thread(200, [0, self::OTHER], true);
        $this->thread(300, [self::OTHER, self::THIRD]);
        $this->thread(400, [0, self::OTHER]);

        self::assertEqualsCanonicalizing([100, 200], PeepSoMessageRepository::groupConversationsOrUnknown([100, 200, 300, 400, 0, -1]));
        self::assertSame([], PeepSoMessageRepository::groupConversationsOrUnknown([]));
        self::assertSame([100], PeepSoMessageRepository::groupConversationsOrUnknown([...range(1000, 1120), 100]), 'also the last one of a long list');

        $this->db->failOn = '/peepso_message_participants/';
        self::assertNull(PeepSoMessageRepository::groupConversationsOrUnknown([100]), 'a failed read is not "no group"');
    }

    public function testAThreadWithNobodyLeftGoesAsAWhole(): void
    {
        // 43 has no account either, although a participant row still names it.
        $this->thread(100, [self::MEMBER, 43]);
        $this->message(100, self::MEMBER, 0, 'one');
        $this->message(101, 43, 100, 'two');
        $this->message(102, self::MEMBER, 100, 'left', Repo::TYPE_NOTICE);
        // This one left the thread earlier and still has an account. The coordinator's rule: it goes too.
        $this->message(103, self::OTHER, 100, 'three');
        $this->thread(200, [self::MEMBER, 0]);
        $this->message(200, 0, 0, '');
        $this->thread(300, [self::OTHER, self::THIRD]);
        $this->message(300, self::OTHER, 0, 'stays');

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_THREADS, self::MEMBER));

        self::assertSame(['300'], $this->column('posts', 'ID'));
        self::assertSame(['1300'], $this->column(self::POSTS, 'act_id'));
        self::assertSame(['300'], array_values(array_unique($this->column(self::INBOX, 'mrec_msg_id'))));
        self::assertSame(['300'], array_values(array_unique($this->column(self::PEOPLE, 'mpart_msg_id'))));
    }

    public function testALongThreadWithNobodyLeftIsFinishedByCallingAgain(): void
    {
        $this->thread(1000, [self::MEMBER, 43]);
        for ($id = 1000; $id < 1060; $id++) {
            $this->message($id, self::MEMBER, $id === 1000 ? 0 : 1000, 'text');
        }

        self::assertSame(Eraser::MORE, Eraser::run(Eraser::STEP_THREADS, self::MEMBER));
        self::assertCount(1, $this->rows('posts', 'ID = 1000'), 'the first message goes last');
        self::assertSame([self::MEMBER, 43], $this->people(1000), 'still there, so the next run finds the thread');

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_THREADS, self::MEMBER));
        self::assertSame([], $this->rows('posts'));
        self::assertSame([], $this->rows(self::PEOPLE));
    }

    public function testJoinedAndLeftLinesGoWithTheirInboxRows(): void
    {
        $this->message(100, self::OTHER, 0, 'stays');
        $this->message(101, self::MEMBER, 100, 'left', Repo::TYPE_NOTICE);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_NOTICES, self::MEMBER));

        self::assertSame(['100'], $this->column('posts', 'ID'));
        self::assertSame(['100'], array_values(array_unique($this->column(self::INBOX, 'mrec_msg_id'))));
    }

    // ── Posts and comments ───────────────────────────────────────────────

    /** PeepSo stores the post OWNER's id on every comment, so that column does not say who wrote it. */
    public function testPostsAndCommentsAreFoundByTheirWriterNotByTheWall(): void
    {
        $this->post(200, self::MEMBER, 'my post');
        $this->activity(20, self::MEMBER, 200);
        $this->post(201, self::OTHER, 'comment by another member', Repo::TYPE_COMMENT);
        $this->activity(21, self::MEMBER, 201, ['act_comment_object_id' => 200]);
        $this->post(202, self::OTHER, 'their post');
        $this->activity(22, self::OTHER, 202);
        $this->post(203, self::MEMBER, 'my comment', Repo::TYPE_COMMENT);
        $this->activity(23, self::OTHER, 203, ['act_comment_object_id' => 202]);
        $this->post(204, self::MEMBER, 'my draft', Repo::TYPE_POST, 'draft');
        $this->add('postmeta', ['post_id' => 200, 'meta_key' => 'k', 'meta_value' => 'v']);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));

        self::assertSame(['201', '202'], $this->column('posts', 'ID'));
        self::assertSame(['21', '22'], $this->column(self::POSTS, 'act_id'));
        self::assertSame([], $this->rows('postmeta'));
        self::assertSame([20], $GLOBALS['__me_seen'][200], 'WordPress\'s delete hooks can still look the activity up');
    }

    public function testPlainRepostsGoAndQuotesStay(): void
    {
        $this->post(200, self::MEMBER, 'original');
        $this->activity(20, self::MEMBER, 200);
        $this->post(201, self::OTHER, '');
        $this->activity(21, self::OTHER, 201, ['act_repost_id' => 20]);
        $this->post(202, self::OTHER, 'my own words about it');
        $this->activity(22, self::OTHER, 202, ['act_repost_id' => 20]);
        $this->post(203, self::OTHER, '');
        $this->activity(23, self::OTHER, 203, ['act_repost_id' => 99]);
        $this->post(204, self::OTHER, 'an ordinary post');
        $this->activity(24, self::OTHER, 204);
        // A photo that has the number of the empty post 203.
        $this->activity(25, self::OTHER, 203, ['act_module_id' => 4, 'act_repost_id' => 20]);
        $this->add('peepso_reactions', ['reaction_user_id' => self::THIRD, 'reaction_act_id' => 21]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));

        self::assertSame(['202', '203', '204'], $this->column('posts', 'ID'));
        self::assertSame(['22', '23', '24', '25'], $this->column(self::POSTS, 'act_id'));
        self::assertSame([], $this->rows('peepso_reactions'));
    }

    public function testWhatOthersLeftOnAnErasedPostGoesAndTheirOtherRowsStay(): void
    {
        $this->post(200, self::MEMBER, 'mine');
        $this->activity(20, self::MEMBER, 200);
        $this->post(202, self::OTHER, 'theirs');
        $this->activity(22, self::OTHER, 202);
        foreach ([[20, 200], [22, 202]] as [$act, $post]) {
            $this->add('peepso_activity_ranking', ['rank_act_id' => $act]);
            $this->add('peepso_activity_views', ['user_id' => self::THIRD, 'act_id' => $act]);
            $this->add('peepso_activity_read', ['user_id' => self::THIRD, 'act_id' => $act]);
            $this->add('peepso_reactions', ['reaction_user_id' => self::THIRD, 'reaction_act_id' => $act]);
            $this->add('peepso_notifications', ['not_user_id' => self::THIRD, 'not_act_id' => $act, 'not_module_id' => 6]);
            $this->add('peepso_notifications', ['not_user_id' => self::THIRD, 'not_external_id' => $post]);
            $this->add('peepso_activity_followers', ['user_id' => self::THIRD, 'post_id' => $post]);
            $this->add('peepso_saved_posts', ['user_id' => self::THIRD, 'post_id' => $act]);
            $this->add('peepso_revisions', ['user_id' => self::THIRD, 'post_id' => $post]);
            $this->add('peepso_polls_user_answers', ['pu_user_id' => self::THIRD, 'pu_poll_id' => $post]);
            $this->add('peepso_likes', ['like_user_id' => self::THIRD, 'like_external_id' => $post]);
            $this->add('peepso_report', ['rep_user_id' => self::THIRD, 'rep_external_id' => $post]);
        }

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));

        self::assertSame(['22'], $this->column('peepso_activity_ranking', 'rank_act_id'));
        self::assertSame(['22'], $this->column('peepso_activity_views', 'act_id'));
        self::assertSame(['22'], $this->column('peepso_activity_read', 'act_id'));
        self::assertSame(['22'], $this->column('peepso_reactions', 'reaction_act_id'));
        self::assertCount(2, $this->rows('peepso_notifications'));
        self::assertSame(['202'], $this->column('peepso_activity_followers', 'post_id'));
        self::assertSame(['22'], $this->column('peepso_saved_posts', 'post_id'));
        self::assertSame(['202'], $this->column('peepso_revisions', 'post_id'));
        self::assertSame(['202'], $this->column('peepso_polls_user_answers', 'pu_poll_id'));
        self::assertSame(['202'], $this->column('peepso_report', 'rep_external_id'));
        self::assertSame(['202'], $this->column('peepso_likes', 'like_external_id'));
    }

    /** A photo's activity row holds the photo's number where a post's row holds the post's. */
    public function testAnotherMembersPhotoWithTheSameNumberAsAPostStays(): void
    {
        $this->post(7, self::MEMBER, 'mine');
        $this->activity(20, self::MEMBER, 7);
        $this->add(self::PHOTOS, ['pho_id' => 7, 'pho_owner_id' => self::OTHER]);
        $this->activity(21, self::OTHER, 7, ['act_module_id' => 4, 'act_ip' => '10.0.0.2']);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));

        $left = $this->rows(self::POSTS);
        self::assertCount(1, $left);
        self::assertSame(['21', '10.0.0.2'], [(string) $left[0]['act_id'], $left[0]['act_ip']]);
    }

    public function testAPostThatCannotBeDeletedIsAFailureAndTheNextRunFinishesIt(): void
    {
        $this->post(200, self::MEMBER, 'stuck');
        $this->activity(20, self::MEMBER, 200, ['act_link' => 'https://example.test', 'act_link_title' => 't', 'act_description' => 'd']);
        $this->post(201, self::MEMBER, 'fine');
        $this->activity(21, self::MEMBER, 201);
        $GLOBALS['__me_undeletable'] = [200];

        self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));

        self::assertSame(['200'], $this->column('posts', 'ID'));
        $left = $this->rows(self::POSTS);
        self::assertSame(['20'], array_map('strval', array_column($left, 'act_id')));
        self::assertSame(['', null, null, null], [$left[0]['act_ip'], $left[0]['act_link'], $left[0]['act_link_title'], $left[0]['act_description']]);

        $GLOBALS['__me_undeletable'] = [];
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));
        self::assertSame([], $this->rows('posts'));
        self::assertSame([], $this->rows(self::POSTS));
    }

    public function testManyPostsAreDoneInSteps(): void
    {
        for ($id = 1; $id <= 60; $id++) {
            $this->post($id, self::MEMBER, 'text');
            $this->activity(1000 + $id, self::MEMBER, $id);
        }

        self::assertSame(Eraser::MORE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));
        self::assertCount(10, $this->rows('posts'));
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));
        self::assertSame([], $this->rows('posts'));
        self::assertSame([], $this->rows(self::POSTS));
    }

    public function testMoreRepostsThanOneBatchKeepTheOriginalUntilTheyAreGone(): void
    {
        $this->post(1, self::MEMBER, 'original');
        $this->activity(1, self::MEMBER, 1);
        for ($id = 2; $id <= 56; $id++) {
            $this->post($id, self::OTHER, '');
            $this->activity($id, self::OTHER, $id, ['act_repost_id' => 1]);
        }

        self::assertSame(Eraser::MORE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));
        self::assertCount(1, $this->rows('posts', 'ID = 1'));
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));
        self::assertSame([], $this->rows('posts'));
        self::assertSame([], $this->rows(self::POSTS));
    }

    // ── Photos ───────────────────────────────────────────────────────────

    public function testPhotosWaitForThePostsAndThenGoWithTheirRows(): void
    {
        $this->post(200, self::MEMBER, 'photo post');
        $this->activity(20, self::MEMBER, 200, ['act_module_id' => 4]);
        $this->add(self::PHOTOS, ['pho_id' => 7, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 200]);
        $this->activity(21, self::MEMBER, 7, ['act_module_id' => 4]);
        $this->add(self::PHOTOS, ['pho_id' => 8, 'pho_owner_id' => self::OTHER]);
        $this->activity(22, self::OTHER, 8, ['act_module_id' => 4]);
        // A photo whose post is long gone.
        $this->add(self::PHOTOS, ['pho_id' => 9, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
        $this->activity(23, self::OTHER, 9, ['act_module_id' => 4]);
        $this->add('peepso_activity_views', ['user_id' => self::THIRD, 'act_id' => 21]);
        $this->add('peepso_activity_views', ['user_id' => self::THIRD, 'act_id' => 23]);
        $this->add('peepso_photos_album', ['pho_album_id' => 1, 'pho_owner_id' => self::MEMBER]);
        $this->add('peepso_photos_album', ['pho_album_id' => 2, 'pho_owner_id' => self::OTHER]);

        self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_PHOTOS, self::MEMBER));
        self::assertCount(3, $this->rows(self::PHOTOS), 'the files of the post are found through its photo rows');

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));
        self::assertSame(['22', '23'], $this->column(self::POSTS, 'act_id'), 'the rows of a photo that goes with its post');
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_PHOTOS, self::MEMBER));

        self::assertSame(['8'], $this->column(self::PHOTOS, 'pho_id'));
        self::assertSame(['22'], $this->column(self::POSTS, 'act_id'));
        self::assertSame(['2'], $this->column('peepso_photos_album', 'pho_album_id'));
        self::assertSame([], $this->rows('peepso_activity_views'));
    }

    // ── One number, two things ───────────────────────────────────────────

    /** On this member's wall, where the wall's owner says nothing about who posted. */
    public function testAnotherMembersPhotoOnThisWallStays(): void
    {
        $this->post(7, self::MEMBER, 'mine');
        $this->activity(20, self::MEMBER, 7);
        $this->post(300, self::OTHER, 'their photo post');
        $this->activity(30, self::MEMBER, 300, ['act_module_id' => 4]);
        $this->add(self::PHOTOS, ['pho_id' => 7, 'pho_owner_id' => self::OTHER, 'pho_post_id' => 300]);
        $this->activity(31, self::MEMBER, 7, ['act_module_id' => 4]);

        $this->runEverything();

        self::assertSame(['30' => '10.0.0.41', '31' => '10.0.0.41'], $this->ips());
        self::assertSame(['7'], $this->column(self::PHOTOS, 'pho_id'));
    }

    /** PeepSo puts the wall's owner on a photo post and on its photos. */
    public function testThisMembersPhotoPostOnAnotherWallGoes(): void
    {
        $this->post(200, self::MEMBER, 'photo post');
        $this->activity(20, self::OTHER, 200, ['act_module_id' => 4]);
        $this->add(self::PHOTOS, ['pho_id' => 7, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 200]);
        $this->activity(21, self::OTHER, 7, ['act_module_id' => 4]);

        $this->runEverything();

        self::assertSame([], $this->rows(self::POSTS));
    }

    /** PeepSo gives a photo's row a text, '' or more, and a post's row none. */
    public function testThePostsRowAndThePhotosRowAreToldApartByTheirText(): void
    {
        // A photo post of this member and a photo of another one.
        $this->post(200, self::MEMBER, 'photo post');
        $this->activity(20, self::OTHER, 200, ['act_module_id' => 4]);
        $this->add(self::PHOTOS, ['pho_id' => 200, 'pho_owner_id' => self::OTHER, 'pho_post_id' => 900]);
        $this->activity(21, self::OTHER, 200, ['act_module_id' => 4, 'act_description' => '']);
        // The other way round, without and with a text.
        foreach ([300 => '', 310 => 'secret'] as $id => $text) {
            $this->add(self::PHOTOS, ['pho_id' => $id, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
            $this->activity($id + 1, self::OTHER, $id, ['act_module_id' => 4, 'act_description' => $text]);
            $this->post($id, self::OTHER, 'their photo post');
            $this->activity($id + 2, self::OTHER, $id, ['act_module_id' => 4]);
        }

        $this->runEverything();

        self::assertSame(['21' => '10.0.0.42', '302' => '10.0.0.42', '312' => '10.0.0.42'], $this->ips());
    }

    /** A draft has no row, so the only row with its number is the other member's. */
    public function testAnotherMembersPhotoWithADraftsNumberKeepsItsIp(): void
    {
        $this->post(200, self::MEMBER, 'draft', Repo::TYPE_POST, 'draft');
        $this->add(self::PHOTOS, ['pho_id' => 200, 'pho_owner_id' => self::OTHER, 'pho_post_id' => 900]);
        $this->activity(21, self::OTHER, 200, ['act_module_id' => 4, 'act_description' => '']);

        $this->runEverything();

        self::assertSame(['21' => '10.0.0.42'], $this->ips());
    }

    /** An article draft has no activity row, and bcc-trust's mark says it is an article. */
    public function testAnotherMembersArticleDraftDoesNotKeepAPhotosRow(): void
    {
        foreach ([300 => 'secret', 310 => '', 320 => null] as $id => $text) {
            $this->add(self::PHOTOS, ['pho_id' => $id, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
            $this->add(self::POSTS, ['act_id' => $id + 1, 'act_owner_id' => self::MEMBER, 'act_external_id' => $id, 'act_module_id' => 4, 'act_ip' => 'ip', 'act_description' => $text]);
            $this->post($id, self::OTHER, 'their draft', Repo::TYPE_POST, 'draft');
            $this->add('postmeta', ['post_id' => $id, 'meta_key' => '_bcc_activity_module', 'meta_value' => 'blog']);
        }

        $this->runEverything();

        self::assertSame([], $this->ips());
        self::assertSame(['300', '310', '320'], $this->column('posts', 'ID'));
    }

    /** WordPress restores a photo post from the trash as a draft. It still has its row. */
    public function testAnotherMembersRestoredPhotoPostKeepsItsRow(): void
    {
        foreach ([300 => 'theirs', 310 => null] as $id => $text) {
            $this->add(self::PHOTOS, ['pho_id' => $id, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
            $this->post($id, self::OTHER, 'their photo post', Repo::TYPE_POST, 'draft');
            $this->add('postmeta', ['post_id' => $id, 'meta_key' => 'peepso_group_id', 'meta_value' => '5']);
            $this->add(self::POSTS, ['act_id' => $id + 1, 'act_owner_id' => self::OTHER, 'act_external_id' => $id, 'act_module_id' => 4, 'act_ip' => 'ip', 'act_description' => $text]);
        }

        $this->runEverything();

        self::assertSame(['301' => 'ip', '311' => 'ip'], $this->ips());
        self::assertSame(['', 'theirs'], $this->column(self::POSTS, 'act_description'));
    }

    /** bcc-trust marks a page's posts with the same key. They can be photo posts. */
    public function testAnotherMembersPhotoPostOnAPageKeepsItsRow(): void
    {
        foreach ([300 => 'page_status', 310 => 'page_announcement'] as $id => $module) {
            $this->add(self::PHOTOS, ['pho_id' => $id, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
            $this->post($id, self::OTHER, 'their photo post');
            $this->add('postmeta', ['post_id' => $id, 'meta_key' => '_bcc_activity_module', 'meta_value' => $module]);
            $this->activity($id + 1, self::OTHER, $id, ['act_module_id' => 4, 'act_description' => 'theirs']);
        }

        $this->runEverything();

        self::assertSame(['301' => '10.0.0.42', '311' => '10.0.0.42'], $this->ips());
        self::assertSame(['theirs', 'theirs'], $this->column(self::POSTS, 'act_description'));
    }

    /** PeepSo's text editor can write to either row. A text on a post's row does not make it a photo's. */
    public function testAnotherMembersPhotoPostWithATextStays(): void
    {
        $this->add(self::PHOTOS, ['pho_id' => 300, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
        $this->post(300, self::OTHER, 'their photo post');
        $this->activity(30, self::OTHER, 300, ['act_module_id' => 4, 'act_description' => 'theirs']);

        $this->runEverything();

        self::assertSame(['30' => '10.0.0.42'], $this->ips());
    }

    public function testTwoRowsThatBothHaveATextStayWithoutTheirIp(): void
    {
        $this->add(self::PHOTOS, ['pho_id' => 300, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
        $this->activity(29, self::OTHER, 300, ['act_module_id' => 4, 'act_description' => '']);
        $this->post(300, self::OTHER, 'their photo post');
        $this->activity(30, self::OTHER, 300, ['act_module_id' => 4, 'act_description' => 'theirs']);
        $this->post(200, self::MEMBER, 'photo post');
        $this->activity(20, self::OTHER, 200, ['act_module_id' => 4, 'act_description' => 'mine']);
        $this->add(self::PHOTOS, ['pho_id' => 200, 'pho_owner_id' => self::OTHER, 'pho_post_id' => 900]);
        $this->activity(21, self::OTHER, 200, ['act_module_id' => 4, 'act_description' => '']);

        $this->runEverything();

        self::assertSame(['20' => '', '21' => '', '29' => '', '30' => ''], $this->ips());
    }

    /** Emptying a photo's text makes it NULL, as on a post's row. Then nothing says which one is whose. */
    public function testRowsThatCannotBeToldApartStayWithoutTheirIp(): void
    {
        // A photo post of this member and a photo of another one.
        $this->post(200, self::MEMBER, 'photo post');
        $this->activity(20, self::OTHER, 200, ['act_module_id' => 4]);
        $this->add(self::PHOTOS, ['pho_id' => 200, 'pho_owner_id' => self::OTHER, 'pho_post_id' => 900]);
        $this->activity(21, self::OTHER, 200, ['act_module_id' => 4]);
        $this->activity(22, self::OTHER, 200, ['act_module_id' => 0]); // Not one of the two.
        // The other way round.
        $this->add(self::PHOTOS, ['pho_id' => 300, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
        $this->activity(30, self::OTHER, 300, ['act_module_id' => 4]);
        $this->post(300, self::OTHER, 'their photo post');
        $this->activity(31, self::OTHER, 300, ['act_module_id' => 4]);

        $this->runEverything();

        self::assertSame(['20' => '', '21' => '', '22' => '10.0.0.42', '30' => '', '31' => ''], $this->ips());
        self::assertSame(['300'], $this->column('posts', 'ID'));
        self::assertSame(['200'], $this->column(self::PHOTOS, 'pho_id'));
    }

    /** A picture in a comment or a message has no activity row, so the only row is the other member's. */
    public function testAnotherMembersPhotoPostKeepsItsIpWhenThePhotoHasNoRow(): void
    {
        $this->add(self::PHOTOS, ['pho_id' => 300, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
        $this->post(300, self::OTHER, 'their photo post');
        $this->activity(30, self::OTHER, 300, ['act_module_id' => 4]);

        $this->runEverything();

        self::assertSame(['30' => '10.0.0.42'], $this->ips());
    }

    public function testAnotherMembersOrdinaryPostDoesNotKeepAPhotosRow(): void
    {
        $this->add(self::PHOTOS, ['pho_id' => 300, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
        $this->activity(30, self::MEMBER, 300, ['act_module_id' => 4]);
        $this->post(300, self::OTHER, 'their status');
        $this->activity(31, self::OTHER, 300);

        $this->runEverything();

        self::assertSame(['31' => '10.0.0.42'], $this->ips());
    }

    /** bcc-trust's oldest rows have module 0 and the number of a review, claim or batch. */
    public function testARowOfAnUnknownModuleGoesOnlyFromTheMembersOwnWall(): void
    {
        $this->post(200, self::MEMBER, 'mine');
        $this->activity(20, self::MEMBER, 200, ['act_module_id' => 0]);
        $this->activity(21, self::OTHER, 200, ['act_module_id' => 0]);
        $this->activity(22, self::OTHER, 200, ['act_module_id' => 77]);
        // A poll on another member's wall: that module's number is always a post's.
        $this->post(201, self::MEMBER, 'my poll');
        $this->activity(23, self::OTHER, 201, ['act_module_id' => 30]);

        $this->runEverything();

        self::assertSame(['21' => '10.0.0.42', '22' => '10.0.0.42'], $this->ips());
    }

    /** Post 200, photo 200, member 200 and bcc-trust's own notifications can all carry that number. */
    public function testRowsOnAnotherThingWithThePostsNumberStay(): void
    {
        $tables = [
            ['peepso_likes', 'like_user_id', 'like_external_id', 'like_module_id'],
            ['peepso_report', 'rep_user_id', 'rep_external_id', 'rep_module_id'],
            ['peepso_notifications', 'not_user_id', 'not_external_id', 'not_module_id'],
        ];
        $this->post(200, self::MEMBER, 'also the number of a photo');
        $this->activity(20, self::MEMBER, 200);
        $this->add(self::PHOTOS, ['pho_id' => 200, 'pho_owner_id' => self::OTHER, 'pho_post_id' => 900]);
        $this->post(201, self::MEMBER, 'photo post');
        $this->activity(21, self::MEMBER, 201, ['act_module_id' => 4]);
        foreach ($tables as [$table, $user, $number, $module]) {
            foreach ([[200, 0], [200, 1], [200, 4], [200, 30], [200, 9000], [201, 0], [201, 4]] as [$id, $kind]) {
                $this->add($table, [$user => self::THIRD, $number => $id, $module => $kind]);
            }
        }
        foreach ([200, 201] as $id) {
            $this->add('peepso_activity_followers', ['user_id' => self::THIRD, 'post_id' => $id]);
        }

        $this->runEverything();

        foreach ($tables as [$table, , $number, $module]) {
            $left = array_map(static fn (array $row): array => [(int) $row[$number], (int) $row[$module]], $this->rows($table));
            sort($left);
            self::assertSame([[200, 0], [200, 4], [200, 9000], [201, 0]], $left, $table);
        }
        self::assertSame(['200'], $this->column('peepso_activity_followers', 'post_id'), 'the photo\'s number');
    }

    public function testRowsOnAPhotoGoUnlessAPostHasItsNumber(): void
    {
        $this->post(300, self::OTHER, 'theirs');
        $this->activity(30, self::OTHER, 300);
        foreach ([7, 300] as $id) {
            $this->add(self::PHOTOS, ['pho_id' => $id, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150]);
            foreach ([1, 4] as $module) {
                $this->add('peepso_likes', ['like_user_id' => self::THIRD, 'like_external_id' => $id, 'like_module_id' => $module]);
            }
        }

        $this->runEverything();

        self::assertSame(['1', '1', '4'], $this->column('peepso_likes', 'like_module_id'));
        self::assertSame(['7', '300', '300'], $this->column('peepso_likes', 'like_external_id'));
    }

    /** An activity and a post have their own numbering. */
    public function testActivityNumbersAndPostNumbersAreNotMixedUp(): void
    {
        $this->post(200, self::MEMBER, 'mine');
        $this->activity(20, self::MEMBER, 200);
        foreach (
            [
                ['peepso_activity_ranking', 'rank_act_id', 200], ['peepso_activity_views', 'act_id', 200],
                ['peepso_activity_read', 'act_id', 200], ['peepso_reactions', 'reaction_act_id', 200],
                ['peepso_notifications', 'not_act_id', 200], ['peepso_saved_posts', 'post_id', 200],
                ['peepso_activity_followers', 'post_id', 20], ['peepso_revisions', 'post_id', 20],
                ['peepso_polls_user_answers', 'pu_poll_id', 20], ['peepso_likes', 'like_external_id', 20],
                ['peepso_report', 'rep_external_id', 20], ['peepso_notifications', 'not_external_id', 20],
            ] as [$table, $column, $number]
        ) {
            $this->add($table, [$column => $number]);
        }
        $before = $this->dump();

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));

        $before['posts'] = $before[self::POSTS] = [];
        self::assertSame($before, $this->dump());
    }

    /** The owner of an album in a community or on a page is that community or page. */
    public function testTheAlbumsOfACommunityWithTheMembersNumberStay(): void
    {
        foreach ([1 => 0, 2 => 8, 3 => 9] as $album => $module) {
            $this->add('peepso_photos_album', ['pho_album_id' => $album, 'pho_owner_id' => self::MEMBER, 'pho_module_id' => $module]);
        }

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_PHOTOS, self::MEMBER));

        self::assertSame(['2', '3'], $this->column('peepso_photos_album', 'pho_album_id'));
    }

    public function testAPhotoInACommunityGoesUnlessItsPostIsSomeoneElses(): void
    {
        $this->post(300, self::OTHER, 'theirs');
        $this->add(self::PHOTOS, ['pho_id' => 1, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 150, 'pho_module_id' => 8]);
        $this->add(self::PHOTOS, ['pho_id' => 2, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 300, 'pho_module_id' => 8]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_PHOTOS, self::MEMBER));

        self::assertSame(['2'], $this->column(self::PHOTOS, 'pho_id'));
    }

    public function testLikesAndReportsOnTheProfileGoAndThoseOnAPostWithThatNumberStay(): void
    {
        foreach ([0, 1, 4] as $module) {
            $this->add('peepso_likes', ['like_user_id' => self::OTHER, 'like_external_id' => self::MEMBER, 'like_module_id' => $module]);
            $this->add('peepso_report', ['rep_user_id' => self::OTHER, 'rep_external_id' => self::MEMBER, 'rep_module_id' => $module]);
        }
        $this->add('peepso_likes', ['like_user_id' => self::OTHER, 'like_external_id' => self::THIRD, 'like_module_id' => 0]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_OWN_ROWS, self::MEMBER));

        self::assertSame(['0', '1', '4'], $this->column('peepso_likes', 'like_module_id'));
        self::assertSame(['1', '4'], $this->column('peepso_report', 'rep_module_id'));
    }

    /** Every number column in SCHEMA either names a member, and then something handles it, or it does not. */
    public function testEveryNumberColumnIsAccountedFor(): void
    {
        $elsewhere = [
            'users.ID', 'posts.ID', 'posts.post_author', 'posts.post_parent', 'postmeta.meta_id', 'postmeta.post_id',
            'peepso_activities.act_id', 'peepso_activities.act_owner_id', 'peepso_activities.act_external_id',
            'peepso_activities.act_repost_id', 'peepso_activities.act_comment_object_id', 'peepso_activity_ranking.rank_act_id',
            'peepso_message_participants.mpart_key', 'peepso_message_participants.mpart_msg_id', 'peepso_message_participants.mpart_user_id',
            'peepso_message_recipients.mrec_msg_id', 'peepso_photos.pho_id', 'peepso_photos.pho_owner_id', 'peepso_photos.pho_post_id',
            'peepso_photos_album.pho_album_id', 'peepso_photos_album.pho_owner_id', 'peepso_likes.like_external_id',
            'peepso_reactions.reaction_act_id', 'peepso_notifications.not_external_id', 'peepso_notifications.not_act_id',
            'peepso_superq_notifications.last_user_id', 'peepso_superq_mail.last_user_id', 'peepso_activity_views.act_id',
            'peepso_activity_read.act_id', 'peepso_activity_followers.post_id', 'peepso_saved_posts.post_id', 'peepso_revisions.id', 'peepso_revisions.post_id',
            'peepso_polls_user_answers.pu_poll_id', 'peepso_report.rep_external_id',
            'peepso_group_members.gm_group_id', 'peepso_group_members.gm_user_id', 'peepso_group_members.gm_invited_by_id', 'peepso_group_members.gm_accepted_by_id',
            'peepso_page_members.pm_page_id', 'peepso_page_members.pm_user_id', 'peepso_page_members.pm_invited_by_id', 'peepso_page_members.pm_accepted_by_id',
        ];
        $all = [];
        foreach (self::SCHEMA as $table => $columns) {
            preg_match_all('/(\w+)`? BIGINT/', $columns, $found);
            foreach ($found[1] as $column) {
                $all[] = "{$table}.{$column}";
            }
        }
        $whole = array_map(static fn (array $pair): string => implode('.', $pair), Repo::OWN_ROWS);

        self::assertEqualsCanonicalizing($all, [...$whole, ...$elsewhere]);
    }

    public function testAnotherMembersPhotoOnAnErasedPostKeepsItsRow(): void
    {
        $this->post(200, self::MEMBER, 'mine');
        $this->activity(20, self::MEMBER, 200);
        $this->add(self::PHOTOS, ['pho_id' => 7, 'pho_owner_id' => self::OTHER, 'pho_post_id' => 200]);
        $this->activity(21, self::OTHER, 7, ['act_module_id' => 4]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));

        self::assertSame(['21' => '10.0.0.42'], $this->ips());
    }

    /** Everywhere a row of someone else has the member's number in a column that is not about members. */
    public function testRowsOfOthersWithTheMembersNumberInAnotherColumnStay(): void
    {
        $own = [];
        foreach (Repo::OWN_ROWS as [$table, $column]) {
            $own[$table][] = $column;
        }
        $own += ['peepso_group_members' => ['gm_user_id'], 'peepso_page_members' => ['pm_user_id'], self::PEOPLE => ['mpart_user_id'], self::PHOTOS => ['pho_owner_id'], 'peepso_photos_album' => ['pho_owner_id']];
        foreach ($own as $table => $columns) {
            preg_match_all('/(\w+)`? BIGINT/', self::SCHEMA[$table], $all);
            $row = [];
            foreach ($all[1] as $column) {
                if (!str_ends_with($column, '_by_id')) {
                    $row[$column] = in_array($column, $columns, true) ? self::OTHER : self::MEMBER;
                }
            }
            $this->add($table, $row);
        }
        $before = $this->dump();

        $this->runEverything();

        self::assertSame($before, $this->dump());
    }

    // ── Communities and pages ────────────────────────────────────────────

    /** WordPress answers false for a failed write and for a number that was already right. */
    public function testACountThatCouldNotBeCorrectedIsAFailure(): void
    {
        $this->add('posts', ['ID' => 500, 'post_type' => 'peepso-group', 'post_author' => self::OTHER]);
        $this->add('peepso_group_members', ['gm_group_id' => 500, 'gm_user_id' => self::OTHER]);
        $this->add('peepso_group_members', ['gm_group_id' => 500, 'gm_user_id' => self::MEMBER]);
        $this->add('postmeta', ['post_id' => 500, 'meta_key' => 'peepso_group_members_count', 'meta_value' => '2']);

        $GLOBALS['__me_meta_fails'] = true;
        self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_MEMBERSHIPS, self::MEMBER));
        self::assertCount(2, $this->rows('peepso_group_members'), 'the row is how the next run finds the community');

        $GLOBALS['__me_meta_fails'] = false;
        update_post_meta(500, 'peepso_group_members_count', 1);
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MEMBERSHIPS, self::MEMBER));
        self::assertCount(1, $this->rows('peepso_group_members'));
    }

    public function testOthersKeepTheirRowWithoutTheMemberWhoInvitedOrAcceptedThem(): void
    {
        foreach ([['group', 'gm'], ['page', 'pm']] as [$kind, $p]) {
            $row = ["{$p}_{$kind}_id" => self::MEMBER, "{$p}_user_id" => self::OTHER];
            $this->add("peepso_{$kind}_members", $row + ["{$p}_invited_by_id" => self::MEMBER, "{$p}_accepted_by_id" => self::THIRD]);
            $this->add("peepso_{$kind}_members", $row + ["{$p}_invited_by_id" => self::THIRD, "{$p}_accepted_by_id" => self::MEMBER]);
        }

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MEMBERSHIPS, self::MEMBER));

        foreach ([['group', 'gm'], ['page', 'pm']] as [$kind, $p]) {
            $rows = $this->rows("peepso_{$kind}_members", "{$p}_{$kind}_id = " . self::MEMBER);
            self::assertSame([null, self::THIRD], array_map(static fn ($v) => $v === null ? null : (int) $v, array_column($rows, "{$p}_invited_by_id")));
            self::assertSame([self::THIRD, null], array_map(static fn ($v) => $v === null ? null : (int) $v, array_column($rows, "{$p}_accepted_by_id")));
        }
    }

    /** A row with number 0, or of a community that no longer exists, has no count to correct. */
    public function testRowsThatBelongToNothingGoToo(): void
    {
        $this->add('peepso_group_members', ['gm_group_id' => 0, 'gm_user_id' => self::MEMBER]);
        $this->add('peepso_group_members', ['gm_group_id' => 0, 'gm_user_id' => self::OTHER]);
        $this->add('peepso_page_members', ['pm_page_id' => 777, 'pm_user_id' => self::MEMBER]);
        $this->thread(0, [self::MEMBER, self::OTHER]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MEMBERSHIPS, self::MEMBER));
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_THREADS, self::MEMBER));

        self::assertSame([(string) self::OTHER], $this->column('peepso_group_members', 'gm_user_id'));
        self::assertSame([], $this->rows('peepso_page_members'));
        self::assertSame([], $this->rows('postmeta'));
        self::assertSame([self::OTHER], $this->people(0));
    }

    public function testACommunityAndAPageStayWithoutTheirOwner(): void
    {
        $this->add('peepso_users', ['usr_id' => self::MEMBER]);
        $this->add('peepso_users', ['usr_id' => 44, 'usr_role' => 'ban']);
        foreach ([['group', 'gm', 500], ['page', 'pm', 600]] as [$kind, $p, $id]) {
            $table = "peepso_{$kind}_members";
            $this->add('posts', ['ID' => $id, 'post_type' => "peepso-{$kind}", 'post_author' => self::MEMBER]);
            $this->add('posts', ['ID' => $id + 1, 'post_type' => "peepso-{$kind}", 'post_author' => self::OTHER]);
            $this->add($table, ["{$p}_{$kind}_id" => $id, "{$p}_user_id" => self::MEMBER, "{$p}_user_status" => 'member_owner']);
            $this->add($table, ["{$p}_{$kind}_id" => $id, "{$p}_user_id" => self::OTHER]);
            $this->add($table, ["{$p}_{$kind}_id" => $id, "{$p}_user_id" => 44]);
            $this->add($table, ["{$p}_{$kind}_id" => $id, "{$p}_user_id" => self::THIRD, "{$p}_user_status" => 'pending_admin']);
            $this->add($table, ["{$p}_{$kind}_id" => $id + 1, "{$p}_user_id" => self::OTHER, "{$p}_user_status" => 'member_owner']);
            $this->add($table, ["{$p}_{$kind}_id" => $id + 1, "{$p}_user_id" => self::MEMBER, "{$p}_user_status" => 'pending_admin']);
            $this->add('postmeta', ['post_id' => $id, 'meta_key' => "peepso_{$kind}_members_count", 'meta_value' => '2']);
            $this->add('postmeta', ['post_id' => $id + 1, 'meta_key' => "peepso_{$kind}_pending_admin_members_count", 'meta_value' => '1']);
        }

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MEMBERSHIPS, self::MEMBER));

        self::assertSame(['500' => 0, '501' => self::OTHER, '600' => 0, '601' => self::OTHER], array_map('intval', array_column($this->rows('posts'), 'post_author', 'ID')));
        self::assertEqualsCanonicalizing([500, 600], $GLOBALS['__me_cleaned']);
        foreach ([['group', 'gm', 500], ['page', 'pm', 600]] as [$kind, $p, $id]) {
            self::assertEqualsCanonicalizing([self::OTHER, 44, self::THIRD, self::OTHER], array_map('intval', $this->column("peepso_{$kind}_members", "{$p}_user_id")));
            self::assertSame(['1'], array_column($this->rows('postmeta', "post_id = {$id} AND meta_key = 'peepso_{$kind}_members_count'"), 'meta_value'));
            self::assertSame(['0'], array_column($this->rows('postmeta', 'post_id = ' . ($id + 1) . " AND meta_key = 'peepso_{$kind}_pending_admin_members_count'"), 'meta_value'));
        }
    }

    public function testAPageThatHasANewOwnerKeepsThem(): void
    {
        $this->add('posts', ['ID' => 600, 'post_type' => 'peepso-page', 'post_author' => self::OTHER]);

        self::assertSame(0, Repo::clearOwner(Repo::PAGES, [600], self::MEMBER));

        self::assertSame([(string) self::OTHER], $this->column('posts', 'post_author'));
    }

    // ── Everything that goes as a whole ──────────────────────────────────

    public function testEveryOwnRowGoesAndEveryOtherRowStays(): void
    {
        foreach (Repo::OWN_ROWS as [$table, $column]) {
            foreach ([self::MEMBER, self::OTHER, self::THIRD] as $id) {
                $this->add($table, [$column => $id]);
            }
        }
        // How far the queue got; it says nothing about who the row belongs to.
        $this->add('peepso_superq_mail', ['last_user_id' => self::MEMBER, 'from_id' => self::OTHER]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_OWN_ROWS, self::MEMBER));

        foreach (Repo::OWN_ROWS as [$table, $column]) {
            self::assertSame([], $this->rows($table, "`{$column}` = " . self::MEMBER), "{$table}.{$column}");
            self::assertNotSame([], $this->rows($table, "`{$column}` = " . self::OTHER), "{$table}.{$column}");
            self::assertNotSame([], $this->rows($table, "`{$column}` = " . self::THIRD), "{$table}.{$column}");
        }
        self::assertCount(1, $this->rows('peepso_superq_mail', 'last_user_id = ' . self::MEMBER));
    }

    public function testOneTableThatFailsDoesNotStopTheOthers(): void
    {
        $this->add('peepso_likes', ['like_user_id' => self::MEMBER]);
        $this->add('peepso_blocks', ['blk_user_id' => self::MEMBER]);
        $this->db->failOn = '/^DELETE FROM \S*peepso_likes/';

        self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_OWN_ROWS, self::MEMBER));

        self::assertCount(1, $this->rows('peepso_likes'));
        self::assertSame([], $this->rows('peepso_blocks'));
    }

    public function testATableOfAnAddOnThatIsNotInstalledIsNotAFailure(): void
    {
        foreach (array_keys(self::SCHEMA) as $table) {
            if (str_starts_with($table, 'peepso_')) {
                $this->pdo?->exec("DROP TABLE {$this->prefix}{$table}");
            }
        }

        foreach (Eraser::STEPS as $step) {
            self::assertSame(Eraser::DONE, Eraser::run($step, self::MEMBER), $step);
        }
        self::assertSame(Eraser::DONE, Eraser::eraseFailedSignIns(['name']));
    }

    /** @return array<string, array{string, string}> */
    public static function failures(): array
    {
        return [
            'hide: the read'               => [Eraser::STEP_HIDE, '/^SELECT ID AS id/'],
            'hide: the status'             => [Eraser::STEP_HIDE, '/^UPDATE \S*posts/'],
            'threads: the read'            => [Eraser::STEP_THREADS, '/^SELECT mpart_key/'],
            'threads: who else is there'   => [Eraser::STEP_THREADS, '/^SELECT DISTINCT mp\./'],
            'threads: taking the member out' => [Eraser::STEP_THREADS, '/^UPDATE \S*participants/'],
            'messages: the read'           => [Eraser::STEP_MESSAGES, '/^SELECT ID AS id/'],
            'messages: the activity rows'  => [Eraser::STEP_MESSAGES, '/^DELETE FROM \S*activities/'],
            'messages: the text'           => [Eraser::STEP_MESSAGES, '/^UPDATE \S*posts/'],
            'messages: is there a table'   => [Eraser::STEP_MESSAGES, '/^SHOW TABLES/'],
            'posts: the read'              => [Eraser::STEP_POSTS, '/^SELECT ID AS id/'],
            'posts: the activity rows'     => [Eraser::STEP_POSTS, '/^SELECT a\.act_id.*pho_owner_id/'],
            'posts: the reposts'           => [Eraser::STEP_POSTS, '/^SELECT a\.act_id.*INNER JOIN/'],
            'posts: emptying the rows'     => [Eraser::STEP_POSTS, '/^UPDATE \S*activities/'],
            'posts: their photos'          => [Eraser::STEP_POSTS, '/^SELECT pho_id/'],
            'posts: the photos\' rows'     => [Eraser::STEP_POSTS, "/^SELECT a\\.act_id.*NOT EXISTS \\( SELECT 1 FROM \\S*posts/"],
            'posts: is there a photo table' => [Eraser::STEP_POSTS, '/^SHOW TABLES LIKE .*photos/'],
            'posts: rows that cannot be told apart' => [Eraser::STEP_POSTS, '/HAVING COUNT/'],
            'posts: likes'                 => [Eraser::STEP_POSTS, '/^DELETE FROM \S*likes/'],
            'posts: followers'             => [Eraser::STEP_POSTS, '/^DELETE FROM \S*activity_followers/'],
            'on the profile: the read'     => [Eraser::STEP_ON_PROFILE, '/^SELECT a\.act_id.*LEFT JOIN/'],
            'on the profile: emptying the rows' => [Eraser::STEP_ON_PROFILE, '/^UPDATE \S*activities/'],
            'photos: the read'             => [Eraser::STEP_PHOTOS, '/^SELECT pho_id/'],
            'photos: likes'                => [Eraser::STEP_PHOTOS, '/^DELETE FROM \S*likes/'],
            'photos: the albums'           => [Eraser::STEP_PHOTOS, '/^DELETE FROM \S*album/'],
            'memberships: who invited'     => [Eraser::STEP_MEMBERSHIPS, '/^UPDATE \S*group_members/'],
            'memberships: rows without a community' => [Eraser::STEP_MEMBERSHIPS, '/^DELETE FROM \S*group_members .*gm_group_id = 0/'],
            'profile: likes'               => [Eraser::STEP_OWN_ROWS, '/^DELETE FROM \S*likes .*like_module_id = 0/'],
            'profile: reports'             => [Eraser::STEP_OWN_ROWS, '/^DELETE FROM \S*report .*rep_module_id = 0/'],
            'memberships: the read'        => [Eraser::STEP_MEMBERSHIPS, '/^SELECT DISTINCT gm_group_id/'],
            'memberships: the count'       => [Eraser::STEP_MEMBERSHIPS, '/^SELECT COUNT/'],
            'mentions: is there a table'   => [Eraser::STEP_MENTIONS, '/^SHOW TABLES LIKE .*revisions/'],
            'mentions: the read'           => [Eraser::STEP_MENTIONS, '/^SELECT ID AS text_id/'],
            'mentions: the read of photos' => [Eraser::STEP_MENTIONS, '/^SELECT act_id AS text_id/'],
            'mentions: the read of an article\'s fields' => [Eraser::STEP_MENTIONS, '/^SELECT meta_id AS text_id/'],
            'mentions: the rendered copy'  => [Eraser::STEP_MENTIONS, '/^DELETE FROM \S*postmeta/'],
            'mentions: the text'           => [Eraser::STEP_MENTIONS, '/^UPDATE \S*posts/'],
            'mentions: the old versions'   => [Eraser::STEP_MENTIONS, '/^UPDATE \S*revisions/'],
            'exports: the requests'        => [Eraser::STEP_EXPORTS, '/^DELETE FROM \S*gdpr/'],
            'memberships: the owner'       => [Eraser::STEP_MEMBERSHIPS, '/^UPDATE \S*posts/'],
        ];
    }

    /** A failure is always said, and whatever the member still has can be found by the next run. */
    #[DataProvider('failures')]
    public function testAFailedStatementIsReportedAndTheNextRunFinishes(string $step, string $failOn): void
    {
        $this->fullMember();
        if ($step === Eraser::STEP_PHOTOS) {
            Eraser::run(Eraser::STEP_POSTS, self::MEMBER);
        }
        $this->db->failOn = $failOn;
        self::assertSame(Eraser::FAILED, Eraser::run($step, self::MEMBER));
        self::assertFileExists($this->files . '/peepso/personaldata/41/export.zip');

        $this->db->failOn = null;
        $this->runEverything();
        $this->assertNothingLeft();
    }

    public function testAfterAllStepsNoTableNamesTheMemberAnyMore(): void
    {
        $this->fullMember();

        $this->runEverything();

        $this->assertNothingLeft();
        $again = $this->dump();
        $this->runEverything();
        self::assertSame($again, $this->dump(), 'a second run changes nothing');
    }

    public function testFailedSignInsGoByTheNamesTheyWereTypedWith(): void
    {
        // PeepSo's install script also makes this one. Its name column is a number, and nothing writes to it.
        $this->pdo?->exec("CREATE TABLE {$this->prefix}peepso_login_failed_attempts_logs (attempts_username BIGINT)");
        foreach (['u_gone', 'gone@example.test', 'u_other', ''] as $name) {
            $this->add('peepso_brute_force_attempts_logs', ['attempts_username' => $name]);
        }

        self::assertSame(Eraser::DONE, Eraser::eraseFailedSignIns(['u_gone', ' gone@example.test ', '']));
        self::assertSame(['', 'u_other'], $this->column('peepso_brute_force_attempts_logs', 'attempts_username'));

        self::assertSame(Eraser::DONE, Eraser::eraseFailedSignIns(['', ' ']));
        self::assertCount(2, $this->rows('peepso_brute_force_attempts_logs'));

        $this->db->failOn = '/^DELETE/';
        self::assertSame(Eraser::FAILED, Eraser::eraseFailedSignIns(['u_other']));
        self::assertSame([], preg_grep('/login_failed/', $this->db->log));
        $this->pdo?->exec("DROP TABLE {$this->prefix}peepso_login_failed_attempts_logs");
    }

    // ── Mentions ─────────────────────────────────────────────────────────

    /** @return array<string, array{string, string, 2?: string}> */
    public static function mentions(): array
    {
        return [
            'two in one text, and someone else between them' => ['@peepso_user_41(Jane Doe), @peepso_user_42(John) and @peepso_user_41(Jane)!', 'Deleted member, @peepso_user_42(John) and Deleted member!'],
            'two that touch'                       => ['@peepso_user_41(Jane)@peepso_user_41(Jane)', 'Deleted memberDeleted member'],
            'longer numbers with the same digits'  => ['@peepso_user_410(Jane Doe) @peepso_user_141(Jane Doe) @peepso_user_4(1)', '@peepso_user_410(Jane Doe) @peepso_user_141(Jane Doe) @peepso_user_4(1)'],
            'only the longer number stays'         => ['@peepso_user_410(A) @peepso_user_41(B)', '@peepso_user_410(A) Deleted member'],
            'a name or handle typed by hand'       => ['Jane Doe, @jane-doe and peepso_user_41(Jane)', 'Jane Doe, @jane-doe and peepso_user_41(Jane)'],
            'the handle inside a web address'      => ['https://example.test/u/jane-doe?id=41 @peepso_user_41(jane-doe)', 'https://example.test/u/jane-doe?id=41 Deleted member'],
            'no name in it'                        => ['hi @peepso_user_41, (you)', 'hi Deleted member, (you)'],
            'capitals, and letters before the number' => ['@PeepSo_User_41(Jane) @peepso_user_anon41(Jane)', 'Deleted member Deleted member'],
            'accents, emoji, entities, spaces and lines' => ["  Zo\u{eb} \u{1f680}\n @peepso_user_41(Zo\u{eb} O&#039;Neil \u{1f680})\t100% \\ 'q' \u{1f680} ", "  Zo\u{eb} \u{1f680}\n Deleted member\t100% \\ 'q' \u{1f680} "],
            'the author\'s own brackets'           => ['(@peepso_user_41(Jane) (too))', '(Deleted member (too))'],
            'a name with brackets, known'          => ['@peepso_user_41(Jane (CEO) Doe) Doe)', 'Deleted member Doe)', 'Jane (CEO) Doe'],
            'known, stored as it was typed'        => ['@peepso_user_41(Jane "J" (CEO) O\'Doe) ok', 'Deleted member ok', 'Jane "J" (CEO) O\'Doe'],
            'known, stored with entities'          => ['@peepso_user_41(Jane &quot;J&quot; (CEO) O&#039;Doe) ok', 'Deleted member ok', 'Jane "J" (CEO) O\'Doe'],
            'known, coded once, quotes as typed'   => ['@peepso_user_41(Tom &amp; "J" (CEO) &lt;Doe&gt;) ok', 'Deleted member ok', 'Tom & "J" (CEO) <Doe>'],
            'known, coded twice in an article'     => ['@peepso_user_41(Tom &amp;amp; "J" (CEO) &amp;lt;Doe&amp;gt;) ok)', 'Deleted member ok)', 'Tom & "J" (CEO) <Doe>'],
            'the account holds the name coded, the text as typed' => ['@peepso_user_41(Tom & Jo (CEO) <Doe>) ok', 'Deleted member ok', 'Tom &amp; Jo (CEO) &lt;Doe&gt;'],
            'the account holds the name coded, the article twice' => ['@peepso_user_41(Tom &amp;amp; Jo (CEO) &amp;lt;Doe&amp;gt;) ok', 'Deleted member ok', 'Tom &amp; Jo (CEO) &lt;Doe&gt;'],
            'the text holds the name exactly as the account does' => ['@peepso_user_41(Jo &hearts; (CEO) Doe) ok', 'Deleted member ok', 'Jo &hearts; (CEO) Doe'],
            'the name was changed since'           => ['@peepso_user_41(Jane (CEO) Doe)', 'Deleted member Doe)', 'Jane (CTO) Doe'],
            'other capitals are another name'      => ['@peepso_user_41(Jane (CEO) Doe)', 'Deleted member Doe)', 'Jane (CEO) DOE'],
            'the name is not known any more'       => ['@peepso_user_41(Jane (CEO) Doe)', 'Deleted member Doe)'],
            'the name is not a pattern'            => ['@peepso_user_41(Jane xCEO) and more)', 'Deleted member and more)', 'Jane .*)'],
            'the same name on another number'      => ['@peepso_user_42(Jane (CEO) Doe)', '@peepso_user_42(Jane (CEO) Doe)', 'Jane (CEO) Doe'],
        ];
    }

    #[DataProvider('mentions')]
    public function testOnlyTheMentionChangesAndNoOtherCharacter(string $text, string $wanted, string $displayName = ''): void
    {
        $this->post(600, self::OTHER, $text);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER, $displayName));

        self::assertSame($wanted, $this->text(600));
        self::assertSame($text === $wanted ? [] : [600], $GLOBALS['__me_cleaned']);
        self::assertSame($text === $wanted ? 0 : 1, count(preg_grep('/^UPDATE/', $this->db->log) ?: []));
    }

    public function testAMentionGoesFromEveryPlaceThatHoldsAText(): void
    {
        $token = '@peepso_user_41(Jane)';
        foreach (['peepso-post', 'peepso-comment', 'peepso-message', 'revision', 'page'] as $i => $type) {
            $this->add('posts', [
                'ID' => 600 + $i, 'post_author' => self::OTHER, 'post_type' => $type, 'post_status' => 'trash',
                'post_title' => "t {$token}", 'post_content' => "c {$token}", 'post_excerpt' => "e {$token}", 'post_name' => 'jane-41',
            ]);
        }
        $this->activity(60, self::OTHER, 700, ['act_module_id' => 4, 'act_description' => "a {$token}"]);
        $this->activity(61, self::OTHER, 701);
        $this->add('peepso_revisions', ['id' => 62, 'user_id' => self::OTHER, 'content_before' => "b {$token}", 'content_after' => 'nobody']);
        $this->add('peepso_revisions', ['id' => 63, 'user_id' => self::OTHER, 'content_before' => 'nobody', 'content_after' => "n {$token}"]);
        $before = $this->dump();

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));

        $wanted = [];
        foreach ($before as $table => $rows) {
            $wanted[$table] = array_map(static fn (array $row): array => array_map(
                static fn (int|string|null $value): int|string|null => is_string($value) ? str_replace($token, 'Deleted member', $value) : $value,
                $row
            ), $rows);
        }
        self::assertSame($wanted, $this->dump());
        self::assertSame([600, 601, 602, 603, 604], $GLOBALS['__me_cleaned']);
    }

    public function testPeepSosRenderedCopyGoesOnlyFromAPostThatChanges(): void
    {
        foreach ([600 => '@peepso_user_41(Jane)', 601 => '@peepso_user_410(Jim)'] as $id => $text) {
            $this->post($id, self::OTHER, $text);
            $this->add('postmeta', ['post_id' => $id, 'meta_key' => 'peepso_human_friendly', 'meta_value' => 'a name']);
            $this->add('postmeta', ['post_id' => $id, 'meta_key' => 'peepso_media', 'meta_value' => 'theirs']);
        }
        // A number that is not a post's: the photo row and the history row of another member.
        $this->activity(601, self::OTHER, 700, ['act_module_id' => 4, 'act_description' => '@peepso_user_41(Jane)']);
        $this->add('peepso_revisions', ['id' => 601, 'user_id' => self::OTHER, 'content_after' => '@peepso_user_41(Jane)']);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));

        self::assertCount(1, $this->rows('postmeta', 'post_id = 600'));
        self::assertCount(2, $this->rows('postmeta', 'post_id = 601'));
        self::assertSame([600], $GLOBALS['__me_cleaned']);
    }

    /** @return array<string, array{string}> */
    public static function edits(): array
    {
        return ['other words' => ['edited @peepso_user_41(Jane)'], 'only a capital' => ['Hi @peepso_user_41(Jane)'], 'only a space' => ['hi @peepso_user_41(Jane) ']];
    }

    #[DataProvider('edits')]
    public function testATextItsAuthorChangesAtThatMomentIsNotOverwritten(string $edited): void
    {
        $this->post(600, self::OTHER, 'hi @peepso_user_41(Jane)');
        $this->post(601, self::OTHER, 'yo @peepso_user_41(Jane)');
        $this->db->beforeQuery = function (string $sql) use ($edited): void {
            if (preg_match('/^UPDATE \S*posts .*ID = 600 /', $sql) === 1) {
                $this->db->beforeQuery = null;
                $this->pdo?->prepare("UPDATE {$this->prefix}posts SET post_content = ? WHERE ID = 600")->execute([$edited]);
            }
        };

        self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));
        self::assertSame($edited, $this->text(600));
        self::assertSame('yo Deleted member', $this->text(601), 'one text does not keep the others from being done');

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));
        self::assertSame(str_replace('@peepso_user_41(Jane)', 'Deleted member', $edited), $this->text(600));
    }

    public function testATextThatCouldNotBeWrittenStaysAsItWasAndIsFoundAgain(): void
    {
        $this->post(600, self::OTHER, 'hi @peepso_user_41(Jane)');
        $this->activity(60, self::OTHER, 700, ['act_module_id' => 4, 'act_description' => '@peepso_user_41(Jane)']);
        foreach (['/^UPDATE \S*posts/', '/^DELETE FROM \S*postmeta/', '/^SELECT ID AS text_id/'] as $failOn) {
            $this->db->failOn = $failOn;
            self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER), $failOn);
            self::assertSame('hi @peepso_user_41(Jane)', $this->text(600));
            self::assertSame(['Deleted member'], $this->column(self::POSTS, 'act_description'), 'the other tables are done');
        }

        $this->db->failOn = null;
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));
        self::assertSame('hi Deleted member', $this->text(600));
    }

    /** PeepSo's tables have the character set of the database, which is not always utf8mb4. */
    public function testATextInATableOfAnotherCharacterSetIsChangedToo(): void
    {
        if ($this->pdo?->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            self::markTestSkipped('SQLite has one character set.');
        }
        $this->pdo?->exec("ALTER TABLE {$this->prefix}peepso_revisions CONVERT TO CHARACTER SET latin1");
        $this->add('peepso_revisions', ['id' => 62, 'content_before' => "Zo\u{eb} \u{20ac}5 @peepso_user_41(Zo\u{eb})", 'content_after' => "\u{eb}"]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));

        self::assertSame(["Zo\u{eb} \u{20ac}5 Deleted member"], $this->column('peepso_revisions', 'content_before'));
        self::assertSame(["\u{eb}"], $this->column('peepso_revisions', 'content_after'));
    }

    /** @return array<string, array{string, string, string, 3?: string}> key, stored, wanted, the member's name */
    public static function articleFields(): array
    {
        $note    = '_bcc_blog_disclosure';
        $sources = '_bcc_blog_sources';

        return [
            'the disclosure note'     => [$note, '{"tickers":["ATOM","41"],"note":"with @peepso_user_41(Jane), paid"}', '{"tickers":["ATOM","41"],"note":"with Deleted member, paid"}'],
            'one source of three'     => [$sources, '["https://a.test/x?id=41","@peepso_user_41(Jane) (2026)","@peepso_user_410(Jim)"]', '["https://a.test/x?id=41","Deleted member (2026)","@peepso_user_410(Jim)"]'],
            'a "(" never closed takes nothing of the next source' => [$sources, '["@peepso_user_41(Jane","my book (2026)"]', '["Deleted member(Jane","my book (2026)"]'],
            'quotes, slashes, lines, accents and emoji stay' => [$sources, '["say \\"hi\\" \\\\ a/b\\nZo' . "\u{eb} \u{1f680}" . ' @peepso_user_41(Jane)"]', '["say \\"hi\\" \\\\ a/b\\nZo' . "\u{eb} \u{1f680}" . ' Deleted member"]'],
            'a name with quotes and brackets, known' => [$sources, '["@peepso_user_41(Jane \\"J\\" (CEO) Doe) ok"]', '["Deleted member ok"]', 'Jane "J" (CEO) Doe'],
            'an accent stored as a code, name known' => [$sources, '["@peepso_user_41(Zo\\u00eb (CEO) Doe) ok"]', '["Deleted member ok"]', "Zo\u{eb} (CEO) Doe"],
            'an accent and an emoji that lost their backslashes' => [$sources, '["@peepso_user_41(Zou00eb ud83dude80 (CEO) Doe) ok"]', '["Deleted member ok"]', "Zo\u{eb} \u{1f680} (CEO) Doe"],
            'the same, and no JSON any more' => [$note, '{"note":"I "like" @peepso_user_41(Zou00eb (CEO) Doe) ok"}', '{"note":"I "like" Deleted member ok"}', "Zo\u{eb} (CEO) Doe"],
            'cut off, with its backslashes' => [$note, '{"note":"@peepso_user_41(Zo\\u00eb \\"Z\\" (CEO) Doe) ok', '{"note":"Deleted member ok', "Zo\u{eb} \"Z\" (CEO) Doe"],
            'no JSON any more: the name goes all the same' => [$note, '{"note":"I "like" @peepso_user_41(Jane) a lot"}', '{"note":"I "like" Deleted member a lot"}'],
            'only a longer number'    => [$note, '{"tickers":[],"note":"@peepso_user_410(Jim)\\/"}', '{"tickers":[],"note":"@peepso_user_410(Jim)\\/"}'],
        ];
    }

    /** ⭐ An article's disclosure note and sources: text its author types freely, stored as JSON. */
    #[DataProvider('articleFields')]
    public function testAMentionGoesFromAnArticlesExtraFields(string $key, string $stored, string $wanted, string $displayName = ''): void
    {
        self::assertSame(!str_contains($stored, 'I "like"') && str_ends_with($stored, $key === '_bcc_blog_sources' ? ']' : '}'), json_decode($stored) !== null, 'the case is what its name says');
        $this->post(600, self::OTHER, 'nobody here');
        $this->add('postmeta', ['meta_id' => 9, 'post_id' => 600, 'meta_key' => $key, 'meta_value' => $stored]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER, $displayName));

        self::assertSame([$wanted], $this->column('postmeta', 'meta_value'));
        self::assertSame('nobody here', $this->text(600));
        self::assertSame($stored === $wanted ? [] : [600], $GLOBALS['__me_cleaned'], 'the post, not the number of the field');
        self::assertCount($stored === $wanted ? 0 : 1, preg_grep('/^UPDATE/', $this->db->log) ?: []);
    }

    /** What a plugin stores for itself is not a text of a member, and may be of any shape. */
    public function testOtherExtraFieldsAreLeftAlone(): void
    {
        foreach (['_bcc_blog_disclosure_old', 'peepso_media', '_wp_old_slug'] as $key) {
            $this->add('postmeta', ['meta_id' => 9, 'post_id' => 600, 'meta_key' => $key, 'meta_value' => 'a:1:{i:0;s:21:"@peepso_user_41(Jane)";}']);
        }
        $before = $this->dump();

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));

        self::assertSame($before, $this->dump());
    }

    /**
     * ⭐ When the replacement itself does not run, the answer is null ("failed", nothing written) and never
     * a field with the author's words gone. Asked directly: the limit would stop the test's database too.
     */
    public function testAReplacementThatDidNotRunLosesNothing(): void
    {
        $replace = new \ReflectionMethod(Eraser::class, 'replaceInJson');
        $pattern = (new \ReflectionMethod(Eraser::class, 'mentionPattern'))->invoke(null, self::MEMBER, 'Jane');
        $stored  = '["my own words","@peepso_user_41(Jane)","mine"]';
        self::assertSame('["my own words","Deleted member","mine"]', $replace->invoke(null, $pattern, $stored));

        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '1');

        self::assertNull($replace->invoke(null, $pattern, $stored));
        self::assertNull($replace->invoke(null, $pattern, 'no JSON @peepso_user_41(Jane)'));
    }

    /** The same for the whole step. A name too long for a pattern stops every replacement. */
    public function testAStepWhoseReplacementsDidNotRunSaysFailed(): void
    {
        $this->post(600, self::OTHER, 'hi @peepso_user_41(Jane)');
        $this->add('postmeta', ['meta_id' => 9, 'post_id' => 600, 'meta_key' => '_bcc_blog_sources', 'meta_value' => '["@peepso_user_41(Jane)"]']);
        $before = $this->dump();

        set_error_handler(static fn (int $type, string $message): bool => str_contains($message, 'Compilation failed'));
        $outcome = Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER, str_repeat('Jane', 20000) . ')');
        restore_error_handler();

        self::assertSame(Eraser::FAILED, $outcome);
        self::assertSame($before, $this->dump());
    }

    public function testAnExtraFieldThatCouldNotBeReadOrWrittenIsFoundAgain(): void
    {
        $stored = '["@peepso_user_41(Jane)"]';
        $this->add('postmeta', ['meta_id' => 9, 'post_id' => 600, 'meta_key' => '_bcc_blog_sources', 'meta_value' => $stored]);
        foreach (['/^SELECT meta_id AS text_id/', '/^UPDATE \S*postmeta/'] as $failOn) {
            $this->db->failOn = $failOn;
            self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER), $failOn);
            self::assertSame([$stored], $this->column('postmeta', 'meta_value'));
        }

        $this->db->failOn = null;
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));
        self::assertSame(['["Deleted member"]'], $this->column('postmeta', 'meta_value'));
    }

    /** ⭐ One text that failed among 200: "failed", not "more", so the caller doesn't take the step for going well. */
    public function testAFailureAmongManyChangesIsSaid(): void
    {
        $this->pdo?->beginTransaction();
        for ($id = 1000; $id < 1250; $id++) {
            $this->post($id, self::OTHER, '@peepso_user_41(Jane)');
        }
        $this->pdo?->commit();
        $this->db->failOn = '/^UPDATE \S*posts .*ID = 1003 /s';

        self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));
        self::assertCount(199, $this->rows('posts', "post_content = 'Deleted member'"), 'one run stops after 200');

        $this->db->failOn = null;
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));
        self::assertCount(250, $this->rows('posts', "post_content = 'Deleted member'"));
    }

    /** 450 texts with a number that looks alike, before and between the real ones. */
    public function testManyTextsAreDoneInStepsAndLookAlikesDoNotLoop(): void
    {
        $this->pdo?->beginTransaction();
        for ($id = 1000; $id < 1450; $id++) {
            $this->post($id, self::OTHER, '@peepso_user_410(Jim)');
        }
        for ($id = 1450; $id < 1700; $id++) {
            $this->post($id, self::OTHER, '@peepso_user_41(Jane)');
        }
        $this->pdo?->commit();
        $this->activity(60, self::OTHER, 700, ['act_module_id' => 4, 'act_description' => '@peepso_user_41(Jane)']);

        self::assertSame(Eraser::MORE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));
        self::assertNotSame([], $this->rows('posts', "post_content = 'Deleted member'"));
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_MENTIONS, self::MEMBER));

        self::assertCount(450, $this->rows('posts', "post_content = '@peepso_user_410(Jim)'"));
        self::assertCount(250, $this->rows('posts', "post_content = 'Deleted member'"));
        self::assertSame(['Deleted member'], $this->column(self::POSTS, 'act_description'));
    }

    // ── Export files ─────────────────────────────────────────────────────

    public function testTheExportGoesAfterTheRequestAndOnlyThisMembers(): void
    {
        foreach ([self::MEMBER, self::OTHER, self::THIRD] as $id) {
            $this->export($id);
            $this->add('peepso_gdpr_request_data', ['request_user_id' => $id]);
        }
        $there = null;
        $this->db->beforeQuery = function (string $sql) use (&$there): void {
            if (preg_match('/^DELETE FROM \S*gdpr/', $sql) === 1) {
                $there = is_file($this->files . '/peepso/personaldata/41/export.zip');
            }
        };

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_EXPORTS, self::MEMBER));

        self::assertTrue($there, 'an open request goes first, or PeepSo writes a new export');
        self::assertEqualsCanonicalizing(['42', '410'], $this->column('peepso_gdpr_request_data', 'request_user_id'));
        self::assertSame(['410', '42'], array_values(array_diff((array) scandir($this->files . '/peepso/personaldata'), ['.', '..'])));
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_EXPORTS, self::MEMBER), 'nothing there is done');
    }

    public function testExportsThatCouldNotBeRemovedAreAFailure(): void
    {
        file_put_contents($this->files . '/peepso/personaldata/41', 'a file, not a folder');
        self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_EXPORTS, self::MEMBER));

        rename($this->files . '/peepso', $this->files . '/moved');
        self::assertSame(Eraser::FAILED, Eraser::run(Eraser::STEP_EXPORTS, self::MEMBER), 'nobody could look');
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    private function fullMember(): void
    {
        $this->thread(100, [self::MEMBER, self::OTHER]);
        $this->message(100, self::MEMBER, 0, 'secret');
        $this->message(101, self::OTHER, 100, 'answer');
        $this->message(102, self::MEMBER, 100, 'left', Repo::TYPE_NOTICE);
        $this->post(200, self::MEMBER, 'post');
        $this->activity(20, self::MEMBER, 200);
        $this->post(203, self::MEMBER, 'comment', Repo::TYPE_COMMENT);
        $this->activity(23, self::OTHER, 203, ['act_comment_object_id' => 202]);
        $this->add(self::PHOTOS, ['pho_id' => 7, 'pho_owner_id' => self::MEMBER]);
        $this->activity(24, self::MEMBER, 7, ['act_module_id' => 4]);
        $this->post(210, self::MEMBER, 'post');
        $this->activity(25, self::OTHER, 210, ['act_module_id' => 4, 'act_ip' => '10.0.0.' . self::MEMBER]);
        $this->add(self::PHOTOS, ['pho_id' => 8, 'pho_owner_id' => self::MEMBER, 'pho_post_id' => 210]);
        $this->activity(26, self::OTHER, 8, ['act_module_id' => 4, 'act_ip' => '10.0.0.' . self::MEMBER]);
        $this->post(230, self::OTHER, 'post');
        $this->activity(28, self::MEMBER, 230, ['act_module_id' => 209]);
        // One that nothing can tell from the photo below it.
        $this->post(220, self::MEMBER, 'post');
        $this->activity(27, self::OTHER, 220, ['act_module_id' => 4, 'act_ip' => '10.0.0.' . self::MEMBER]);
        $this->add(self::PHOTOS, ['pho_id' => 220, 'pho_owner_id' => self::OTHER]);
        $this->add('peepso_likes', ['like_user_id' => self::OTHER, 'like_external_id' => self::MEMBER, 'like_module_id' => 0]);
        $this->add('peepso_report', ['rep_user_id' => self::OTHER, 'rep_external_id' => self::MEMBER, 'rep_module_id' => 0]);
        $this->add('peepso_group_members', ['gm_group_id' => 500, 'gm_user_id' => self::OTHER, 'gm_invited_by_id' => self::MEMBER, 'gm_accepted_by_id' => self::MEMBER]);
        $this->add('peepso_group_members', ['gm_group_id' => 0, 'gm_user_id' => self::MEMBER]);
        $this->thread(0, [self::MEMBER]);
        $this->add('peepso_photos_album', ['pho_album_id' => 1, 'pho_owner_id' => self::MEMBER]);
        $this->add('posts', ['ID' => 500, 'post_type' => 'peepso-group', 'post_author' => self::MEMBER]);
        $this->add('peepso_group_members', ['gm_group_id' => 500, 'gm_user_id' => self::MEMBER, 'gm_user_status' => 'member_owner']);
        foreach (Repo::OWN_ROWS as [$table, $column]) {
            $this->add($table, [$column => self::MEMBER]);
        }
        $this->post(600, self::OTHER, 'with @peepso_user_41(Gone Name)');
        $this->add('postmeta', ['post_id' => 600, 'meta_key' => 'peepso_human_friendly', 'meta_value' => 'with Gone Name']);
        $this->activity(60, self::OTHER, 601, ['act_module_id' => 4, 'act_description' => '@peepso_user_41(Gone Name)']);
        $this->add('peepso_revisions', ['id' => 61, 'user_id' => self::OTHER, 'content_before' => '@peepso_user_41(Gone Name)', 'content_after' => '@peepso_user_41(Gone Name)!']);
        $this->export(self::MEMBER);
    }

    private function runEverything(): void
    {
        foreach (Eraser::STEPS as $step) {
            self::assertSame(Eraser::DONE, Eraser::run($step, self::MEMBER), $step);
        }
    }

    /** Looks at every column in SCHEMA. A PeepSo table or column that is not listed there is not checked. */
    private function assertNothingLeft(): void
    {
        foreach ($this->dump() as $table => $rows) {
            foreach ($rows as $row) {
                foreach ($row as $column => $value) {
                    self::assertNotSame((string) self::MEMBER, (string) $value, "{$table}.{$column}");
                    self::assertNotSame('10.0.0.' . self::MEMBER, (string) $value, "{$table}.{$column}");
                    self::assertNotContains($value, ['secret', 'post', 'comment', 'left'], "{$table}.{$column}");
                    self::assertStringNotContainsString('Gone Name', (string) $value, "{$table}.{$column}");
                }
            }
        }
        self::assertDirectoryDoesNotExist($this->files . '/peepso/personaldata/41');
    }

    private function export(int $id): void
    {
        $dir = $this->files . '/peepso/personaldata/' . $id;
        mkdir($dir . '/json', 0777, true);
        file_put_contents($dir . '/export.zip', 'zip');
        file_put_contents($dir . '/json/personal-data.json', '{}');
    }

    private function text(int $postId): string
    {
        return (string) $this->rows('posts', "ID = {$postId}")[0]['post_content'];
    }

    private function connect(): PDO
    {
        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        $port    = getenv('BCC_TEST_DB_PORT');
        if ($port !== false && $port !== '') {
            return new PDO(
                sprintf(
                    'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                    getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1',
                    (int) $port,
                    getenv('BCC_TEST_DB_NAME') ?: 'bcc_test'
                ),
                getenv('BCC_TEST_DB_USER') ?: 'root',
                getenv('BCC_TEST_DB_PASS') ?: '',
                $options
            );
        }
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            if (getenv('GITHUB_ACTIONS') === 'true') {
                self::fail('pdo_sqlite is missing in CI: these statements would not run at all.');
            }
            self::markTestSkipped('Needs pdo_sqlite, or BCC_TEST_DB_PORT for MySQL.');
        }

        return new PDO('sqlite::memory:', null, null, $options);
    }

    /** @param array<string, int|string|null> $row */
    private function add(string $table, array $row): void
    {
        $marks = implode(',', array_fill(0, count($row), '?'));
        $names = implode(',', array_map(static fn (string $c): string => "`{$c}`", array_keys($row)));
        $this->pdo?->prepare("INSERT INTO {$this->prefix}{$table} ({$names}) VALUES ({$marks})")->execute(array_values($row));
    }

    private function post(int $id, int $author, string $text, string $type = Repo::TYPE_POST, string $status = 'publish'): void
    {
        $this->add('posts', ['ID' => $id, 'post_author' => $author, 'post_type' => $type, 'post_status' => $status, 'post_content' => $text]);
    }

    /** @param array<string, int|string> $more */
    private function activity(int $id, int $owner, int $externalId, array $more = []): void
    {
        $this->add(self::POSTS, $more + ['act_id' => $id, 'act_owner_id' => $owner, 'act_external_id' => $externalId, 'act_ip' => '10.0.0.' . $owner]);
    }

    /** A message with everything PeepSo writes for it: the text in four columns, an activity row, two inbox rows. */
    private function message(int $id, int $author, int $parent, string $text, string $type = Repo::TYPE_MESSAGE): void
    {
        $this->add('posts', [
            'ID' => $id, 'post_author' => $author, 'post_type' => $type, 'post_parent' => $parent, 'post_content' => $text,
            'post_title' => $text, 'post_excerpt' => $text, 'post_name' => $text, 'post_content_filtered' => $text, 'guid' => $text,
        ]);
        $this->activity(1000 + $id, $author, $id, ['act_module_id' => 6]);
        $this->add(self::INBOX, ['mrec_msg_id' => $id, 'mrec_user_id' => self::OTHER]);
        $this->add(self::INBOX, ['mrec_msg_id' => $id, 'mrec_user_id' => self::THIRD]);
    }

    /** @param list<int> $members */
    private function thread(int $rootId, array $members, bool $group = false): void
    {
        foreach ($members as $i => $member) {
            $this->add(self::PEOPLE, ['mpart_key' => $rootId * 10 + $i + 1, 'mpart_msg_id' => $rootId, 'mpart_user_id' => $member, 'mpart_is_group' => $group ? 1 : 0]);
        }
    }

    /** @return list<int> */
    private function people(int $rootId): array
    {
        $ids = array_map('intval', array_column($this->rows(self::PEOPLE, "mpart_msg_id = {$rootId}"), 'mpart_user_id'));
        sort($ids);

        return $ids;
    }

    /** @return list<string> */
    private function column(string $table, string $column): array
    {
        $values = array_map('strval', array_column($this->rows($table), $column));
        sort($values);

        return $values;
    }

    /** @return array<int|string, string> the IP address by activity id */
    private function ips(): array
    {
        $ips = array_column($this->rows(self::POSTS), 'act_ip', 'act_id');
        ksort($ips);

        return $ips;
    }

    /** @return list<array<string, int|string|null>> */
    private function rows(string $table, string $where = '1 = 1'): array
    {
        self::assertNotNull($this->pdo);
        $found = $this->pdo->query("SELECT * FROM {$this->prefix}{$table} WHERE {$where}");
        self::assertNotFalse($found);

        return $found->fetchAll(PDO::FETCH_ASSOC);
    }

    /** @return array<string, list<array<string, int|string|null>>> */
    private function dump(): array
    {
        $all = [];
        foreach (array_keys(self::SCHEMA) as $table) {
            $all[$table] = $this->rows($table);
        }

        return $all;
    }
}

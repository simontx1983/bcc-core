<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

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
        'posts' => "ID BIGINT, post_author BIGINT DEFAULT 0, post_type VARCHAR(20) DEFAULT 'peepso-post', post_status VARCHAR(20) DEFAULT 'publish', post_parent BIGINT DEFAULT 0, post_content VARCHAR(255) DEFAULT '', post_title VARCHAR(255) DEFAULT '', post_excerpt VARCHAR(255) DEFAULT '', post_name VARCHAR(200) DEFAULT '', post_content_filtered VARCHAR(255) DEFAULT ''",
        'postmeta' => "post_id BIGINT, meta_key VARCHAR(255), meta_value VARCHAR(255)",
        self::POSTS => "act_id BIGINT, act_owner_id BIGINT, act_external_id BIGINT, act_module_id INT DEFAULT 1, act_ip VARCHAR(64) NOT NULL DEFAULT '', act_repost_id BIGINT NOT NULL DEFAULT 0, act_link VARCHAR(100) NULL, act_link_title VARCHAR(100) NULL, act_description VARCHAR(255) NULL, act_comment_object_id BIGINT NOT NULL DEFAULT 0",
        'peepso_activity_ranking' => 'rank_act_id BIGINT',
        self::PEOPLE => 'mpart_key BIGINT, mpart_msg_id BIGINT, mpart_user_id BIGINT, mpart_is_group INT DEFAULT 0',
        self::INBOX  => 'mrec_msg_id BIGINT, mrec_user_id BIGINT',
        self::PHOTOS => 'pho_id BIGINT, pho_owner_id BIGINT, pho_post_id BIGINT DEFAULT 0',
        'peepso_photos_album' => 'pho_album_id BIGINT, pho_owner_id BIGINT',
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
        'peepso_revisions' => 'user_id BIGINT DEFAULT 0, post_id BIGINT DEFAULT 0',
        'peepso_polls_user_answers' => 'pu_user_id BIGINT DEFAULT 0, pu_poll_id BIGINT DEFAULT 0',
        'peepso_report' => 'rep_user_id BIGINT DEFAULT 0, rep_external_id BIGINT DEFAULT 0, rep_module_id INT DEFAULT 1',
        'peepso_gdpr_request_data' => 'request_user_id BIGINT',
        'peepso_users' => "usr_id BIGINT, usr_role VARCHAR(20) DEFAULT 'member'",
        'peepso_login_failed_attempts_logs' => 'attempts_username VARCHAR(255)',
        'peepso_group_members' => "gm_group_id BIGINT, gm_user_id BIGINT, gm_user_status VARCHAR(20) DEFAULT 'member'",
        'peepso_page_members' => "pm_page_id BIGINT, pm_user_id BIGINT, pm_user_status VARCHAR(20) DEFAULT 'member'",
    ];

    private ?PDO $pdo = null;
    private PdoWpdb $db;
    private string $prefix = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/member-eraser-stubs.php';
        $GLOBALS['__me_lookup_fails'] = false;
        $GLOBALS['__me_undeletable']  = [];
        $GLOBALS['__me_seen']         = [];
        $GLOBALS['__me_cleaned']      = [];

        $this->pdo    = $this->connect();
        $this->prefix = 'me' . bin2hex(random_bytes(3)) . '_';
        foreach (self::SCHEMA as $table => $columns) {
            $this->pdo->exec("CREATE TABLE {$this->prefix}{$table} ({$columns})");
        }
        $this->db        = new PdoWpdb($this->pdo, $this->prefix);
        $GLOBALS['wpdb'] = $this->db;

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
        $before = $this->dump();
        $GLOBALS['__me_lookup_fails'] = $lookupFails;

        self::assertSame(Eraser::REFUSED, Eraser::run($step, $userId));

        self::assertSame($before, $this->dump());
    }

    /** Author 0, participant 0 and `act_repost_id` 0 all exist, so a statement built with 0 would find rows. */
    public function testTheRepositoryNeverActsOnIdZero(): void
    {
        $this->message(100, 0, 0, 'erased');
        $this->post(200, 0, 'nobody');
        $this->activity(1, 0, 200);
        $this->thread(100, [0, self::OTHER]);
        $this->add('posts', ['ID' => 300, 'post_type' => 'peepso-page', 'post_author' => 0]);
        $this->add('peepso_page_members', ['pm_page_id' => 300, 'pm_user_id' => 0]);
        $this->add(self::PHOTOS, ['pho_id' => 0, 'pho_owner_id' => 0]);
        $this->add('peepso_likes', ['like_user_id' => 0]);
        $before = $this->dump();

        self::assertSame([], Repo::postIdsBy(0, [Repo::TYPE_MESSAGE, Repo::TYPE_POST], 9));
        self::assertSame([], Repo::activitiesOf([200], 0));
        self::assertSame([], Repo::plainRepostsOf([0], 9));
        self::assertSame([], Repo::threadsOf(0, 9));
        self::assertSame([], Repo::threadsWithSomeoneLeft([0]));
        self::assertSame([], Repo::threadPostIds(0, 9));
        self::assertSame([], Repo::photoIdsOf(0, 9));
        self::assertSame([], Repo::photoActivityIds([200], 0));
        self::assertSame([], Repo::ownedIds(Repo::PAGES, 0, 9));
        self::assertSame([], Repo::membershipsOf(Repo::PAGES, 0, 9));
        self::assertNull(Repo::countWithout(Repo::PAGES, 300, 0, ''));
        self::assertSame(0, Repo::blankMessages([100], 0));
        self::assertSame(0, Repo::clearOwner(Repo::PAGES, [300], 0));
        self::assertSame(0, Repo::deleteMemberships(Repo::PAGES, [300], 0));
        self::assertSame(0, Repo::deleteOwnRows('peepso_likes', 'like_user_id', 0));
        self::assertSame(0, Repo::deleteAlbumsOf(0));
        self::assertSame(0, Repo::deleteThreadParticipants(0));
        foreach ([[], [0], [-1]] as $none) {
            self::assertSame(0, Repo::blankActivities($none));
            self::assertSame(0, Repo::deleteActivities($none));
            self::assertSame(0, Repo::deletePostMeta($none));
            self::assertSame(0, Repo::deleteMessageActivities($none));
            self::assertSame(0, Repo::deleteInboxRowsOf($none));
            self::assertSame(0, Repo::deletePhotos($none));
            self::assertSame(0, Repo::leaveThreads($none, true));
            self::assertSame(0, Repo::leaveThreads($none, false));
            self::assertTrue(Repo::deleteAttachedRows($none, $none));
        }

        self::assertSame($before, $this->dump());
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
            foreach (['post_content', 'post_title', 'post_excerpt', 'post_name', 'post_content_filtered'] as $column) {
                self::assertSame('', $row[$column], $column);
            }
        }
        self::assertSame('their answer', $this->rows('posts', 'ID = 101')[0]['post_content']);
        self::assertSame(['theirs'], array_column($this->rows('postmeta'), 'meta_value'));
        self::assertSame(['1101', '50'], $this->column(self::POSTS, 'act_id'), 'the other member\'s message, and a photo with the same number');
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

        $this->db->failOn = '/peepso_message_participants/';
        self::assertNull(PeepSoMessageRepository::conversationsWithDeletedPeerOrUnknown([100]), 'a failed read is not "still here"');
    }

    public function testAThreadWithNobodyLeftGoesAsAWhole(): void
    {
        // 43 has no account either, although a participant row still names it.
        $this->thread(100, [self::MEMBER, 43]);
        $this->message(100, self::MEMBER, 0, 'one');
        $this->message(101, 43, 100, 'two');
        $this->message(102, self::MEMBER, 100, 'left', Repo::TYPE_NOTICE);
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
            $this->add('peepso_saved_posts', ['user_id' => self::THIRD, 'post_id' => $post]);
            $this->add('peepso_revisions', ['user_id' => self::THIRD, 'post_id' => $post]);
            $this->add('peepso_polls_user_answers', ['pu_user_id' => self::THIRD, 'pu_poll_id' => $post]);
            $this->add('peepso_likes', ['like_user_id' => self::THIRD, 'like_external_id' => $post]);
            $this->add('peepso_report', ['rep_user_id' => self::THIRD, 'rep_external_id' => $post]);
        }
        // The same number, but a photo's.
        $this->add('peepso_likes', ['like_user_id' => self::THIRD, 'like_external_id' => 200, 'like_module_id' => 4]);

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));

        self::assertSame(['22'], $this->column('peepso_activity_ranking', 'rank_act_id'));
        self::assertSame(['22'], $this->column('peepso_activity_views', 'act_id'));
        self::assertSame(['22'], $this->column('peepso_activity_read', 'act_id'));
        self::assertSame(['22'], $this->column('peepso_reactions', 'reaction_act_id'));
        self::assertCount(2, $this->rows('peepso_notifications'));
        self::assertSame(['202'], $this->column('peepso_activity_followers', 'post_id'));
        self::assertSame(['202'], $this->column('peepso_saved_posts', 'post_id'));
        self::assertSame(['202'], $this->column('peepso_revisions', 'post_id'));
        self::assertSame(['202'], $this->column('peepso_polls_user_answers', 'pu_poll_id'));
        self::assertSame(['202'], $this->column('peepso_report', 'rep_external_id'));
        self::assertSame(['1', '4'], $this->column('peepso_likes', 'like_module_id'));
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
        // Another member's photo post with the number of this member's photo.
        $this->activity(23, self::OTHER, 7, ['act_module_id' => 4]);
        $this->add('peepso_activity_views', ['user_id' => self::THIRD, 'act_id' => 21]);
        $this->add('peepso_photos_album', ['pho_album_id' => 1, 'pho_owner_id' => self::MEMBER]);
        $this->add('peepso_photos_album', ['pho_album_id' => 2, 'pho_owner_id' => self::OTHER]);

        self::assertSame(Eraser::MORE, Eraser::run(Eraser::STEP_PHOTOS, self::MEMBER));
        self::assertCount(2, $this->rows(self::PHOTOS), 'the files of the post are found through its photo rows');

        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_POSTS, self::MEMBER));
        self::assertSame(Eraser::DONE, Eraser::run(Eraser::STEP_PHOTOS, self::MEMBER));

        self::assertSame(['8'], $this->column(self::PHOTOS, 'pho_id'));
        self::assertSame(['22', '23'], $this->column(self::POSTS, 'act_id'));
        self::assertSame(['2'], $this->column('peepso_photos_album', 'pho_album_id'));
        self::assertSame([], $this->rows('peepso_activity_views'));
    }

    // ── Communities and pages ────────────────────────────────────────────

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
            'threads: the read'            => [Eraser::STEP_THREADS, '/^SELECT mpart_key/'],
            'threads: who else is there'   => [Eraser::STEP_THREADS, '/^SELECT DISTINCT mp\./'],
            'threads: taking the member out' => [Eraser::STEP_THREADS, '/^UPDATE \S*participants/'],
            'messages: the read'           => [Eraser::STEP_MESSAGES, '/^SELECT ID AS id/'],
            'messages: the activity rows'  => [Eraser::STEP_MESSAGES, '/^DELETE FROM \S*activities/'],
            'messages: the text'           => [Eraser::STEP_MESSAGES, '/^UPDATE \S*posts/'],
            'messages: is there a table'   => [Eraser::STEP_MESSAGES, '/^SHOW TABLES/'],
            'posts: the read'              => [Eraser::STEP_POSTS, '/^SELECT ID AS id/'],
            'posts: the activity rows'     => [Eraser::STEP_POSTS, '/^SELECT act_id, act_external_id/'],
            'posts: the reposts'           => [Eraser::STEP_POSTS, '/^SELECT a\.act_id/'],
            'posts: emptying the rows'     => [Eraser::STEP_POSTS, '/^UPDATE \S*activities/'],
            'photos: the read'             => [Eraser::STEP_PHOTOS, '/^SELECT pho_id/'],
            'memberships: the read'        => [Eraser::STEP_MEMBERSHIPS, '/^SELECT DISTINCT gm_group_id/'],
            'memberships: the count'       => [Eraser::STEP_MEMBERSHIPS, '/^SELECT COUNT/'],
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
        foreach (['u_gone', 'gone@example.test', 'u_other', ''] as $name) {
            $this->add('peepso_login_failed_attempts_logs', ['attempts_username' => $name]);
        }

        self::assertSame(Eraser::DONE, Eraser::eraseFailedSignIns(['u_gone', ' gone@example.test ', '']));
        self::assertSame(['', 'u_other'], $this->column('peepso_login_failed_attempts_logs', 'attempts_username'));

        self::assertSame(Eraser::DONE, Eraser::eraseFailedSignIns(['', ' ']));
        self::assertCount(2, $this->rows('peepso_login_failed_attempts_logs'));

        $this->db->failOn = '/^DELETE/';
        self::assertSame(Eraser::FAILED, Eraser::eraseFailedSignIns(['u_other']));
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
        $this->add('peepso_photos_album', ['pho_album_id' => 1, 'pho_owner_id' => self::MEMBER]);
        $this->add('posts', ['ID' => 500, 'post_type' => 'peepso-group', 'post_author' => self::MEMBER]);
        $this->add('peepso_group_members', ['gm_group_id' => 500, 'gm_user_id' => self::MEMBER, 'gm_user_status' => 'member_owner']);
        foreach (Repo::OWN_ROWS as [$table, $column]) {
            $this->add($table, [$column => self::MEMBER]);
        }
    }

    private function runEverything(): void
    {
        foreach (Eraser::STEPS as $step) {
            self::assertSame(Eraser::DONE, Eraser::run($step, self::MEMBER), $step);
        }
    }

    /** Looks at every column of every table, so a table nobody thought of cannot hide. */
    private function assertNothingLeft(): void
    {
        foreach ($this->dump() as $table => $rows) {
            foreach ($rows as $row) {
                foreach ($row as $column => $value) {
                    self::assertNotSame((string) self::MEMBER, (string) $value, "{$table}.{$column}");
                    self::assertNotSame('10.0.0.' . self::MEMBER, (string) $value, "{$table}.{$column}");
                    self::assertNotContains($value, ['secret', 'post', 'comment', 'left'], "{$table}.{$column}");
                }
            }
        }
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
            'post_title' => $text, 'post_excerpt' => $text, 'post_name' => $text, 'post_content_filtered' => $text,
        ]);
        $this->activity(1000 + $id, $author, $id, ['act_module_id' => 6]);
        $this->add(self::INBOX, ['mrec_msg_id' => $id, 'mrec_user_id' => self::OTHER]);
        $this->add(self::INBOX, ['mrec_msg_id' => $id, 'mrec_user_id' => self::THIRD]);
    }

    /** @param list<int> $members */
    private function thread(int $rootId, array $members, bool $group = false): void
    {
        foreach ($members as $i => $member) {
            $this->add(self::PEOPLE, ['mpart_key' => $rootId * 10 + $i, 'mpart_msg_id' => $rootId, 'mpart_user_id' => $member, 'mpart_is_group' => $group ? 1 : 0]);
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

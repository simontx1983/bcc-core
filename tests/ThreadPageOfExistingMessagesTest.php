<?php

declare(strict_types=1);

namespace BCC\Core\Repositories\Tests;

use BCC\Core\Repositories\PeepSoMessageRepository;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\CoversMethod;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A page of a conversation is chosen from the messages that can be shown, so
 * a caller that asks for one more than it shows can tell whether there are
 * older ones. A recipient row without its message takes no place.
 *
 * Runs the real statements on SQLite, or on MySQL / MariaDB when
 * BCC_TEST_DB_PORT is set (with _HOST, _USER, _PASS and _NAME, as in
 * GroupFactsAllRowSqlTest).
 */
#[CoversMethod(PeepSoMessageRepository::class, 'findMessagesInConversation')]
#[CoversMethod(PeepSoMessageRepository::class, 'findMessagesInConversationOrUnknown')]
final class ThreadPageOfExistingMessagesTest extends TestCase
{
    private const ROOT   = 101;
    private const VIEWER = 7;
    private const PEER   = 8;

    private const OPTIONS = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true];

    private PDO $pdo;

    private string $prefix = 'wp_';

    /** @var mixed */
    private $priorWpdb;

    protected function setUp(): void
    {
        parent::setUp();
        $this->priorWpdb = $GLOBALS['wpdb'] ?? null;
        require_once __DIR__ . '/Stubs/pdo-wpdb.php';

        $port = (string) getenv('BCC_TEST_DB_PORT');
        $port === '' ? $this->openSqlite() : $this->openMysql((int) $port);
        $GLOBALS['wpdb'] = new PdoWpdb($this->pdo, $this->prefix);

        // Ten messages, 101 (the root) to 110.
        for ($id = self::ROOT; $id < self::ROOT + 10; $id++) {
            $this->message($id);
        }
        // The first message can name itself as its parent, or nothing.
        $this->pdo->exec("UPDATE {$this->prefix}peepso_message_recipients SET mrec_parent_id = 0 WHERE mrec_msg_id = " . self::ROOT);
    }

    private function openSqlite(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            if (getenv('GITHUB_ACTIONS') === 'true') {
                self::fail('pdo_sqlite is required in CI.');
            }
            self::markTestSkipped('pdo_sqlite is not loaded (run with -d extension=pdo_sqlite).');
        }

        $this->pdo = new PDO('sqlite::memory:', null, null, self::OPTIONS);
        $this->pdo->exec('CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_parent INT, post_author INT, post_content TEXT, post_date_gmt TEXT, post_type TEXT, post_status TEXT)');
        $this->pdo->exec('CREATE TABLE wp_peepso_message_recipients (mrec_msg_id INT, mrec_parent_id INT, mrec_user_id INT, mrec_viewed INT DEFAULT 0, mrec_deleted INT DEFAULT 0)');
    }

    private function openMysql(int $port): void
    {
        if (!extension_loaded('pdo_mysql')) {
            self::markTestSkipped('pdo_mysql is not loaded (run with -d extension=pdo_mysql).');
        }

        $this->prefix = 'tpm_' . bin2hex(random_bytes(4)) . '_';
        $this->pdo    = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('BCC_TEST_DB_HOST') ?: '127.0.0.1', $port, getenv('BCC_TEST_DB_NAME') ?: 'bcc_test'),
            getenv('BCC_TEST_DB_USER') ?: 'root',
            getenv('BCC_TEST_DB_PASS') ?: 'root',
            self::OPTIONS
        );
        $this->pdo->exec("CREATE TABLE {$this->prefix}posts (
            ID BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            post_author BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            post_parent BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            post_content LONGTEXT NOT NULL,
            post_date_gmt DATETIME NOT NULL,
            post_type VARCHAR(20) NOT NULL DEFAULT 'post',
            post_status VARCHAR(20) NOT NULL DEFAULT 'publish',
            KEY type_status_date (post_type, post_status, post_date_gmt, ID),
            KEY post_parent (post_parent)
        ) ENGINE=InnoDB");
        // PeepSo's own columns and indexes: nothing here is unique.
        $this->pdo->exec("CREATE TABLE {$this->prefix}peepso_message_recipients (
            mrec_msg_id BIGINT(20) UNSIGNED NOT NULL,
            mrec_parent_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
            mrec_user_id BIGINT(20) UNSIGNED NOT NULL,
            mrec_viewed TINYINT(1) UNSIGNED DEFAULT 0,
            mrec_deleted TINYINT(1) UNSIGNED DEFAULT 0,
            INDEX mrec_msg_id (mrec_msg_id), INDEX mrec_user (mrec_user_id)
        ) ENGINE=InnoDB");
    }

    protected function tearDown(): void
    {
        if ($this->prefix !== 'wp_') {
            $this->pdo->exec("DROP TABLE {$this->prefix}posts, {$this->prefix}peepso_message_recipients");
        }
        if ($this->priorWpdb === null) {
            unset($GLOBALS['wpdb']);
        } else {
            $GLOBALS['wpdb'] = $this->priorWpdb;
        }
        parent::tearDown();
    }

    private function message(int $id, int $root = self::ROOT, string $type = 'peepso-message'): void
    {
        $this->pdo->prepare("INSERT INTO {$this->prefix}posts (ID, post_parent, post_author, post_content, post_date_gmt, post_type, post_status) VALUES (?, ?, ?, ?, ?, ?, 'publish')")
            ->execute([$id, $id === $root ? 0 : $root, self::PEER, "text {$id}", gmdate('Y-m-d H:i:s', 1_796_000_000 + $id * 60), $type]);
        $this->received($id, self::VIEWER, $root);
        $this->received($id, self::PEER, $root);
    }

    private function received(int $id, int $user, int $root = self::ROOT): void
    {
        $this->pdo->prepare("INSERT INTO {$this->prefix}peepso_message_recipients (mrec_msg_id, mrec_parent_id, mrec_user_id) VALUES (?, ?, ?)")
            ->execute([$id, $root, $user]);
    }

    private function lose(int $id): void
    {
        $this->pdo->exec("DELETE FROM {$this->prefix}posts WHERE ID = {$id}");
    }

    /** @return list<int> the page's message ids, from both reads */
    private static function page(int $limit, int $offset): array
    {
        $rows = PeepSoMessageRepository::findMessagesInConversationOrUnknown(self::ROOT, self::VIEWER, $limit, $offset);
        self::assertSame($rows, PeepSoMessageRepository::findMessagesInConversation(self::ROOT, self::VIEWER, $limit, $offset));
        self::assertIsArray($rows);

        return array_column($rows, 'id');
    }

    /**
     * Pages of 4, read as a caller does: 5 at a time, the fifth only to see
     * whether there is more. 110-107 is the first page, 106 the extra one.
     *
     * @return array<string, array{int}>
     */
    public static function lost(): array
    {
        return [
            'the extra message itself'  => [106],
            'the last one of the page'  => [107],
            'the newest'                => [110],
            'in the middle of the page' => [108],
        ];
    }

    /** ⭐ One lost message, and the older ones are still found. */
    #[DataProvider('lost')]
    public function testALostMessageDoesNotEndTheConversationEarly(int $lost): void
    {
        $this->lose($lost);
        $left = array_values(array_diff(range(101, 110), [$lost]));

        self::assertSame(array_slice($left, -5), self::page(5, 0), 'a full page and the extra one');
        self::assertSame(array_slice($left, -9, 5), self::page(5, 4), 'the next page starts where the first ended');
        self::assertSame([101], self::page(5, 8), 'the last page: nothing older');
    }

    /** Whole pages of lost messages are passed over too. */
    public function testManyLostMessagesInARow(): void
    {
        foreach (range(103, 109) as $id) {
            $this->lose($id);
        }

        self::assertSame([101, 102, 110], self::page(5, 0));
    }

    /** What the second read would leave out takes no place in the page either. */
    public function testAMessageThatIsNotShownTakesNoPlace(): void
    {
        $this->pdo->exec("UPDATE {$this->prefix}posts SET post_status = 'trash' WHERE ID = 109");
        $this->pdo->exec("UPDATE {$this->prefix}posts SET post_type = 'post' WHERE ID = 108");
        $this->pdo->exec("UPDATE {$this->prefix}posts SET post_type = 'peepso-message-notic' WHERE ID = 107");

        self::assertSame([104, 105, 106, 107, 110], self::page(5, 0));
    }

    /** Two recipient rows for one message are one message. */
    public function testAMessageReceivedTwiceTakesOnePlace(): void
    {
        $this->received(110, self::VIEWER);
        $this->received(107, self::VIEWER);

        self::assertSame([106, 107, 108, 109, 110], self::page(5, 0));
        self::assertSame([102, 103, 104, 105, 106], self::page(5, 4));
    }

    /** The first message is read apart from its replies; the same rules hold. */
    public function testTheFirstMessageFollowsTheSameRules(): void
    {
        $this->received(self::ROOT, self::VIEWER);
        self::assertSame([101, 102], self::page(5, 8), 'received twice, shown once');

        $this->pdo->exec("UPDATE {$this->prefix}posts SET post_status = 'trash' WHERE ID = " . self::ROOT);
        self::assertSame([102], self::page(5, 8), 'not shown any more, its replies still are');
    }

    /**
     * PeepSo names the conversation twice, on the message (post_parent) and on
     * its recipient rows (mrec_parent_id), always with the same id. The read
     * relies on that, so a reply with two different parents is left out on
     * purpose. A count before the release is the check that there are none.
     */
    public function testAReplyBelongsToTheConversationByBothItsParents(): void
    {
        $this->message(120, 120);
        $this->pdo->exec("UPDATE {$this->prefix}posts SET post_parent = 120 WHERE ID = 109");
        $this->pdo->exec("UPDATE {$this->prefix}peepso_message_recipients SET mrec_parent_id = 120 WHERE mrec_msg_id = 107");

        self::assertSame([104, 105, 106, 108, 110], self::page(5, 0));
    }

    /** Unchanged: own rows only, this conversation only, oldest first. */
    public function testWhoseMessagesTheyAreIsUnchanged(): void
    {
        $this->message(120, 120);
        $this->pdo->exec("DELETE FROM {$this->prefix}peepso_message_recipients WHERE mrec_msg_id = 109 AND mrec_user_id = " . self::VIEWER);
        $this->pdo->exec("UPDATE {$this->prefix}peepso_message_recipients SET mrec_deleted = 1 WHERE mrec_msg_id = 108");

        self::assertSame([105, 106, 107, 108, 110], self::page(5, 0));
        self::assertSame([], PeepSoMessageRepository::findMessagesInConversation(self::ROOT, 9, 5, 0));
    }
}

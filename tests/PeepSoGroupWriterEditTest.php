<?php

declare(strict_types=1);

namespace BCC\Core\Tests;

use BCC\Core\PeepSo\PeepSoGroupWriter as Writer;
use BCC\Core\Repositories\PeepSoGroupMembershipWriteRepository as MembershipWrites;
use BCC\Core\Tests\Stubs\PdoWpdb;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * The staff doors on a community itself: its name, description and privacy, and its cover picture.
 * PeepSo and WordPress are stubbed as they behave (tests/Stubs/group-edit-stubs.php); the privacy and
 * meta reads run on SQLite.
 */
#[RequiresPhpExtension('pdo_sqlite')]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PeepSoGroupWriterEditTest extends TestCase
{
    private const GROUP = 40;
    private const OTHER = 41;
    private const LOCKS = ['+bcc_group_owner_40', '-bcc_group_owner_40'];
    /** What WordPress announces when it writes one field of a post, in its order. */
    private const SAVED = ['edit_post_peepso-group', 'edit_post', 'save_post_peepso-group', 'save_post', 'wp_insert_post', 'wp_after_insert_post'];
    private const URL   = 'https://example.test/groups/40/abc-cover.jpg';

    private PDO $pdo;
    private PdoWpdb $db;
    private string $dir = '';

    protected function setUp(): void
    {
        require_once __DIR__ . '/Stubs/group-edit-stubs.php';
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bcc-ge-' . bin2hex(random_bytes(4)) . DIRECTORY_SEPARATOR;
        mkdir($this->dir);
        $GLOBALS['__ge'] = [
            'busy' => [], 'locks' => [], 'dir' => $this->dir, 'cache' => [], 'filter' => null,
            'lose' => [], 'throw' => false, 'sent' => [], 'request' => [], 'saved' => [], 'before' => null, 'actions' => [], 'waited' => null,
        ];

        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdo->exec('CREATE TABLE t_users (ID INTEGER)');
        $this->pdo->exec('CREATE TABLE t_posts (ID INTEGER, post_author INTEGER, post_type TEXT, post_status TEXT, post_name TEXT, post_title TEXT, post_content TEXT, post_modified TEXT, post_modified_gmt TEXT)');
        $this->pdo->exec('CREATE TABLE t_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT)');
        $this->pdo->exec('CREATE TABLE t_peepso_group_members (gm_id INTEGER, gm_user_id INTEGER, gm_group_id INTEGER, gm_user_status TEXT)');
        $this->db        = new PdoWpdb($this->pdo, 't_');
        $GLOBALS['wpdb'] = $this->db;

        foreach ([self::GROUP, self::OTHER] as $id) {
            $this->pdo->exec("INSERT INTO t_posts VALUES ({$id}, 1, 'peepso-group', 'publish', 'old-name', 'Old name', 'Old text', 'then', 'then')");
            $this->meta('peepso_group_privacy', '0', $id);
        }
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '*') ?: []);
        rmdir($this->dir);
    }

    // ── The edit ─────────────────────────────────────────────────────────

    public function testAllThreeChange(): void
    {
        $other = $this->stored(self::OTHER);

        self::assertSame(
            ['outcome' => 'done', 'reason' => null, 'changed' => ['name', 'description', 'privacy'], 'privacy_from' => 0],
            Writer::updatePlainGroup(self::GROUP, ['name' => 'New name', 'description' => 'New text', 'privacy' => 1])
        );

        self::assertSame(['New name', 'New text', 'old-name', ['1']], $this->stored(), 'and the address is the old one');
        self::assertSame($other, $this->stored(self::OTHER));
        self::assertSame([['2026-01-02 03:00:00', '2026-01-02 08:00:00', 'publish', 1]], $this->pdo->query('SELECT post_modified, post_modified_gmt, post_status, post_author FROM t_posts WHERE ID = 40')->fetchAll(PDO::FETCH_NUM));
        self::assertSame(['then'], $this->column('SELECT post_modified FROM t_posts WHERE ID = 41'));
        self::assertSame(['t_posts', 't_postmeta'], array_map(static fn (string $sql): string => explode(' ', $sql)[1], array_values(preg_grep('/^UPDATE/', $this->db->log) ?: [])), 'the privacy last');
        self::assertSame([], $GLOBALS['__ge']['actions'], 'no rename or privacy notice to every member');
        self::assertSame(self::LOCKS, $GLOBALS['__ge']['locks']);
    }

    /** @return array<string, array{array<string, string|int>, list<string>}> */
    public static function single(): array
    {
        return [
            'only the name'             => [['name' => 'New name'], ['name']],
            'only the text'             => [['description' => 'New text'], ['description']],
            'the text emptied'          => [['description' => ''], ['description']],
            'only the privacy'          => [['privacy' => 2], ['privacy']],
            'what is the same is not written' => [['name' => 'Old name', 'description' => 'New text', 'privacy' => 0], ['description']],
        ];
    }

    /**
     * @param array{name?: string, description?: string, privacy?: int} $changes
     * @param list<string> $fields
     */
    #[DataProvider('single')]
    public function testOnlyWhatChangesIsWritten(array $changes, array $fields): void
    {
        self::assertSame(['outcome' => 'done', 'reason' => null, 'changed' => $fields, 'privacy_from' => 0], Writer::updatePlainGroup(self::GROUP, $changes));
        $text = array_values(array_diff($fields, ['privacy']));
        self::assertSame(in_array('privacy', $fields, true) ? [['privacy' => $changes['privacy'] ?? null]] : [], $GLOBALS['__ge']['sent']);

        $columns = ['name' => 'post_title', 'description' => 'post_content'];
        $writes  = array_values(preg_grep('/^UPDATE t_posts/', $this->db->log) ?: []);
        self::assertCount($text === [] ? 0 : 1, $writes);
        if ($text !== []) {
            preg_match_all('/(\w+) = /', (string) strstr($writes[0], ' WHERE ', true), $set);
            self::assertSame([$columns[$text[0]], 'post_modified', 'post_modified_gmt'], $set[1], 'never the owner, the status or the address');
        }
        self::assertSame($text === [] ? [] : self::SAVED, array_column($GLOBALS['__ge']['saved'], 0));
    }

    /** The search and others listen to these. They must see the new text. */
    public function testTheSavedPostIsAnnouncedWithTheNewText(): void
    {
        get_post(self::GROUP);
        Writer::updatePlainGroup(self::GROUP, ['name' => 'New name']);

        self::assertSame(array_map(static fn (string $hook): array => [$hook, self::GROUP, 'New name'], self::SAVED), $GLOBALS['__ge']['saved']);
        self::assertSame('Old name', $GLOBALS['__ge']['before']);
    }

    /** @return array<string, array{string, string}> */
    public static function meanwhile(): array
    {
        return ['another owner' => ['post_author', '7'], 'taken offline' => ['post_status', 'draft'], 'another address' => ['post_name', 'moved']];
    }

    /** wp-admin takes no lock. What it saves at that moment stays. */
    #[DataProvider('meanwhile')]
    public function testAnotherFieldThatChangesDuringTheEditStays(string $column, string $value): void
    {
        $this->during('/^UPDATE t_posts/', fn () => $this->pdo->exec("UPDATE t_posts SET {$column} = '{$value}' WHERE ID = 40"));

        self::assertSame('done', Writer::updatePlainGroup(self::GROUP, ['name' => 'New name'])['outcome']);
        self::assertSame([$value], $this->column("SELECT {$column} FROM t_posts WHERE ID = 40"));
        self::assertSame('New name', $this->stored()[0]);
    }

    /** A community that goes to the trash at the last moment is not written, and nothing is announced. */
    public function testATrashedCommunityKeepsItsText(): void
    {
        $this->during('/^UPDATE t_posts/', fn () => $this->pdo->exec("UPDATE t_posts SET post_status = 'trash' WHERE ID = 40"));

        self::assertSame(['outcome' => 'unavailable', 'reason' => null, 'changed' => [], 'privacy_from' => 0], Writer::updatePlainGroup(self::GROUP, ['name' => 'New name']));
        self::assertSame('Old name', $this->stored()[0]);
        self::assertSame([], $GLOBALS['__ge']['saved']);
    }

    public function testTheStatementOnlyKnowsCommunities(): void
    {
        $this->pdo->exec("INSERT INTO t_posts VALUES (50, 1, 'post', 'publish', 'a', 'A', 'a', '', '')");
        self::assertSame(0, MembershipWrites::updateGroupText(50, 'New name', null));
        foreach ([[0, 'x', null], [-1, 'x', null], [40, null, null]] as [$id, $name, $text]) {
            self::assertFalse(MembershipWrites::updateGroupText($id, $name, $text));
        }
        self::assertSame(['A'], $this->column('SELECT post_title FROM t_posts WHERE ID = 50'));
    }

    // ── Ordinary communities only ────────────────────────────────────────

    /** @return array<string, array{list<string>, string, string|null}> */
    public static function kinds(): array
    {
        return [
            'a Hall'                 => [['hall'], 'refused', 'not_ordinary'],
            'a holder group'         => [['holders'], 'refused', 'not_ordinary'],
            'a delegator community'  => [['delegators'], 'refused', 'not_ordinary'],
            'a system group'         => [['system'], 'refused', 'not_ordinary'],
            'a kind of tomorrow'     => [['guild'], 'refused', 'not_ordinary'],
            'an empty row before it' => [['', 'hall'], 'refused', 'not_ordinary'],
            'only an empty row'      => [[''], 'done', null],
        ];
    }

    /** @param list<string> $kinds */
    #[DataProvider('kinds')]
    public function testOnlyAnOrdinaryCommunityIsChanged(array $kinds, string $outcome, ?string $reason): void
    {
        $file = $this->cover();
        foreach ($kinds as $kind) {
            $this->meta('_bcc_group_kind', $kind);
        }
        $this->meta('_bcc_group_kind', 'hall', self::OTHER);
        $before = $this->stored();

        $edit = Writer::updatePlainGroup(self::GROUP, ['name' => 'New name', 'privacy' => 1]);
        self::assertSame([$outcome, $reason], [$edit['outcome'], $edit['reason']]);
        self::assertSame(['outcome' => $outcome, 'reason' => $reason], Writer::removeGroupCover(self::GROUP));
        if ($outcome === 'refused') {
            self::assertSame($before, $this->stored());
            self::assertFileExists($file);
        }
    }

    public function testAKindThatCannotBeReadStops(): void
    {
        $file = $this->cover();
        $this->db->failOn = '/_bcc_group_kind/';
        $this->refused(['outcome' => 'unavailable', 'reason' => null, 'changed' => [], 'privacy_from' => null], ['name' => 'New name']);
        self::assertSame(['outcome' => 'unavailable', 'reason' => null], Writer::removeGroupCover(self::GROUP));
        self::assertFileExists($file);
    }

    public function testNothingToChangeWritesNothing(): void
    {
        $this->refused(['outcome' => 'unchanged', 'reason' => null, 'changed' => [], 'privacy_from' => 0], ['name' => 'Old name', 'description' => 'Old text', 'privacy' => 0]);
    }

    /** @return array<string, array{string}> */
    public static function texts(): array
    {
        return [
            'quotes'            => ['Rock \'n\' "Roll"'],
            'backslashes'       => ['C:\new\table \\\\server'],
            'both'              => ["\\'quoted\\' and \\\"escaped\\\""],
            'a last backslash'  => ['ends with \\'],
            'lines and letters' => ["first\nsecond é ✓"],
        ];
    }

    /** WordPress strips one level of slashes from whatever is saved. */
    #[DataProvider('texts')]
    public function testTheTextArrivesAsTyped(string $text): void
    {
        self::assertSame('done', Writer::updatePlainGroup(self::GROUP, ['name' => $text, 'description' => $text])['outcome']);
        self::assertSame([$text, $text], array_slice($this->stored(), 0, 2));

        self::assertSame('unchanged', Writer::updatePlainGroup(self::GROUP, ['name' => $text, 'description' => $text])['outcome'], 'and saving it again changes nothing');
    }

    /** A save filter may rewrite the text. What it stores is what was asked for. */
    public function testTextThatWordPressCleansIsStillDone(): void
    {
        $GLOBALS['__ge']['filter'] = static fn (string $slashed): string => trim(strip_tags($slashed));

        self::assertSame('done', Writer::updatePlainGroup(self::GROUP, ['description' => ' <b>It\'s</b> new '])['outcome']);
        self::assertSame("It's new", $this->stored()[1]);
        self::assertSame('bad_value', Writer::updatePlainGroup(self::GROUP, ['name' => '<i></i>'])['reason'], 'a name of which nothing is left');
        self::assertSame('Old name', $this->stored()[0]);
    }

    /** What the request holds must not steer the listeners on the post write. */
    public function testTheRequestIsPinnedDuringTheWrite(): void
    {
        $_POST = ['group_id' => '99', 'type' => 'photo', 'own' => 'x'];
        Writer::updatePlainGroup(self::GROUP, ['name' => 'New name']);

        self::assertSame(0, $GLOBALS['__ge']['request'][0]['group_id']);
        self::assertSame('', $GLOBALS['__ge']['request'][0]['type']);
        self::assertArrayNotHasKey('own', $GLOBALS['__ge']['request'][0]);
        self::assertSame(['group_id' => '99', 'type' => 'photo', 'own' => 'x'], $_POST);
    }

    // ── Privacy only becomes stricter ────────────────────────────────────

    /** @return array<string, array{int, int, string}> */
    public static function privacies(): array
    {
        return [
            'open to closed'   => [0, 1, 'done'],
            'open to secret'   => [0, 2, 'done'],
            'closed to secret' => [1, 2, 'done'],
            'closed to open'   => [1, 0, 'refused'],
            'closed stays'     => [1, 1, 'unchanged'],
        ];
    }

    #[DataProvider('privacies')]
    public function testPrivacyOnlyBecomesStricter(int $from, int $to, string $outcome): void
    {
        $this->privacy($from);
        $answer = Writer::updatePlainGroup(self::GROUP, ['privacy' => $to]);

        self::assertSame($outcome, $answer['outcome']);
        self::assertSame($outcome === 'refused' ? 'privacy_cannot_open' : null, $answer['reason']);
        self::assertSame([(string) ($outcome === 'done' ? $to : $from)], $this->stored()[3]);
    }

    public function testARefusedPrivacyRefusesTheWholeEdit(): void
    {
        $this->privacy(1);
        $this->refused(['outcome' => 'refused', 'reason' => 'privacy_cannot_open', 'changed' => [], 'privacy_from' => null], ['name' => 'New name', 'privacy' => 0]);
    }

    /** A community can have two privacy rows; everywhere else the stricter one counts. */
    public function testTheStrictestOfTwoPrivacyRowsCounts(): void
    {
        $this->meta('peepso_group_privacy', '1');
        $this->refused(['outcome' => 'refused', 'reason' => 'privacy_cannot_open', 'changed' => [], 'privacy_from' => null], ['privacy' => 0]);
    }

    /** The one to record is what the edit found, not what the caller saw before it waited. */
    public function testTheOldPrivacyIsTheOneReadUnderTheLock(): void
    {
        $GLOBALS['__ge']['waited'] = fn () => $this->privacy(1);
        self::assertSame(['outcome' => 'done', 'reason' => null, 'changed' => ['privacy'], 'privacy_from' => 1], Writer::updatePlainGroup(self::GROUP, ['privacy' => 2]));
    }

    // ── A secret community is out of staff's reach ───────────────────────

    /** @return array<string, array{array<string, string|int>}> */
    public static function edits(): array
    {
        return [
            'a name'            => [['name' => 'New name']],
            'the name it has'   => [['name' => 'Old name']],
            'a name of nothing' => [['name' => ' ']],
            'a text'            => [['description' => 'New text']],
            'secret again'      => [['privacy' => 2]],
            'back to closed'    => [['privacy' => 1]],
        ];
    }

    /** @param array<string, string|int> $changes */
    #[DataProvider('edits')]
    public function testASecretCommunityIsNotEdited(array $changes): void
    {
        $this->privacy(2);
        $this->refused(['outcome' => 'refused', 'reason' => 'is_secret', 'changed' => [], 'privacy_from' => null], $changes);
    }

    /** @return array<string, array{int, array{string, string}|null, bool}> privacy, one more meta row, only while the edit waited */
    public static function secrets(): array
    {
        return [
            'secret'                         => [2, null, false],
            'one of two rows'                => [0, ['peepso_group_privacy', '2'], false],
            'a secret Hall'                  => [2, ['_bcc_group_kind', 'hall'], false],
            'secret since the caller looked' => [2, null, true],
        ];
    }

    /** @param array{string, string}|null $row one more meta row */
    #[DataProvider('secrets')]
    public function testBothDoorsRefuseASecretCommunity(int $privacy, ?array $row, bool $meanwhile): void
    {
        $file = $this->cover();
        if ($meanwhile) {
            $GLOBALS['__ge']['waited'] = fn () => $this->privacy($privacy);
        } else {
            $this->privacy($privacy);
        }
        if ($row !== null) {
            $this->meta(...$row);
        }
        $before = $this->stored();
        $this->db->log = [];

        self::assertSame(['outcome' => 'refused', 'reason' => 'is_secret', 'changed' => [], 'privacy_from' => null], Writer::updatePlainGroup(self::GROUP, ['name' => 'New name']));
        self::assertSame(['outcome' => 'refused', 'reason' => 'is_secret'], Writer::removeGroupCover(self::GROUP));

        self::assertSame(array_slice($before, 0, 3), array_slice($this->stored(), 0, 3));
        self::assertSame([], preg_grep('/^(UPDATE|DELETE|INSERT)/', $this->db->log));
        self::assertFileExists($file);
        self::assertSame([self::URL], $this->covers(self::GROUP));
        self::assertSame([...self::LOCKS, ...self::LOCKS], $GLOBALS['__ge']['locks']);
    }

    /** Not known to be secret, not known to be anything else: no write, and not the answer of a secret one. */
    public function testAPrivacyThatCannotBeReadStops(): void
    {
        $file = $this->cover();
        $this->db->failOn = '/^SELECT post_id, MAX/';
        $this->refused(['outcome' => 'unavailable', 'reason' => null, 'changed' => [], 'privacy_from' => null], ['name' => 'New name']);
        self::assertSame(['outcome' => 'unavailable', 'reason' => null], Writer::removeGroupCover(self::GROUP));
        self::assertFileExists($file);
        self::assertSame([self::URL], $this->covers(self::GROUP));
    }

    // ── Refusals and failures ────────────────────────────────────────────

    /** @return array<string, array{array<string, mixed>}> */
    public static function badValues(): array
    {
        return [
            'nothing'            => [[]],
            'an empty name'      => [['name' => '']],
            'a name of spaces'   => [['name' => "  \n"]],
            'an unknown privacy' => [['privacy' => 3]],
            'a negative privacy' => [['privacy' => -1]],
            'privacy as text'    => [['privacy' => '2']],
            'the address'        => [['name' => 'New name', 'slug' => 'new-name']],
            'the owner'          => [['owner_id' => 7]],
        ];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('badValues')]
    public function testABadValueRefusesTheWholeEdit(array $changes): void
    {
        $this->refused(['outcome' => 'refused', 'reason' => 'bad_value', 'changed' => [], 'privacy_from' => null], $changes);
    }

    public function testOnlyAnExistingCommunityCanBeEdited(): void
    {
        $this->pdo->exec("INSERT INTO t_posts VALUES (50, 1, 'post', 'publish', 'a', 'A', 'a', '', ''), (51, 1, 'peepso-group', 'trash', 'b', 'B', 'b', '', '')");
        foreach ([50, 51, 52] as $id) {
            self::assertSame(['outcome' => 'refused', 'reason' => 'no_such_group', 'changed' => [], 'privacy_from' => null], Writer::updatePlainGroup($id, ['name' => 'New name']));
            self::assertSame(['outcome' => 'refused', 'reason' => 'no_such_group'], Writer::removeGroupCover($id));
        }
        self::assertSame('bad_value', Writer::updatePlainGroup(0, ['name' => 'New name'])['reason']);
        self::assertSame('bad_value', Writer::removeGroupCover(0)['reason']);
        self::assertSame([], $GLOBALS['__ge']['sent']);
    }

    /** @return array<string, array{string|null}> */
    public static function readBack(): array
    {
        return ['and it can be read again' => [null], 'and it cannot be read again' => ['/^SELECT post_id, MAX/']];
    }

    /** PeepSo finds no group with an empty id, and an update without an id could reach another post. */
    #[DataProvider('readBack')]
    public function testACommunityThatGoesBeforeTheWriteIsNotWritten(?string $failOn): void
    {
        $reads = 0;
        $this->db->beforeQuery = function (string $sql) use (&$reads, $failOn): void {
            if (str_starts_with($sql, 'SELECT') && str_contains($sql, "post_status <> 'trash'") && ++$reads === 2) {
                $this->pdo->exec("UPDATE t_posts SET post_status = 'trash' WHERE ID = 40");
                $this->db->failOn = $failOn;
            }
        };
        self::assertSame(['outcome' => 'unavailable', 'reason' => null, 'changed' => [], 'privacy_from' => 0], Writer::updatePlainGroup(self::GROUP, ['name' => 'New name']));
        self::assertSame(2, $reads);
        self::assertSame([], preg_grep('/^UPDATE/', $this->db->log));
    }

    /** @return array<string, array{list<string>, string|null, list<string>, string}> */
    public static function lostWrites(): array
    {
        return [
            'the text is lost'    => [[], '/^UPDATE t_posts/', [], 'unavailable'],
            'the privacy is lost' => [['privacy'], null, ['name', 'description'], 'unconfirmed'],
        ];
    }

    /**
     * PeepSo's update() answers nothing. The answer comes from what is stored afterwards: part of
     * the edit is "unconfirmed", and when all is as before, nothing was written. Either way the
     * community is as open as it was, so staff can try again.
     *
     * @param list<string> $lose
     * @param list<string> $stored
     */
    #[DataProvider('lostWrites')]
    public function testAWriteThatDidNotLandIsNotDone(array $lose, ?string $failOn, array $stored, string $outcome): void
    {
        $GLOBALS['__ge']['lose'] = $lose;
        $this->db->failOn        = $failOn;
        $edit = ['name' => 'New name', 'description' => 'New text', 'privacy' => 1];

        self::assertSame(['outcome' => $outcome, 'reason' => null, 'changed' => $stored, 'privacy_from' => 0], Writer::updatePlainGroup(self::GROUP, $edit));
        self::assertSame(self::LOCKS, $GLOBALS['__ge']['locks'], 'the lock is given back');

        self::assertCount($failOn === null ? 6 : 0, $GLOBALS['__ge']['saved'], 'text that was not stored is not announced');
        self::assertCount($failOn === null ? 1 : 0, $GLOBALS['__ge']['sent'], 'without the text the privacy is not even tried');
        self::assertSame(['0'], $this->stored()[3]);

        $GLOBALS['__ge']['lose'] = [];
        $this->db->failOn        = null;
        self::assertSame(['outcome' => 'done', 'reason' => null, 'changed' => array_values(array_diff(['name', 'description', 'privacy'], $stored)), 'privacy_from' => 0], Writer::updatePlainGroup(self::GROUP, $edit), 'calling again finishes it');
        self::assertSame(['New name', 'New text', 'old-name', ['1']], $this->stored());
    }

    /** @return array<string, array{string, list<string>}> what is wrong when the text is read back */
    public static function doubtfulTexts(): array
    {
        return [
            'half of it is there'  => ['half', ['description']],
            'it cannot be read'    => ['/^SELECT ID, post_title/', []],
        ];
    }

    /** @param list<string> $stored */
    #[DataProvider('doubtfulTexts')]
    public function testATextThatIsNotConfirmedStopsBeforeThePrivacy(string $what, array $stored): void
    {
        $written = false;
        $this->db->beforeQuery = function (string $sql) use ($what, &$written): void {
            if ($written && $what === 'half') {
                $this->pdo->exec("UPDATE t_posts SET post_title = 'New na' WHERE ID = 40");
            } elseif ($written) {
                $this->db->failOn = $what;
            }
            $written = $written || str_starts_with($sql, 'UPDATE t_posts');
        };
        self::assertSame(
            ['outcome' => 'unconfirmed', 'reason' => null, 'changed' => $stored, 'privacy_from' => 0],
            Writer::updatePlainGroup(self::GROUP, ['name' => 'New name', 'description' => 'New text', 'privacy' => 2])
        );
        self::assertSame([], $GLOBALS['__ge']['sent']);
        self::assertSame(['0'], $this->stored()[3], 'still in reach for a second try');
    }

    /** The text is stored, then the community is gone for PeepSo. */
    public function testATextThatIsStoredIsSaidWhenThePrivacyCannotBeTried(): void
    {
        $reads = 0;
        $this->db->beforeQuery = function (string $sql) use (&$reads): void {
            if (str_starts_with($sql, 'SELECT') && str_contains($sql, "post_status <> 'trash'") && ++$reads === 3) {
                $this->pdo->exec("UPDATE t_posts SET post_status = 'trash' WHERE ID = 40");
            }
        };
        self::assertSame(
            ['outcome' => 'unconfirmed', 'reason' => null, 'changed' => ['name'], 'privacy_from' => 0],
            Writer::updatePlainGroup(self::GROUP, ['name' => 'New name', 'privacy' => 1])
        );
        self::assertSame([], $GLOBALS['__ge']['sent']);
    }

    /** The text is stored before anybody is told, so a listener that fails changes nothing about that. */
    public function testAListenerThatThrowsDoesNotUndoTheEdit(): void
    {
        $GLOBALS['__ge']['throw'] = true;
        $edit = ['name' => 'New name', 'description' => 'New text', 'privacy' => 1];

        self::assertSame(['outcome' => 'done', 'reason' => null, 'changed' => ['name', 'description', 'privacy'], 'privacy_from' => 0], Writer::updatePlainGroup(self::GROUP, $edit));
        self::assertSame(['New name', 'New text', 'old-name', ['1']], $this->stored());
        self::assertSame(self::LOCKS, $GLOBALS['__ge']['locks']);
    }

    /** What came before the failure may be stored, so this is not "nothing was written". */
    public function testAnEditThatThrowsHalfwayIsNotConfirmed(): void
    {
        $GLOBALS['__ge']['throw'] = true;
        $this->during('/^UPDATE t_posts/', fn () => $this->db->failOn = '/^SELECT post_id, MAX/');
        self::assertSame(['outcome' => 'unconfirmed', 'reason' => null, 'changed' => [], 'privacy_from' => 0], Writer::updatePlainGroup(self::GROUP, ['name' => 'New name', 'privacy' => 1]));
        self::assertSame(['New name', ['0']], [$this->stored()[0], $this->stored()[3]]);
    }

    /** @return array<string, array{string}> */
    public static function reads(): array
    {
        return ['the community' => ['/^SELECT p\.ID AS id/'], 'its text' => ['/^SELECT ID, post_title/'], 'its privacy' => ['/^SELECT post_id, MAX/']];
    }

    #[DataProvider('reads')]
    public function testWhatCannotBeReadIsNotEdited(string $failOn): void
    {
        $this->db->failOn = $failOn;
        $this->refused(['outcome' => 'unavailable', 'reason' => null, 'changed' => [], 'privacy_from' => null], ['name' => 'New name', 'privacy' => 1]);
    }

    public function testAnEditThatCannotBeReadBackIsNotDone(): void
    {
        $this->db->beforeQuery = function (string $sql): void {
            if (str_starts_with($sql, 'UPDATE')) {
                $this->db->failOn = '/^SELECT post_id, MAX/';
            }
        };
        self::assertSame(['outcome' => 'unconfirmed', 'reason' => null, 'changed' => [], 'privacy_from' => 0], Writer::updatePlainGroup(self::GROUP, ['privacy' => 1]));
    }

    public function testABusyLockWritesNothing(): void
    {
        $GLOBALS['__ge']['busy'] = ['bcc_group_owner_40'];
        $this->refused(['outcome' => 'unavailable', 'reason' => null, 'changed' => [], 'privacy_from' => null], ['name' => 'New name']);
        self::assertSame(['outcome' => 'unavailable', 'reason' => null], Writer::removeGroupCover(self::GROUP));
        self::assertSame([], $this->db->log, 'not even a read');
    }

    // ── The cover picture ────────────────────────────────────────────────

    public function testTheCoverGoesWithItsFile(): void
    {
        $file = $this->cover();
        $this->meta('group_cover_photo', self::URL, self::OTHER);

        self::assertSame(['outcome' => 'done', 'reason' => null], Writer::removeGroupCover(self::GROUP));

        self::assertFileDoesNotExist($file);
        self::assertSame([], $this->covers(self::GROUP));
        self::assertSame([self::URL], $this->covers(self::OTHER));
        self::assertSame(self::LOCKS, $GLOBALS['__ge']['locks']);
        self::assertSame(['outcome' => 'unchanged', 'reason' => null], Writer::removeGroupCover(self::GROUP));
    }

    /** @return array<string, array{bool, bool}> */
    public static function halves(): array
    {
        return ['only the address' => [true, false], 'only the file' => [false, true]];
    }

    #[DataProvider('halves')]
    public function testHalfACoverIsRemovedToo(bool $address, bool $onDisk): void
    {
        $file = $this->cover();
        if (!$address) {
            $this->pdo->exec("DELETE FROM t_postmeta WHERE meta_key = 'group_cover_photo'");
        }
        if (!$onDisk) {
            unlink($file);
        }
        self::assertSame('done', Writer::removeGroupCover(self::GROUP)['outcome']);
        self::assertFileDoesNotExist($file);
        self::assertSame([], $this->covers(self::GROUP));
    }

    public function testACoverWhoseFileStaysIsNotDone(): void
    {
        $file = $this->cover();
        $GLOBALS['__ge']['lose'] = ['file'];
        self::assertSame(['outcome' => 'unconfirmed', 'reason' => null], Writer::removeGroupCover(self::GROUP));

        $GLOBALS['__ge']['lose'] = [];
        self::assertSame('done', Writer::removeGroupCover(self::GROUP)['outcome'], 'calling again finishes it');
        self::assertFileDoesNotExist($file);
    }

    /** The file is gone, the address is not. */
    public function testARemovalThatStopsHalfwayIsNotConfirmed(): void
    {
        $file = $this->cover();
        $GLOBALS['__ge']['throw'] = true;
        self::assertSame(['outcome' => 'unconfirmed', 'reason' => null], Writer::removeGroupCover(self::GROUP));
        self::assertFileDoesNotExist($file);
        self::assertSame(self::LOCKS, $GLOBALS['__ge']['locks'], 'the lock is given back');

        $GLOBALS['__ge']['throw'] = false;
        self::assertSame('done', Writer::removeGroupCover(self::GROUP)['outcome'], 'calling again finishes it');
    }

    public function testARemovalThatCannotBeReadBackIsNotConfirmed(): void
    {
        $this->cover();
        $this->during('/^DELETE/', fn () => $this->db->failOn = '/group_cover_photo/');
        self::assertSame(['outcome' => 'unconfirmed', 'reason' => null], Writer::removeGroupCover(self::GROUP));
    }

    public function testACoverThatCannotBeReadIsNotNoCover(): void
    {
        $file = $this->cover();
        $this->db->failOn = '/group_cover_photo/';
        self::assertSame(['outcome' => 'unavailable', 'reason' => null], Writer::removeGroupCover(self::GROUP));
        self::assertFileExists($file);
    }

    // ── Helpers ──────────────────────────────────────────────────────────

    /** Runs $change once, just before the statement that matches. */
    private function during(string $pattern, \Closure $change): void
    {
        $this->db->beforeQuery = function (string $sql) use ($pattern, $change): void {
            if (preg_match($pattern, $sql) === 1) {
                $this->db->beforeQuery = null;
                $change();
            }
        };
    }

    /**
     * @param array<string, mixed> $answer
     * @param array<string, mixed> $changes
     */
    private function refused(array $answer, array $changes): void
    {
        $before = $this->stored();
        $this->db->log = [];

        self::assertSame($answer, Writer::updatePlainGroup(self::GROUP, $changes));

        self::assertSame([], $GLOBALS['__ge']['sent']);
        self::assertSame([], preg_grep('/^(UPDATE|DELETE|INSERT)/', $this->db->log));
        self::assertSame($before, $this->stored());
    }

    private function meta(string $key, string $value, int $group = self::GROUP): void
    {
        $this->pdo->prepare('INSERT INTO t_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)')->execute([$group, $key, $value]);
    }

    private function privacy(int $value): void
    {
        $this->pdo->exec("UPDATE t_postmeta SET meta_value = '{$value}' WHERE post_id = 40 AND meta_key = 'peepso_group_privacy'");
    }

    private function cover(): string
    {
        $this->meta('group_cover_photo', self::URL);
        $this->meta('peepso_group_cover_hash', 'abc');
        file_put_contents($this->dir . 'abc-cover.jpg', 'x');

        return $this->dir . 'abc-cover.jpg';
    }

    /** @return list<string> */
    private function covers(int $group): array
    {
        return $this->column("SELECT meta_value FROM t_postmeta WHERE post_id = {$group} AND meta_key = 'group_cover_photo'");
    }

    /** @return array{string, string, string, list<string>} name, text, address, privacy rows */
    private function stored(int $group = self::GROUP): array
    {
        $post = $this->pdo->query("SELECT post_title, post_content, post_name FROM t_posts WHERE ID = {$group}")->fetch(PDO::FETCH_NUM);

        return [...$post, $this->column("SELECT meta_value FROM t_postmeta WHERE post_id = {$group} AND meta_key = 'peepso_group_privacy' ORDER BY meta_id")];
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map(strval(...), $this->pdo->query($sql)->fetchAll(PDO::FETCH_COLUMN));
    }
}

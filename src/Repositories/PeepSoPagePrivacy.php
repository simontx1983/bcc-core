<?php
/**
 * PeepSoPagePrivacy — the one rule every BCC surface uses for SECRET pages.
 *
 * PeepSo stores a page's privacy as the `peepso_page_privacy` post meta:
 * 0 open, 1 closed, 2 secret (PeepSo's own `\PeepSoPagePrivacy::PRIVACY_SECRET`).
 * A secret page is still `post_status = 'publish'`, so a status filter alone
 * shows it. BCC reads pages with raw SQL, which PeepSo's own `posts_clauses`
 * privacy filter never sees, so every BCC read has to apply the rule itself.
 *
 * The rule:
 *   - Lists and search never show a secret page, to anyone. Put
 *     `notSecretSql()` in the WHERE clause.
 *   - One page on its own is shown to a member of that page (any `member*`
 *     status, the owner included) and to someone invited to it
 *     (`pending_user`), and to nobody else. Ask `isVisibleTo()`.
 *   - A read that fails counts as secret. Hiding an open page for one
 *     request costs less than showing a secret one.
 *   - Closed pages (1) are NOT hidden: anyone may see that they exist.
 *
 * ⚠ "Secret" means ANY privacy row for the page reads as 2. Nothing stops a
 *   page from carrying two `peepso_page_privacy` rows (add_post_meta without
 *   $unique). The older `LEFT JOIN … AND (meta_value IS NULL OR <> 2)` form
 *   let such a page through when one row said 0, and returned the page once
 *   per row. NOT EXISTS does neither.
 *
 * ⚠ Invited users (`pending_user`) see the page, as in PeepSo's own page
 *   view: they have to open it to accept. Someone who only ASKED to join
 *   (`pending_admin`) does not, and a `banned` row beats every other row.
 *
 * ⚠ Not PeepSo's global `\PeepSoPagePrivacy` (its privacy constants). This
 *   class is namespaced and holds BCC's reads; nothing in BCC uses PeepSo's.
 *
 * No writes. Uncached: the single-page check backs a privacy gate.
 *
 * @package BCC\Core\Repositories
 */

namespace BCC\Core\Repositories;

if (!defined('ABSPATH')) {
    exit;
}

final class PeepSoPagePrivacy
{
    use ProbesReads;

    public const META_KEY = 'peepso_page_privacy';
    public const SECRET   = 2;

    private const MEMBERS_TABLE_SUFFIX = 'peepso_page_members';

    /** Invited by a page admin, not yet accepted. PeepSo lets them see a secret page. */
    private const INVITED_STATUS = 'pending_user';

    /**
     * Rows read for one (page, user) pair. A pair normally has one row, but
     * peepso_page_members has no unique (page, user) key.
     */
    private const PAIR_ROW_CAP = 10;

    private const MAX_BATCH_PAGES = 100;
    private const MAX_BATCH_PAIRS = 500;
    private const MAX_BATCH_SQL_BYTES = 262144;

    /**
     * A WHERE condition that is TRUE when the page whose id is `$idColumn`
     * is not secret.
     *
     * Use it on every list or search read of `peepso-page` posts:
     *
     *     $where[] = PeepSoPagePrivacy::notSecretSql('p.ID');
     *
     * The fragment contains no `%` and no placeholders, so it can go into a
     * string that is later passed to `$wpdb->prepare()`.
     *
     * @param string $idColumn a column reference such as `p.ID`, never input
     * @throws \InvalidArgumentException when `$idColumn` is not a column reference
     */
    public static function notSecretSql(string $idColumn): string
    {
        if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?\z/', $idColumn) !== 1) {
            throw new \InvalidArgumentException('notSecretSql() takes a column reference such as p.ID.');
        }

        return 'NOT EXISTS (' . self::secretRowSql($idColumn) . ')';
    }

    /**
     * Is this page secret? A failed read answers true.
     *
     * The same condition as `notSecretSql()`, asked for one page.
     */
    public static function isSecretOrUnknown(int $pageId): bool
    {
        if ($pageId <= 0) {
            return true;
        }

        global $wpdb;
        $sql = $wpdb->prepare(self::secretRowSql('%d') . ' LIMIT 1', $pageId);

        if (!self::runProbe($sql)) {
            return true;
        }

        return $wpdb->get_var(null) !== null;
    }

    /**
     * May this viewer see this page on its own (its card, its profile)?
     *
     * True for a page that is not secret. For a secret page, true only when
     * the viewer is a member of it (a `member*` status: member, moderator,
     * manager, owner) or invited to it (`pending_user`), with no `banned`
     * row. Anonymous viewers, people who only asked to join, banned users
     * and failed reads all get false.
     *
     * It does not check that the page exists or is published; callers do
     * that first.
     */
    public static function isVisibleTo(int $pageId, int $viewerId): bool
    {
        if ($pageId <= 0) {
            return false;
        }
        if (!self::isSecretOrUnknown($pageId)) {
            return true;
        }

        return $viewerId > 0 && self::isMember($pageId, $viewerId);
    }

    /**
     * The same privacy verdict for a bounded set of page/viewer pairs. This
     * has no administrator exemption. A failed or incomplete batch is null,
     * never a partially permissive map. Results belong to this invocation.
     *
     * @param list<array{page_id:int,user_id:int}> $pairs
     * @return array<string,bool>|null keyed "page_id:user_id"
     */
    public static function visiblePairs(array $pairs): ?array
    {
        if (count($pairs) > self::MAX_BATCH_PAIRS) {
            return null;
        }
        $asked = [];
        $pages = [];
        $out = [];
        foreach ($pairs as $pair) {
            $key = $pair['page_id'] . ':' . $pair['user_id'];
            $asked[$key] = $pair;
            $out[$key] = false;
            if ($pair['page_id'] > 0) {
                $pages[$pair['page_id']] = true;
            }
        }
        if (count($pages) > self::MAX_BATCH_PAGES) {
            return null;
        }
        if ($pages === []) {
            return $out;
        }

        global $wpdb;
        $inputs = [];
        foreach ($pages as $id => $_) {
            $inputs[] = 'SELECT %d AS page_id';
        }
        $secretSql = 'SELECT bcc_priv_input.page_id, EXISTS ('
            . self::secretRowSql('bcc_priv_input.page_id') . ') AS is_secret FROM ('
            . implode(' UNION ALL ', $inputs) . ') bcc_priv_input';
        $secretRows = self::batchRows($wpdb->prepare($secretSql, ...array_keys($pages)));
        if ($secretRows === null) {
            return null;
        }
        $secret = [];
        foreach ($secretRows as $row) {
            $id = self::positiveId($row->page_id ?? null);
            $flag = $row->is_secret ?? null;
            if ($id === null || !isset($pages[$id]) || isset($secret[$id])
                || !in_array($flag, [0, 1, '0', '1'], true)
            ) {
                return null;
            }
            $secret[$id] = $flag === 1 || $flag === '1';
        }
        if (count($secret) !== count($pages)) {
            return null;
        }

        $memberPairs = [];
        foreach ($asked as $key => $pair) {
            if ($pair['page_id'] <= 0) {
                continue;
            }
            if (!$secret[$pair['page_id']]) {
                $out[$key] = true;
            } elseif ($pair['user_id'] > 0) {
                $memberPairs[$key] = $pair;
            }
        }
        if ($memberPairs === []) {
            return $out;
        }

        $members = $wpdb->prefix . self::MEMBERS_TABLE_SUFFIX;
        $branches = [];
        $args = [];
        foreach ($memberPairs as $pair) {
            // Each pair keeps the single-pair ordering and cap. A global cap
            // could discard a later pair or hide a banned membership row.
            $branches[] = "SELECT bcc_priv_pair.page_id, bcc_priv_pair.user_id, bcc_priv_pair.pm_user_status
                FROM (SELECT %d AS page_id, %d AS user_id, pm_user_status FROM {$members}
                       WHERE pm_page_id = %d AND pm_user_id = %d
                       ORDER BY (pm_user_status = 'banned') DESC, pm_id ASC
                       LIMIT %d) bcc_priv_pair";
            array_push($args, $pair['page_id'], $pair['user_id'], $pair['page_id'], $pair['user_id'], self::PAIR_ROW_CAP);
        }
        $memberRows = self::batchRows($wpdb->prepare(implode(' UNION ALL ', $branches), ...$args));
        if ($memberRows === null) {
            return null;
        }
        $statuses = [];
        foreach ($memberRows as $row) {
            $pageId = self::positiveId($row->page_id ?? null);
            $userId = self::positiveId($row->user_id ?? null);
            $status = $row->pm_user_status ?? null;
            $key = $pageId . ':' . $userId;
            if ($pageId === null || $userId === null || !isset($memberPairs[$key]) || !is_string($status)) {
                return null;
            }
            $statuses[$key][] = $status;
            if (count($statuses[$key]) > self::PAIR_ROW_CAP) {
                return null;
            }
        }
        foreach ($memberPairs as $key => $_) {
            $out[$key] = self::membershipAllowed($statuses[$key] ?? []);
        }
        return $out;
    }

    /** @return list<object>|null */
    private static function batchRows(?string $sql): ?array
    {
        if ($sql === null || $sql === '' || strlen($sql) > self::MAX_BATCH_SQL_BYTES) {
            return null;
        }
        $rows = self::trustedRows($sql);
        global $wpdb;
        return is_array($wpdb->last_result) ? $rows : null;
    }

    private static function positiveId(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || $value === '' || !ctype_digit($value)) {
            return null;
        }
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return is_int($id) ? $id : null;
    }

    /**
     * The viewer holds a `member*` or `pending_user` row on the page and no
     * `banned` row. A failed read answers false.
     *
     * Banned rows sort first, so the row cap can never hide a ban behind
     * older member rows.
     */
    private static function isMember(int $pageId, int $userId): bool
    {
        global $wpdb;
        $members = $wpdb->prefix . self::MEMBERS_TABLE_SUFFIX;

        $sql = $wpdb->prepare(
            "SELECT pm_user_status
               FROM {$members}
              WHERE pm_page_id = %d
                AND pm_user_id = %d
              ORDER BY (pm_user_status = 'banned') DESC, pm_id ASC
              LIMIT %d",
            $pageId,
            $userId,
            self::PAIR_ROW_CAP
        );

        if (!self::runProbe($sql)) {
            return false;
        }

        return self::membershipAllowed(array_values(array_map('strval', $wpdb->get_col(null))));
    }

    /** @param list<string> $statuses */
    private static function membershipAllowed(array $statuses): bool
    {
        $admitted = false;
        foreach ($statuses as $status) {
            if ($status === 'banned') {
                return false;
            }
            if (str_starts_with($status, 'member') || $status === self::INVITED_STATUS) {
                $admitted = true;
            }
        }
        return $admitted;
    }

    /**
     * The one secret-row predicate both public reads share: a privacy row
     * for the page whose value reads as 2. `CAST … AS UNSIGNED` matches the
     * comparison the bcc-search and bcc-trust copies used before this class.
     */
    private static function secretRowSql(string $idSql): string
    {
        global $wpdb;

        return "SELECT 1 FROM {$wpdb->postmeta} bcc_page_priv"
            . " WHERE bcc_page_priv.post_id = {$idSql}"
            . " AND bcc_page_priv.meta_key = '" . self::META_KEY . "'"
            . ' AND CAST(bcc_page_priv.meta_value AS UNSIGNED) = ' . self::SECRET;
    }
}

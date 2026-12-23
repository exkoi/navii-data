<?php

declare(strict_types=1);

namespace Exp\NaviiData;

use PDO;

final class JobPicker
{
    /**
     * 次にクロールすべき (lo, page, name) を選ぶ。target_prefs に含まれる都道府県の
     * 市区町村のうち、DesignatedCity（政令市の親、ナビイでは無効）を除外。
     *
     * 優先順:
     *  1. まだ page=0 を取得していない lo（total_count を把握するため）
     *  2. page=0 の total_count から計算した max_page まで未到達の lo
     *  3. 全ページ取得済みなら、取得が最も古いページ（新規施設を拾うため回し続ける）
     *
     * @param list<string> $targetPrefs
     * @return array{0:string,1:int,2:string}|null
     */
    public static function nextList(PDO $pdo, array $targetPrefs): ?array
    {
        $placeholders = implode(',', array_fill(0, count($targetPrefs), '?'));
        $stmt = $pdo->prepare(
            "SELECT lo, name FROM state.municipalities
             WHERE pref_cd IN ({$placeholders})
               AND admin_class != 'DesignatedCity'
             ORDER BY code5"
        );
        $stmt->execute(array_values($targetPrefs));
        $munis = $stmt->fetchAll();

        if (!$munis) {
            return null;
        }

        // 1. page=0 がまだ done でない lo を優先
        $checkP0 = $pdo->prepare('SELECT status FROM state.list_progress WHERE lo = :lo AND page = 0');
        foreach ($munis as $m) {
            $checkP0->execute([':lo' => $m['lo']]);
            $row = $checkP0->fetch();
            if (!$row || $row['status'] !== 'done') {
                return [(string)$m['lo'], 0, (string)$m['name']];
            }
        }

        // 2. 各 lo について、次の未取得ページを選ぶ
        $perPage = 20;
        $progress = $pdo->prepare(
            'SELECT total_count, MAX(page) AS last_page
             FROM state.list_progress
             WHERE lo = :lo AND status = "done"'
        );
        foreach ($munis as $m) {
            $progress->execute([':lo' => $m['lo']]);
            $row = $progress->fetch();
            if (!$row || $row['last_page'] === null) {
                return [(string)$m['lo'], 0, (string)$m['name']];
            }
            $total = (int)($row['total_count'] ?? 0);
            $lastPage = (int)$row['last_page'];
            $maxPage = $total > 0 ? (int)floor(($total - 1) / $perPage) : 0;
            if ($lastPage < $maxPage) {
                return [(string)$m['lo'], $lastPage + 1, (string)$m['name']];
            }
        }

        // 3. 一巡済みなら最も古いページを取り直す
        $stmt = $pdo->prepare(
            "SELECT lp.lo, lp.page, m.name
             FROM state.list_progress lp
             JOIN state.municipalities m ON m.lo = lp.lo
             WHERE m.pref_cd IN ({$placeholders})
               AND m.admin_class != 'DesignatedCity'
             ORDER BY lp.fetched_at, lp.lo, lp.page
             LIMIT 1"
        );
        $stmt->execute(array_values($targetPrefs));
        $row = $stmt->fetch();

        return $row ? [(string)$row['lo'], (int)$row['page'], (string)$row['name']] : null;
    }

    /**
     * 詳細を取得する施設を選ぶ。未取得 → 再試行時刻が来たエラー → 取得が古い順。
     * 最後の段があるので、全件取得後も止まらず回り続ける。
     *
     * @param list<string> $kbns 空なら全区分
     * @return list<array<string, mixed>>
     */
    public static function details(PDO $pdo, array $kbns, int $limit): array
    {
        $kbnSql = $kbns
            ? ' AND kikan_kbn IN (' . implode(',', array_fill(0, count($kbns), '?')) . ')'
            : '';
        $tiers = [
            "status = 'pending'{$kbnSql} ORDER BY kikan_cd",
            "status = 'error' AND (next_attempt_at IS NULL OR next_attempt_at <= datetime('now', '+9 hours')){$kbnSql} ORDER BY next_attempt_at",
            "status = 'done'{$kbnSql} ORDER BY last_scraped_at",
        ];

        $jobs = [];
        foreach ($tiers as $tier) {
            $remaining = $limit - count($jobs);
            if ($remaining <= 0) {
                break;
            }
            $stmt = $pdo->prepare(
                "SELECT kikan_cd, pref_cd, kikan_kbn, content_hash, retry_count
                 FROM facilities WHERE {$tier} LIMIT {$remaining}"
            );
            $stmt->execute(array_map('strval', array_values($kbns)));
            array_push($jobs, ...$stmt->fetchAll());
        }

        return $jobs;
    }
}

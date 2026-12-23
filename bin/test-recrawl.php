<?php

declare(strict_types=1);

// 再クロールの選択順とエラー画面判定の自己チェック。実行: php bin/test-recrawl.php
require __DIR__ . '/../vendor/autoload.php';

use Exp\NaviiData\Db;
use Exp\NaviiData\DetailPage;
use Exp\NaviiData\JobPicker;

function same(mixed $expected, mixed $actual, string $label): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL {$label}: expected " . json_encode($expected) . ' got ' . json_encode($actual) . "\n");
        exit(1);
    }
    echo "ok {$label}\n";
}

$dir = sys_get_temp_dir() . '/navii-test-' . getmypid();
mkdir($dir);
register_shutdown_function(function () use ($dir): void {
    array_map('unlink', glob($dir . '/*') ?: []);
    rmdir($dir);
});
Db::migrate(Db::open("{$dir}/main.sqlite"), __DIR__ . '/../migrations');
Db::migrate(Db::open("{$dir}/state.sqlite"), __DIR__ . '/../migrations-state');
$pdo = Db::open("{$dir}/main.sqlite", stateDbPath: "{$dir}/state.sqlite");

// 詳細
$pdo->exec("INSERT INTO facilities (kikan_cd, pref_cd, kikan_kbn, status, last_scraped_at, retry_count, next_attempt_at) VALUES
    ('new',    '13', '2', 'pending', NULL, 0, NULL),
    ('mid',    '13', '3', 'done',  '2026-08-01 00:00:00', 0, NULL),
    ('oldest', '13', '1', 'done',  '2026-06-01 00:00:00', 0, NULL),
    ('due',    '13', '2', 'error', '2026-01-01 00:00:00', 9, '2026-01-02 00:00:00'),
    ('wait',   '13', '2', 'error', '2026-01-01 00:00:00', 9, '2999-01-01 00:00:00'),
    ('gone',   '13', '2', 'skip',  '2026-01-01 00:00:00', 0, NULL)");
$cds = fn(array $kbns, int $limit): array => array_column(JobPicker::details($pdo, $kbns, $limit), 'kikan_cd');
same(['new', 'due', 'oldest', 'mid'], $cds([], 10), 'detail order');
same(['new', 'due', 'oldest'], $cds(['1', '2'], 10), 'detail kbn filter');
same(['new', 'due'], $cds([], 2), 'detail limit');
$plan = $pdo->query("EXPLAIN QUERY PLAN SELECT kikan_cd FROM facilities
    WHERE status = 'done' AND kikan_kbn IN ('1','2') ORDER BY last_scraped_at LIMIT 10")->fetchAll();
$plan = implode(' ', array_column($plan, 'detail'));
same(true, str_contains($plan, 'idx_facilities_recrawl') && !str_contains($plan, 'TEMP B-TREE'), 'recrawl uses index');

// 一覧
$pdo->exec("INSERT INTO state.municipalities (code5, lo, name, pref_cd, pref_name, admin_class) VALUES
    ('13101', '113101', 'A', '13', 'T', 'SpecialWard'),
    ('13102', '113102', 'B', '13', 'T', 'SpecialWard'),
    ('27100', '127100', 'X', '27', 'O', 'DesignatedCity')");
$addPage = fn(string $lo, int $page, int $total, string $at) => $pdo->exec(
    "INSERT INTO state.list_progress (lo, page, total_count, fetched_at, status) VALUES ('{$lo}', {$page}, {$total}, '{$at}', 'done')"
);
$addPage('113101', 0, 30, '2026-06-03');
same(['113102', 0, 'B'], JobPicker::nextList($pdo, ['13']), 'list page0 first');
$addPage('113102', 0, 5, '2026-06-02');
same(['113101', 1, 'A'], JobPicker::nextList($pdo, ['13']), 'list remaining page');
$addPage('113101', 1, 30, '2026-06-01');
same(['113101', 1, 'A'], JobPicker::nextList($pdo, ['13']), 'list recrawls oldest');
same(null, JobPicker::nextList($pdo, ['27']), 'list ignores designated city');

// ページ判定
same('ok', DetailPage::classify('<th>正式名称</th>'), 'page ok');
same('missing', DetailPage::classify('指定されたデータは存在しません。[9999999999](E-0109)'), 'page missing');
same('invalid', DetailPage::classify('<h1>メンテナンス中</h1>'), 'page invalid');

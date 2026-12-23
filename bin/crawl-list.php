<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

date_default_timezone_set('Asia/Tokyo');

use Exp\NaviiData\CircuitBreaker;
use Exp\NaviiData\Db;
use Exp\NaviiData\HttpClient;
use Exp\NaviiData\JobPicker;
use Exp\NaviiData\ListPageParser;
use Exp\NaviiData\Logger;
use Exp\NaviiData\RateLimiter;

$config = require __DIR__ . '/../config/config.php';

$lockHandle = fopen($config['lock_file'], 'c');
if ($lockHandle === false) {
    fwrite(STDERR, "failed to open lock file: {$config['lock_file']}\n");
    exit(1);
}
// 詳細クロールは1回で60秒を超えるため、即あきらめると一覧の番がほぼ回ってこない。
// cron 間隔（2分）を超えない範囲で空くのを待つ。
$waitUntil = time() + 100;
while (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    if (time() >= $waitUntil) {
        fwrite(STDOUT, "another instance is running, exit\n");
        exit(0);
    }
    sleep(1);
}

$logger = new Logger($config['log_dir'], 'list');

if (file_exists($config['stop_file'])) {
    $logger->warn("stop file present at {$config['stop_file']}, abort");
    exit(0);
}

$pdo = Db::open($config['db_path'], stateDbPath: $config['state_db_path']);
$logger->attachPdo($pdo);

$breaker = new CircuitBreaker($config['stop_file'], $config['circuit_breaker_threshold'], $logger);
$http = new HttpClient(
    $config['user_agent'],
    $config['base_url'],
    $config['connect_timeout'],
    $config['total_timeout'],
    $config['max_retry'],
    $logger,
    $breaker,
);
$rate = new RateLimiter($config['sleep_min_sec'], $config['sleep_max_sec']);

$targetPrefs = $config['target_prefs'];
if (!$targetPrefs) {
    $logger->error('NAVII_TARGET_PREFS is empty, nothing to do');
    exit(1);
}

$next = JobPicker::nextList($pdo, $targetPrefs);
if ($next === null) {
    $logger->info('all target municipalities completed for known pages');
    exit(0);
}

[$lo, $page, $loName] = $next;
$logger->info("fetch list lo={$lo} ({$loName}) page={$page}");

try {
    $result = $http->get($config['list_path'], [
        'sortNo' => $config['list_sort_no'],
        'sjk'    => $config['list_sjk'],
        'jc'     => $config['list_jc'],
        'lo'     => $lo,
        'page'   => $page,
    ]);
} catch (Throwable $e) {
    upsertListProgress($pdo, $lo, $page, null, null, null, 'error');
    $logger->error('fetch failed: ' . $e->getMessage());
    exit(1);
}

$parsed = ListPageParser::parse($result['body']);
$logger->info(sprintf(
    'parsed total=%s max_page=%s current=%s facilities=%d',
    $parsed['total_count'] ?? 'null',
    $parsed['max_page'] ?? 'null',
    $parsed['current_page'] ?? 'null',
    count($parsed['facilities']),
));

$pdo->beginTransaction();
try {
    // 新規施設は status='pending' で挿入、既存施設は last_seen_at と code5 を更新。
    // 詳細が消えて skip にした施設が一覧に再び現れたら pending に戻す。
    // code5 はクロール起点 lo の後5桁。同一施設が別 lo で再ヒットしたら最後の値で上書き。
    $code5 = substr($lo, 1);
    $upsertFacility = $pdo->prepare(
        'INSERT INTO facilities (kikan_cd, pref_cd, kikan_kbn, code5, first_seen_at, last_seen_at, status)
         VALUES (:cd, :pref, :kbn, :code5, datetime("now", "+9 hours"), datetime("now", "+9 hours"), "pending")
         ON CONFLICT(kikan_cd, pref_cd, kikan_kbn) DO UPDATE SET
           last_seen_at = datetime("now", "+9 hours"),
           code5        = excluded.code5,
           status       = CASE WHEN status = "skip" THEN "pending" ELSE status END,
           deleted_at   = NULL'
    );

    foreach ($parsed['facilities'] as $f) {
        $upsertFacility->execute([
            ':cd'    => $f['kikan_cd'],
            ':pref'  => $f['pref_cd'],
            ':kbn'   => $f['kikan_kbn'],
            ':code5' => $code5,
        ]);
    }

    upsertListProgress(
        $pdo,
        $lo,
        $page,
        $result['status'],
        $parsed['total_count'],
        count($parsed['facilities']),
        'done',
    );

    $pdo->commit();
} catch (Throwable $e) {
    $pdo->rollBack();
    $logger->error('db write failed: ' . $e->getMessage());
    exit(1);
}

$logger->info("done lo={$lo} ({$loName}) page={$page} stored=" . count($parsed['facilities']));

/**
 * 取得済みページの再取得に失敗しても done のままにする（fetched_at は進むので次の周回で再試行）。
 * error に落とすと未取得扱いで最優先になり、そのページで一覧巡回が止まり続けるため。
 */
function upsertListProgress(
    PDO $pdo,
    string $lo,
    int $page,
    ?int $httpStatus,
    ?int $totalCount,
    ?int $facilityCount,
    string $status,
): void {
    $stmt = $pdo->prepare(
        'INSERT INTO state.list_progress (lo, page, http_status, total_count, facility_count, fetched_at, status)
         VALUES (:lo, :pg, :st, :tc, :fc, datetime("now", "+9 hours"), :s)
         ON CONFLICT(lo, page) DO UPDATE SET
           http_status = excluded.http_status,
           total_count = COALESCE(excluded.total_count, state.list_progress.total_count),
           facility_count = excluded.facility_count,
           fetched_at = excluded.fetched_at,
           status = CASE WHEN excluded.status = "error" AND state.list_progress.status = "done"
                         THEN "done" ELSE excluded.status END'
    );
    $stmt->execute([
        ':lo' => $lo,
        ':pg' => $page,
        ':st' => $httpStatus,
        ':tc' => $totalCount,
        ':fc' => $facilityCount,
        ':s'  => $status,
    ]);
}

<?php
// 公車 GPS 軌跡：存進資料庫的 bus_trail 資料表，點公車時可以畫出它剛剛開過的路
const TRAIL_KEEP_HOURS = 3;

/** GPS 時間（ISO 或 "2026-11-25 08:00:12"）→ 資料庫的 DATETIME（臺灣時間） */
function trail_time(string $text): ?string
{
    if ($text === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($text, new DateTimeZone('Asia/Taipei')))->setTimezone(new DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s');
    } catch (Exception $e) {
        return null;
    }
}

/** 把這次的公車位置寫進資料庫（同一台車同一個 GPS 時間只存一次；20 秒內不重複寫） */
function trail_record(string $city, array $collection): int
{
    $pdo = db();
    if (!$pdo || !db_ready()) {
        return 0;
    }
    $state = state_read("trail-$city") ?? [];
    $now = now_taipei()->getTimestamp();
    if ($now - ($state['at'] ?? 0) < 20) {
        return 0;
    }
    $rows = [];
    foreach ($collection['features'] ?? [] as $f) {
        $p = $f['properties'];
        $t = trail_time((string) ($p['time'] ?? ''));
        if (!$t || empty($p['plate'])) {
            continue;
        }
        [$lng, $lat] = $f['geometry']['coordinates'];
        $rows[] = ['plate' => $p['plate'], 'gps_time' => $t, 'city' => $city, 'route' => $p['route'] ?? null,
            'lat' => $lat, 'lng' => $lng, 'speed' => is_numeric($p['speed'] ?? null) ? (float) $p['speed'] : null];
    }
    try {
        $n = db_save($pdo, 'bus_trail', ['plate', 'gps_time', 'city', 'route', 'lat', 'lng', 'speed'], $rows);
        if ($now - ($state['cleaned'] ?? 0) > 600) {  // 十分鐘清一次舊資料
            $old = now_taipei()->modify('-' . TRAIL_KEEP_HOURS . ' hours')->format('Y-m-d H:i:s');
            $pdo->prepare('DELETE FROM bus_trail WHERE gps_time < ?')->execute([$old]);
            $state['cleaned'] = $now;
        }
    } catch (PDOException $e) {
        error_log('公車軌跡寫入失敗：' . $e->getMessage());
        return 0;
    }
    $state['at'] = $now;
    state_write("trail-$city", $state);
    return $n;
}

/** 某台車最近幾分鐘的 GPS 點（舊的在前） */
function trail_points(string $plate, int $minutes = 30): array
{
    $since = now_taipei()->modify("-$minutes minutes")->format('Y-m-d H:i:s');
    $rows = db_query('SELECT gps_time, route, lat, lng, speed FROM bus_trail WHERE plate = ? AND gps_time >= ? ORDER BY gps_time', [$plate, $since]);
    if ($rows === null) {
        throw new AppError('資料庫還沒準備好', 503);
    }
    return array_map(fn($r) => ['time' => str_replace(' ', 'T', $r['gps_time']) . '+08:00', 'route' => $r['route'],
        'lon' => (float) $r['lng'], 'lat' => (float) $r['lat'], 'speed' => $r['speed'] === null ? null : (float) $r['speed']], $rows);
}

<?php
// 「大家常這樣走」：記下大家在路線規劃選了哪個方案（只存大約的起訖格子），規劃時拿出來當參考
const TRIP_CELL = 0.003;  // 約 300 公尺

function trip_cell(float $lat, float $lon): string
{
    return sprintf('%.3f,%.3f', round($lat / TRIP_CELL) * TRIP_CELL, round($lon / TRIP_CELL) * TRIP_CELL);
}

/** 周圍 3×3 格（起點、終點差一點點也算同一趟） */
function trip_cells_around(float $lat, float $lon): array
{
    $out = [];
    foreach ([-1, 0, 1] as $i) {
        foreach ([-1, 0, 1] as $j) {
            $out[] = trip_cell($lat + $i * TRIP_CELL, $lon + $j * TRIP_CELL);
        }
    }
    return array_values(array_unique($out));
}

/** 方案 → 搭法摘要（只看搭車的段落） */
function trip_summary(array $journey): array
{
    $rides = [];
    foreach ($journey['legs'] ?? [] as $l) {
        if (in_array($l['mode'] ?? '', ['walk', 'wait', 'station'], true)) {
            continue;
        }
        $rides[] = ['mode' => (string) $l['mode'], 'line' => mb_substr((string) ($l['line'] ?? ''), 0, 30),
            'from' => mb_substr((string) ($l['from']['name'] ?? ''), 0, 30), 'to' => mb_substr((string) ($l['to']['name'] ?? ''), 0, 30),
            'color' => preg_match('/^#[0-9A-Fa-f]{6}$/', (string) ($l['color'] ?? '')) ? $l['color'] : null];
    }
    return $rides;
}

function trip_signature(array $rides): string
{
    return mb_substr(implode('|', array_map(fn($r) => "{$r['mode']}:{$r['line']}@{$r['from']}>{$r['to']}", $rides)) ?: 'walk', 0, 250);
}

/** 記一筆：有人選了這個方案 */
function trip_record(array $from, array $to, array $journey): bool
{
    $pdo = db();
    if (!$pdo) {
        return false;
    }
    $rides = trip_summary($journey);
    $o = trip_cell((float) $from['lat'], (float) $from['lon']);
    $d = trip_cell((float) $to['lat'], (float) $to['lon']);
    $sig = trip_signature($rides);
    $min = max(0, (int) round(((int) ($journey['duration'] ?? 0)) / 60));
    $now = now_taipei()->format('Y-m-d H:i:s');
    $up = $pdo->prepare('UPDATE trip_pattern SET times_chosen = times_chosen + 1, total_minutes = total_minutes + ?, last_chosen = ?
        WHERE origin_cell = ? AND dest_cell = ? AND signature = ?');
    $up->execute([$min, $now, $o, $d, $sig]);
    if ($up->rowCount() === 0) {
        $pdo->prepare('INSERT INTO trip_pattern (origin_cell, dest_cell, signature, summary, times_chosen, total_minutes, last_chosen)
            VALUES (?, ?, ?, ?, 1, ?, ?)')->execute([$o, $d, $sig, json_encode($rides, JSON_UNESCAPED_UNICODE), $min, $now]);
    }
    return true;
}

/** 從這附近到那附近，大家最常選的幾種搭法 */
function trip_popular(array $from, array $to, int $limit = 3): array
{
    $oc = trip_cells_around((float) $from['lat'], (float) $from['lon']);
    $dc = trip_cells_around((float) $to['lat'], (float) $to['lon']);
    $sql = 'SELECT signature, summary, SUM(times_chosen) AS n, SUM(total_minutes) AS m, MAX(last_chosen) AS last FROM trip_pattern
        WHERE origin_cell IN (' . implode(',', array_fill(0, count($oc), '?')) . ') AND dest_cell IN (' . implode(',', array_fill(0, count($dc), '?')) . ')
        GROUP BY signature, summary ORDER BY n DESC, last DESC LIMIT ' . max(1, min(10, $limit));
    $rows = db_query($sql, array_merge($oc, $dc)) ?? [];
    return array_map(fn($r) => ['signature' => $r['signature'], 'rides' => json_decode($r['summary'], true) ?: [],
        'times' => (int) $r['n'], 'minutes' => (int) $r['n'] ? (int) round($r['m'] / $r['n']) : null, 'last' => $r['last']], $rows);
}

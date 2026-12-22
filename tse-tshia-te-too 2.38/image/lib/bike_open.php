<?php
// 雙北 YouBike 即時車數改用市政府的開放資料（不用金鑰、不算 TDX 點數）——目前只給背景記錄（recorder）用，地圖畫面照舊用 TDX。
//   臺北市：https://tcgbusfs.blob.core.windows.net/dotapp/youbike/v2/youbike_immediate.json（約每 1 分鐘更新）
//   新北市：https://data.ntpc.gov.tw/api/datasets/010e5b15-3823-4b20-b401-b1cf000550c5/json（約每 5 分鐘更新，一頁最多 1,000 站）
// 授權：政府資料開放授權條款－第 1 版（資料來源：臺北市政府交通局、新北市政府交通局）。
// 抓不到、格式變了、站數明顯太少，就自動改回 TDX，紀錄不會斷。

const BIKE_OPEN_TAIPEI_URL = 'https://tcgbusfs.blob.core.windows.net/dotapp/youbike/v2/youbike_immediate.json';
const BIKE_OPEN_NTPC_ID = '010e5b15-3823-4b20-b401-b1cf000550c5';
const BIKE_OPEN_PREFIX = ['Taipei' => 'TPE', 'NewTaipei' => 'NWT'];  // TDX 的 StationUID = 縣市代碼＋站點代號

/** 這個縣市有市政府的 YouBike 開放資料嗎 */
function bike_open_supported(string $city): bool
{
    return BIKE_OPEN && isset(BIKE_OPEN_PREFIX[$city]);
}

/** 市政府原始資料 → 統一的欄位：[['sno', 'name', 'rent', 'return', 'active', 'lat', 'lon']] */
function bike_open_fetch(string $city): array
{
    if ($city === 'Taipei') {
        $rows = http_json(BIKE_OPEN_TAIPEI_URL, ['timeout' => 30]);
    } else {
        $rows = [];
        for ($page = 0; $page < 10; $page++) {  // 新北約 2,000 站：一頁 1,000，最多翻 10 頁
            $part = http_json('https://data.ntpc.gov.tw/api/datasets/' . BIKE_OPEN_NTPC_ID . "/json?page=$page&size=1000", ['timeout' => 30]);
            if (!is_array($part) || !$part) {
                break;
            }
            $rows = array_merge($rows, $part);
            if (count($part) < 1000) {
                break;
            }
        }
    }
    if (!is_array($rows) || !array_is_list($rows)) {
        throw new AppError('YouBike 開放資料格式不對', 502);
    }
    $out = [];
    foreach ($rows as $r) {
        if (!is_array($r)) {
            continue;
        }
        // 欄位名稱兩市不一樣、也改過版：舊的 sbi/bemp/tot，新的 available_rent_bikes、sbi_quantity……都認
        $pick = function (array $names) use ($r) {
            foreach ($names as $n) {
                if (isset($r[$n]) && $r[$n] !== '') {
                    return $r[$n];
                }
            }
            return null;
        };
        $sno = trim((string) $pick(['sno', 'StationID']));
        $rent = $pick(['available_rent_bikes', 'sbi_quantity', 'sbi']);
        $ret = $pick(['available_return_bikes', 'bemp']);
        if ($sno === '' || $rent === null || !is_numeric($rent)) {
            continue;
        }
        $out[] = [
            'sno' => $sno,
            'name' => preg_replace('/^YouBike[12]\.0_/', '', trim((string) $pick(['sna']))),
            'rent' => (int) $rent,
            'return' => is_numeric($ret) ? (int) $ret : 0,
            'active' => (string) ($pick(['act']) ?? '1') !== '0',
            'lat' => (float) $pick(['latitude', 'lat']),
            'lon' => (float) $pick(['longitude', 'lng']),
        ];
    }
    return $out;
}

/**
 * 給背景記錄用：[$stations, [StationUID => ['AvailableRentBikes' => n, 'AvailableReturnBikes' => n]], 來源]。
 * 站點清單用 TDX（一週才更新一次，幾乎不花點數）把開放資料的站對到 TDX 的 StationUID，歷史紀錄才接得起來；
 * 先比站點代號，對不到再比站名。TDX 站點清單拿不到時，直接用「縣市代碼＋站點代號」。
 * 開放資料失敗或對到的站不到 TDX 的一半：改用 TDX（照舊的做法），來源寫 'tdx'。
 */
function bike_record_snapshot(string $city): array
{
    if (!bike_open_supported($city)) {
        [$stations, $byUid] = bike_snapshot($city);
        return [$stations, $byUid, 'tdx'];
    }
    try {
        $open = bike_open_fetch($city);
    } catch (Throwable $e) {
        $open = [];
    }
    $prefix = BIKE_OPEN_PREFIX[$city];
    try {
        $stations = unwrap(tdx_cached("v2/Bike/Station/City/$city", WEEK, ['priority' => 'low']));
    } catch (Throwable $e) {
        $stations = [];
    }
    $byId = $byName = [];
    foreach ($stations as $s) {
        $uid = (string) ($s['StationUID'] ?? '');
        if ($uid === '') {
            continue;
        }
        $byId[(string) ($s['StationID'] ?? substr($uid, 3))] = $uid;
        $byName[normalize(bike_name($s))] = $uid;
    }
    $byUid = [];
    foreach ($open as $o) {
        if (!$o['active']) {  // 暫停營運的站不記（0 台不代表「借不到」）
            continue;
        }
        $uid = $byId[$o['sno']] ?? $byName[normalize($o['name'])] ?? ($stations ? null : $prefix . $o['sno']);
        if ($uid === null) {
            continue;
        }
        $byUid[$uid] = ['AvailableRentBikes' => $o['rent'], 'AvailableReturnBikes' => $o['return']];
    }
    $enough = $stations ? count($byUid) >= count($stations) * 0.5 : count($byUid) >= 50;
    if (!$enough) {  // 開放資料抓不到或對不起來：這一次改用 TDX
        [$stations, $tdx] = bike_snapshot($city);
        return [$stations, $tdx, 'tdx'];
    }
    if (!$stations) {
        $stations = array_map(fn($uid) => ['StationUID' => $uid], array_keys($byUid));
    }
    return [$stations, $byUid, 'open'];
}

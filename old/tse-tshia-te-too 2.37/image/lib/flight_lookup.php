<?php
// 航班對照表（移植自作業 3「台灣空域即時航班儀表板」的 lookup.js）
const AIRLINES = [
    'CAL' => '中華航空', 'EVA' => '長榮航空', 'SJX' => '星宇航空', 'TTW' => '台灣虎航', 'MDA' => '華信航空', 'UIA' => '立榮航空', 'DAC' => '德安航空',
    'CPA' => '國泰航空', 'HKE' => '香港快運', 'CRK' => '香港航空', 'AMU' => '澳門航空', 'JAL' => '日本航空', 'ANA' => '全日空', 'APJ' => '樂桃航空',
    'JJP' => '捷星日本', 'SKY' => '天馬航空', 'KAL' => '大韓航空', 'AAR' => '韓亞航空', 'JNA' => '真航空', 'TWB' => '德威航空', 'JJA' => '濟州航空',
    'ABL' => '釜山航空', 'SIA' => '新加坡航空', 'TGW' => '酷航', 'THA' => '泰國航空', 'TLM' => '泰獅航', 'VJC' => '越捷航空', 'HVN' => '越南航空',
    'PAL' => '菲律賓航空', 'CEB' => '宿霧太平洋', 'MAS' => '馬來西亞航空', 'AXM' => '亞洲航空', 'GIA' => '印尼航空', 'UAE' => '阿聯酋航空',
    'QTR' => '卡達航空', 'ETD' => '阿提哈德航空', 'KLM' => '荷蘭皇家航空', 'UAL' => '聯合航空', 'AAL' => '美國航空', 'DAL' => '達美航空',
    'ACA' => '加拿大航空', 'QFA' => '澳洲航空', 'CCA' => '中國國際航空', 'CES' => '中國東方航空', 'CSN' => '中國南方航空', 'CXA' => '廈門航空',
    'CSZ' => '深圳航空', 'CHH' => '海南航空', 'CSC' => '四川航空', 'CQH' => '春秋航空', 'FDX' => '聯邦快遞', 'UPS' => '優比速快遞',
    'CKS' => '卡利塔航空', 'GTI' => '亞特拉斯航空', 'CLX' => '盧森堡貨運航空', 'NCA' => '日本貨物航空', 'CAO' => '中國國際貨運航空', 'ABW' => '空橋航空',
];
const TAIWAN_AIRLINES = ['CAL', 'EVA', 'SJX', 'TTW', 'MDA', 'UIA', 'DAC'];
const CARGO_AIRLINES = ['FDX', 'UPS', 'CKS', 'GTI', 'CLX', 'NCA', 'CAO', 'ABW'];
const TYPE_NAMES = [
    'A20N' => 'Airbus A320neo', 'A21N' => 'Airbus A321neo', 'A320' => 'Airbus A320', 'A321' => 'Airbus A321', 'A332' => 'Airbus A330-200',
    'A333' => 'Airbus A330-300', 'A339' => 'Airbus A330-900neo', 'A359' => 'Airbus A350-900', 'A35K' => 'Airbus A350-1000', 'A388' => 'Airbus A380',
    'B738' => 'Boeing 737-800', 'B38M' => 'Boeing 737 MAX 8', 'B744' => 'Boeing 747-400', 'B748' => 'Boeing 747-8', 'B763' => 'Boeing 767-300',
    'B772' => 'Boeing 777-200', 'B77W' => 'Boeing 777-300ER', 'B77L' => 'Boeing 777-200LR', 'B788' => 'Boeing 787-8', 'B789' => 'Boeing 787-9',
    'B78X' => 'Boeing 787-10', 'AT76' => 'ATR 72-600', 'AT75' => 'ATR 72-500', 'DH8D' => 'Dash 8-400', 'E190' => 'Embraer 190', 'MD11' => 'MD-11',
];
const WAKE_HEAVY = ['A332', 'A333', 'A339', 'A359', 'A35K', 'B744', 'B748', 'B763', 'B772', 'B77W', 'B77L', 'B788', 'B789', 'B78X', 'MD11'];
const AIRPORT_NAMES_ZH = [
    'TPE' => '台北桃園', 'TSA' => '台北松山', 'KHH' => '高雄', 'RMQ' => '台中', 'TNN' => '台南', 'CYI' => '嘉義', 'MZG' => '澎湖', 'KNH' => '金門',
    'LZN' => '南竿', 'MFK' => '北竿', 'HUN' => '花蓮', 'TTT' => '台東', 'KYD' => '蘭嶼', 'GNI' => '綠島', 'CMJ' => '七美', 'WOT' => '望安',
    'NRT' => '東京成田', 'HND' => '東京羽田', 'KIX' => '大阪關西', 'NGO' => '名古屋', 'FUK' => '福岡', 'CTS' => '札幌', 'OKA' => '沖繩',
    'ICN' => '首爾仁川', 'GMP' => '首爾金浦', 'PUS' => '釜山', 'HKG' => '香港', 'MFM' => '澳門', 'SIN' => '新加坡', 'BKK' => '曼谷',
    'MNL' => '馬尼拉', 'CEB' => '宿霧', 'SGN' => '胡志明市', 'HAN' => '河內', 'DAD' => '峴港', 'KUL' => '吉隆坡', 'CGK' => '雅加達', 'DPS' => '峇里島',
    'PVG' => '上海浦東', 'SHA' => '上海虹橋', 'PEK' => '北京首都', 'PKX' => '北京大興', 'CAN' => '廣州', 'SZX' => '深圳', 'XMN' => '廈門',
    'LAX' => '洛杉磯', 'SFO' => '舊金山', 'SEA' => '西雅圖', 'YVR' => '溫哥華', 'ANC' => '安克拉治', 'JFK' => '紐約', 'DXB' => '杜拜',
    'AMS' => '阿姆斯特丹', 'LHR' => '倫敦', 'CDG' => '巴黎', 'FRA' => '法蘭克福', 'SYD' => '雪梨', 'BNE' => '布里斯本', 'MEL' => '墨爾本',
];
const FLIGHT_COUNTRIES = ['Taiwan' => '台灣', 'Republic of China (Taiwan)' => '台灣', 'Japan' => '日本', 'Republic of Korea' => '韓國',
    'China' => '中國', 'Hong Kong' => '香港', 'Singapore' => '新加坡', 'Thailand' => '泰國', 'Viet Nam' => '越南', 'Philippines' => '菲律賓',
    'Malaysia' => '馬來西亞', 'United States' => '美國', 'United Kingdom' => '英國', 'Netherlands' => '荷蘭', 'Germany' => '德國', 'France' => '法國',
    'United Arab Emirates' => '阿聯', 'Qatar' => '卡達', 'Australia' => '澳洲', 'Canada' => '加拿大', 'Luxembourg' => '盧森堡', 'Macao' => '澳門'];

/** 呼號前 3 個英文字母 → 航空公司代碼 */
function airline_code(string $callsign): ?string
{
    return preg_match('/^([A-Z]{3})\d/', $callsign, $m) ? $m[1] : null;
}

function airline_type(?string $code): string
{
    if (!$code) {
        return '私人或其他';
    }
    if (in_array($code, CARGO_AIRLINES, true)) {
        return '貨運';
    }
    return in_array($code, TAIWAN_AIRLINES, true) ? '台灣' : (isset(AIRLINES[$code]) ? '外國' : '私人或其他');
}

/** 飛行階段：地面、爬升（> 2.5 m/s）、下降、平飛 */
function flight_phase(bool $ground, ?float $vrate): string
{
    if ($ground) {
        return '地面';
    }
    if ($vrate !== null && $vrate > 2.5) {
        return '爬升';
    }
    return $vrate !== null && $vrate < -2.5 ? '下降' : '平飛';
}

/** 高度分級：地面、低空（1 萬英尺以下）、中空（2.5 萬以下）、高空 */
function altitude_band(bool $ground, ?int $ft): string
{
    if ($ground) {
        return 'ground';
    }
    if ($ft === null) {
        return 'unknown';
    }
    return $ft < 10000 ? 'low' : ($ft < 25000 ? 'mid' : 'high');
}

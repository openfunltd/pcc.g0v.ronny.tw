<?php

include(__DIR__ . '/../init.inc.php');
date_default_timezone_set('Asia/Taipei');
ini_set('memory_limit', '2G');

$args = array_values(array_filter(array_slice($_SERVER['argv'], 1), function ($a) { return $a !== '--force'; }));
$force = in_array('--force', $_SERVER['argv']);
$now = ($args[0] ?? null) ? strtotime($args[0]) : time();
$until = ($args[1] ?? null) ? strtotime($args[1]) : time() - 10 * 86400;

while (true) {
    $ymd = date('Ymd', $now);
    touch('heartbeat');
    $year = date('Y', $now);
    $list_source = "list/{$ymd}.html.gz";
    $list_source_np = "list/np-{$ymd}.html.gz";

    if ($ymd < date('Ymd', $until)) {
        break;
    }
    $now -= 86400;
    $records = array();

    if (file_Exists($list_source)) {
        $list_content = gzdecode(file_get_contents($list_source));
        $records = array_merge($records, Parser::parse_list($list_content));
    }
    if (file_Exists($list_source_np)) {
        $list_content = gzdecode(file_get_contents($list_source_np));
        $records = array_merge($records, Parser::parse_list_np($list_content));
    }

    if (!$records) {
        continue;
    }

    $total = count($records);
    error_log("parsing {$ymd} " . $total);
    foreach ($records as $seq => $record) {
        $filename = Entity::getFilename($record);
        $url = Entity::updateUrl($record, $ymd, $filename);
        $entry_source = "entry/{$year}/{$ymd}-{$filename}.gz";

        if (!file_exists($entry_source)) {
            continue;
        }
        $entry_target = "entry-json/{$year}/{$ymd}-{$filename}.json.gz";
        if (!file_exists("entry-json/{$year}")) {
            mkdir("entry-json/{$year}");
        }
        // JSON 比 HTML 新就跳過，只看 mtime 不讀 JSON 內容（每小時回頭 11 天，全部讀一次很吃 HDD）
        // crawl-entry.php 之後重新下載過（例如原本抓到空殼頁或錯誤頁），HTML 會比 JSON 新，就會重新解析
        // （20241223-TIQ-1-70659801 就是 HTML 修好了、JSON 還停在舊的「公告」頁，導致 import.php 整天匯入失敗）
        // 錯誤頁不會留下 JSON（見下方），所以 crawl-entry.php 也能用「JSON 比 HTML 新」判斷 HTML 是好的
        // Parser 改版後要重新解析舊資料時，加 --force
        if (!$force and file_exists($entry_target) and filesize($entry_target) > 300
            and filemtime($entry_target) >= filemtime($entry_source)) {
            continue;
        }
        if (in_array($url, array(
        ))) {
            // 內容有問題無法解析
            continue;
        }
        error_log("$url $entry_source");
        $content = gzdecode(file_get_contents($entry_source));
        if ($url == 'http://web.pcc.gov.tw/prkms/prms-viewTenderDetailClient.do?ds=20100108&fn=TIQ-1-50003926.xml') {
            $content = str_replace('<由票據交換所或受理查詢金融機構出具之票據信用查覆單，應加蓋查覆單位及該單位有權人員、經辦員共3個圖章始為有效>', '&lt;由票據交換所或受理查詢金融機構出具之票據信用查覆單，應加蓋查    覆單位及該單位有權人員、經辦員共3個圖章始為有效&gt;', $content);
            $content = str_replace('<br>', "\n", $content);
            $content = str_replace('<b>', '', $content);
            $content = str_replace('</b>', '', $content);
        }
        try {
            if (strpos($content, '尚無資料')) {
                //continue;
            }
            $values = Parser::parseHTML($content, $url);
            $values->fetched_at = date('c', filemtime($entry_source));
            if (in_array($values->url, array(
                'http://web.pcc.gov.tw/prkms/prms-viewTenderDetailClient.do?ds=20121227&fn=BDM-1-50864742.xml',
            )) and $values->{'已公告資料:標案名稱'} == '') {
                $values->{'已公告資料:標案名稱'} = '< 新修彰化縣志・政事志〉纂修案';
            } elseif (in_array($values->url, array(
                'http://web.pcc.gov.tw/prkms/prms-viewTenderDetailClient.do?ds=20121204&fn=TIQ-3-50768140.xml',
                'http://web.pcc.gov.tw/prkms/prms-viewTenderDetailClient.do?ds=20121114&fn=TIQ-3-50750126.xml',
            )) and $values->{'採購資料:標案名稱'} == '') {
                $values->{'採購資料:標案名稱'} = '< 新修彰化縣志・政事志〉纂修案';
            } elseif (in_array($values->url, array(
                'http://web.pcc.gov.tw/prkms/prms-viewTenderDetailClient.do?ds=20121130&fn=NAI-1-50835192.xml',
            )) and $values->{'無法決標公告:標案名稱'} == '') {
                $values->{'無法決標公告:標案名稱'} = '< 新修彰化縣志・政事志〉纂修案';
            }
        } catch (Exception $e) {
            error_log("{$url} {$entry_source} " . $e->getMessage());
            if ($e->GetCode() === 999) {
                throw $e;
            }
            // TODO: too big file_put_contents('big-file', $entry_source . "\n", FILE_APPEND);
            continue;
        }

        if ($values->type == '政府電子採購網' or $values->type == '◎' or $values->type == '公告' or is_numeric($values->type)) {
            // 錯誤頁：不寫 JSON（已有的也刪掉），讓 crawl-entry.php 下次重抓
            // type=公告 是標題只有「公告」的頁面（crawl-entry.php 的 title_1 公告 判斷），import.php 會丟「找不到 公告」
            // （例：20261218-TIQ-3-71202903，2026-12-18 因為 JSON 存在而沒被重抓，import.php 整批失敗）
            error_log("{$url} {$entry_source} 是錯誤頁（type={$values->type}），不寫 JSON");
            @unlink($entry_target);
            continue;
        }

        file_put_contents($entry_target, gzencode(json_encode($values, JSON_UNESCAPED_UNICODE)));
        //readline('continue');
    }
}

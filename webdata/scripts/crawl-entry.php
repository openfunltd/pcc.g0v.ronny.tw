<?php

include(__DIR__ . '/../config.php');
$if_count = 5;
ini_set('memory_limit', '512m');
date_default_timezone_set('Asia/Taipei');
$fetch_user_agent = getenv('FETCH_USER_AGENT') ?: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:132.0) Gecko/20100101 Firefox/132.0';
$now = $_SERVER['argv'][1] ? strtotime($_SERVER['argv'][1]) : time() - 86400;
$end_date = $_SERVER['argv'][2] ? strtotime($_SERVER['argv'][2]) : 0;
$sleep_time = 100;
#$now = strtotime('2017/1/1');

// 採購網偶爾會回一個「版面完整、有 </html>，但所有欄位都是空的」空殼頁
// （例如 2026-12-01 的 TIQ-1-71180739.xml），存下來後 Parser 會丟例外讓 parse-entry.php 中止。
// 判斷方式：頁面上有「機關代碼」或「標案案號」欄位，但值（去掉 HTML tag 後）是空的。
$empty_shell_max_retry = 3;     // 同一筆最多重抓幾次
$empty_shell_retry_wait = 30;   // 每次重抓前等幾秒
$empty_shell_failed = [];       // 重抓到上限仍是空殼的標案
$empty_shell_retry = [];        // record => 已重抓次數
$is_empty_shell = function ($content) {
    if (!preg_match_all('#>\s*(機關代碼|標案案號)\s*</td>\s*<td[^>]*>(.*?)</td>#su', $content, $matches)) {
        return false;
    }
    foreach ($matches[2] as $value) {
        if (trim(html_entity_decode(strip_tags($value))) === '') {
            return true;
        }
    }
    return false;
};
// 重抓到上限還是空殼時，把清單寫到這個檔案，hourly-run.php 會附在 Slack 失敗通知裡
$empty_shell_report_file = getcwd() . '/crawl-entry-empty-shell.txt';
@unlink($empty_shell_report_file);

$hack_captcha = function($content, $if_id) {
    // id = /tps/tpam/validate.do?id=k9SbtD25s6r0Msvd4z52WaOBJnYw8F
    preg_match('#/tps/validate/check\?id=([^&"]*)#', $content, $matches);
    $url = 'https://web.pcc.gov.tw' . $matches[0];
    $validate_id = $matches[1];

    // load cookie
    $curl = curl_init($url);
    $proxy_port = 20001 + $if_id;
    // set proxy to 'http://{env('PROXY_USER')}:{env('PROXY_PASS')}@{env('PROXY_HOST')}:{proxy_port}'
    curl_setopt($curl, CURLOPT_PROXY, getenv('PROXY_HOST') . ':' . $proxy_port);
    curl_setopt($curl, CURLOPT_PROXYUSERPWD, getenv('PROXY_USER') . ':' . getenv('PROXY_PASS'));
    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'User-Agent: ' . (getenv('FETCH_USER_AGENT') ?: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:132.0) Gecko/20100101 Firefox/132.0'),
    ));
    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($curl, CURLOPT_COOKIEFILE, '/tmp/cookiefile');
    curl_setopt($curl, CURLOPT_COOKIEJAR, '/tmp/cookiefile');
    $content = curl_exec($curl);

    preg_match('#<input type="hidden" name="_csrf" value="([^"]+)"#', $content, $matches);
    $csrf = $matches[1];

    // answer pic
    preg_match('#/tps/validate/init\?poker=answer&[0-9.]*#', $content, $matches);
    $answer_pic_url = $matches[0];
    curl_setopt($curl, CURLOPT_URL, "https://web.pcc.gov.tw" .  $answer_pic_url);
    $proxy_port = 20001 + $if_id;
    // set proxy to 'http://{env('PROXY_USER')}:{env('PROXY_PASS')}@{env('PROXY_HOST')}:{proxy_port}'
    curl_setopt($curl, CURLOPT_PROXY, getenv('PROXY_HOST') . ':' . $proxy_port);
    curl_setopt($curl, CURLOPT_PROXYUSERPWD, getenv('PROXY_USER') . ':' . getenv('PROXY_PASS'));
    $answer_pic_content = curl_exec($curl);
    $info = curl_getinfo($curl);
    file_put_contents('tmp', $answer_pic_content);

    if (!$answer_pic = imagecreatefrompng('tmp')) {
        print_r($info);
        error_log("圖片下載失敗");
        return;
    }
    // 先找直線
    $height = imagesy($answer_pic);
    $answer_cards = array();
    foreach (array(6, 89) as $left) {
        $answer_card = array();
        for ($x = 0; $x < 69; $x ++) {
            $line_info = array();
            for ($y = 0; $y < 80; $y ++) {
                $color = imagecolorat($answer_pic, $left + 1 + $x, $height / 2 - 40 + $y);

                $line_info[$y] = $color;
            }
            $answer_card[] = $line_info;
        }
        $answer_cards[] = $answer_card;
    }

    preg_match_all('#/tps/validate/init\?poker=question&id=([^"]*)#', $content, $matches);
    $answers = array();
    foreach ($matches[0] as $idx => $question_pic_url) {
        curl_setopt($curl, CURLOPT_URL, 'https://web.pcc.gov.tw' . $question_pic_url);
        $proxy_port = 20001 + $if_id;
        // set proxy to 'http://{env('PROXY_USER')}:{env('PROXY_PASS')}@{env('PROXY_HOST')}:{proxy_port}'
        curl_setopt($curl, CURLOPT_PROXY, getenv('PROXY_HOST') . ':' . $proxy_port);
        curl_setopt($curl, CURLOPT_PROXYUSERPWD, getenv('PROXY_USER') . ':' . getenv('PROXY_PASS'));
        $answer_pic_content = curl_exec($curl);
        file_put_contents('tmp', $answer_pic_content);
        $question_pic = imagecreatefrompng('tmp');
        // 先找直線
        $height = imagesy($answer_pic);

        foreach ($answer_cards as $ans => $answer_card) {
            $total = 0;
            $wrong = 0;
            for ($x = 0; $x < 69; $x ++) {
                for ($y = 0; $y < 80; $y ++) {
                    $color = imagecolorat($question_pic, $x + 1, $height / 2 - 40 + $y);

                    if (!in_array($color, array(16711680, 16777215, 0))) {
                        continue;
                    }
                    if (!in_array($answer_card[$x][$y], array(16711680, 16777215, 0))) {
                        continue;
                    }
                    $total ++;

                    if ($color != $answer_card[$x][$y]) {
                        continue 3;
                    }

                }
            }
            $answers[] = $matches[1][$idx];
        }
    }

    curl_setopt($curl, CURLOPT_HTTPHEADER, array(
        'User-Agent: ' . (getenv('FETCH_USER_AGENT') ?: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:132.0) Gecko/20100101 Firefox/132.0'),
        'Referer: https://web.pcc.gov.tw/tps/QueryTender/query/searchTenderDetail',
    ));
    curl_setopt($curl, CURLOPT_URL, 'https://web.pcc.gov.tw/tps/validate/check');
    $proxy_port = 20001 + $if_id;
    // set proxy to 'http://{env('PROXY_USER')}:{env('PROXY_PASS')}@{env('PROXY_HOST')}:{proxy_port}'
    curl_setopt($curl, CURLOPT_PROXY, getenv('PROXY_HOST') . ':' . $proxy_port);
    curl_setopt($curl, CURLOPT_PROXYUSERPWD, getenv('PROXY_USER') . ':' . getenv('PROXY_PASS'));
    $post_field = "choose={$answers[0]}&choose={$answers[1]}&id={$validate_id}&_csrf={$csrf}";
    error_log($post_field);

    curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
    // timeout 10 seconds
    curl_setopt($curl, CURLOPT_TIMEOUT, 10);
    curl_setopt($curl, CURLOPT_POSTFIELDS, $post_field);
    $content = curl_exec($curl);
    $info = curl_getinfo($curl);
};

$if_id = 0;
$skip_if = array();
while ($now >= $end_date) {
    $ymd = date('Ymd', $now);
    $year = date('Y', $now);
    $target = "list/{$ymd}.html.gz";
    $np_target = "list/np-{$ymd}.html.gz";
    $now -= 86400;
    $records = array();
    if (file_Exists($target)) {
        $doc = new DOMDocument;
        @$doc->loadHTML(gzdecode(file_get_contents($target)));

        foreach ($doc->getElementsByTagName('a') as $a_dom) {
            if ($a_dom->getAttribute('class') == 'tenderLinkPublish') {
                $records[] = $a_dom->getAttribute('href');
            }
        }
    }
    if (file_Exists($np_target)) {
        $doc = new DOMDocument;
        @$doc->loadHTML(gzdecode(file_get_contents($np_target)));

        foreach ($doc->getElementsByTagName('a') as $a_dom) {
            if (strpos($a_dom->getAttribute('class'), 'tenderLinkUnPublish') !== false) {
                $href = $a_dom->getAttribute('href');
                if (preg_match('#unPublish.(tender|award).(.*)#', $href, $matches)) {
                    // ttd
                    $records[] = $href;
                } elseif (preg_match('#unPublish.nonAward.(.*)#', $href, $matches)) {
                    // anaa
                    $records[] = $href;
                } elseif (preg_match('#unPublish\.tender\.(.*)#', $href, $matches)) {
                    // aaa
                    $records[] = $href;
                } elseif (preg_match('#unPublish\.gpa\.(.*)#', $href, $matches)) {
                    // TODO: 採購預告公告
                    continue;
                } elseif (preg_match('#unPublish\.tpRead\.(.*)#', $href, $matches)) {
                    $records[] = $href;
                } elseif (preg_match('#unPublish\.(aspam|arpam)\.(.*)#', $href, $matches)) {
                    // TODO: 財物變更公告
                } elseif (preg_match('#/opas/aspam/public/readOneAspamDetailNew#', $href, $matches)) {
                    // TODO: 財物變更公告
                } elseif (preg_match('#/opas/arpam/public/readOneArpamDetailNew#', $href, $matches)) {
                    // TODO: 財物出租公告
                } elseif (preg_match('#unPublish\.tpAppeal\.(.*)#', $href, $matches)) {
                    // TODO: 公開徵求廠商提供參考資料(不刊公報)
                } else {
                    print_r($href);
                    echo "\n";
                    readline($np_target . ' wrong!!!');
                }
            }
        }
    }

    if (!$records) {
        continue;
    }

    $total = count($records);
    error_log("crawling {$ymd} " . $total);
    for ($seq = 0; $seq < count($records); $seq ++) {
        $record = $records[$seq];
        if (strpos($record, 'xml')) {
            $url = "https://web.pcc.gov.tw/prkms/tender/common/noticeDate/redirectPublic?ds={$ymd}&fn={$record}";
        } elseif (preg_match('#unPublish.tender.(.*)#', $record, $matches)) {
            $url = "https://web.pcc.gov.tw/prkms/urlSelector/common/tpam?pk=" . $matches[1];
            $record = 'ttd-' . base64_decode($matches[1]);
        } elseif (preg_match('#unPublish.nonAward.(.*)#', $record, $matches)) {
            $url = "https://web.pcc.gov.tw/prkms/urlSelector/common/nonAtm?pk=" . $matches[1];
            $record = 'anaa-' . base64_decode($matches[1]);
        } elseif (preg_match('#unPublish\.award\.(.*)#', $record, $matches)) {
            $url = "https://web.pcc.gov.tw/prkms/urlSelector/common/atm?pk=" . $matches[1];
            $record = 'aaa-' . base64_decode($matches[1]);
        } elseif (preg_match('#unPublish\.tpRead\.(.*)#', $record, $matches)) {
            $url = "https://web.pcc.gov.tw/prkms/urlSelector/common/tpRead?pk=" . $matches[1];
            $record = 'idpr-' . base64_decode($matches[1]);
        } else {
            print_r($record);
            exit;
        }
        if (in_array($url, [
            'http://web.pcc.gov.tw/prkms/prms-viewTenderDetailClient.do?ds=20220321&fn=BDM-2-53517820.xml', // too big
        ])) {
            continue;
        }
        $entry_target = "entry/{$year}/{$ymd}-{$record}.gz";
        // parse-entry.php 已經成功解析過這份 HTML（JSON 比 HTML 新），代表 HTML 是好的，不用再讀 HTML 內容檢查
        // （每小時回頭 11 天、每天數千個檔，全部 gzdecode 一次約 1GB 讀取量）
        // captcha、錯誤頁、空殼頁 parse-entry.php 不會寫 JSON；HTML 重抓後 mtime 會比 JSON 新，都會往下走原本的檢查
        $entry_json = "entry-json/{$year}/{$ymd}-{$record}.json.gz";
        clearstatcache();
        if (file_exists($entry_target) and file_exists($entry_json) and filesize($entry_json) > 300
            and filemtime($entry_json) >= filemtime($entry_target)) {
            continue;
        }
        $old_content = '';
        if (file_exists($entry_target)) {
            $old_content = gzdecode(file_get_contents($entry_target));
        }

        if (!file_exists($entry_target)) { // 找不到檔案 
        } elseif (filesize($entry_target) == 20) { // 空檔
        } else if (strpos($old_content, '為預防惡意程式針對本系統進行大量') !== FALSE) { // captcha
        } else if (strpos($old_content, '政府電子採購網_失敗訊息畫面') !== FALSE) { //
        } else if (strpos($old_content, 'Web Page Blocked') !== FALSE) { // captcha
        } else if (strpos($old_content, '特別預算類型為') !== FALSE) { // old format
        } else if (strpos($old_content, '您尚未登入或已被登出本系統') !== FALSE) { // old format
        } else if (strpos($old_content, '500 Internal Server Error') !== FALSE) {
        } else if (strpos($old_content, 'Internal Server Error') !== FALSE) {
        } else if (strpos($old_content, 'Service Unavailable') !== FALSE) {
        } else if (strpos($old_content, '502 Proxy Error') !== FALSE) {
        } else if (strpos($old_content, '尚無資料') !== FALSE ){
        } else if (strpos($old_content, '錯誤訊息') !== FALSE ){
        } elseif (strpos($old_content, '</html>') === false) { //
        } elseif (preg_match('#<div class="title_1">\s+公告\s+</div>#', $old_content)) {
        } elseif ($is_empty_shell($old_content)) { // 欄位全空的空殼頁
            error_log("{$entry_target} 是空殼頁，重新抓取");
        } else {
            continue;
        }
        $curl = curl_init();
        // curl -interface eth1 'http://web.pcc.gov.tw/prkms/prms-viewTenderStatClient.do?ds=20170628&root=tps' 
        // -H 'User-Agent: '$FETCH_USER_AGENT' (見 config.php)
        // -H 'Referer: http://web.pcc.gov.tw/prkms/prms-viewDailyTenderListClient.do?root=tps'
        $proxy_port = 20001 + $if_id;
        // set proxy to 'http://{env('PROXY_USER')}:{env('PROXY_PASS')}@{env('PROXY_HOST')}:{proxy_port}'
        curl_setopt($curl, CURLOPT_PROXYUSERPWD, getenv('PROXY_USER') . ':' . getenv('PROXY_PASS'));
        curl_setopt($curl, CURLOPT_URL, $url);
        curl_setopt($curl, CURLOPT_TIMEOUT, 300);
        curl_setopt($curl, CURLOPT_FOLLOWLOCATION, true);
        $wait_time = 30;
        while (true) {
            if (count($skip_if) == $if_count) {
                error_log("都不能用了，等 {$wait_time} 秒看看");
                sleep($wait_time);
            }
            $if_id = ($if_id + 1) % $if_count;
            $proxy_port = 20001 + $if_id;
            curl_setopt($curl, CURLOPT_PROXY, getenv('PROXY_HOST') . ':' . $proxy_port);
            if (!array_key_exists($if_id, $skip_if) or $skip_if[$if_id] < time() - $wait_time) {
                unset($skip_if[$if_id]);
                break;
            }
        }


        curl_setopt($curl, CURLOPT_HTTPHEADER, array(
            'User-Agent: ' . $fetch_user_agent,
            'Referer: http://web.pcc.gov.tw/prkms/prms-viewDailyTenderListClient.do?root=tps',
        ));
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        //curl_setopt($curl, CURLINFO_HEADER_OUT, true);
        $output = curl_exec($curl);
        $info = curl_Getinfo($curl);
        curl_close($curl);

        if (strpos($output, '為預防惡意程式針對本系統進行大量')) {
            //usleep($sleep_time * 10000 / ($if_count - count($skip_if)));
            error_log("crawled {$ymd} {$seq}/{$total} {$record} failed, 遇到驗證碼" . strlen($output));
            $output = $hack_captcha($output, $if_id);
            $seq --;
            continue;

            $skip_if[$if_id] = time();
            if (count($skip_if) == $if_count) { 
                //throw new Exception("全部界面都不能用了");
            }

            //sleep(60);
            //usleep($sleep_time * 10000 / ($if_count - count($skip_if)));
            continue;
        } elseif (strpos($output, 'Web Page Blocked')) {
            error_log("if_id={$if_id} 無法使用 $url");
            $skip_if[$if_id] = time();
            if (count($skip_if) == $if_count) { 
                //throw new Exception("全部界面都不能用了");
            }
            sleep(5);
            $seq --;
            continue;
        } elseif (strlen($output) == 0) {
            error_log(json_encode($info, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            error_log("{$ymd} {$record} {$url} failed, retry (proxy_port={$proxy_port})");
            $skip_if[$if_id] = time(); // 等 30 秒
            //usleep($sleep_time * 10000 / ($if_count - count($skip_if)));
            //sleep(10);
            $seq --;
            continue;
        } elseif ($is_empty_shell($output)) {
            $empty_shell_retry[$record] = ($empty_shell_retry[$record] ?? 0) + 1;
            if ($empty_shell_retry[$record] <= $empty_shell_max_retry) {
                error_log("{$ymd} {$record} {$url} 抓到空殼頁，{$empty_shell_retry_wait} 秒後重抓（第 {$empty_shell_retry[$record]}/{$empty_shell_max_retry} 次，proxy_port={$proxy_port}）");
                sleep($empty_shell_retry_wait);
                $seq --;
                continue;
            }
            // 重抓到上限還是空殼：不存檔（避免 parse-entry.php 中止），繼續抓其他筆，
            // 最後整支程式以非 0 結束，讓 hourly-run.php 停止後續匯入並發 Slack 警告
            error_log("{$ymd} {$record} {$url} 重抓 {$empty_shell_max_retry} 次仍是空殼頁，放棄");
            $empty_shell_failed[] = $url;
            continue;
        }

        if (strlen($output)) {
            file_put_contents($entry_target, gzencode($output));
            touch('heartbeat');
        } else {
            //error_log("crawled {$ymd} {$seq}/{$total} {$record} " . strlen($output));
            sleep(60);
        }
        fwrite(STDERR, chr(27) . "k{$ymd} {$seq}/{$total}" . chr(27) . "\\");
        error_log(date('His') . " crawled {$ymd} {$seq}/{$total} {$record} " . strlen($output) . " proxy_port={$proxy_port}");
        usleep($sleep_time * 100000 / $if_count);
    }
    error_log("crawled {$ymd} " . $total);
}

if ($empty_shell_failed) {
    file_put_contents($empty_shell_report_file, implode("\n", $empty_shell_failed) . "\n");
    error_log(sprintf("有 %d 筆標案重抓 %d 次仍是空殼頁，請確認採購網是否改版或該公告異常：\n%s",
        count($empty_shell_failed), $empty_shell_max_retry, implode("\n", $empty_shell_failed)));
    exit(2);
}

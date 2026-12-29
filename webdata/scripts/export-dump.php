<?php
/**
 * 匯出打包資料（年度 dump／月份樣本）
 *
 * 用法：
 *   php export-dump.php 2025                 # 整年，輸出到 {PCC_DUMP_DIR}/2025/
 *   php export-dump.php 202506               # 單月樣本，輸出到 {PCC_DUMP_DIR}/sample/
 *   php export-dump.php 2026 --cutoff="2026-12-23 00:00"   # 指定判斷等標期的時間點（預設現在）
 *
 * 輸出目錄 PCC_DUMP_DIR 設在 config.php（不進版控）。每次匯出後更新 {PCC_DUMP_DIR}/index.json（各期間最新版本的檔名），
 * 同一期間只保留最新兩個版本；排除清單寫到 PCC_DUMP_LOG_DIR（預設 PCC_DUMP_DIR 旁的 dump-logs/）。
 *
 * 只輸出等標期外的公告：招標階段的公告（招標、更正、公開取得報價單、限制性招標、選擇性招標、
 * 公開閱覽、公開徵求參考資料、財物變賣／出租）要截止日已過才放入。
 * - 截止日取自 領投開標:截止投標、標案內容:截標時間、公開徵求期間、公開閱覽日期、民眾意見之送達期限 中最晚的日期
 * - 近一年內的公告另外查同機關代碼＋同案號、之後的更正公告，取最晚截止日（更正公告可能延後截止日）；
 *   公開閱覽在招標公告之前，要等之後的招標公告截止。同案號之後的新一輪招標不算

 * - 本身沒有截止日的公告（例如只改部分欄位的更正公告）沿用同案號前一筆公告的截止日；
 *   還是找不到任何截止日的，公告後 90 天內不放入
 * 決標、無法決標、定期彙送、拒絕往來廠商、公示送達等公告一律放入。
 *
 * 資料來自 PostgreSQL（逐日查詢），不讀 entry-json。
 */

include(__DIR__ . '/../init.inc.php');
ini_set('memory_limit', '2G');
date_default_timezone_set('Asia/Taipei');

$args = [];
$cutoff = time();
foreach (array_slice($_SERVER['argv'], 1) as $arg) {
    if (preg_match('#^--cutoff=(.+)$#', $arg, $m)) {
        $cutoff = strtotime($m[1]);
        if (!$cutoff) {
            throw new Exception("無法解析 --cutoff: {$m[1]}");
        }
    } else {
        $args[] = $arg;
    }
}
$period = $args[0] ?? '';
if (preg_match('#^\d{4}$#', $period)) {
    $from = "{$period}0101";
    $to = "{$period}1231";
    $sub_dir = $period;
} elseif (preg_match('#^(\d{4})(\d{2})$#', $period, $m)) {
    $from = "{$period}01";
    $to = date('Ymd', strtotime("{$m[1]}-{$m[2]}-01 +1 month -1 day"));
    $sub_dir = 'sample';
} else {
    fwrite(STDERR, "用法: php export-dump.php <YYYY|YYYYMM> [--cutoff=YYYY-mm-dd HH:MM]\n");
    exit(1);
}
$dump_dir = getenv('PCC_DUMP_DIR');
if (!$dump_dir or !is_dir($dump_dir)) {
    throw new Exception('PCC_DUMP_DIR 未設定或不存在（請設定在 config.php）');
}
$out_dir = "{$dump_dir}/{$sub_dir}";
// 排除清單等 log 放在 dump 目錄外面（dump/ 會整個透過 bulk 提供給買方）
$log_dir = getenv('PCC_DUMP_LOG_DIR') ?: dirname($dump_dir) . '/dump-logs';
foreach ([$out_dir, $log_dir] as $d) {
    if (!is_dir($d)) {
        mkdir($d, 0775, true);
    }
}
$version = date('Ymd', $cutoff);
$prefix = "pcc-{$period}";

$db = Entity::getDb();

// 民國日期（可含時間）→ timestamp，字串裡有多個日期時取最晚的；只有日期時視為當天 23:59:59
$parse_roc_deadline = function ($value) {
    if (!is_string($value) or !preg_match_all('#(\d{2,3})/(\d{1,2})/(\d{1,2})(?:\s*(\d{1,2}):(\d{2}))?#', $value, $ms, PREG_SET_ORDER)) {
        return null;
    }
    $max = null;
    foreach ($ms as $m) {
        $y = intval($m[1]) + 1911;
        if (isset($m[4]) and $m[4] !== '') {
            $t = mktime(intval($m[4]), intval($m[5]), 0, intval($m[2]), intval($m[3]), $y);
        } else {
            $t = mktime(23, 59, 59, intval($m[2]), intval($m[3]), $y);
        }
        if ($t !== false and ($max === null or $t > $max)) {
            $max = $t;
        }
    }
    return $max;
};
$deadline_keys = [
    '領投開標:截止投標',
    '標案內容:截標時間',
    '標案內容:公開徵求期間',
    '標案內容:公開閱覽日期',
    '標案內容:民眾意見之送達期限',
];
$get_deadline = function ($data) use ($deadline_keys, $parse_roc_deadline) {
    $max = null;
    foreach ($deadline_keys as $k) {
        if (isset($data[$k])) {
            $t = $parse_roc_deadline($data[$k]);
            if ($t !== null and ($max === null or $t > $max)) {
                $max = $t;
            }
        }
    }
    return $max;
};
$is_tender_stage = function ($type) {
    return preg_match('#招標|報價單|參考資料|公開閱覽|財物變賣|財物出租#u', $type) and !preg_match('#決標#u', $type);
};

// 同機關代碼＋同案號、公告日 >= $ymd 的招標階段公告中最晚的截止日（走 entity_oid_jobnumber_date 索引）
$case_cache = [];
$get_case_deadline = function ($oid, $job_number, $ymd, $self_type, $self_deadline) use ($db, &$case_cache, $get_deadline, $is_tender_stage) {
    $key = "{$oid}\t{$job_number}";
    if (!array_key_exists($key, $case_cache)) {
        $rows = [];
        $res = $db->query(sprintf(
            "SELECT e.date, e.brief->>'type' AS type, d.data FROM entity e JOIN entity_data d USING (date, filename) WHERE e.oid = %s AND e.job_number = %s",
            $db->quoteWithColumn('', $oid), $db->quoteWithColumn('', $job_number)
        ));
        while ($row = $res->fetch_assoc()) {
            if (!$is_tender_stage((string)$row['type'])) {
                continue;
            }
            $rows[] = [intval($row['date']), (string)$row['type'], $get_deadline(json_decode($row['data'], true) ?: [])];
        }
        $case_cache[$key] = $rows;
        if (count($case_cache) > 50000) {
            $case_cache = [];
        }
    }
    $max = null;
    // 這筆公告本身沒有截止日（例如只改部分欄位的更正公告）：沿用同案號、在它之前最近一筆有截止日的公告
    if ($self_deadline === null) {
        $prev_date = null;
        foreach ($case_cache[$key] as list($date, $type, $deadline)) {
            if ($date <= $ymd and $deadline !== null and ($prev_date === null or $date >= $prev_date)) {
                $prev_date = $date;
                $max = $deadline;
            }
        }
    }
    // 只看會延長「這一輪」等標期的公告：更正公告；公開閱覽則看之後的招標公告。
    // 同案號之後的新一輪招標（例如無法決標後重新招標、財物變賣重新標售）不算，否則舊一輪會一直被擋住
    $is_preview = preg_match('#公開閱覽#u', $self_type);
    foreach ($case_cache[$key] as list($date, $type, $deadline)) {
        if (!$is_preview and !preg_match('#更正#u', $type)) {
            continue;
        }
        if ($date >= $ymd and $deadline !== null and ($max === null or $deadline > $max)) {
            $max = $deadline;
        }
    }
    return $max;
};

$recent_since = intval(date('Ymd', $cutoff - 365 * 86400));
$no_deadline_since = intval(date('Ymd', $cutoff - 90 * 86400));

$files = [
    'notices' => "{$prefix}-notices-{$version}.jsonl.gz",
    'summary' => "{$prefix}-summary-{$version}.csv.gz",
    'winners' => "{$prefix}-winners-{$version}.csv.gz",
];
$fp = [];
foreach ($files as $k => $name) {
    $fp[$k] = gzopen("{$out_dir}/{$name}.tmp", 'wb6');
}
$excluded_fp = fopen("{$log_dir}/{$prefix}-excluded-{$version}.tsv", 'w');
fwrite($excluded_fp, "id\ttype\treason\tdeadline\n");

$write_csv = function ($gz, array $row) {
    $f = fopen('php://memory', 'r+');
    fputcsv($f, $row, ',', '"', '');
    rewind($f);
    gzwrite($gz, stream_get_contents($f));
    fclose($f);
};
$bom = "\xEF\xBB\xBF"; // 讓 Excel 解壓後直接開啟不會亂碼
gzwrite($fp['summary'], $bom);
$write_csv($fp['summary'], ['id', '公告日', '公告類型', '機關代碼', '機關名稱', '單位名稱', '標案案號', '標案名稱', '標的分類', '招標方式', '預算金額', '決標金額', '截止投標', '決標日期', '得標廠商數', '網址']);
// 民國日期轉西元（114/06/10 17:00 → 2025-06-10 17:00），格式不符就原樣保留
$roc_to_iso = function ($value) {
    if (is_string($value) and preg_match('#^\s*(\d{2,3})/(\d{1,2})/(\d{1,2})(?:\s+(\d{1,2}):(\d{2}))?\s*$#', $value, $m)) {
        return sprintf('%04d-%02d-%02d', intval($m[1]) + 1911, $m[2], $m[3]) . (isset($m[4]) ? sprintf(' %02d:%02d', $m[4], $m[5]) : '');
    }
    return $value;
};
// 同一個欄位在不同公告類型、新舊格式下掛在不同類別底下，依序取第一個有值的
$first_of = function ($data, $suffix) {
    foreach (['招標資料', '採購資料', '已公告資料', '無法決標公告', '標案內容'] as $category) {
        if (isset($data["{$category}:{$suffix}"]) and $data["{$category}:{$suffix}"] !== '') {
            return $data["{$category}:{$suffix}"];
        }
    }
    return null;
};
gzwrite($fp['winners'], $bom);
$write_csv($fp['winners'], ['id', '公告日', '機關代碼', '標案案號', '廠商代碼', '廠商名稱', '金額']);

$stats = ['total' => 0, 'included' => 0, 'excluded' => [], 'types' => [], 'rows' => ['notices' => 0, 'summary' => 0, 'winners' => 0]];
$fields = []; // 欄位名稱（數字換成 N）=> [次數, 範例值]
$started = microtime(true);

for ($t = strtotime($from); intval(date('Ymd', $t)) <= intval($to); $t = strtotime('+1 day', $t)) {
    $ymd = intval(date('Ymd', $t));
    if ($ymd > intval(date('Ymd', $cutoff))) {
        break;
    }
    $winners = [];
    $res = $db->query("SELECT filename, company_id, company_name, amount FROM entity_winner WHERE date = {$ymd} ORDER BY filename, company_id, company_name");
    while ($row = $res->fetch_assoc()) {
        $winners[$row['filename']][] = $row;
    }
    $res = $db->query("SELECT e.filename, e.oid, e.job_number, e.dept_name, e.brief, e.award_amount, e.budget_amount, d.data FROM entity e JOIN entity_data d USING (date, filename) WHERE e.date = {$ymd} ORDER BY e.filename");
    $day_count = 0;
    while ($row = $res->fetch_assoc()) {
        $stats['total']++;
        $day_count++;
        $brief = json_decode($row['brief'], true) ?: [];
        $data = json_decode($row['data'], true) ?: [];
        $type = $brief['type'] ?? ($data['type'] ?? '');
        $id = "{$ymd}-{$row['filename']}";

        // 等標期判斷
        $exclude = null;
        $deadline = null;
        if ($is_tender_stage($type)) {
            $deadline = $get_deadline($data);
            if ($deadline !== null and $deadline >= $cutoff) {
                $exclude = 'deadline';
            } else {
                $case_deadline = null;
                if ($ymd >= $recent_since and $row['oid'] and $row['job_number']) {
                    $case_deadline = $get_case_deadline($row['oid'], $row['job_number'], $ymd, $type, $deadline);
                    if ($case_deadline !== null and $case_deadline >= $cutoff) {
                        $exclude = 'case_deadline';
                        $deadline = $case_deadline;
                    }
                }
                if (!$exclude and $deadline === null and $case_deadline === null and $ymd >= $no_deadline_since) {
                    $exclude = 'no_deadline_recent';
                }
            }
        }
        if ($exclude) {
            $stats['excluded'][$exclude] = ($stats['excluded'][$exclude] ?? 0) + 1;
            fwrite($excluded_fp, implode("\t", [$id, $type, $exclude, $deadline ? date('c', $deadline) : '']) . "\n");
            continue;
        }
        $stats['included']++;
        $stats['types'][$type] = ($stats['types'][$type] ?? 0) + 1;

        $url = $data['url'] ?? null;
        $fetched_at = $data['fetched_at'] ?? null;
        unset($data['url'], $data['type'], $data['fetched_at']);
        foreach ($data as $k => $v) {
            $nk = preg_replace('#\d+#', 'N', $k);
            if (!isset($fields[$nk])) {
                $fields[$nk] = [0, is_scalar($v) ? mb_substr(preg_replace('#\s+#u', ' ', (string)$v), 0, 60) : json_encode($v, JSON_UNESCAPED_UNICODE)];
            }
            $fields[$nk][0]++;
        }
        $unit_name = $data['機關資料:機關名稱'] ?? ($data['標案內容:機關名稱'] ?? null);
        $title = $brief['title'] ?? null;
        $date_iso = date('Y-m-d', $t);

        gzwrite($fp['notices'], json_encode([
            'id' => $id,
            'date' => $date_iso,
            'filename' => $row['filename'],
            'type' => $type,
            'unit_id' => $row['oid'],
            'unit_name' => $unit_name,
            'job_number' => $row['job_number'],
            'title' => $title,
            'url' => $url,
            'fetched_at' => $fetched_at,
            'data' => (object)$data,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        $stats['rows']['notices']++;

        $w = $winners[$row['filename']] ?? [];
        $write_csv($fp['summary'], [
            $id, $date_iso, $type, $row['oid'], $unit_name, $row['dept_name'], $row['job_number'], $title,
            $first_of($data, '標的分類') ?? ($brief['category'] ?? null), $first_of($data, '招標方式'),
            $row['budget_amount'], $row['award_amount'],
            $roc_to_iso($data['領投開標:截止投標'] ?? null), $roc_to_iso($data['決標資料:決標日期'] ?? null), count($w), $url,
        ]);
        $stats['rows']['summary']++;
        foreach ($w as $wr) {
            $write_csv($fp['winners'], [$id, $date_iso, $row['oid'], $row['job_number'], $wr['company_id'], $wr['company_name'], $wr['amount']]);
            $stats['rows']['winners']++;
        }
    }
    error_log(sprintf("%s %d 筆，累計 %d／%d 筆放入，%.0f 秒", $ymd, $day_count, $stats['included'], $stats['total'], microtime(true) - $started));
}
fclose($excluded_fp);

// 欄位字典（欄位名稱中的數字換成 N）
ksort($fields);
$fields_name = "{$prefix}-fields-{$version}.tsv";
$f = fopen("{$out_dir}/{$fields_name}.tmp", 'w');
fwrite($f, "欄位\t出現次數\t範例值\n");
foreach ($fields as $k => list($count, $example)) {
    fwrite($f, "{$k}\t{$count}\t" . str_replace(["\t", "\n"], ' ', $example) . "\n");
}
fclose($f);
$files['fields'] = $fields_name;

$manifest_files = [];
foreach ($files as $k => $name) {
    if (isset($fp[$k])) {
        gzclose($fp[$k]);
    }
    rename("{$out_dir}/{$name}.tmp", "{$out_dir}/{$name}");
    $manifest_files[] = [
        'name' => $name,
        'bytes' => filesize("{$out_dir}/{$name}"),
        'sha256' => hash_file('sha256', "{$out_dir}/{$name}"),
        'rows' => $k == 'fields' ? count($fields) : $stats['rows'][$k],
    ];
}
arsort($stats['types']);
$manifest = [
    'dataset' => '政府電子採購網公告資料',
    'period' => $period,
    'from' => date('Y-m-d', strtotime($from)),
    'to' => date('Y-m-d', min(strtotime($to), $cutoff)),
    'version' => $version,
    'cutoff' => date('c', $cutoff),
    'generated_at' => date('c'),
    'notices_total' => $stats['total'],
    'notices_included' => $stats['included'],
    'notices_excluded' => $stats['excluded'],
    'types' => $stats['types'],
    'files' => $manifest_files,
];
$manifest_name = "{$prefix}-manifest-{$version}.json";
file_put_contents("{$out_dir}/{$manifest_name}.tmp", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
rename("{$out_dir}/{$manifest_name}.tmp", "{$out_dir}/{$manifest_name}");

// 同一期間只保留最新兩個版本（上一版留著，讓正在下載舊版的人不會中途找不到檔案）
$versions = [];
foreach (glob("{$out_dir}/{$prefix}-manifest-*.json") as $path) {
    if (preg_match('#-manifest-(\d{8})\.json$#', $path, $m)) {
        $versions[] = $m[1];
    }
}
rsort($versions);
foreach (array_slice($versions, 2) as $old_version) {
    foreach (glob("{$out_dir}/{$prefix}-*-{$old_version}.*") as $path) {
        if (preg_match('#^' . preg_quote($prefix, '#') . '-(manifest|notices|summary|winners|fields)-' . $old_version . '\.(json|jsonl\.gz|csv\.gz|tsv)$#', basename($path))) {
            unlink($path);
        }
    }
}

// 固定路徑的索引 dump/index.json：bulk 沒有目錄列表，買方從這裡查各期間目前最新版本的檔名
$index = ['dataset' => '政府電子採購網公告資料', 'generated_at' => date('c'), 'periods' => []];
foreach (glob("{$dump_dir}/*/pcc-*-manifest-*.json") as $path) {
    $m = json_decode(file_get_contents($path), true);
    if (!$m or !isset($m['period'], $m['version'])) {
        continue;
    }
    $dir = basename(dirname($path));
    $key = "{$dir}/{$m['period']}";
    if (isset($index['periods'][$key]) and $index['periods'][$key]['version'] >= $m['version']) {
        continue;
    }
    $index['periods'][$key] = [
        'period' => $m['period'],
        'from' => $m['from'],
        'to' => $m['to'],
        'version' => $m['version'],
        'cutoff' => $m['cutoff'],
        'notices_included' => $m['notices_included'],
        'manifest' => "{$dir}/" . basename($path),
        'files' => array_map(function ($f) use ($dir) {
            return ['path' => "{$dir}/{$f['name']}", 'bytes' => $f['bytes'], 'sha256' => $f['sha256'], 'rows' => $f['rows']];
        }, $m['files']),
    ];
}
ksort($index['periods']);
$index['periods'] = array_values($index['periods']);
file_put_contents("{$dump_dir}/index.json.tmp", json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
rename("{$dump_dir}/index.json.tmp", "{$dump_dir}/index.json");

// 給買方看的文件（repo 的 webdata/bulk/）複製到 dump 根目錄；KNOWLEDGE.md 的涵蓋範圍表依 index.json 產生
$doc_dir = __DIR__ . '/../bulk';
$coverage = "| 期間 | 起 | 迄 | 公告筆數 | 版本 |\n|---|---|---|---:|---|\n";
$total = 0;
foreach ($index['periods'] as $p) {
    $coverage .= sprintf("| %s | %s | %s | %s | %s |\n", $p['period'], $p['from'], $p['to'], number_format($p['notices_included']), $p['version']);
    if (strlen($p['period']) == 4) {
        $total += $p['notices_included'];
    }
}
$coverage .= sprintf("\n年度合計 %s 筆（不含 sample）。各年檔案大小與 sha256 見 `index.json`。\n", number_format($total));
foreach (['SKILL.md', 'KNOWLEDGE.md'] as $doc) {
    if (!file_exists("{$doc_dir}/{$doc}")) {
        continue;
    }
    $content = file_get_contents("{$doc_dir}/{$doc}");
    $content = preg_replace('#(<!-- coverage:start -->\n).*?(\n<!-- coverage:end -->)#s', '${1}' . str_replace(['\\', '$'], ['\\\\', '\\$'], rtrim($coverage)) . '${2}', $content);
    file_put_contents("{$dump_dir}/{$doc}.tmp", $content);
    rename("{$dump_dir}/{$doc}.tmp", "{$dump_dir}/{$doc}");
}

// 與上一版的筆數差異，提醒資料有修正時要在 KNOWLEDGE.md 的「資料修正歷程」加一列
if (isset($versions[1]) and $versions[1] != $version and file_exists("{$out_dir}/{$prefix}-manifest-{$versions[1]}.json")) {
    $prev = json_decode(file_get_contents("{$out_dir}/{$prefix}-manifest-{$versions[1]}.json"), true);
    error_log(sprintf("與上一版 %s 相比：%d → %d 筆（%+d）。若這次不只是例行補上新公告，請在 webdata/bulk/KNOWLEDGE.md「資料修正歷程」加一列",
        $versions[1], $prev['notices_included'] ?? 0, $stats['included'], $stats['included'] - ($prev['notices_included'] ?? 0)));
} else {
    error_log("{$period} 沒有上一版可比較。若這是資料修正，請在 webdata/bulk/KNOWLEDGE.md「資料修正歷程」加一列");
}
error_log(sprintf("完成 %s：%d 筆中放入 %d 筆，排除 %s，耗時 %.1f 分鐘", $period, $stats['total'], $stats['included'],
    json_encode($stats['excluded'], JSON_UNESCAPED_UNICODE), (microtime(true) - $started) / 60));

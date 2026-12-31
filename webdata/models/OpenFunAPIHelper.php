<?php

/**
 * 歐噴公司各 API 服務共用的 token 驗證與使用記錄輔助類別。
 *
 * 使用方式：
 *   0. 在 bootstrap 呼叫 OpenFunAPIHelper::setInternalSecret($VERIFY_TOKEN_SECRET);
 *      （與本服務呼叫 portal verify_token 用的是同一把 secret。設定後，portal MCP 轉送的請求
 *       ——帶正確的 X-Internal-Secret ＋ X-OpenFun-Client-IP——usage log 會記呼叫端 IP 並標 via=portal-mcp；
 *       不設定就一律不採用這兩個標頭）
 *   1. 在 bootstrap 呼叫 OpenFunAPIHelper::setUsageLogPath('/path/to/log/dir');
 *   2. 每支 API action 最開頭呼叫 OpenFunAPIHelper::checkUsage(['service' => 'example-api', ...]);
 *   3. 回傳資料前呼叫 OpenFunAPIHelper::apiDone(['size' => $bytes, 'count' => $n]);
 *
 * 前提：nginx gateway 已透過 verify_token.lua 驗證 token，
 * 並將 verify_token 回傳的 JSON 以 Base64URL 編碼後放入 X-Token-Info header。
 *
 * token_type：api、oauth（Claude 連接器等 OAuth 授權，2026-12 起）同等對待；只有 frontend 有額外的來源限制。
 *
 * 每日資料筆數上限：verify_token 回 record_quota_exceeded=true（該 user 今日已超量，由 portal cron 判定）時，
 * checkUsage() 直接回 429 並記一筆 http_status=429 的 usage log，不進入資料查詢。
 *
 * 訪客（無 token）每日資料筆數上限：bootstrap 呼叫 OpenFunAPIHelper::setGuestRecordQuota($limit, $dir) 後啟用
 * （不呼叫就不限；上限數字放在各服務的設定檔／環境變數，不要寫進程式碼）。依呼叫端來源計，台灣時間 00:00 換日；
 * 超過後 checkUsage() 回 429（error=guest_record_quota_exceeded）並記一筆 http_status=429、source=guest 的 usage log。
 * 帶有效 token 的請求不經過這套計數（歸 portal 的 record quota 管）。訪客另外還有各服務自己的速率限制。
 *
 * 版本：2026-12-31（訪客每日資料筆數上限 setGuestRecordQuota）
 */
class OpenFunAPIHelper
{
    protected static $_log_path   = null;
    protected static $_token_info = null;
    protected static $_options    = null;
    protected static $_start_time = null;
    protected static $_internal_secret = null;
    protected static $_guest_quota = null;     // ['limit' => int, 'dir' => string]
    protected static $_guest_counting = false; // 這次請求是訪客、要在 apiDone() 累加筆數

    /** 本服務的 VERIFY_TOKEN_SECRET；用來驗證 portal MCP 轉送請求帶的 X-Internal-Secret */
    public static function setInternalSecret(string $secret): void
    {
        self::$_internal_secret = $secret !== '' ? $secret : null;
    }

    /**
     * 呼叫端 IP：portal MCP 轉送（X-Internal-Secret 與本服務 secret 相等，且 X-OpenFun-Client-IP 是合法 IP）
     * 時用該 IP，回 [ip, 'portal-mcp']；否則回 [REMOTE_ADDR, null]。驗不過不拒絕請求、不寫 warning。
     */
    public static function clientIp(): array
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? null;
        $secret = $_SERVER['HTTP_X_INTERNAL_SECRET'] ?? '';
        $client = trim((string)($_SERVER['HTTP_X_OPENFUN_CLIENT_IP'] ?? ''));
        if (self::$_internal_secret !== null && $secret !== '' && hash_equals(self::$_internal_secret, $secret)
            && filter_var($client, FILTER_VALIDATE_IP)) {
            return [$client, 'portal-mcp'];
        }
        return [$remote, null];
    }

    /**
     * 啟用訪客（無 token）每日資料筆數上限。$dir 放每日計數檔（{$dir}/{台灣日期}/{來源 key}），
     * 換日後第一次累加時刪掉前幾天的目錄。計數檔不存在或損壞都視為 0。
     */
    public static function setGuestRecordQuota(int $limit, string $dir): void
    {
        self::$_guest_quota = $limit > 0 ? ['limit' => $limit, 'dir' => rtrim($dir, '/')] : null;
    }

    /** 計數用的來源 key（同一個網段的位址共用額度）；不合法回 null */
    public static function guestQuotaKey(?string $ip): ?string
    {
        $bin = $ip !== null ? @inet_pton($ip) : false;
        if ($bin === false) {
            return null;
        }
        if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            $bin = substr($bin, 12);
        }
        if (strlen($bin) === 4) {
            return inet_ntop($bin);
        }
        return inet_ntop(substr($bin, 0, 8) . str_repeat("\0", 8));
    }

    protected static function guestQuotaToday(): string
    {
        return (new DateTime('now', new DateTimeZone('Asia/Taipei')))->format('Y-m-d');
    }

    /** 這個訪客今天的計數檔路徑；沒啟用或 IP 不合法回 null */
    protected static function guestQuotaFile(): ?string
    {
        if (self::$_guest_quota === null) {
            return null;
        }
        [$ip] = self::clientIp();
        $key = self::guestQuotaKey($ip);
        if ($key === null) {
            return null;
        }
        return self::$_guest_quota['dir'] . '/' . self::guestQuotaToday() . '/' . strtr($key, ':/', '-_');
    }

    /** 這個訪客今天已累計的筆數（檔案不存在或損壞視為 0） */
    public static function guestRecordsUsed(): int
    {
        $file = self::guestQuotaFile();
        if ($file === null || !is_file($file)) {
            return 0;
        }
        return max(0, intval(@file_get_contents($file)));
    }

    protected static function guestQuotaAdd(int $count): void
    {
        $file = self::guestQuotaFile();
        if ($file === null || $count <= 0) {
            return;
        }
        $day_dir = dirname($file);
        if (!is_dir($day_dir)) {
            if (@mkdir($day_dir, 0777, true)) {
                // 今天第一個建目錄的程序負責清掉前幾天的計數
                foreach (glob(self::$_guest_quota['dir'] . '/????-??-??', GLOB_ONLYDIR) ?: [] as $old) {
                    if (basename($old) < basename($day_dir)) {
                        array_map('unlink', glob($old . '/*') ?: []);
                        @rmdir($old);
                    }
                }
            } elseif (!is_dir($day_dir)) {
                return;
            }
        }
        // 多個程序同時累加：flock 後讀出、加上、寫回
        $fp = @fopen($file, 'c+');
        if (!$fp) {
            return;
        }
        if (flock($fp, LOCK_EX)) {
            $used = max(0, intval(stream_get_contents($fp)));
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string)($used + $count));
            fflush($fp);
            flock($fp, LOCK_UN);
        }
        fclose($fp);
    }

    /** 隔天台灣時間 00:00 前還有幾秒（Retry-After 用） */
    protected static function secondsUntilTomorrow(): int
    {
        $tz = new DateTimeZone('Asia/Taipei');
        return max(60, (new DateTime('tomorrow', $tz))->getTimestamp() - time());
    }

    public static function setUsageLogPath(string $path): void
    {
        self::$_log_path = rtrim($path, '/');
    }

    /**
     * 在每支 API action 最開頭呼叫。
     *
     * $options:
     *   'service' => string  本服務識別符，用於 scope 比對（如 'example-api'）
     *   其餘 key 會保留到 $_options 供 apiDone() 讀取
     */
    public static function checkUsage(array $options): void
    {
        self::$_options    = $options;
        self::$_start_time = microtime(true);
        self::$_token_info = null;
        self::$_guest_counting = false;

        $raw = $_SERVER['HTTP_X_TOKEN_INFO'] ?? '';
        if ($raw === '') {
            if ($options['require_token'] ?? false) {
                self::errorJson('此 API 需要歐噴 token，請前往 https://data.openfun.tw/user 免費申請', 401);
            }
            // guest 請求，無 token：速率限制由各服務自己處理（例如 APILimiter）；
            // 有 setGuestRecordQuota() 時另有每日資料筆數上限
            if (self::$_guest_quota !== null) {
                if (self::guestRecordsUsed() >= self::$_guest_quota['limit']) {
                    self::apiDone(['http_status' => 429, 'count' => 0, 'size' => 0]);
                    header('Retry-After: ' . self::secondsUntilTomorrow());
                    http_response_code(429);
                    header('Content-Type: application/json');
                    echo json_encode([
                        'error'   => 'guest_record_quota_exceeded',
                        'message' => '今日未登入（無 API 金鑰）的資料抓取額度已用完。請至 https://data.openfun.tw/user 免費註冊取得 API 金鑰，免費金鑰的每日額度較高，且不受此限制。',
                    ], JSON_UNESCAPED_UNICODE);
                    exit;
                }
                self::$_guest_counting = true;
            }
            return;
        }

        // Base64URL decode（補回 = padding）
        $padded = strtr($raw, '-_', '+/');
        $padded = str_pad($padded, strlen($padded) + (4 - strlen($padded) % 4) % 4, '=');
        $json   = base64_decode($padded, true);
        $info   = $json !== false ? json_decode($json, true) : null;

        if (!is_array($info) || !($info['valid'] ?? false)) {
            self::errorJson('Invalid token info', 401);
        }

        self::$_token_info = $info;

        // 每日資料筆數上限：該 user 今日已超量（portal cron 判定、verify_token 回報）→ 429，不查資料
        if (!empty($info['record_quota_exceeded'])) {
            self::$_options = $options;
            self::apiDone(['http_status' => 429, 'count' => 0, 'size' => 0]);
            header('Retry-After: ' . self::secondsUntilTomorrow());
            http_response_code(429);
            header('Content-Type: application/json');
            echo json_encode([
                'error'   => 'record_quota_exceeded',
                'message' => $info['record_quota_exceeded_message']
                    ?? '您的資料抓取已超過您的會員等級的每日抓取上限，請至 https://data.openfun.tw 升級帳號，或聯絡 contact@openfun.tw',
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }

        // scope check：若 token 限制了允許呼叫的服務，確認本服務在列表中
        $scope   = $info['allowed_services'] ?? null;
        $service = $options['service'] ?? '';
        if (is_array($scope) && $service !== '' && !in_array($service, $scope, true)) {
            self::errorJson('Token scope not allowed for this service', 403);
        }

        // allowed_origins check：frontend token 限定請求來源
        // 優先用 Origin header（CORS 請求必送），fallback 到 Referer
        $token_type      = $info['token_type'] ?? 'api';
        $allowed_origins = $info['allowed_origins'] ?? null;
        if ($token_type === 'frontend' && is_array($allowed_origins)) {
            $origin_hdr   = $_SERVER['HTTP_ORIGIN']  ?? '';
            $referer_hdr  = $_SERVER['HTTP_REFERER'] ?? '';
            $request_host = '';
            if ($origin_hdr !== '') {
                $request_host = parse_url($origin_hdr, PHP_URL_HOST) ?: '';
            } elseif ($referer_hdr !== '') {
                $request_host = parse_url($referer_hdr, PHP_URL_HOST) ?: '';
            }
            $match = false;
            foreach ($allowed_origins as $allowed) {
                $allowed_host = parse_url($allowed, PHP_URL_HOST) ?: $allowed;
                if ($request_host !== '' && $request_host === $allowed_host) {
                    $match = true;
                    break;
                }
            }
            if (!$match) {
                self::errorJson('Origin not allowed', 403);
            }
        }
    }

    /**
     * 這次請求是否帶有效的歐噴 token（要在 checkUsage() 之後呼叫），
     * 例如依有無 token 給不同的參數上限。
     */
    public static function hasToken(): bool
    {
        return self::$_token_info !== null;
    }

    /**
     * 在取得回傳資料後、送出 response 前呼叫。
     * 將此次請求記錄寫入 usage log（JSONL 格式）。
     *
     * $options:
     *   'size'        => int  回應大小（bytes）
     *   'count'       => int  回應筆數
     *   'http_status' => int  HTTP 狀態碼（預設 200）
     */
    public static function apiDone(array $options): void
    {
        // 訪客每日筆數：回應後累加
        if (self::$_guest_counting) {
            self::$_guest_counting = false;
            self::guestQuotaAdd((int)($options['count'] ?? 0));
        }
        if (!self::$_log_path) {
            return;
        }

        $ts          = microtime(true);
        $sec         = (int)$ts;
        $ms          = (int)(($ts - $sec) * 1000);
        $time_str    = gmdate('Y-m-d\TH:i:s', $sec) . '.' . sprintf('%03d', $ms) . 'Z';
        $response_ms = self::$_start_time !== null
            ? (int)round(($ts - self::$_start_time) * 1000)
            : 0;

        $info       = self::$_token_info;
        $sha256     = $info['token_sha256'] ?? '';
        $token_hash = $sha256 !== '' ? substr($sha256, 0, 12) : null;

        $query_params = $_GET ?: null;
        [$ip, $via]   = self::clientIp();

        $entry = [
            '_time'        => $time_str,
            '_msg'         => 'api request',
            'service'      => self::$_options['service']   ?? 'unknown',
            'ip'           => $ip,
            'user_agent'   => $_SERVER['HTTP_USER_AGENT']   ?? null,
            'referer'      => $_SERVER['HTTP_REFERER']       ?? null,
            'user_id'      => $info ? ($info['user_id']    ?? null) : null,
            'token_hash'   => $token_hash,
            'plan'         => $info ? ($info['plan']       ?? null) : null,
            'source'       => $info ? ($info['token_type'] ?? 'api') : 'guest',
            'token_id'     => null,
            'path'         => $_SERVER['REQUEST_URI']       ?? null,
            'http_status'  => $options['http_status']       ?? 200,
            'record_count' => $options['count']             ?? 0,
            'record_size'  => $options['size']              ?? 0,
            'response_ms'  => $response_ms,
            'query_params' => $query_params,
        ];
        if ($via !== null) $entry['via'] = $via;

        $logfile = self::$_log_path . '/' . gmdate('Y-m-d') . '.log';
        @file_put_contents($logfile, json_encode($entry, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
    }

    public static function errorJson(string $message, int $status = 400): void
    {
        http_response_code($status);
        header('Content-Type: application/json');
        echo json_encode(['error' => true, 'message' => $message], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

<?php

error_reporting(E_ALL ^ E_STRICT ^ E_NOTICE);

include(__DIR__ . '/stdlibs/pixframework/Pix/Loader.php');
set_include_path(__DIR__ . '/stdlibs/pixframework/'
    . PATH_SEPARATOR . __DIR__ . '/models'
);

Pix_Loader::registerAutoLoad();

APILimiter::check("/tmp/pcc-api-limiter", '/api');

if (file_exists(__DIR__ . '/config.php')) {
    include(__DIR__ . '/config.php');
} elseif (file_exists("/srv/config/pcc-api.openfun.app.php")) {
    include("/srv/config/pcc-api.openfun.app.php");
}

Pix_Table::setLongQueryTime(3);
// TODO: 之後要搭配 geoip
date_default_timezone_set('Asia/Taipei');

if (getenv('DATABASE_URL')) {
    Pix_Table_Db::addDbFromURI(getenv('DATABASE_URL'));
}
Pix_Table::addStaticResultSetHelper('Pix_Array_Volume');

OpenFunAPIHelper::setUsageLogPath('/srv/data/pcc-api.openfun.app/usage');
// 訪客（無 token）每日資料筆數上限：數字放在設定檔（GUEST_RECORD_QUOTA），不寫進程式碼；沒設定就不限
if (getenv('GUEST_RECORD_QUOTA')) {
    OpenFunAPIHelper::setGuestRecordQuota(intval(getenv('GUEST_RECORD_QUOTA')), '/tmp/pcc-api-guest-quota');
}
// portal MCP 轉送的請求：驗證 X-Internal-Secret 後，usage log 記呼叫端 IP（via=portal-mcp）
// 沒設定 VERIFY_TOKEN_SECRET 時不啟用（getenv 回 false，直接傳給 setInternalSecret 會 TypeError）
if (getenv('VERIFY_TOKEN_SECRET')) {
    OpenFunAPIHelper::setInternalSecret(getenv('VERIFY_TOKEN_SECRET'));
}


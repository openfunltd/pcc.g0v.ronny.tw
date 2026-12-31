# 台灣政府採購公告 API — `tw.openfun~api~procurement`

給 AI 閱讀的使用指引。人類可在 https://data.openfun.tw/datasets/tw.openfun~api~procurement 看到資料集說明。
若需要政府採購法制的背景知識（招標/決標方式、押標金、巨額採購門檻、特別預算法源等），詳見 [knowledge.md](knowledge.md)。

## ⚠️ 開始之前（AI agent 必讀）

**Base URL**：`https://pcc-api.openfun.app/api`
**認證**：使用 data.openfun.tw 核發的 Bearer Token 可解除流量限制；不帶 Token 仍可呼叫，但訪客依來源 IP 限流，另外還有**每 IP 每日資料筆數上限**（門檻隨時調整，不保證特定數字）。雲端主機、AI agent 平台等共用 IP 很可能一開始就被擋（HTTP 429），稍後重試多半仍是 429，請直接引導使用者註冊帳號取得 Token。回 `429` 且 JSON body 的 `error` 為 `guest_record_quota_exceeded`，表示今日匿名資料筆數已用完，到台灣時間隔日 00:00 前重試都無用，請直接引導使用者到 https://data.openfun.tw/user 免費註冊取得 Token（帶 Token 不受此限）。**例外**：`searchbyrefusedvendor`、`listrecentrefusedvendor` 這兩支拒絕往來廠商名單相關端點**強制要求**帶有效 Token，未帶或帶無效 Token 會直接回 `401`，不像其他端點可以匿名呼叫。
**回應格式**：一律 `application/json`，CORS 完全開放（前端可直接呼叫）。

最簡查詢範例：
```bash
curl -H "Authorization: Bearer YOUR_TOKEN" \
  "https://pcc-api.openfun.app/api/getinfo"
```

**透過歐噴 MCP 連線的 agent**：直接用 `openfun_api_call` 工具（slug `tw.openfun~api~procurement`、path 為相對於 Base URL 的路徑）呼叫本 API，不需要自己取得 Token，以下可跳過。

**取得 Token 方式（Device Authorization Grant）：**
```bash
# 步驟一：取得驗證連結
curl -s -X POST https://data.openfun.tw/api/v1/auth/device

# 步驟二：在瀏覽器開啟回應中的 verification_uri_complete，用 Google 帳號登入授權

# 步驟三：在同一個程序裡每 5 秒輪詢，拿到 Token 就直接保存使用
curl -s -X POST https://data.openfun.tw/api/v1/auth/token \
  -H "Content-Type: application/json" \
  -d '{"grant_type": "device_code", "device_code": "DEVICE_CODE_FROM_STEP1"}'
# 尚未同意（HTTP 200）：{"error": "authorization_pending"} → 5 秒後再試
# 成功：{"access_token": "ofk_...", "expires_in": 86400} → 只回傳這一次
# HTTP 400 invalid_grant：device_code 不存在或已領過 Token → 重新從步驟一開始
```
**device_code 是一次性的，Token 只回傳一次**：不要先用測試指令試領再正式使用，發起、輪詢、保存、查詢要在同一個程序完成。
若無 Token，也可在 https://data.openfun.tw/user 登入後從 Dashboard 取得長效 API 金鑰。

禁止用 WebFetch 抓 HTML 頁面，請直接呼叫 API。

## 從哪裡開始找（依手上的線索選端點）

**個別標案不在歐噴的 `openfun_search` 索引裡**：用案號或標案名稱呼叫 `openfun_search` 一定是 0 筆，請直接呼叫本 API 的端點（透過 MCP 時用 `openfun_api_call`，slug `tw.openfun~api~procurement`）。

| 手上有什麼 | 先呼叫 | 說明 |
|---|---|---|
| 標案案號（不知道機關） | `/api/tender?job_number=案號` | 只有一個機關用這個案號時直接回傳全部公告；多個機關時 `records` 為空，`matched_units` 列出各機關的名稱、公告數、最新標案名稱與 `tender_api_url`，選一個再查 |
| 機關代碼 + 案號 | `/api/tender?unit_id=…&job_number=…` | 回傳這個標案歷次公告的完整內容（`detail`） |
| 標案名稱或關鍵字 | `/api/searchbytitle?query=…` | 回傳每筆公告的 `unit_id`、`job_number` 與 `tender_api_url`，再用 `tender` 看完整內容 |
| 機關名稱 | `/api/unit` 查代碼，或 `/api/listbyunit?unit_name=…` | `unit_id` 是點號分隔的機關代碼，不是名稱 |
| 廠商名稱或統編 | `/api/searchbycompanyname`、`/api/searchbycompanyid` | |
| 某一天的公告 | `/api/listbydate?date=YYYYMMDD` | |

**公告頁面上的任何欄位都查得到**：例如「是否已辦理公開閱覽」在 `tender` 回傳的 `detail` 裡（`招標資料:是否已辦理公開閱覽`），列表類端點也可以加 `columns[]=招標資料:是否已辦理公開閱覽` 一起帶出。**公開閱覽文件本身的內容**（招標文件、規格書）本 API 沒有提供。

## ⚠️ 資料涵蓋範圍與查詢眉角

- **query 等參數含中文/非 ASCII 字元時，一定要做 URL encode，不要把原始字串直接接在雙引號 URL 裡給 curl**：`curl "...?query=威智精密股份有限公司"` 這種寫法，curl 不會自動幫你編碼，未編碼的原始 UTF-8 位元組在 HTTP request line 裡是不合法的，伺服器會直接判定為 malformed request 並關閉連線——你會收到**完全空白、沒有任何錯誤訊息**的回應，很難排查。正確寫法是用 `curl -G --data-urlencode "query=威智精密股份有限公司" URL`（範例見下方）。
- **資料涵蓋起始日**：最早一筆公告是 1999-01-21；1999 年只有招標階段的公告，決標公告從 2000-03 起。部分公告類型（無法決標、拒絕往來廠商、財物變賣等）2010 年才開始有。
- **`unit_id` 是機關代碼，不是機關名稱**：呼叫 `listbyunit` / `tender` 前，建議先呼叫 `/api/unit` 或用 `searchbycompanyname`/`searchbytitle` 結果裡的 `unit_id` 取得正確代碼（格式類似 `3.76.53.97.30` 這種點號分隔的階層代碼），不要自己猜代碼。`listbyunit` 也可以改用 `unit_name` 以機關名稱前綴查（例如 `彰化縣政府` 會比對到 `彰化縣政府建設處` 等各處），但名稱前綴只看名稱，縣立學校等名稱不同的下屬機關不會被比對到；要列出整個機關體系請用 `unit_id` 加 `include_children=1`。
- **標案系統的機關代碼常是改制前的舊代碼**：例如大陸委員會官方代碼是 `A43000000A`（`A.43`），標案卻掛在 `3.57`（行政院大陸委員會）；臺中市政府 `3.87` 改制前的標案在 `3.76.59`（舊臺中市政府）、`3.76.46`（臺中縣政府）。`listbyunit`/`unitstat` 的 `unit_id` 可以直接帶官方代碼，10 碼（`A43000000A`）或點號格式（`A.43`）都可以；官方代碼在標案系統沒有資料時，會依人事總處機關代碼表的改制紀錄一併查舊代碼，實際查詢的代碼列在回應的 `resolved_units`。
- **縣市政府的「處」「局」多半沒有自己的機關代碼**：例如彰化縣政府各處的標案都掛在 `3.76.47 彰化縣政府` 底下，只能靠公告裡的「機關資料:單位名稱」（例如 `水利資源處`）區分。`listbyunit`/`unitstat` 用 `dept_name` 參數做前綴比對（`水利資源處` 也會比對到 `水利資源處水利工程科`），各機關實際有哪些單位名稱寫法，可以先用 `unitstat` 的 `dept_names` 清單查。
- **2006 年以前的公告大多沒有「單位名稱」**：原始公告頁面有這個欄位但幾乎都是空白，2006 年下半年起才普遍填寫，所以用 `dept_name` 篩選時會漏掉 2006 年以前的標案（`unitstat` 的 `dept_names` 裡 `dept_name: null` 那一列大多是這些）。2007 年以後仍有少數公告沒有單位名稱，集中在招標文件公開閱覽、財物出租、財物變賣、拒絕往來廠商名單等公告類型。
- **得標廠商統編有部分是用同名廠商補上的**：舊資料解析共同投標的決標公告時，主得標廠商的統編會被共同投標廠商蓋掉；這類沒有統編的得標廠商，若同名廠商在其他公告出現的 8 碼統編有九成以上是同一個，就用該統編補上。仍查不到統編（`company_id: null`）的多半是事務所、自然人或外國廠商，`unitstat` 排行會以名稱分組。
- **`columns[]` 參數是「區塊:欄位」的階層 key（用 `:` 分隔）**，例如 `機關資料:聯絡人`、`已公告資料:決標方式`，指定的欄位值會放在每筆資料的 `detail` 物件裡。不同公告類型（決標公告/無法決標公告/財物變賣公告…）欄位不一定存在，指定一個該公告沒有的欄位時，對應值會是 `null`，不會噴錯。某個標案有哪些欄位名稱，可以先用 `/api/tender` 查看完整公告。
- **`columns[]` 有數量上限，也不支援正規表示式**：未帶 Token 最多 **3 個**、帶 Token 最多 **30 個**（重複的欄位名稱只算一次）；只接受完整欄位名稱，`/.../` 形式的正規表示式會被拒絕。超過或格式不符會回 `400`，回應的 `error_code` 與 `message` 會說明原因：
  - `columns_limit_exceeded_without_token`：未帶 Token 且超過 3 個。請減少到 3 個以內；需要更多欄位時，**請提示使用者到 https://data.openfun.tw/user 免費註冊歐噴資料庫取得 Token**（帶 Token 可指定 30 個）。
  - `columns_limit_exceeded`：已帶 Token 且超過 30 個。請減少到 30 個以內，或分成多次請求，每次最多 30 個。
  - `columns_regex_not_supported`：改成逐一列出完整的欄位名稱。
- **每筆資料都有 `source_url`**：政府電子採購網上該則公告的原始網址，不需要另外用 `columns[]` 指定（`url` 欄位是舊版網站的內部路徑，不是採購網網址）。
- **`searchbyspecialbudget` 的 `query` 必須是精確的特別預算名稱**（底層用 exact match 查詢），建議先呼叫 `searchallspecialbudget` 取得所有特別預算名稱清單，再用清單裡的名稱去查，不要自己猜名稱。
- **分頁大小不一致**：`searchbycompanyname`/`searchbycompanyid`/`searchbytitle`/`searchbyspecialbudget`/`searchbyrefusedvendor` 每頁 100 筆；`listbyunit` 預設每頁 1000 筆（可用 `limit` 調小）；`listbydate`/`tender` 不分頁，一次回傳全部符合的筆數；`listrecentrefusedvendor` 固定回傳最近 100 筆，不分頁。
- **拒絕往來廠商名單只有廠商名稱，沒有統一編號**：政府採購網「拒絕往來廠商名單公告」原始頁面本身就沒有公布廠商統編，所以 `searchbyrefusedvendor` 只能用公司名稱查，回傳資料裡也不會有廠商統編欄位。

## 端點與查詢說明

所有端點皆為 `GET`，掛在 `https://pcc-api.openfun.app/api/` 下。

| 方法 | 路徑 | 說明 | 參數 |
|------|------|------|------|
| GET | `/api/` | 列出 API 列表 | 無 |
| GET | `/api/getinfo` | 取得資料狀況（最新/最舊資料時間、公告總數） | 無 |
| GET | `/api/unit` | 列出全部機關代碼對照（`{unit_id: 機關名稱}`）。每次呼叫只計 1 筆額度，建議抓一次快取在本機，不要每次查詢前都重抓 | 無 |
| GET | `/api/searchbycompanyname` | 依公司名稱搜尋標案 | `query`（必填，公司名稱）、`page`（選填，預設 1）、`columns[]`（選填） |
| GET | `/api/searchbycompanyid` | 依公司統一編號搜尋標案 | `query`（必填，統編）、`page`（選填）、`columns[]`（選填） |
| GET | `/api/searchbytitle` | 依標案名稱搜尋標案 | `query`（必填，標案名稱，空白會被當 AND 切詞）、`page`（選填）、`columns[]`（選填） |
| GET | `/api/listbydate` | 列出特定日期的標案公告列表 | `date`（必填，`YYYYMMDD`）、`columns[]`（選填） |
| GET | `/api/listbyunit` | 列出特定機關的標案公告列表（依日期新到舊）。每筆另有 `dept_name`（機關資料:單位名稱）、`award_amount`（總決標金額）、`budget_amount`（預算金額），金額為整數（元），沒有或不公開時為 `null`；有帶 `unit_name` 時頂層另有 `matched_units`（比對到的機關清單） | `unit_id`（機關代碼，也可以帶人事總處 10 碼代碼，見上方說明）或 `unit_name`（機關名稱前綴，最多比對 500 個機關），至少帶一個，兩個都帶時只列 `unit_id` 範圍內（`include_children=1` 時含下屬機關）名稱符合前綴的機關；`include_children`（選填，`1` 時含下屬機關）、`date_from`/`date_to`（選填，`YYYYMMDD`，含當天）、`dept_name`（選填，機關資料:單位名稱前綴）、`type`（選填，公告類型完全比對，例如 `決標公告`）、`limit`（選填，1~1000，預設 1000）、`page`（選填）、`columns[]`（選填） |
| GET | `/api/unitstat` | 機關標案統計：各年度標案數（以 `job_number` 去重）/公告數/決標件數/決標金額、得標廠商排行（統編、名稱、件數、金額）、範圍內出現過的單位名稱與件數 | 範圍參數同 `listbyunit`（`unit_id`/`unit_name`/`include_children`/`dept_name`/`date_from`/`date_to`）；`top`（選填，得標廠商排行筆數 1~100，預設 20）、`winner_sort`（選填，`amount` 預設或 `count`）。決標件數、金額與得標廠商只計「決標公告」，不含更正決標公告與定期彙送；總決標金額不公開的件數另列在 `award_amount_unknown`。相同參數的結果會快取一天，`computed_at` 是實際計算時間 |
| GET | `/api/tender` | 取得某個標案代碼的完整公告詳細資料（含歷次公告） | `job_number`（必填，標案代碼）、`unit_id`（建議帶）。只帶 `job_number` 時：只有一個機關用這個案號就直接回傳；多個機關時回 `200`、`records` 為空，`matched_units` 列出各機關（`unit_name`、`announcements`、`first_date`/`last_date`、`title`、`tender_api_url`，最多 50 個）。缺 `job_number` 回 `400`；查無資料回 `404`，`error_code` 為 `unit_not_found`（機關代碼不存在）或 `tender_not_found`（沒有這個案號），若同一案號出現在其他機關，回應的 `matched_units` 會列出可改查的 `tender_api_url` |
| GET | `/api/searchallspecialbudget` | 列出資料庫中所有特別預算名稱 | 無 |
| GET | `/api/searchbyspecialbudget` | 搜尋特定特別預算底下的標案 | `query`（必填，特別預算精確名稱，見上方注意事項）、`page`（選填）、`columns[]`（選填） |
| GET | `/api/searchbyrefusedvendor` 🔒需要 Token | 依公司名稱查詢是否曾有拒絕往來廠商名單公告記錄 | `query`（必填，公司名稱）、`page`（選填，預設 1）、`columns[]`（選填） |
| GET | `/api/listrecentrefusedvendor` 🔒需要 Token | 列出最近 100 筆拒絕往來廠商名單公告（依公告日期新到舊） | `columns[]`（選填） |

curl 範例（`query`/`columns[]` 等含中文參數一律用 `-G --data-urlencode` 帶，不要手動拼在雙引號 URL 裡）：

```bash
# 依公司名稱搜尋，並多取兩個詳細欄位
curl -G -H "Authorization: Bearer YOUR_TOKEN" \
  --data-urlencode "query=開放文化基金會" \
  --data-urlencode "page=1" \
  --data-urlencode "columns[]=機關資料:聯絡人" \
  --data-urlencode "columns[]=已公告資料:決標方式" \
  "https://pcc-api.openfun.app/api/searchbycompanyname"

# 列出某天所有標案公告
curl -H "Authorization: Bearer YOUR_TOKEN" \
  "https://pcc-api.openfun.app/api/listbydate?date=20230829"

# 取得某個標案代碼在指定機關底下的完整公告歷程
curl -H "Authorization: Bearer YOUR_TOKEN" \
  "https://pcc-api.openfun.app/api/tender?unit_id=A.41&job_number=ndc109050"

# 先查有哪些特別預算，再依名稱查標案
curl -H "Authorization: Bearer YOUR_TOKEN" "https://pcc-api.openfun.app/api/searchallspecialbudget"
curl -G -H "Authorization: Bearer YOUR_TOKEN" \
  --data-urlencode "query=前瞻基礎建設" --data-urlencode "page=1" \
  "https://pcc-api.openfun.app/api/searchbyspecialbudget"

# 查詢某公司是否曾被列入拒絕往來廠商名單（這支一定要帶有效 Token，否則回 401；
# query 沒帶或空字串會回 400，不會被當成萬用字元）
curl -G -H "Authorization: Bearer YOUR_TOKEN" \
  --data-urlencode "query=威智精密股份有限公司" \
  "https://pcc-api.openfun.app/api/searchbyrefusedvendor"

# 列出最近 100 筆拒絕往來廠商名單公告（這支一定要帶有效 Token，否則回 401）
curl -H "Authorization: Bearer YOUR_TOKEN" \
  "https://pcc-api.openfun.app/api/listrecentrefusedvendor"
```

搜尋類端點（`searchbycompanyname`/`searchbycompanyid`/`searchbytitle`/`searchbyspecialbudget`/`searchbyrefusedvendor`）回傳格式：

```json
{
  "query": "開放文化基金會",
  "page": 1,
  "total_records": 304,
  "total_pages": 4,
  "took": 0.123,
  "records": [
    {
      "date": "20230829",
      "filename": "BDM-1-70370443",
      "brief": { "type": "公告類型", "title": "標案名稱", "companies": { "ids": ["..."], "names": ["..."] } },
      "job_number": "nwda1120349",
      "unit_id": "A.17.2.1",
      "unit_name": "機關名稱",
      "unit_api_url": "https://pcc-api.openfun.app/api/listbyunit?unit_id=A.17.2.1",
      "tender_api_url": "https://pcc-api.openfun.app/api/tender?unit_id=A.17.2.1&job_number=nwda1120349",
      "url": "/index/entry/20230829/BDM-1-70370443",
      "source_url": "https://web.pcc.gov.tw/prkms/tender/common/noticeDate/redirectPublic?ds=20230829&fn=BDM-1-70370443.xml",
      "detail": { "機關資料:聯絡人": "王小明", "已公告資料:決標方式": "最低標" }
    }
  ]
}
```

`detail` 只有帶 `columns[]` 時才會出現。`listbydate`、`listbyunit` 與 `listrecentrefusedvendor` 的 `records` 陣列格式也跟上面一樣（`listbyunit` 另有 `dept_name`/`award_amount`/`budget_amount`）；`listrecentrefusedvendor` 沒有 `query`/`page`/`total_pages` 這幾個欄位（固定回傳最近 100 筆，不分頁）。

**`total_records` 準確度**：`searchbyrefusedvendor`/`listrecentrefusedvendor` 這兩支已明確設定精確計數，`total_records` 一定是真實筆數。其他搜尋類端點（`searchbycompanyname` 等）沒有特別設定，命中筆數一旦超過 Elasticsearch 預設上限（10000），`total_records`/`total_pages` 就會被蓋牌成剛好 10000/100，不代表真實總數——查詢條件夠窄（例如指定公司名稱）通常不會踩到，只有命中結果本身很多筆時才會發生。

## 快速參考

| 項目 | 說明 |
|------|------|
| Base URL | `https://pcc-api.openfun.app/api` |
| 認證 | `Authorization: Bearer {token}` 可解除流量限制（不帶也能呼叫，`searchbyrefusedvendor`/`listrecentrefusedvendor` 除外，這兩支強制要求 Token） |
| 取得 Token | https://data.openfun.tw/user |
| 資料涵蓋起始 | 刊登公報 2010-01-02 起；不刊登公報 2012-06-19 起 |
| 機關代碼查詢 | `/api/unit` |
| 特別預算名稱查詢 | `/api/searchallspecialbudget`（用回傳值查 `searchbyspecialbudget`，不要自己猜名稱） |
| 拒絕往來廠商名單查詢 | `/api/searchbyrefusedvendor`（只能用公司名稱查，無統編欄位）、`/api/listrecentrefusedvendor`（最近 100 筆） |
| `columns[]` 上限 | 未帶 Token 3 個、帶 Token 30 個，不支援正規表示式；超過回 `400` 並說明原因 |
| 分頁大小 | 搜尋類 API 每頁 100 筆；`listbyunit` 預設每頁 1000 筆（`limit` 可調 1~1000）；`listbydate`/`tender`/`listrecentrefusedvendor` 不分頁 |

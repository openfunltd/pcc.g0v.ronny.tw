# 政府電子採購網公告整包資料 — `tw.openfun~bulk~procurement-tenders`

給買方與買方的 AI agent 閱讀的下載指引。人類可在 https://data.openfun.tw/datasets/tw.openfun~bulk~procurement-tenders 看到資料集說明。

內容：政府電子採購網（web.pcc.gov.tw）1999-01-21 起每一筆公告（招標、更正、決標、無法決標、定期彙送、拒絕往來廠商等），依公告日分年打包。各年筆數與檔案見 `index.json`。

資料品質問題、涵蓋範圍、每一版修正了什麼（要不要重新下載）請看同目錄的 [KNOWLEDGE.md](KNOWLEDGE.md)。

## ⚠️ 開始之前（AI agent 必讀）

**Base URL**：`https://bulk.data.openfun.tw/tw.openfun~bulk~procurement-tenders/dump/`
**認證**：一律要帶 data.openfun.tw 核發的 Token，而且 Token 所屬帳號要在本資料集的購買群組裡。沒有匿名存取。
**沒有目錄列表**：請求目錄只會 302 轉到資料集頁面，無法列出檔名。請先下載固定路徑的 `index.json`，裡面有各年度目前最新版本的檔名。

最簡下載範例：
```bash
TOKEN=ofk_YOUR_TOKEN
BASE=https://bulk.data.openfun.tw/tw.openfun~bulk~procurement-tenders/dump
# 1. 下載索引，查各年度目前的檔名
curl -fsS -H "Authorization: Bearer $TOKEN" "$BASE/index.json" -o index.json
# 2. 下載 2020 年的摘要表（路徑取自 index.json）
path=$(jq -r '.periods[] | select(.period=="2020") | .files[] | select(.path|test("-summary-")) | .path' index.json)
curl -fL -H "Authorization: Bearer $TOKEN" "$BASE/$path" -o "$(basename "$path")"
```
也可以用 `X-Api-Key: ofk_YOUR_TOKEN` 標頭帶 Token，效果相同。

**取得 Token 方式（Device Authorization Grant）：**
```bash
# 步驟一：取得驗證連結
curl -s -X POST https://data.openfun.tw/api/v1/auth/device

# 步驟二：在瀏覽器開啟回應中的 verification_uri_complete，用購買時的 Google 帳號登入授權

# 步驟三：在同一個程序裡每 5 秒輪詢，拿到 Token 就直接保存使用
curl -s -X POST https://data.openfun.tw/api/v1/auth/token \
  -H "Content-Type: application/json" \
  -d '{"grant_type": "device_code", "device_code": "DEVICE_CODE_FROM_STEP1"}'
# 尚未同意（HTTP 200）：{"error": "authorization_pending"} → 5 秒後再試
# 成功：{"access_token": "ofk_...", "expires_in": 86400} → 只回傳這一次，有效 24 小時
# HTTP 400 invalid_grant：device_code 不存在或已領過 Token → 重新從步驟一開始
```
**device_code 是一次性的，Token 只回傳一次**：不要先用測試指令試領再正式使用，發起、輪詢、保存、下載要在同一個程序完成。
要長期自動下載，請在 https://data.openfun.tw/user 登入後從 Dashboard 取得長效 API 金鑰。

禁止用 WebFetch 抓 HTML 頁面，請直接用上面的網址下載檔案。

## 錯誤碼

| HTTP | message | 意思與處理 |
|---|---|---|
| 401 | `Authentication required.` | 沒帶 Token |
| 401 | `Invalid token.` | Token 錯誤或已過期（Device Auth 的 Token 只有 24 小時）→ 重新取得 |
| 403 | `No permission for this dataset.` | **帳號不在本資料集的購買群組**。不論檔案存不存在都回 403，所以 403 不代表檔名錯。請確認用的是購買時的帳號，或聯絡歐噴開通 |
| 403 | （frontend token） | 用了網頁前端用的 Token，請改用 Device Auth 或 Dashboard 的 API 金鑰 |
| 404 | | 有權限但檔名或年份不存在 → 檢查檔名的版本日期 |
| 429 | | 免費帳號的試用期已到期 |

支援 Range 續傳：下載中斷時用 `curl -C -` 接著下載，不用整檔重下（Token 過期的話先換新 Token 再續傳）：
```bash
curl -fL -C - -H "Authorization: Bearer $TOKEN" "$BASE/$path" -o "$(basename "$path")"
```
續傳完請用 `index.json` 或 manifest 的 `sha256` 驗證。檔名帶版本日期，就算中途換了新版本，舊版檔案也會保留到再下一次匯出（約一週），續傳不會接到不同版本的內容。

## 檔案清單

每個年度一個目錄，檔名格式 `{年度}/pcc-{年度}-{種類}-{版本}.{副檔名}`：

```
dump/
├── SKILL.md                                  本文件
├── KNOWLEDGE.md                              資料品質、涵蓋範圍與修正歷程
├── index.json                                固定路徑的索引：各年度目前最新版本的檔名、大小、sha256
├── 1999/ … 2026/                             各年度一個目錄
│   ├── pcc-2020-manifest-20261223.json       這一年的清單：筆數、檔案大小、sha256
│   ├── pcc-2020-notices-20261223.jsonl.gz    完整公告內容（約 450 MB）
│   ├── pcc-2020-summary-20261223.csv.gz      每筆公告一列的摘要表（約 45 MB）
│   ├── pcc-2020-winners-20261223.csv.gz      得標廠商明細（約 7 MB）
│   └── pcc-2020-fields-20261223.tsv          notices 的 data 欄位字典
└── sample/                                   2025 年 6 月一個月的樣本，檔名期間為 202506
```

- **版本**（`20261223`）是匯出當天的日期，收錄範圍看 `cutoff` 與 `to`（見下方「更新方式」）。每個年度目錄保留最新兩個版本，更舊的會刪除，所以檔名請每次從 `index.json` 取得，不要寫死。
- **建議流程**：下載 `index.json` → 依 `periods[].files[].path` 下載需要的檔案 → 用 `sha256` 驗證。之後定期重抓 `index.json`，`version` 或 `sha256` 變了才需要重新下載。

### index.json

```json
{
  "dataset": "政府電子採購網公告資料",
  "generated_at": "2026-12-24T18:28:11+08:00",
  "periods": [
    {"period": "2020", "from": "2020-01-01", "to": "2020-12-31", "version": "20261223",
     "cutoff": "2026-12-23T21:02:53+08:00", "notices_included": 633719,
     "manifest": "2020/pcc-2020-manifest-20261223.json",
     "files": [{"path": "2020/pcc-2020-notices-20261223.jsonl.gz", "bytes": 478468972, "sha256": "…", "rows": 633719}, "…"]},
    "…"
  ]
}
```
`path` 是相對於 `dump/` 的路徑，接在 Base URL 後面即可下載。`period` 為 `202506` 的是 `sample/` 的一個月樣本。

### 該下載哪一個

| 用途 | 下載 |
|---|---|
| 統計標案件數、金額、機關、決標方式 | `summary.csv.gz` |
| 分析哪些廠商得標、得標金額 | `winners.csv.gz`（用 `id` 對回 summary） |
| 需要公告的全部欄位（投標廠商、評選委員、履約地點、押標金等） | `notices.jsonl.gz`，先看 `fields.tsv` 找欄位名稱 |
| 先確認資料格式 | `sample/` 的一個月樣本 |

### manifest.json

```json
{
  "dataset": "政府電子採購網公告資料",
  "period": "2020", "from": "2020-01-01", "to": "2020-12-31",
  "version": "20261223",
  "cutoff": "2026-12-23T21:02:53+08:00",
  "generated_at": "2026-12-23T21:05:22+08:00",
  "notices_total": 633719, "notices_included": 633719,
  "notices_excluded": [],
  "types": {"決標公告": 175830, "公開招標公告": 127956, "...": 0},
  "files": [{"name": "pcc-2020-notices-20261223.jsonl.gz", "bytes": 478468972, "sha256": "…", "rows": 633719}, "..."]
}
```
- `to`：資料最後一天。當年度是 cutoff 那天（例行每週匯出是前一個星期日），不是 12/31。
- `notices_excluded`：因還在等標期而沒放入的筆數，依原因分類（見「資料注意事項」）。沒有排除時是空陣列 `[]`，有排除時是物件，例如 `{"deadline": 11211, "case_deadline": 680}`。
- `types`：各公告類型放入的筆數。

### notices.jsonl.gz

gzip 壓縮的 JSON Lines，UTF-8，一行一筆公告：
```json
{"id": "20200102-BDM-1-52978844", "date": "2020-01-02", "filename": "BDM-1-52978844",
 "type": "決標公告", "unit_id": "3.5.48", "unit_name": "國防部海軍司令部",
 "job_number": "PF09023P059", "title": "引擎起動器等14項",
 "url": "http://web.pcc.gov.tw/prkms/prms-viewTenderDetailClient.do?ds=20200102&fn=BDM-1-52978844.xml",
 "fetched_at": "2020-01-02T02:00:05+08:00",
 "data": {"機關資料:機關代碼": "3.5.48", "決標資料:決標日期": "108/12/24", "...": "..."}}
```
| 欄位 | 說明 |
|---|---|
| `id` | 公告唯一識別：`公告日YYYYMMDD-filename`。三個檔案都用它串接 |
| `date` | 公告日（採購網刊登日） |
| `filename` | 採購網的公告檔名 |
| `type` | 公告類型，例如 `公開招標公告`、`決標公告`、`更正決標公告`、`無法決標公告` |
| `unit_id` / `unit_name` | 機關代碼 / 機關名稱 |
| `job_number` | 標案案號（機關自訂，只在同一機關內有意義） |
| `title` | 標案名稱 |
| `url` | 抓取時的採購網原始網址。舊網址採購網可能已不再提供 |
| `fetched_at` | 抓取時間 |
| `data` | 公告頁面上的全部欄位，鍵是 `區塊:欄位名稱`，值保留原文（民國日期、含單位的金額等） |

`data` 的鍵會隨公告類型與年度不同。同一欄位重複出現時會帶序號，例如 `投標廠商:投標廠商1:廠商代碼`、`投標廠商:投標廠商2:廠商代碼`。完整清單請看當年度的 `fields.tsv`。

### summary.csv.gz

gzip 壓縮的 CSV，UTF-8 含 BOM（Excel 可直接開），一列一筆公告，筆數與 notices 相同：

`id, 公告日, 公告類型, 機關代碼, 機關名稱, 單位名稱, 標案案號, 標案名稱, 標的分類, 招標方式, 預算金額, 決標金額, 截止投標, 決標日期, 得標廠商數, 網址`

- 金額單位為新台幣元（整數），沒有資料時留空。
- 日期已轉成西元 `YYYY-MM-DD`。

### winners.csv.gz

gzip 壓縮的 CSV，UTF-8 含 BOM，一列一個「公告 × 得標廠商」：

`id, 公告日, 機關代碼, 標案案號, 廠商代碼, 廠商名稱, 金額`

- 決標類公告才有資料；一個標案有多家得標廠商就有多列。
- `廠商代碼` 通常是統一編號（8 碼，保留開頭的 0，請以字串讀取）。個人或事務所得標時是採購網遮蔽過的身分證字號（例如 `D2206*****`），外國廠商是採購網給的其他代碼（例如 `FFP50011`）。

### fields.tsv

`欄位	出現次數	範例值`：notices 的 `data` 在這一年出現過的每個鍵，鍵裡的數字換成 `N`（例如 `投標廠商:投標廠商N:廠商代碼`），附出現次數與一個範例值（最多 60 字）。

## 更新方式

- **當年度每週重產一次，收錄到前一個星期日為止的公告**（`cutoff` 是該星期日 23:59:59，`to` 是該星期日），通常週一更新。每次都是整年重新產生，不做增量。
- **前一年度在每年 1 到 3 月跟著每週重產**（同樣切到前一個星期日），把去年年底發布、等標期跨年才結束的招標公告補進去年的檔案；4 月起前一年停止例行重產，之後只在資料修正時重產。
- 版本日期（檔名裡的 `YYYYMMDD`）是匯出當天；收錄範圍看 manifest／`index.json` 的 `cutoff` 與 `to`。
- 更早的年度內容不再變動，只在資料修正時重產，修正內容記在 [KNOWLEDGE.md](KNOWLEDGE.md) 的「資料修正歷程」。版本更新時可以用 sha256 判斷內容有沒有改。

## 資料注意事項

- **以公告為單位，不是以標案為單位**：同一標案的招標、更正、決標、無法決標後重新招標都是不同筆。要以標案統計，請用 `機關代碼 + 標案案號` 分組，並依需要篩選公告類型（例如只算 `決標公告`、排除 `更正決標公告`）。
- **年度依公告日**：決標公告的「決標日期」可能落在前一年，跨年統計請注意要用哪個日期。
- **等標期中的公告不放入**：招標階段的公告（招標、更正、公開取得報價單、限制性招標、選擇性招標、公開閱覽、公開徵求參考資料、財物變賣／出租）要截止投標日已過才會放入。截止日取公告與之後同案號更正公告中最晚的一個。找不到截止日的招標階段公告，公告 90 天後才放入。決標、無法決標、定期彙送、拒絕往來廠商、公示送達等公告一律放入。所以當年度（以及跨年度剛公告的）會少一部分招標公告，下一版會補上，排除筆數見 manifest 的 `notices_excluded`。
- **原文照錄**：`data` 保留採購網上的原文，包含機關填寫錯誤、全形半形混用、「台／臺」不一致等，使用前請自行清理。
- **機關代碼與名稱會變動**：機關改制、合併時代碼或名稱會不同，跨年比較同一機關需自行對照。
- **個人資料**：公告中的聯絡人姓名、電話等是採購網公開刊登的內容，使用時請遵守個人資料保護法，不要用於與採購研究無關的用途。
- **完整性與早期資料**：1999–2016 年的公告是事後回補、早期年度缺少部分公告類型與欄位、2023 年起因公告金額調整而筆數變少等已知問題，以及外部比對的範圍，請看 [KNOWLEDGE.md](KNOWLEDGE.md)。如發現缺漏，請回報 data.openfun.tw；訂閱者的資料問題請寄 data-pro@openfun.tw。

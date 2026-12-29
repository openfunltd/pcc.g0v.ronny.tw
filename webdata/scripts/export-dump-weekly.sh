#!/bin/bash
# 每週重新匯出當年度整包資料（export-dump.php），收錄到前一個星期日 23:59:59 為止；
# 1 到 3 月同時重產前一年（補上前一年年底公告、等標期跨年的招標公告），4 月起前一年只在資料修正時手動重產
# 主要的 IO 是 postgres 容器讀整年 entity_data（php 的 nice/ionice 管不到），所以排在離峰時段、一次只跑一個
# 用法：export-dump-weekly.sh [--deadline=HH:MM]
#   開跑前等 hourly-run.php 結束、降速旗標 /srv/config/slowdown 消失；過了 deadline 還不能開跑就這次跳過
set -e
cd "$(dirname "$0")"
LOG_DIR=${PCC_DUMP_LOG_DIR:-/srv/open-forest/storages/data-20t-1/pure-tw.gov.pcc-政府採購資料/dump-logs}
LOG="$LOG_DIR/export-dump.log"
mkdir -p "$LOG_DIR"
log() { echo "$(date '+%F %T') $*" >> "$LOG"; }

deadline=
for arg in "$@"; do
    case "$arg" in
        --deadline=*) deadline=$(date -d "today ${arg#--deadline=}" +%s) ;;
    esac
done

exec 9>/tmp/pcc-export-dump.lock
flock -n 9 || { log "已有匯出在跑，略過"; exit 0; }

while pgrep -f "[h]ourly-run.php" > /dev/null || [ -e /srv/config/slowdown ]; do
    if [ -n "$deadline" ] && [ "$(date +%s)" -ge "$deadline" ]; then
        log "等到期限仍不能開跑（hourly-run 還在跑或有降速旗標），這次跳過"
        exit 0
    fi
    sleep 30
done

# 前一個星期日（週一跑就是昨天；週日跑是上週日）
cutoff="$(date -d "-$(date +%u) days" +%F) 23:59:59"
cutoff_year=${cutoff:0:4}
years=$cutoff_year
if [ "$(date -d "${cutoff:0:10}" +%-m)" -le 3 ]; then
    years="$(( cutoff_year - 1 )) $years"
fi
first=1
for y in $years; do
    # 第二年開始前再等一次：hourly-run（xx:10 開始）在跑、有降速旗標、或時間在 xx:00–xx:14 就等（當年度在 1–3 月只有幾週資料，約 1–3 分鐘），避免跟 hourly-run 重疊
    if [ $first = 0 ]; then
        while pgrep -f "[h]ourly-run.php" > /dev/null || [ -e /srv/config/slowdown ] || { m=$((10#$(date +%M))); [ $m -le 14 ]; }; do
            sleep 30
        done
    fi
    first=0
    log "開始匯出 $y（cutoff $cutoff）"
    nice -n 19 ionice -c2 -n7 php export-dump.php "$y" --cutoff="$cutoff" >> "$LOG" 2>&1
done
log "匯出完成：$years"

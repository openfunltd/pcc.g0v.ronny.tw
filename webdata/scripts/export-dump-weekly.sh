#!/bin/bash
# 每週重新匯出當年度整包資料（export-dump.php），1 月時也重產前一年（補上年底還在等標期的公告）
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

years=$(date +%Y)
if [ "$(date +%m)" = "01" ]; then
    years="$(( $(date +%Y) - 1 )) $years"
fi
for y in $years; do
    log "開始匯出 $y"
    nice -n 19 ionice -c2 -n7 php export-dump.php "$y" >> "$LOG" 2>&1
done
log "匯出完成：$years"

#!/bin/bash
# ------------------------------------------------------------------
# Cron DUY NHẤT của CRM. cPanel → Cron Jobs:
#   */5 * * * * bash /home/sweetsic/public_html/data.sweetsica.com/deploy/cron/run.sh
#
# Mỗi lượt làm xong việc rồi thoát, không có worker nằm chờ.
# Đồng bộ booking bình thường chạy ngay khi user bấm; lượt cron chỉ gửi lại/kéo bù cái bị lỗi,
# chạy các lệnh định kỳ và xử lý hàng đợi import/ads/backup.
# ------------------------------------------------------------------

APP_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
LOG_FILE="$APP_DIR/storage/logs/cron.log"
LOCK_FILE="$APP_DIR/storage/framework/cron.lock"
PHP_BIN="${PHP_BIN:-php}"

cd "$APP_DIR" || exit 1

# Giữ log dưới 2MB, 1 bản cũ.
if [ -f "$LOG_FILE" ] && [ "$(stat -c%s "$LOG_FILE")" -gt 2097152 ]; then
    mv "$LOG_FILE" "$LOG_FILE.1"
fi

# Lượt trước chưa xong thì bỏ qua lượt này.
(
    flock -n 9 || { echo "[$(date '+%F %T')] SKIP: lượt trước chưa xong" >> "$LOG_FILE"; exit 0; }
    echo "[$(date '+%F %T')] START" >> "$LOG_FILE"
    "$PHP_BIN" artisan schedule:run >> "$LOG_FILE" 2>&1
    # --max-time 200s: hàng đợi dài thì nhường lượt sau, không đè lên cron kế tiếp.
    "$PHP_BIN" artisan queue:work --stop-when-empty --max-time=200 --tries=3 --backoff=30 >> "$LOG_FILE" 2>&1
    echo "[$(date '+%F %T')] END" >> "$LOG_FILE"
) 9>"$LOCK_FILE"

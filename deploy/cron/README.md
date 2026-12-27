# Cron trên shared hosting (cPanel)

Mỗi app chỉ cần **một** cron, 5 phút một lần. Không chạy worker thường trực.

| App | Lệnh cron (`*/5 * * * *`) |
|---|---|
| CRM | `bash /home/sweetsic/public_html/data.sweetsica.com/deploy/cron/run.sh` |
| sbooking | `bash /home/sweetsic/public_html/sbooking.sweetsica.com/deploy/cron/run.sh` |

## Cài đặt

1. `git pull` cả hai app (sbooking trước, CRM sau).
2. Thêm 2 cron trên.
3. **Xóa các cron cũ** gọi `queue-drain.sh`, `queue:work` hoặc `schedule:run`, kẻo chạy hai lần.
4. Dừng worker cũ còn sống: `php artisan queue:restart`.

PHP khác mặc định thì đặt trước lệnh: `PHP_BIN=/opt/cpanel/ea-php84/root/usr/bin/php`.

## Cái gì chạy ngay, cái gì chờ cron

| Việc | Bình thường | Khi lỗi mạng |
|---|---|---|
| Tạo, sửa, hủy, hẹn lại booking từ CRM | Ngay | `bookings:sync` gửi lại trong 24 giờ |
| Duyệt, check-in, đổi sale từ sbooking | Ngay | `bookings:sync` kéo về |
| Lead từ landing page | Ngay | Hàng đợi |
| Import file, đồng bộ ads, backup | Lượt cron kế tiếp | Lượt sau |

## Kiểm tra

```bash
tail -f storage/logs/cron.log      # mỗi 5 phút có START ... END
php artisan bookings:sync          # chạy tay một lượt
php artisan bookings:sync --since="2026-12-20 00:00"   # kéo bù từ một mốc cũ hơn
```

Chu kỳ phải chia hết cho 5 phút và không quá 5 phút: lệnh định kỳ chỉ chạy khi cron trúng đúng phút của nó
(ví dụ 02:15). Đặt `*/10` hoặc `*/19` thì một số lệnh hằng ngày không bao giờ chạy.

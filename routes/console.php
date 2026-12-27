<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Thu hồi lead quá SLA (chỉ tác dụng khi có policy mode=auto)
Schedule::command('leads:recall-overdue')->everyTenMinutes();

// Phase 6.6 — 3 job vòng đời lead
Schedule::command('leads:process-recalls')->dailyAt('00:30');
// B1d (2026-08-14): MKT-specific 3-tier recall (1d/3d/30d).
Schedule::command('leads:process-mkt-recalls')->hourly();
// 2026-09-07: MKT — Tele không ghi cuộc gọi trong 10' sau khi UPS chia → thu hồi về kho cơ sở (theo spec MKT List).
Schedule::command('leads:recall-mkt-idle-no-call --minutes=10')->everyMinute();
// Gửi lại booking chưa tới sbooking + kéo thay đổi bên sbooking. PHẢI đứng trước auto-cancel-late:
// lệnh đó chỉ hủy booking đã đồng bộ khi dữ liệu sbooking vừa được kéo.
Schedule::command('bookings:sync')->everyFiveMinutes()->withoutOverlapping(10);
// B5b (2026-08-14): Auto-hủy booking khách trễ quá 30 phút chưa tới.
Schedule::command('bookings:auto-cancel-late')->everyFiveMinutes();
Schedule::command('leads:process-escalates')->dailyAt('02:00');
Schedule::command('leads:mark-overdue-booking')->dailyAt('02:15');

// Miền Nam: recall lead phase Booking idle về kho team booking. Bật/tắt + số ngày cấu hình qua Vận hành › Cài đặt.
Schedule::command('leads:recall-idle-booking-hcm')->dailyAt('02:30');

// 2026-08-04 — Thu hồi theo quy tắc PKD (col 1-3 sau 1 ngày, col 4-5 sau 3 ngày).
// 2026-08-07: mặc định áp mọi lead cá nhân; chỉ skip nếu skip_recall=true (CM tick "Không thu hồi").
// 2026-09-07 (TEST): tạm hạ ngưỡng day1/day3 xuống 5' để test. Bật lại 1440/4320 khi xong.
Schedule::command('leads:recall-by-columns --day1-minutes=5 --day3-minutes=5')->everyMinute();

// Aggregate hôm nay mỗi lượt cron (5 phút); chốt cứng hôm qua sau nửa đêm
Schedule::command('stats:aggregate')->everyFiveMinutes();
Schedule::command('stats:aggregate', ['--from' => now()->subDay()->toDateString()])->dailyAt('00:30');

// Kéo lead từ Ads API mỗi 15 phút
Schedule::command('ads:sync')->everyFifteenMinutes();

// Prune audit_logs cũ hơn 12 tháng (chạy hàng đêm)
Schedule::command('audit:prune')->dailyAt('01:00');

<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Thu hồi khách quá hạn theo luật từng nguồn (Thiết lập > Sơ đồ luồng theo nguồn).
// Mốc "chưa gọi" có thể ngắn vài phút nên xét mỗi phút, các mốc còn lại 10 phút một lần.
Schedule::command('leads:recall --fast')->everyMinute()->withoutOverlapping(10);
Schedule::command('leads:recall')->everyTenMinutes()->withoutOverlapping(10);
// Gửi lại booking chưa tới sbooking + kéo thay đổi bên sbooking. PHẢI đứng trước auto-cancel-late:
// lệnh đó chỉ hủy booking đã đồng bộ khi dữ liệu sbooking vừa được kéo.
Schedule::command('bookings:sync')->everyFiveMinutes()->withoutOverlapping(10);
// B5b (2026-08-14): Auto-hủy booking khách trễ quá 30 phút chưa tới.
Schedule::command('bookings:auto-cancel-late')->everyFiveMinutes();
Schedule::command('leads:process-escalates')->dailyAt('02:00');
Schedule::command('leads:mark-overdue-booking')->dailyAt('02:15');

// Aggregate hôm nay mỗi lượt cron (5 phút); chốt cứng hôm qua sau nửa đêm
Schedule::command('stats:aggregate')->everyFiveMinutes();
Schedule::command('stats:aggregate', ['--from' => now()->subDay()->toDateString()])->dailyAt('00:30');

// Danh mục Booking (dịch vụ, phòng, bác sĩ, tài khoản): Booking tự báo khi sửa, lượt này là lưới đỡ.
Schedule::command('sb:sync-all')->hourly();

// Kéo lead từ Ads API mỗi 15 phút
Schedule::command('ads:sync')->everyFifteenMinutes();

// Prune audit_logs cũ hơn 12 tháng (chạy hàng đêm)
Schedule::command('audit:prune')->dailyAt('01:00');

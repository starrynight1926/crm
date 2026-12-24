<?php

namespace App\Console\Commands;

use App\Models\BookingLog;
use App\Models\Lead;
use App\Models\LeadStatusLog;
use App\Services\SbookingClient;
use Illuminate\Console\Command;

/**
 * B5b (2026-08-14) — Auto-hủy booking khi khách trễ quá grace period.
 *
 * Rule: booking scheduled_at + 30 phút < now VÀ khách chưa được báo "đã tới"
 *       (sync_status != 'checkedin', 'done', 'canceled') → mark canceled.
 *
 * Phase 6.29 fix (2026-12-24) — bug: khách đã bấm "Khách đã tới" trên sbooking
 * nhưng CRM vẫn auto-hủy do webhook sbooking→CRM đến trễ. Race condition cũ
 * chỉ 15 phút grace + không verify. Giờ:
 *   1) Grace mở rộng 15' → 30' (giảm tần suất race).
 *   2) Trước khi hủy, HTTP GET /bookings/{id} để check trang_thai_khach bên sbooking.
 *      Nếu sbooking đã có da_toi / toi_tre / da_xong → sync CRM, KHÔNG hủy.
 */
class AutoCancelLateBookings extends Command
{
    protected $signature = 'bookings:auto-cancel-late';

    protected $description = 'Hủy booking khi khách trễ quá 30 phút mà chưa được báo tới (verify qua sbooking trước).';

    public function handle(SbookingClient $sb): int
    {
        $deadline = now()->subMinutes(30);
        $cancelled = 0;
        $rescued = 0;

        BookingLog::query()
            ->where('status', BookingLog::STATUS_DA_XAC_NHAN)
            ->whereNotIn('sync_status', ['checkedin', 'done', 'canceled'])
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', $deadline)
            ->chunkById(100, function ($logs) use (&$cancelled, &$rescued, $sb) {
                foreach ($logs as $bl) {
                    // Phase 6.29 fix — nếu đã sync với sbooking, verify state bên đó trước khi hủy.
                    if ($bl->sbooking_booking_id) {
                        $remote = $sb->fetchOne((int) $bl->sbooking_booking_id);
                        if ($remote) {
                            $rk = $remote['trang_thai_khach'] ?? null;
                            $rt = $remote['trang_thai'] ?? null;
                            // Khách đã tới / trễ / đã xong bên sbooking → sync CRM, skip cancel.
                            if (in_array($rk, ['da_toi', 'toi_tre'], true) || $rt === 'da_xong') {
                                $newSync = $rt === 'da_xong' ? 'done' : 'checkedin';
                                $bl->update([
                                    'sync_status' => $newSync,
                                    'sync_error' => null,
                                    'synced_at' => now(),
                                ]);
                                $rescued++;
                                continue;
                            }
                            // Sbooking đã hủy → chỉ mirror state, không push ngược.
                            if ($rk === 'huy' || in_array($rt, ['huy', 'tu_choi'], true)) {
                                $bl->update([
                                    'status' => BookingLog::STATUS_HUY_DOI_LICH,
                                    'sync_status' => 'canceled',
                                    'sync_error' => 'Sbooking đã hủy.',
                                    'synced_at' => now(),
                                ]);
                                Lead::where('id', $bl->lead_id)->update(['booking_status' => Lead::BOOKING_KHACH_HUY]);
                                $cancelled++;
                                continue;
                            }
                        }
                    }

                    // Không có sbooking_booking_id hoặc verify trả về chưa check-in → auto-hủy như cũ.
                    $bl->update([
                        'status' => BookingLog::STATUS_HUY_DOI_LICH,
                        'sync_status' => 'canceled',
                        'sync_error' => 'Auto-hủy: khách trễ quá 30 phút chưa tới.',
                        'synced_at' => now(),
                    ]);

                    Lead::where('id', $bl->lead_id)->update([
                        'booking_status' => Lead::BOOKING_KHACH_HUY,
                    ]);

                    LeadStatusLog::record(
                        Lead::find($bl->lead_id),
                        'note', null,
                        'Auto-hủy booking ' . ($bl->sbooking_booking_ma ?: '#'.$bl->id) . ' — khách trễ quá 30 phút.',
                        null
                    );

                    // Push canceled status sang sbooking để đồng bộ 2 chiều.
                    if ($bl->sbooking_booking_id) {
                        try { $sb->pushBookingUpdate($bl); } catch (\Throwable $e) { /* log silently */ }
                    }

                    $cancelled++;
                }
            });

        $this->info("Auto-hủy {$cancelled} booking trễ. Rescued {$rescued} booking đã check-in bên sbooking.");
        return self::SUCCESS;
    }
}

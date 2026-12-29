<?php

namespace App\Console\Commands;

use App\Models\BookingLog;
use App\Models\Lead;
use App\Models\LeadStatusLog;
use App\Services\SbookingClient;
use App\Services\SbookingPuller;
use Illuminate\Console\Command;

/**
 * B5b (2026-08-14) — Auto-hủy booking khi khách trễ quá grace period.
 *
 * Rule: booking scheduled_at + 30 phút < now VÀ khách chưa được báo "đã tới"
 *       (sync_status != 'checkedin', 'done', 'canceled') → mark canceled.
 *
 * Tin "khách đã tới" từ sbooking có thể bị mất, nên với booking đã đồng bộ chỉ hủy khi bookings:sync
 * vừa kéo được dữ liệu mới. Grace 30 phút. Booking admin đang ghim bên sbooking thì không hủy.
 */
class AutoCancelLateBookings extends Command
{
    protected $signature = 'bookings:auto-cancel-late';

    protected $description = 'Hủy booking khi khách trễ quá 30 phút mà chưa được báo tới (chỉ khi vừa kéo được dữ liệu sbooking).';

    public function handle(SbookingClient $sb): int
    {
        $deadline = now()->subMinutes(30);
        $cancelled = 0;
        $sbookingDown = false;
        // Tin check-in từ sbooking có thể bị mất; bookings:sync chạy ngay trước lệnh này để kéo bù.
        // Không kéo được thì không đủ căn cứ, chưa hủy booking đã có bên sbooking.
        $fresh = SbookingPuller::isFresh();
        if (! $fresh) $this->warn('Chưa có dữ liệu mới từ sbooking, bỏ qua các booking đã đồng bộ.');

        BookingLog::query()
            ->where('status', BookingLog::STATUS_DA_XAC_NHAN)
            ->whereNotIn('sync_status', ['checkedin', 'done', 'canceled'])
            ->where('sbooking_ghim', false)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', $deadline)
            ->when(! $fresh, fn ($q) => $q->whereNull('sbooking_booking_id'))
            ->chunkById(100, function ($logs) use (&$cancelled, &$sbookingDown, $sb) {
                foreach ($logs as $bl) {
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
                        if ($sbookingDown) {
                            $bl->update(['synced_at' => null]); // để bookings:sync gửi lại
                        } elseif (! $sb->pushBookingUpdate($bl)) {
                            $sbookingDown = $sb->lastFailureRetryable();
                        }
                    }

                    $cancelled++;
                }
            });

        $this->info("Auto-hủy {$cancelled} booking trễ.");
        return self::SUCCESS;
    }
}

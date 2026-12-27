<?php

namespace App\Console\Commands;

use App\Models\BookingLog;
use App\Services\SbookingClient;
use App\Services\SbookingPuller;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Lưới đỡ của đồng bộ booking, cron gọi mỗi 5 phút. Mọi thao tác đã đẩy ngay lúc bấm; lệnh này chỉ:
 *   1. Gửi lại booking mới và thay đổi chưa tới được sbooking.
 *   2. Kéo các thay đổi bên sbooking mà callback bị mất.
 */
class SyncBookings extends Command
{
    protected $signature = 'bookings:sync {--since= : Kéo từ mốc này (Y-m-d H:i) thay vì từ lượt trước}';

    protected $description = 'Gửi lại booking chưa tới sbooking và kéo thay đổi bên sbooking về CRM.';

    public function handle(SbookingClient $client, SbookingPuller $puller): int
    {
        $sent = $this->resend($client);
        $pull = $puller->pull($this->option('since') ? Carbon::parse($this->option('since')) : null);

        if (! $pull['ok']) {
            Log::warning('bookings:sync không kéo được từ sbooking: ' . $pull['reason']);
            $this->error("Gửi lại {$sent}. Không kéo được: {$pull['reason']}");

            return self::FAILURE;
        }
        $this->info("Gửi lại {$sent}, kéo {$pull['seen']}, cập nhật {$pull['changed']}.");

        return self::SUCCESS;
    }

    private function resend(SbookingClient $client): int
    {
        // Bỏ qua bản ghi vừa đổi trong 1 phút (request của user có thể đang gửi) và bản ghi quá cũ.
        $window = [now()->subDay(), now()->subMinute()];
        $sent = 0;

        // Sửa/hủy trước, tạo mới sau: hẹn lại phải trả chỗ của lịch cũ rồi mới đặt lịch mới.
        $updates = BookingLog::whereNotNull('sbooking_booking_id')->whereNull('synced_at')
            ->whereBetween('updated_at', $window)->orderBy('id')->get();
        foreach ($updates as $log) {
            if ($client->pushBookingUpdate($log)) $sent++;
            elseif ($client->lastFailureRetryable()) return $sent;
        }

        $creates = BookingLog::where('sync_status', 'pending')->whereNull('sbooking_booking_id')
            ->where('status', '!=', BookingLog::STATUS_HUY_DOI_LICH)
            ->whereBetween('updated_at', $window)->orderBy('id')->get();
        foreach ($creates as $log) {
            if ($log->scheduled_at?->isPast()) {
                $log->update(['sync_status' => 'failed', 'sync_error' => 'Đã qua giờ hẹn mà chưa gửi được sang sbooking.']);
                continue;
            }
            if ($client->pushOrRetryLater($log)) $sent++;
            elseif ($client->lastFailureRetryable()) return $sent; // sbooking đang lỗi, để lượt sau
        }

        return $sent;
    }
}

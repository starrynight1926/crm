<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\BookingLateLog;
use App\Models\BookingLog;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Kéo các booking vừa đổi bên sbooking, bù cho callback bị mất. Bình thường callback đã tới nên
 * không có gì để áp; chỉ booking lệch trạng thái mới chạy qua BookingEventHandler.
 */
class SbookingPuller
{
    private const LAST_PULL = 'sbooking_pulled_at';

    /** Kéo lùi thêm để không sót booking đổi đúng lúc kéo, và thử lại booking lỗi ở lượt trước. */
    private const OVERLAP_MINUTES = 30;

    public function __construct(private BookingEventHandler $handler) {}

    /**
     * @return array{ok:bool, reason:string, seen:int, changed:int}
     */
    public function pull(?Carbon $since = null): array
    {
        $token = config('services.booking.api_token');
        $baseUrl = rtrim(config('services.booking.api_url') ?: '', '/');
        if (! $token || ! $baseUrl) return $this->failed('Chưa cấu hình sbooking API.');

        $startedAt = now();
        $since ??= ($last = AppSetting::get(self::LAST_PULL))
            ? Carbon::parse($last)->subMinutes(self::OVERLAP_MINUTES)
            : now()->subDay();

        $rows = [];
        $page = 1;
        do {
            try {
                $r = Http::withToken($token)->connectTimeout(3)->timeout(20)->acceptJson()->get($baseUrl . '/bookings', [
                    'updated_since' => $since->format('Y-m-d H:i:s'), 'per_page' => 200, 'page' => $page,
                ]);
            } catch (Throwable $e) {
                return $this->failed($e->getMessage());
            }
            if (! $r->successful() || ! is_array($r->json('data'))) return $this->failed('HTTP ' . $r->status());
            array_push($rows, ...$r->json('data'));
        } while ($page++ < (int) $r->json('meta.last_page', 1));

        // Sbooking trả mới nhất trước; áp từ cũ tới mới để trạng thái cuối của lead là của booking đổi sau cùng.
        $changed = 0;
        foreach (array_reverse($rows) as $row) {
            try {
                if ($this->apply($row)) $changed++;
            } catch (Throwable $e) {
                report($e);
            }
        }
        AppSetting::set(self::LAST_PULL, $startedAt->toDateTimeString());

        return ['ok' => true, 'reason' => '', 'seen' => count($rows), 'changed' => $changed];
    }

    /** Dữ liệu sbooking trong CRM có đủ mới để quyết định tự hủy lịch không. */
    public static function isFresh(int $minutes = 10): bool
    {
        $last = AppSetting::get(self::LAST_PULL);

        return $last && Carbon::parse($last)->gte(now()->subMinutes($minutes));
    }

    /** Sbooking trả ngày dạng UTC ("2026-08-28T17:00:00Z" là ngày 29/08 giờ VN). */
    public static function localDate(?string $value): ?string
    {
        return $value ? Carbon::parse($value)->setTimezone(config('app.timezone'))->toDateString() : null;
    }

    private function apply(array $row): bool
    {
        $bl = BookingLog::with('lead')->where('sbooking_booking_id', (int) ($row['id'] ?? 0))->first();
        // Ghim là của riêng sbooking, CRM không sửa, nên nhận cả khi CRM còn thay đổi chưa gửi.
        if ($bl && array_key_exists('ghim_luc', $row)) $bl->update(['sbooking_ghim' => (bool) $row['ghim_luc']]);
        // CRM còn thay đổi chưa gửi được thì chờ gửi xong đã, kẻo bản cũ của sbooking đè lên.
        if (! $bl?->lead || $bl->hasUnsentChanges()) return false;

        $changed = $this->statusDiffers($bl, $row);
        if ($changed) {
            $this->handler->handle($bl->lead, [
                'type' => 'status',
                'booking_ma' => $row['ma_booking'] ?? null,
                'sbooking_booking_id' => $bl->sbooking_booking_id,
                'trang_thai' => $row['trang_thai'] ?? null,
                'trang_thai_khach' => $row['trang_thai_khach'] ?? null,
                'ly_do_tu_choi' => $row['ly_do_tu_choi'] ?? null,
            ]);
        }

        return $this->handler->applyFields($bl->refresh(), ['ngay_dat' => self::localDate($row['ngay_dat'] ?? null)] + $row) || $changed;
    }

    private function statusDiffers(BookingLog $bl, array $row): bool
    {
        $khach = $row['trang_thai_khach'] ?? null;
        $new = BookingLog::syncStatusFromSbooking($row['trang_thai'] ?? null, $khach);
        // 'failed' trên booking đang chờ duyệt = sbooking chặn lúc duyệt; giữ lỗi đó cho sale thấy.
        if ($new === null || ($bl->sync_status === 'failed' && $new === 'synced')) return false;
        if ($new !== $bl->sync_status) return true;

        // "Đã tới" và "tới trễ" cùng là checkedin, phân biệt bằng nhật ký tới trễ.
        return $new === 'checkedin'
            && ($khach === 'toi_tre') !== BookingLateLog::where('booking_log_id', $bl->id)->exists();
    }

    private function failed(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason, 'seen' => 0, 'changed' => 0];
    }
}

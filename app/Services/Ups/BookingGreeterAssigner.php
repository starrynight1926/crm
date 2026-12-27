<?php

namespace App\Services\Ups;

use App\Models\BookingLog;
use App\Models\Facility;
use App\Models\LeadStatusLog;
use App\Models\UpsDailyConfirm;
use App\Models\User;
use App\Services\SbookingClient;
use App\Support\SbookingCoSoMap;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Chia sale tiếp đón vào các booking HÔM NAY đã được sbooking duyệt mà chưa có người tiếp đón.
 * UPS list chốt theo ngày nên booking ngày nào chờ tới lúc chốt UPS của ngày đó.
 * Cơ sở = cơ sở khách tới (booking.facility_id), không phải cơ sở của người đặt.
 */
class BookingGreeterAssigner
{
    public function __construct(private UpsDispatcher $ups, private SbookingClient $sb) {}

    /** Booking hôm nay của cơ sở này đang "Chờ chia sale tiếp đón". */
    public function pendingQuery(int $facilityPoolUnitId): Builder
    {
        $coSoId = SbookingCoSoMap::coSoIdOfPool($facilityPoolUnitId);
        $rootIds = $coSoId ? Facility::where('sbooking_co_so_id', $coSoId)->pluck('id') : collect();
        $facilityIds = $rootIds->merge(Facility::whereIn('parent_id', $rootIds)->pluck('id'));

        return BookingLog::query()
            ->whereIn('facility_id', $facilityIds)
            ->whereDate('scheduled_at', now()->toDateString())
            ->whereNotNull('sbooking_booking_id')
            ->whereIn('sync_status', BookingLog::SYNC_APPROVED)
            ->where('status', '!=', BookingLog::STATUS_HUY_DOI_LICH)
            ->whereDoesntHave('consultants', fn ($q) => $q->where('booking_log_consultants.position', 1));
    }

    /**
     * @return array{assigned:int, errors:array<int, string>}
     */
    public function assign(int $facilityPoolUnitId, User $actor): array
    {
        if (! UpsDailyConfirm::isConfirmed($facilityPoolUnitId, now()->toDateString())) {
            return ['assigned' => 0, 'errors' => ['Cơ sở này chưa chốt UPS hôm nay.']];
        }

        $assigned = 0;
        $errors = [];
        foreach ($this->pendingQuery($facilityPoolUnitId)->orderBy('scheduled_at')->orderBy('id')->pluck('id') as $id) {
            $res = DB::transaction(fn () => $this->assignOne($facilityPoolUnitId, $id, $actor));
            if ($res['ok']) $assigned++;
            if ($res['reason'] !== '') $errors[] = $res['reason'];
            if ($res['stop']) break;
        }

        return ['assigned' => $assigned, 'errors' => $errors];
    }

    /** @return array{ok:bool, reason:string, stop:bool} */
    private function assignOne(int $facilityPoolUnitId, int $bookingLogId, User $actor): array
    {
        // Khóa dòng + kiểm lại: 2 người bấm cùng lúc thì người sau thấy booking đã có sale.
        $log = $this->pendingQuery($facilityPoolUnitId)->whereKey($bookingLogId)->lockForUpdate()->first();
        if (! $log) return ['ok' => false, 'reason' => '', 'stop' => false];

        $sale = $this->nextLinkedSale($facilityPoolUnitId);
        if (! $sale) {
            return ['ok' => false, 'stop' => true,
                'reason' => 'UPS list không có sale nào đang nhận khách và đã nối tài khoản sbooking.'];
        }

        // Sbooking nhận trước rồi mới ghi bên này, để 2 hệ không lệch người tiếp đón.
        $push = $this->sb->assignGreeter($log, $sale);
        if (! $push['ok']) {
            $ma = $log->sbooking_booking_ma ?: '#' . $log->sbooking_booking_id;
            return ['ok' => false, 'reason' => "{$ma}: {$push['reason']}", 'stop' => $push['unreachable']];
        }

        $sync = [$sale->id => ['position' => 1]];
        foreach ($log->consultants as $cv) {
            if ($cv->id !== $sale->id) $sync[$cv->id] = ['position' => $cv->pivot->position];
        }
        $log->syncConsultantsTracked($sync);
        LeadStatusLog::record($log->lead, 'note', null,
            'Chia sale tiếp đón cho booking ' . ($log->sbooking_booking_ma ?: '#' . $log->sbooking_booking_id) . ': ' . $sale->name,
            $actor->id);

        return ['ok' => true, 'reason' => '', 'stop' => false];
    }

    /** Sale kế tiếp theo vòng UPS, bỏ qua người chưa nối sbooking (sbooking không gán được). */
    private function nextLinkedSale(int $facilityPoolUnitId): ?User
    {
        $seen = [];
        while ($sale = $this->ups->pickGreet($facilityPoolUnitId)) {
            if ($sale->sbooking_user_id) return $sale;
            if (isset($seen[$sale->id])) return null; // đã đi hết 1 vòng
            $seen[$sale->id] = true;
        }

        return null;
    }
}

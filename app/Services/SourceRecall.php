<?php

namespace App\Services;

use App\Models\CustomField;
use App\Models\Lead;
use App\Models\LeadStatusLog;
use App\Models\SourceFlow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Tìm và thu hồi khách quá hạn theo luật từng nguồn (SourceFlow).
 *
 * Luôn được miễn: nguồn tắt thu hồi, khách "Không áp dụng luật thu hồi", khách chia vĩnh viễn,
 * khách có lịch chờ duyệt hoặc hẹn lại.
 */
class SourceRecall
{
    private const NO_PROGRESS = ['new', 'lead', 'missed', 'goi_lai_sau', 'klld'];

    public function __construct(private DistributionEngine $engine) {}

    /**
     * Khách phải thu hồi của một nguồn.
     *
     * @param  bool  $fast  chỉ xét mốc "chưa gọi" (chạy mỗi phút, mốc này có thể ngắn vài phút)
     * @return array<int, string> [lead_id => lý do]
     */
    public function due(SourceFlow $flow, bool $fast = false): array
    {
        if (! $flow->recall_enabled) {
            return [];
        }
        $due = [];
        $add = function (Builder $q, string $reason) use (&$due) {
            foreach ($q->pluck('leads.id') as $id) {
                $due[$id] ??= $reason;
            }
        };

        if ($flow->recall_no_call) {
            $add($this->unbooked($flow, $flow->recall_no_call)->whereDoesntHave('callLogs')->whereDoesntHave('bookingLogs'),
                $this->reason('recall_no_call', $flow));
        }
        if ($fast) {
            return $due;
        }

        if ($flow->recall_not_updated) {
            foreach ($this->notUpdated($flow) as $id => $missing) {
                $due[$id] ??= $this->reason('recall_not_updated', $flow) . ' (thiếu ' . implode(', ', $missing) . ')';
            }
        }
        if ($flow->recall_after_call) {
            $cut = now()->subMinutes($flow->recall_after_call);
            $add($this->unbooked($flow, $flow->recall_after_call)
                ->where(fn ($q) => $q->has('callLogs')->orHas('bookingLogs'))
                ->whereDoesntHave('callLogs', fn ($q) => $q->where('call_logs.created_at', '>', $cut))
                ->whereDoesntHave('bookingLogs', fn ($q) => $q->where('booking_logs.created_at', '>', $cut)),
                $this->reason('recall_after_call', $flow));
        }
        if ($flow->recall_after_booking) {
            $cut = now()->subMinutes($flow->recall_after_booking);
            $add($this->held($flow, $flow->recall_after_booking)
                ->whereIn('booking_status', array_diff(Lead::BOOKING_ACTIVE, Lead::BOOKING_WAITING))
                ->whereDoesntHave('callLogs', fn ($q) => $q->where('call_logs.created_at', '>', $cut))
                ->whereDoesntHave('bookingLogs', fn ($q) => $q->where('booking_logs.created_at', '>', $cut)),
                $this->reason('recall_after_booking', $flow));
        }

        // Hạn riêng quản lý đặt lúc chia tay, hoặc khách "Gọi lại sau" hết ngày khóa.
        foreach ($this->held($flow)->where('recall_at', '<=', now())->with('orgUnit')->lazyById(200) as $lead) {
            $conditions = $lead->orgUnit ? RecallPolicyResolver::for($lead->orgUnit)['recall_conditions'] : [];
            if (collect($conditions)->every(fn ($c) => $this->matches($lead, $c))) {
                $due[$lead->id] ??= 'Hết hạn thu hồi đặt riêng cho khách này';
            }
        }

        return $due;
    }

    /** Thu hồi về kho cơ sở. Trả false nếu trong lúc chờ khách đã được trả về hoặc vừa có lịch. */
    public function recall(int $leadId, string $reason): bool
    {
        return DB::transaction(function () use ($leadId, $reason) {
            $lead = Lead::lockForUpdate()->find($leadId);
            if (! $lead || ! $lead->owner_id || in_array($lead->booking_status, Lead::BOOKING_WAITING, true)) {
                return false;
            }
            $this->engine->recall($lead, Lead::POOL_TEAM, null, $reason);
            LeadStatusLog::record($lead, 'note', null, "Thu hồi tự động: {$reason}.", null);

            return true;
        });
    }

    /** Khách đang có người giữ, được giao đủ $minutes phút, không thuộc diện miễn. */
    private function held(SourceFlow $flow, int $minutes = 0): Builder
    {
        return Lead::query()
            ->where('source_group', $flow->source_group)
            ->where('pool_level', Lead::POOL_PERSONAL)
            ->whereNotNull('owner_id')
            ->where('skip_recall', false)
            ->where('is_permanent_assignment', false)
            ->whereNotIn('booking_status', Lead::BOOKING_WAITING)
            ->when($minutes, fn ($q) => $q->where('assigned_at', '<=', now()->subMinutes($minutes)));
    }

    private function unbooked(SourceFlow $flow, int $minutes): Builder
    {
        return $this->held($flow, $minutes)->whereNotIn('booking_status', Lead::BOOKING_ACTIVE);
    }

    /** @return array<int, string[]> [lead_id => mục còn thiếu]; trường không dùng ở đơn vị đó thì bỏ qua. */
    private function notUpdated(SourceFlow $flow): array
    {
        $out = [];
        $fieldsByOrg = [];
        $leads = $this->unbooked($flow, $flow->recall_not_updated)
            ->with(['orgUnit', 'customValues'])->withCount('callLogs')->lazyById(200);
        foreach ($leads as $lead) {
            $fields = $fieldsByOrg[$lead->org_unit_id ?? 0] ??= CustomField::applicableTo($lead->orgUnit)
                ->whereIn('key', ['phan_loai', 'ket_qua'])->pluck('label', 'id')->all();
            $filled = $lead->customValues->filter(fn ($v) => (string) $v->value !== '')->pluck('custom_field_id')->all();
            $missing = array_values(array_diff_key($fields, array_flip($filled)));
            if ($lead->call_logs_count === 0) {
                array_unshift($missing, 'cuộc gọi');
            }
            if ($missing) {
                $out[$lead->id] = $missing;
            }
        }

        return $out;
    }

    private function matches(Lead $lead, string $condition): bool
    {
        return match ($condition) {
            'no_activity' => $lead->last_care_at === null || $lead->last_care_at <= $lead->assigned_at,
            'no_booking' => ! in_array($lead->booking_status, Lead::BOOKING_ACTIVE, true),
            'no_progress' => in_array($lead->classification, self::NO_PROGRESS, true),
            default => true,
        };
    }

    private function reason(string $step, SourceFlow $flow): string
    {
        return SourceFlow::RECALL_STEPS[$step] . ' quá ' . SourceFlow::minutesLabel($flow->$step);
    }
}

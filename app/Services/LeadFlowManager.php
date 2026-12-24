<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BookingLog;
use App\Models\Lead;
use App\Models\LeadFlow;
use App\Models\LeadFlowAssignee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class LeadFlowManager
{
    /**
     * Luồng 1 — auto khi có booking_log đầu tiên.
     * - owner = lead.owner_id
     * - tele = user tạo booking_log loại 'tu_van' đầu tiên (nếu có)
     * - reception = user tạo booking_log loại 'kham_ls' / 'tham_kham' đầu tiên (nếu có)
     * Idempotent: không tạo lại nếu Luồng 1 đã tồn tại.
     */
    public function autoCreateFlow1(Lead $lead): ?LeadFlow
    {
        if ($lead->flows()->where('flow_no', 1)->exists()) {
            return null;
        }

        if (! $lead->owner_id) {
            return null;
        }

        return DB::transaction(function () use ($lead) {
            $flow = LeadFlow::create([
                'lead_id' => $lead->id,
                'flow_no' => 1,
                'created_by_id' => null,
                'reason' => 'auto',
            ]);

            LeadFlowAssignee::create([
                'flow_id' => $flow->id,
                'user_id' => $lead->owner_id,
                'role' => LeadFlowAssignee::ROLE_OWNER,
            ]);

            $teleUserId = BookingLog::where('lead_id', $lead->id)
                ->whereIn('type', ['tu_van'])
                ->orderBy('id')
                ->value('user_id');
            if ($teleUserId && $teleUserId !== $lead->owner_id) {
                LeadFlowAssignee::create([
                    'flow_id' => $flow->id,
                    'user_id' => $teleUserId,
                    'role' => LeadFlowAssignee::ROLE_TELE,
                ]);
            } elseif ($teleUserId) {
                // Nếu owner cũng là người tạo tele log, vẫn ghi role tele để search đúng
                LeadFlowAssignee::create([
                    'flow_id' => $flow->id,
                    'user_id' => $teleUserId,
                    'role' => LeadFlowAssignee::ROLE_TELE,
                ]);
            }

            $receptionUserId = BookingLog::where('lead_id', $lead->id)
                ->whereIn('type', ['kham_ls', 'tham_kham'])
                ->orderBy('id')
                ->value('user_id');
            if ($receptionUserId) {
                LeadFlowAssignee::create([
                    'flow_id' => $flow->id,
                    'user_id' => $receptionUserId,
                    'role' => LeadFlowAssignee::ROLE_RECEPTION,
                ]);
            }

            AuditLog::record('lead_flow_created', $lead, [
                'flow_no' => 1,
                'auto' => true,
            ]);

            return $flow;
        });
    }

    /**
     * CM chia thêm 1 luồng mới (chỉ tele + reception).
     * Guards:
     * - Actor có quyền lead.flow_grant.
     * - Lead có booking ở 1 cơ sở nào đó khớp với facility của CM, hoặc actor có quyền reassign_any (Admin).
     * - Tele + reception cùng facility với CM.
     */
    public function addFlow(Lead $lead, User $actor, User $tele, User $reception, string $reason): LeadFlow
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new InvalidArgumentException('Lý do chia luồng không được để trống.');
        }

        $isAdmin = $actor->hasPermission('lead.reassign_any');

        if (! $isAdmin) {
            if (! $actor->hasPermission('lead.flow_grant')) {
                throw new RuntimeException('Không có quyền chia luồng.');
            }

            $cmFacilityIds = method_exists($actor, 'facilityIds') ? $actor->facilityIds() : [];
            if (! $cmFacilityIds) {
                throw new RuntimeException('CM chưa thuộc cơ sở nào.');
            }

            $leadVisitedFacilityIds = BookingLog::where('lead_id', $lead->id)
                ->whereNotNull('facility_id')
                ->pluck('facility_id')
                ->unique()
                ->all();
            if (empty(array_intersect($cmFacilityIds, $leadVisitedFacilityIds))) {
                throw new RuntimeException('Khách chưa khám tại cơ sở của CM.');
            }

            $teleFacilityIds = method_exists($tele, 'facilityIds') ? $tele->facilityIds() : [];
            $receptionFacilityIds = method_exists($reception, 'facilityIds') ? $reception->facilityIds() : [];
            if (empty(array_intersect($cmFacilityIds, $teleFacilityIds))
                || empty(array_intersect($cmFacilityIds, $receptionFacilityIds))) {
                throw new RuntimeException('Tele và Tiếp đón phải cùng cơ sở với CM.');
            }
        }

        if ($tele->id === $reception->id) {
            throw new InvalidArgumentException('Tele và Tiếp đón phải khác nhau.');
        }

        return DB::transaction(function () use ($lead, $actor, $tele, $reception, $reason) {
            $nextFlowNo = (int) ($lead->flows()->max('flow_no')) + 1;

            $flow = LeadFlow::create([
                'lead_id' => $lead->id,
                'flow_no' => $nextFlowNo,
                'created_by_id' => $actor->id,
                'reason' => $reason,
            ]);

            LeadFlowAssignee::create([
                'flow_id' => $flow->id,
                'user_id' => $tele->id,
                'role' => LeadFlowAssignee::ROLE_TELE,
            ]);
            LeadFlowAssignee::create([
                'flow_id' => $flow->id,
                'user_id' => $reception->id,
                'role' => LeadFlowAssignee::ROLE_RECEPTION,
            ]);

            AuditLog::record('lead_flow_created', $lead, [
                'flow_no' => $nextFlowNo,
                'auto' => false,
                'tele_user_id' => $tele->id,
                'reception_user_id' => $reception->id,
                'reason' => $reason,
            ]);

            return $flow;
        });
    }
}

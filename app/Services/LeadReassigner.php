<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BookingLog;
use App\Models\Lead;
use App\Models\LeadStatusLog;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Phase 6.28 — Đổi người tiếp đón.
 *
 * Luồng:
 *  - Team Leader (perm `lead.reassign_facility`): đổi `owner` của lead cùng cơ sở mình, chỉ khi
 *    cơ sở bật toggle `allow_lead_reassign` VÀ lead đang có booking ở trạng thái "chờ duyệt"
 *    (lead.booking_status = BOOKING_CHO_DUYET). Sale mới phải cùng cơ sở lead.
 *  - Admin hệ thống (perm `lead.reassign_any`): toàn quyền đổi `owner` / `creator` / `consultant`
 *    bất kỳ cơ sở, bất kỳ trạng thái. KHÔNG áp dụng cho Admin vận hành (DM HCM, Admin cơ sở).
 *
 * Nguyên tắc UPS: KHÔNG đụng `ups_rotation_state` — sale cũ giữ vị trí vòng, sale mới nhận hộ,
 * không tăng counter. Nguồn không chia UPS cũng đổi được.
 *
 * Sync 2 chiều: nếu lead có booking → push sang sbooking qua SbookingClient::pushReassign().
 */
class LeadReassigner
{
    public const ROLE_OWNER      = 'owner';      // Sale phụ trách (Lead.owner_id)
    public const ROLE_CREATOR    = 'creator';    // Sale tạo (Lead.imported_by)
    public const ROLE_CONSULTANT = 'consultant'; // Sale tư vấn chính (Lead.consultant_1_id)

    public const CHANNEL_CRM      = 'crm';
    public const CHANNEL_BOOKING  = 'booking';
    public const CHANNEL_SBOOKING = 'sbooking';

    private const ROLE_FIELDS = [
        self::ROLE_OWNER      => 'owner_id',
        self::ROLE_CREATOR    => 'imported_by',
        self::ROLE_CONSULTANT => 'consultant_1_id',
    ];

    public function __construct(private SbookingClient $sbooking)
    {
    }

    /**
     * Đổi người cho lead. Throw DomainException nếu guard fail.
     *
     * @return array{from:int|null, to:int, role:string, channel:string}
     */
    public function reassign(
        Lead $lead,
        User $newOwner,
        User $actor,
        string $reason,
        string $role = self::ROLE_OWNER,
        string $channel = self::CHANNEL_CRM,
    ): array {
        if (! array_key_exists($role, self::ROLE_FIELDS)) {
            throw new DomainException("Role không hợp lệ: {$role}");
        }
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('Phải nhập lý do đổi người tiếp đón.');
        }

        $isAny = $actor->hasPermission('lead.reassign_any');
        $isFac = $actor->hasPermission('lead.reassign_facility');

        if (! $isAny && ! $isFac) {
            throw new DomainException('Bạn không có quyền đổi người tiếp đón.');
        }

        // Team Leader scope: chỉ ROLE_OWNER + cơ sở bật toggle + cùng cơ sở + booking chờ duyệt.
        if (! $isAny) {
            if ($role !== self::ROLE_OWNER) {
                throw new DomainException('Chỉ Admin hệ thống mới đổi được vai trò này.');
            }
            $facilityOrg = $lead->org_unit_id;
            if ($facilityOrg === null) {
                throw new DomainException('Lead chưa gắn cơ sở — không đổi được.');
            }
            $orgUnit = $lead->orgUnit;
            if (! $orgUnit || ! $orgUnit->allow_lead_reassign) {
                throw new DomainException('Cơ sở này chưa bật quyền đổi người tiếp đón.');
            }
            $actorOrgs = $actor->memberOrgUnitIds();
            if (! in_array($facilityOrg, $actorOrgs, true)) {
                throw new DomainException('Bạn không phụ trách cơ sở của lead này.');
            }
            $newOwnerOrgs = $newOwner->memberOrgUnitIds();
            if (! in_array($facilityOrg, $newOwnerOrgs, true)) {
                throw new DomainException('Sale mới không thuộc cơ sở của lead.');
            }
            if ($lead->booking_status !== Lead::BOOKING_CHO_DUYET) {
                throw new DomainException('Chỉ đổi được khi booking ở trạng thái "chờ duyệt".');
            }
        }

        $field = self::ROLE_FIELDS[$role];
        $fromId = $lead->{$field};
        if ($fromId === $newOwner->id) {
            throw new DomainException('Sale mới trùng với sale hiện tại.');
        }

        $leadId = $lead->id;
        $newOwnerId = $newOwner->id;
        $actorId = $actor->id;

        DB::transaction(function () use ($lead, $field, $role, $fromId, $newOwnerId, $actorId, $actor, $newOwner, $reason, $channel) {
            // 1. Update lead field. Lead::updated() hook sẽ tự ghi lead_ownership_history
            //    khi field là owner_id (xem app/Models/Lead.php:514).
            $lead->{$field} = $newOwnerId;
            $lead->save();

            // 2. Với ROLE_OWNER: update sale phụ trách các booking "chờ duyệt" của lead.
            //    Bên sbooking sync qua pushReassign bên dưới.
            if ($role === self::ROLE_OWNER) {
                BookingLog::where('lead_id', $lead->id)
                    ->where('status', BookingLog::STATUS_CHO_XAC_NHAN)
                    ->update(['user_id' => $newOwnerId, 'updated_at' => now()]);
            }

            // 3. Audit + status log.
            AuditLog::record('reassign_lead', $lead, [
                'role'      => $role,
                'from'      => $fromId,
                'to'        => $newOwnerId,
                'reason'    => $reason,
                'channel'   => $channel,
                'actor_id'  => $actorId,
            ]);

            LeadStatusLog::record(
                $lead,
                'reassign_' . $role,
                $fromId !== null ? (string) $fromId : null,
                (string) $newOwnerId,
                $actorId,
            );
        });

        // 4. Sync sang sbooking cho các booking chờ duyệt (ngoài transaction — không rollback nếu fail).
        //    Fail chỉ log cảnh báo, không block CRM.
        if ($role === self::ROLE_OWNER) {
            $logs = BookingLog::where('lead_id', $leadId)
                ->whereNotNull('sbooking_booking_id')
                ->where('status', BookingLog::STATUS_CHO_XAC_NHAN)
                ->get();
            foreach ($logs as $log) {
                try {
                    $this->sbooking->pushReassign($log, $newOwner, $actor, $reason);
                } catch (\Throwable $e) {
                    Log::warning('LeadReassigner::pushReassign fail', [
                        'booking_log_id' => $log->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        return [
            'from'    => $fromId,
            'to'      => $newOwnerId,
            'role'    => $role,
            'channel' => $channel,
        ];
    }
}

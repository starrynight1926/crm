<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\BookingLog;
use App\Models\Lead;
use App\Models\LeadPhaseClosure;
use App\Models\LeadStatusLog;
use App\Services\BookingEventHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Endpoint nhận push từ lara-sbooking khi:
 *   - status: nhân viên bấm 1 trong 4 nút Khách đã tới / tới trễ / hủy / đã xong.
 *   - comment: bình luận mới trong booking.
 *   - edit: đổi giờ/phòng/dịch vụ… của booking.
 *
 * Auth: Bearer token = user.api_token (chung 2 hệ).
 * Route: POST /api/leads/{code}/booking-event  (khớp cột leads.code)
 */
class BookingEventController extends Controller
{
    public function __invoke(Request $request, string $code)
    {
        $data = $request->validate([
            'type'         => ['required', 'in:status,comment,edit,delete,validation_error,ghim'],
            'booking_ma'   => ['nullable', 'string', 'max:40'],
            'sbooking_booking_id' => ['nullable', 'integer'],
            'trang_thai_khach' => ['nullable', 'string', 'max:20'],
            'trang_thai'   => ['nullable', 'string', 'max:20'],
            'ghim'         => ['nullable', 'boolean'], // type=ghim
            'comment'      => ['nullable', 'string', 'max:2000'],
            'summary'      => ['nullable', 'string', 'max:500'], // mô tả edit (VD "Đổi giờ 09:00 → 10:30")
            'ly_do_tu_choi' => ['nullable', 'string', 'max:1000'],
            'validation_error' => ['nullable', 'string', 'max:1000'],
            'cv1_user_id'  => ['nullable', 'integer'], // id user BÊN SBOOKING (tiep_don_user_id)
            'scheduled_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'scheduled_end_at' => ['nullable', 'date_format:Y-m-d H:i:s'],
            'note'         => ['nullable', 'string'],
            'changes'      => ['nullable', 'array'], // type=edit: các field sbooking vừa đổi
        ]);

        $lead = Lead::where('code', $code)->firstOrFail();
        $actorId = auth()->id();

        // Phase C1.b rev10 2026-08-02: guard status/delete — chỉ chấp nhận callback nếu
        // sbooking_booking_id KHỚP với 1 BookingLog của lead. Tránh case sbooking booking
        // link nhầm crm_khach_ma → overwrite state của lead khác.
        if (in_array($data['type'], ['status', 'delete'], true) && ! empty($data['sbooking_booking_id'])) {
            $exists = BookingLog::where('sbooking_booking_id', $data['sbooking_booking_id'])
                ->where('lead_id', $lead->id)->exists();
            if (! $exists) {
                return response()->json([
                    'ok' => false,
                    'reason' => 'sbooking_booking_id không thuộc lead ' . $code,
                ], 409);
            }
        }

        $upsAssignment = app(BookingEventHandler::class)->handle($lead, $data, $actorId);

        return response()->json([
            'ok' => true,
            'lead_code' => $lead->code,
            'ups_assignment' => $upsAssignment,
        ]);
    }

    /**
     * 2026-08-18 — Sale tiếp đón bấm "Đã xong" bên sbooking → close phase 4 (Check-in)
     * + đồng bộ classification/checkin_status/checkin_result về lead.
     *
     * Auth: AuthByApiToken middleware (Bearer = user.api_token).
     * Payload: crm_khach_ma, ma_booking, tinh_trang_checkin, ket_qua_sau_checkin,
     *          phan_loai, hoan_tat_at, hoan_tat_by_email.
     */
    public function checkinDone(Request $request)
    {
        $data = $request->validate([
            'crm_khach_ma'         => ['required', 'string', 'max:60'],
            'ma_booking'           => ['nullable', 'string', 'max:40'],
            'tinh_trang_checkin'   => ['required', 'in:checkin,doi_lich,huy_lich'],
            'ket_qua_sau_checkin'  => ['nullable', 'in:tham_kham,tu_van,mua_hang,khong_mua,hoan_thanh,huy_lich_tao_moi'],
            'phan_loai'            => ['required', 'in:follow,booking,close'],
            'hoan_tat_at'          => ['nullable', 'date'],
            'hoan_tat_by_email'    => ['nullable', 'email'],
        ]);

        $lead = Lead::where('code', $data['crm_khach_ma'])->first();
        if (! $lead) {
            return response()->json(['ok' => false, 'reason' => 'Lead not found for crm_khach_ma'], 404);
        }

        $actor = auth()->user();
        $actorId = $actor?->id;

        DB::transaction(function () use ($lead, $data, $actor, $actorId) {
            $before = [
                'checkin_status' => $lead->checkin_status,
                'checkin_result' => $lead->checkin_result,
                'classification' => $lead->classification,
            ];
            $lead->update([
                'checkin_status' => $data['tinh_trang_checkin'],
                'checkin_result' => $data['ket_qua_sau_checkin'] ?? null,
                'classification' => $data['phan_loai'],
                'last_care_at'   => now(),
            ]);

            LeadStatusLog::record($lead, 'checkin_status', $before['checkin_status'], $data['tinh_trang_checkin'], $actorId);
            LeadStatusLog::record($lead, 'checkin_result', $before['checkin_result'], $data['ket_qua_sau_checkin'] ?? null, $actorId);
            LeadStatusLog::record($lead, 'classification', $before['classification'], $data['phan_loai'], $actorId);
            LeadStatusLog::record($lead, 'note', null,
                'Sbooking checkin-done: ' . ($data['ma_booking'] ?? '?')
                . ' · ' . (Lead::CHECKIN_STATUSES[$data['tinh_trang_checkin']] ?? '?')
                . ($data['ket_qua_sau_checkin'] ? ' · ' . (Lead::CHECKIN_RESULTS[$data['ket_qua_sau_checkin']] ?? '?') : '')
                . ($data['hoan_tat_by_email'] ? ' · by ' . $data['hoan_tat_by_email'] : ''),
                $actorId);

            // Auto-close Phase 4 (Check-in) nếu lead đang ở phase 4 và chưa closed.
            if ((int) $lead->phase === Lead::CF_PHASE_CHECKIN && $actor) {
                $alreadyClosed = LeadPhaseClosure::where('lead_id', $lead->id)
                    ->where('phase', Lead::CF_PHASE_CHECKIN)->exists();
                if (! $alreadyClosed) {
                    try {
                        $lead->closePhase(Lead::CF_PHASE_CHECKIN, $actor,
                            'Auto-close từ sbooking (Sale tiếp đón bấm Đã xong).');
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::warning('checkinDone closePhase 4 fail: ' . $e->getMessage(), ['lead' => $lead->id]);
                    }
                }
            }

            AuditLog::record('checkin_done_push', $lead, $data + ['actor_email' => $actor?->email]);
        });

        return response()->json(['ok' => true, 'lead_code' => $lead->code, 'phase' => $lead->fresh()->phase]);
    }
}

<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BookingLateLog;
use App\Models\BookingLog;
use App\Models\Lead;
use App\Models\LeadPhaseClosure;
use App\Models\LeadStatusLog;
use App\Models\SbService;
use App\Models\Service;
use App\Models\User;
use App\Support\NotificationEvents;
use Illuminate\Support\Facades\DB;

/**
 * Áp một thay đổi từ sbooking vào CRM. Dùng chung cho callback (BookingEventController)
 * và lượt kéo bù của cron (SbookingPuller), để tin bị mất vẫn được xử lý y như tin nhận ngay.
 */
class BookingEventHandler
{
    private ?array $upsAssignment = null;

    /** @return array|null sale được UPS chia khi khách check-in, trả lại cho sbooking */
    public function handle(Lead $lead, array $data, ?int $actorId = null): ?array
    {
        $this->upsAssignment = null;
        $bookingMa = $data['booking_ma'] ?? null;

        DB::transaction(function () use ($lead, $data, $bookingMa, $actorId) {
            switch ($data['type']) {
                case 'status':
                    // Ưu tiên: Đã xong > Khách hủy > Tới trễ > Đã tới > (Admin duyệt/từ chối) > Booked.
                    // 2026-09-16: thêm case tu_choi (badge đỏ "Bị từ chối") + cho_duyet + da_duyet
                    //   để badge lead phản ánh đúng trạng thái admin sbooking; trước đây tất cả rơi
                    //   default → BOOKING_BOOKED, sale không biết booking bị reject.
                    $newStatus = match (true) {
                        ($data['trang_thai'] ?? null) === 'da_xong'       => Lead::BOOKING_DA_XONG,
                        ($data['trang_thai_khach'] ?? null) === 'huy'     => Lead::BOOKING_KHACH_HUY,
                        ($data['trang_thai_khach'] ?? null) === 'toi_tre' => Lead::BOOKING_KHACH_TOI_TRE,
                        ($data['trang_thai_khach'] ?? null) === 'da_toi'  => Lead::BOOKING_KHACH_DA_TOI,
                        ($data['trang_thai'] ?? null) === 'huy'           => Lead::BOOKING_KHACH_HUY,
                        ($data['trang_thai'] ?? null) === 'tu_choi'       => Lead::BOOKING_TU_CHOI,
                        ($data['trang_thai'] ?? null) === 'cho_duyet'     => Lead::BOOKING_CHO_DUYET,
                        ($data['trang_thai'] ?? null) === 'da_duyet'      => Lead::BOOKING_BOOKED,
                        default                                            => Lead::BOOKING_BOOKED,
                    };
                    $before = $lead->booking_status;
                    $update = [
                        'booking_status' => $newStatus,
                        'booking_ma'     => $bookingMa ?: $lead->booking_ma,
                        'last_care_at'   => now(),
                    ];
                    // 2026-08-05: booking đã hoàn thành (da_xong) → auto set is_first_visit=false ("Khách quay lại"),
                    //   không cho user tick tay. Không set true trở lại (rollback booking rất hiếm).
                    if ($newStatus === Lead::BOOKING_DA_XONG && $lead->is_first_visit) {
                        $update['is_first_visit'] = false;
                    }
                    $lead->update($update);
                    LeadStatusLog::record($lead, 'booking_status', $before, $newStatus, $actorId);
                    LeadStatusLog::record($lead, 'note', null,
                        'Booking ' . ($bookingMa ?: '?') . ' — ' . (Lead::BOOKING_STATUSES[$newStatus] ?? $newStatus),
                        $actorId);
                    AuditLog::record('booking_status_push', $lead, [
                        'booking_ma' => $bookingMa,
                        'before' => $before,
                        'after' => $newStatus,
                    ]);

                    // Phase C1.b rev12 2026-08-02: khi callback đổi từ toi_tre → da_toi (user bấm lại)
                    // → xóa BookingLateLog cũ để không hiển thị "tới trễ" nữa.
                    if ($newStatus === Lead::BOOKING_KHACH_DA_TOI && ! empty($data['sbooking_booking_id'])) {
                        BookingLateLog::where('lead_id', $lead->id)
                            ->where('sbooking_booking_id', $data['sbooking_booking_id'])
                            ->delete();
                    }

                    // Phase 6.25.C — Khách checkin (da_toi) → auto-chia sale từ Sale Tiếp Đón (A→B→C→OFF)
                    // + mark sale busy + broadcast realtime để sbooking không phải F5.
                    // 2026-08-04 fix Bug U7: BỎ QUA auto-chia nếu chưa chốt UPS hôm nay ở cơ sở đó
                    // (trước đây pickGreet không check UpsDailyConfirm → chia dù chưa chốt).
                    // 2026-09-04 fix: UPS pickGreet CHỈ chạy khi nguồn chia theo UPS list VÀ chưa có owner. Trước đây cứ da_toi là chia lại,
                    //   ghi đè Sale phụ trách của SA/BA/BOD/WI/CM (lead đã có sale rõ từ đầu)
                    //   — user báo: nguồn SA Hoài Như đặt, check-in lại bị chia sang slot UPS.
                    if ($newStatus === Lead::BOOKING_KHACH_DA_TOI
                        && Lead::isUpsBasedSource($lead->source_group)
                        && empty($lead->owner_id)) {
                        // 2026-08-12: fallback resolve facility từ owner_id nếu pool_unit_id null
                        //   (lead cũ trước fix assignToOwner/manualAssign vẫn có null).
                        $facility = null;
                        if ($lead->pool_unit_id) {
                            $poolNode = \App\Models\PoolUnit::find($lead->pool_unit_id);
                            $facility = $poolNode;
                            while ($facility && $facility->kind !== 'facility') {
                                $facility = $facility->parent;
                            }
                        }
                        if (! $facility && $lead->owner_id) {
                            $orgId = \App\Models\Assignment::where('user_id', $lead->owner_id)->value('org_unit_id');
                            if ($orgId) {
                                $orgUnit = \App\Models\OrgUnit::find($orgId);
                                $ancestors = [];
                                if ($orgUnit) {
                                    foreach (array_filter(explode('/', trim($orgUnit->path, '/'))) as $seg) $ancestors[(int) $seg] = true;
                                }
                                $facility = \App\Models\PoolUnit::where('kind', 'facility')->where('is_active', true)
                                    ->whereIn('id', function ($q) use ($ancestors) {
                                        $q->select('pool_unit_id')->from('org_pool_map')->whereIn('org_unit_id', array_keys($ancestors));
                                    })->first();
                            }
                        }
                        if ($facility && \App\Models\UpsDailyConfirm::isConfirmed($facility->id, now()->toDateString())) {
                            $picked = app(\App\Services\Ups\UpsDispatcher::class)->pickGreet($facility->id);
                            if ($picked) {
                                app(\App\Services\Ups\UpsDispatcher::class)->markBusy($picked->id);
                                $lead->update(['owner_id' => $picked->id, 'pool_level' => Lead::POOL_PERSONAL, 'assigned_at' => now()]);
                                LeadStatusLog::record($lead, 'note', null,
                                    'UPS: Tự động chia cho ' . $picked->name . ' (Sale Tiếp Đón)', $actorId);
                                event(new \App\Events\UpsSaleAssigned($lead->id, $picked->id, $picked->name, $data['sbooking_booking_id'] ?? null));
                                $this->upsAssignment = [
                                    'sale_user_id' => $picked->id,
                                    'sale_name' => $picked->name,
                                    'sale_email' => $picked->email,
                                    'sbooking_user_id' => $picked->sbooking_user_id,
                                ];
                            }
                        }
                    }

                    // 2026-08-05: da_xong (khách hoàn thành dịch vụ) → auto-close phase 5 (Bán hàng) + advance phase.
                    //   Bỏ da_xong (rollback) → xóa closure phase 5 + hạ phase về 4 (Check-in).
                    if ($newStatus === Lead::BOOKING_DA_XONG) {
                        // Đảm bảo phase 4 (Check-in) đã close (khách đã tới trước khi hoàn thành).
                        LeadPhaseClosure::updateOrCreate(
                            ['lead_id' => $lead->id, 'phase' => Lead::CF_PHASE_CHECKIN],
                            ['closed_by' => $actorId ?: 1, 'closed_at' => now(), 'note' => 'Auto: sbooking mark khách đã tới (tiền đề đã xong)']
                        );
                        LeadPhaseClosure::updateOrCreate(
                            ['lead_id' => $lead->id, 'phase' => Lead::CF_PHASE_SALES],
                            ['closed_by' => $actorId ?: 1, 'closed_at' => now(), 'note' => 'Auto: sbooking mark Đã hoàn thành']
                        );
                        if ((int) $lead->phase < Lead::CF_PHASE_SALES) {
                            $lead->update(['phase' => Lead::CF_PHASE_SALES]);
                        }
                    } else {
                        // Nếu trạng thái mới không phải da_xong nhưng đã từng close phase 5 → rollback.
                        //   Chỉ rollback nếu closure trước đó là "Auto: sbooking mark Đã hoàn thành"
                        //   (không đá closure manual của user).
                        $sale = LeadPhaseClosure::where('lead_id', $lead->id)->where('phase', Lead::CF_PHASE_SALES)->first();
                        if ($sale && str_starts_with((string) $sale->note, 'Auto: sbooking mark Đã hoàn thành')) {
                            $sale->delete();
                            if ((int) $lead->phase >= Lead::CF_PHASE_SALES) {
                                $lead->update(['phase' => Lead::CF_PHASE_CHECKIN]);
                            }
                        }
                    }

                    // Phase C1.b rev5 2026-08-01: khách tới (da_toi/toi_tre) → auto-close phase 4 + đưa lead lên phase 5.
                    if (in_array($newStatus, [Lead::BOOKING_KHACH_DA_TOI, Lead::BOOKING_KHACH_TOI_TRE], true)) {
                        // Đóng phase 4 (Booking) nếu chưa.
                        LeadPhaseClosure::updateOrCreate(
                            ['lead_id' => $lead->id, 'phase' => Lead::CF_PHASE_BOOKING],
                            ['closed_by' => $actorId ?: 1, 'closed_at' => now(), 'note' => 'Auto-close khi khách tới (sbooking push)']
                        );
                        // Đóng phase 5 (Check-in) — sbooking là nguồn sự thật, khách đã tới thì check-in luôn.
                        // updateOrCreate với UPDATE khi tồn tại → note reflect trạng thái mới nhất (đúng khi user đổi da_toi ↔ toi_tre).
                        LeadPhaseClosure::updateOrCreate(
                            ['lead_id' => $lead->id, 'phase' => Lead::CF_PHASE_CHECKIN],
                            ['closed_by' => $actorId ?: 1, 'closed_at' => now(),
                             'note' => $newStatus === Lead::BOOKING_KHACH_TOI_TRE ? 'Auto: sbooking mark khách tới trễ' : 'Auto: sbooking mark khách đã tới']
                        );
                        if ((int) $lead->phase < Lead::CF_PHASE_CHECKIN) {
                            $lead->update(['phase' => Lead::CF_PHASE_CHECKIN]);
                        }

                        // Ghi log tới trễ nếu toi_tre.
                        if ($newStatus === Lead::BOOKING_KHACH_TOI_TRE && ! empty($data['sbooking_booking_id'])) {
                            $bl = BookingLog::where('sbooking_booking_id', $data['sbooking_booking_id'])
                                ->where('lead_id', $lead->id)->first();
                            if ($bl) {
                                $expected = $bl->scheduled_at;
                                $arrived = now();
                                $lateMin = $expected ? max(0, (int) $expected->diffInMinutes($arrived, false)) : null;
                                BookingLateLog::create([
                                    'booking_log_id' => $bl->id,
                                    'lead_id' => $lead->id,
                                    'sbooking_booking_id' => $bl->sbooking_booking_id,
                                    'sbooking_booking_ma' => $bl->sbooking_booking_ma,
                                    'expected_at' => $expected,
                                    'arrived_at' => $arrived,
                                    'late_minutes' => $lateMin,
                                    // Phase C1.b rev8: callback từ sbooking → nhãn "Admin vận hành (sbooking)" thay vì tên user push (chỉ là kênh truyền).
                                    'marked_by' => 'Admin vận hành (sbooking)',
                                    'note' => 'Sbooking mark khách tới trễ' . ($lateMin !== null ? " ({$lateMin} phút)" : ''),
                                ]);
                            }
                        }
                    }

                    // Phase C1.b 2026-08-01 + rev11 2026-08-02: cập nhật BookingLog theo trang_thai (Admin duyệt)
                    // hoặc trang_thai_khach (Check-in). Ưu tiên trang_thai_khach nếu có (đến/trễ = đã duyệt xong).
                    if (! empty($data['sbooking_booking_id'])) {
                        $bl = BookingLog::where('sbooking_booking_id', $data['sbooking_booking_id'])
                            ->where('lead_id', $lead->id)->first();
                        if ($bl) {
                            $trangThai = $data['trang_thai'] ?? null;
                            $unsent = $bl->hasUnsentChanges();
                            // CRM vừa hủy mà lệnh hủy chưa tới sbooking → giữ hủy, cron gửi lại sau.
                            if ($unsent && $bl->sync_status === 'canceled') break;
                            $update = [
                                'sync_status' => BookingLog::syncStatusFromSbooking($trangThai, $data['trang_thai_khach'] ?? null) ?? $bl->sync_status,
                                'sync_error' => in_array($trangThai, ['tu_choi', 'huy'], true) ? ($data['ly_do_tu_choi'] ?? 'Sbooking đã hủy') : null,
                                'synced_at' => $unsent ? null : now(),
                            ];
                            if ($trangThai === 'da_duyet') {
                                $update['status'] = BookingLog::STATUS_DA_XAC_NHAN;
                            }
                            $bl->update($update);

                            // Admin sbooking đổi giờ/ghi chú/sale lúc duyệt → nhận về.
                            $fields = ['ghi_chu' => $data['note'] ?? null, 'tiep_don_user_id' => $data['cv1_user_id'] ?? null];
                            if (! empty($data['scheduled_at'])) {
                                $fields += ['ngay_dat' => substr($data['scheduled_at'], 0, 10), 'gio_thuc_hien' => substr($data['scheduled_at'], 11)];
                            }
                            if (! empty($data['scheduled_end_at'])) {
                                $fields['gio_ket_thuc'] = substr($data['scheduled_end_at'], 11);
                            }
                            $this->applyFields($bl, $fields);
                        }
                    }
                    break;

                case 'ghim':
                    BookingLog::where('sbooking_booking_id', $data['sbooking_booking_id'] ?? 0)->where('lead_id', $lead->id)
                        ->update(['sbooking_ghim' => (bool) ($data['ghim'] ?? false)]);
                    break;

                case 'validation_error':
                    // Admin sbooking bấm Duyệt nhưng capacity/KTV check chặn → mark BookingLog failed
                    // để user SCRM thấy lỗi ngay trên card booking, tự sửa (đổi bác sĩ/khung giờ).
                    if (! empty($data['sbooking_booking_id'])) {
                        $bl = BookingLog::where('sbooking_booking_id', $data['sbooking_booking_id'])
                            ->where('lead_id', $lead->id)->first();
                        if ($bl) {
                            $bl->update([
                                'sync_status' => 'failed',
                                'sync_error' => $data['validation_error'] ?? 'Sbooking từ chối duyệt (không rõ lý do).',
                                'synced_at' => now(),
                            ]);
                            LeadStatusLog::record($lead, 'note',
                                null,
                                'Booking ' . ($bookingMa ?: '?') . ' — Sbooking từ chối duyệt: ' . ($data['validation_error'] ?? ''),
                                $actorId);
                        }
                    }
                    break;

                case 'comment':
                    $content = trim((string) ($data['comment'] ?? ''));
                    // Phase C1.f 2026-08-02: lưu vào booking_log_comments (source=sbooking) để thread 2 chiều.
                    if ($content !== '' && ! empty($data['sbooking_booking_id'])) {
                        $bl = BookingLog::where('sbooking_booking_id', $data['sbooking_booking_id'])
                            ->where('lead_id', $lead->id)->first();
                        if ($bl) {
                            $sbookingUserName = null;
                            $sbookingUserId = $data['sbooking_user_id'] ?? null;
                            if ($sbookingUserId) {
                                $sbookingUserName = \App\Models\SbUser::where('sbooking_id', $sbookingUserId)->value('ten');
                            }
                            \App\Models\BookingLogComment::create([
                                'booking_log_id' => $bl->id,
                                'lead_id' => $lead->id,
                                'source' => 'sbooking',
                                'user_id' => null,
                                'sbooking_user_id' => $sbookingUserId,
                                'user_name' => $sbookingUserName ?? 'Admin sbooking',
                                'content' => $content,
                            ]);
                        }
                    }
                    $note = 'Bình luận Booking ' . ($bookingMa ?: '?') . ': ' . $content;
                    LeadStatusLog::record($lead, 'note', null, $note, $actorId);
                    $lead->update(['last_care_at' => now()]);
                    AuditLog::record('booking_comment_push', $lead, ['booking_ma' => $bookingMa]);
                    break;

                case 'edit':
                    // Phase C1.e.2 (2026-08-02) — apply structured changes vào booking_log.
                    if (! empty($data['sbooking_booking_id']) && ! empty($data['changes']) && is_array($data['changes'])) {
                        $bl = BookingLog::where('sbooking_booking_id', $data['sbooking_booking_id'])
                            ->where('lead_id', $lead->id)->first();
                        if ($bl) {
                            $this->applyFields($bl, $data['changes']);
                        }
                    }
                    $note = 'Booking ' . ($bookingMa ?: '?') . ' đã đổi: ' . ($data['summary'] ?? 'không mô tả');
                    LeadStatusLog::record($lead, 'note', null, $note, $actorId);
                    $lead->update(['last_care_at' => now()]);
                    AuditLog::record('booking_edit_push', $lead, ['booking_ma' => $bookingMa, 'summary' => $data['summary'] ?? null]);
                    break;

                case 'delete':
                    // Phase C1.b rev4 2026-08-01: Admin sbooking xóa booking → mark log deleted.
                    if (! empty($data['sbooking_booking_id'])) {
                        $bl = BookingLog::where('sbooking_booking_id', $data['sbooking_booking_id'])
                            ->where('lead_id', $lead->id)->first();
                        if ($bl) {
                            $bl->update([
                                'sync_status' => 'deleted',
                                'sync_error' => 'Admin sbooking đã xóa booking',
                                'synced_at' => now(),
                            ]);
                        }
                    }
                    $note = 'Booking ' . ($bookingMa ?: '?') . ' đã bị Admin sbooking xóa.';
                    LeadStatusLog::record($lead, 'note', null, $note, $actorId);
                    AuditLog::record('booking_delete_push', $lead, ['booking_ma' => $bookingMa]);
                    break;
            }
        });

        $this->dispatchNotification($lead, $data, $bookingMa, $actorId);

        // 2026-08-04 fix delay: broadcast để lead-form Livewire auto-refresh, không cần F5.
        event(new \App\Events\BookingStatusSynced(
            $lead->id,
            $data['sbooking_booking_id'] ?? null,
            $data['type'] ?? null,
            $lead->fresh()->booking_status,
        ));

        return $this->upsAssignment;
    }

    /**
     * Chép field của booking bên sbooking (tên cột sbooking) vào BookingLog; key không có thì giữ nguyên.
     * Bỏ qua khi CRM còn thay đổi chưa gửi được (kẻo đè mất), và với combo 41: 1 bản ghi CRM ứng với
     * 2 booking sbooking nên giờ/dịch vụ không khớp từng cái.
     */
    public function applyFields(BookingLog $bl, array $f): bool
    {
        if ($bl->hasUnsentChanges() || (int) $bl->sb_dich_vu_id === BookingLog::COMBO_SB_DICH_VU_ID) return false;

        $update = [];
        if (trim((string) ($f['ghi_chu'] ?? '')) !== '') $update['note'] = $f['ghi_chu'];
        if (! empty($f['ngay_dat']) && ! empty($f['gio_thuc_hien'])) {
            $update['scheduled_at'] = $f['ngay_dat'] . ' ' . substr($f['gio_thuc_hien'], 0, 8);
        }
        if (! empty($f['gio_ket_thuc'])
            && substr($f['gio_ket_thuc'], 0, 5) !== $bl->scheduled_end_at?->format('H:i')) {
            $update['scheduled_end_at'] = substr($f['gio_ket_thuc'], 0, 8);
        }
        foreach (['phong_id' => 'sb_phong_id', 'khung_gio_id' => 'sb_khung_gio_id'] as $from => $to) {
            if (! empty($f[$from])) $update[$to] = (int) $f[$from];
        }
        // Bác sĩ / hỗ trợ: null nghĩa là sbooking đã bỏ chọn.
        foreach (['bac_si_id' => 'sb_bac_si_id', 'ho_tro_id' => 'sb_ho_tro_id'] as $from => $to) {
            if (array_key_exists($from, $f)) $update[$to] = $f[$from] ? (int) $f[$from] : null;
        }
        foreach (['ket_hop_medical', 'co_tu_van', 'co_kham_cls'] as $k) {
            if (isset($f[$k])) $update[$k] = (bool) $f[$k];
        }
        if (! empty($f['dich_vu_id']) && (int) $f['dich_vu_id'] !== (int) $bl->sb_dich_vu_id) {
            $update['sb_dich_vu_id'] = (int) $f['dich_vu_id'];
            $ten = SbService::where('sbooking_id', $f['dich_vu_id'])->value('ten');
            $update['service_id'] = $ten ? Service::where('name', $ten)->value('id') : null;
        }

        $bl->fill($update);
        $changed = $bl->isDirty();
        $bl->save();

        return $this->applyGreeter($bl, $f['tiep_don_user_id'] ?? null) || $changed;
    }

    /**
     * Người tiếp đón sbooking → CV1. Nguồn chia UPS: theo sbooking. Nguồn tự có: CV1 là chủ khách,
     * chỉ điền khi còn trống (sbooking có thể chọn người cơ sở khác đón hộ).
     */
    private function applyGreeter(BookingLog $bl, mixed $sbUserId): bool
    {
        $sale = $sbUserId ? User::where('sbooking_user_id', $sbUserId)->first() : null;
        if (! $sale) return false;
        $current = $bl->consultants()->wherePivot('position', 1)->value('users.id');
        if ((int) $current === $sale->id) return false;
        if ($current && ! Lead::isUpsBasedSource($bl->lead?->source_group)) return false;
        $bl->setGreeter($sale);

        return true;
    }

    protected function dispatchNotification(Lead $lead, array $data, ?string $bookingMa, ?int $actorId): void
    {
        // Lỗi duyệt hiện ngay trên thẻ booking, ghim chỉ để chặn tự hủy: không có mẫu thông báo riêng.
        if (in_array($data['type'], ['validation_error', 'ghim'], true)) return;

        // 2026-09-04: type=status + trang_thai=tu_choi → notification riêng đỏ, đính kèm lý do.
        $isRejected = ($data['type'] ?? null) === 'status' && ($data['trang_thai'] ?? null) === 'tu_choi';

        [$eventKey, $tieuDe, $noiDung] = match ($data['type']) {
            'status'  => $isRejected ? [
                NotificationEvents::BOOKING_STATUS_CHANGED,
                '❌ Booking bị TỪ CHỐI',
                $lead->name.($bookingMa ? " ($bookingMa)" : '').' — Lý do: '.trim((string) ($data['ly_do_tu_choi'] ?? 'Admin sbooking không nêu lý do')),
            ] : [
                NotificationEvents::BOOKING_STATUS_CHANGED,
                'Booking đổi trạng thái',
                $lead->name.' — '.(Lead::BOOKING_STATUSES[$lead->fresh()->booking_status] ?? $lead->booking_status).($bookingMa ? " ($bookingMa)" : ''),
            ],
            'comment' => [
                NotificationEvents::BOOKING_NOTE_ADDED,
                'Booking có ghi chú mới',
                $lead->name.' — '.\Illuminate\Support\Str::limit(trim((string) ($data['comment'] ?? '')), 100),
            ],
            'edit'    => [
                NotificationEvents::BOOKING_RESCHEDULED,
                'Booking đổi lịch',
                $lead->name.' — '.($data['summary'] ?? 'không mô tả'),
            ],
            'delete'  => [
                NotificationEvents::BOOKING_STATUS_CHANGED,
                'Booking bị xóa',
                $lead->name.' — Admin sbooking đã xóa booking'.($bookingMa ? " ($bookingMa)" : ''),
            ],
        };

        $payload = [
            'tieu_de'    => $tieuDe,
            'noi_dung'   => $noiDung,
            'link'       => '/leads/'.$lead->id,
            'lead_id'    => $lead->id,
            'booking_ma' => $bookingMa,
        ];

        $dispatcher = app(NotificationDispatcher::class);
        if ($lead->owner_id && $lead->owner_id !== $actorId) {
            $dispatcher->send($eventKey, [$lead->owner_id], $payload);
        }
        $dispatcher->sendToRoles($eventKey, $payload, [
            'owner_id'    => $lead->owner_id,
            'org_unit_id' => $lead->org_unit_id,
        ]);
    }
}

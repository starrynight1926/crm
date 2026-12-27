<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Lệnh thu hồi lead chạy theo cron phải dùng ngưỡng thật và tôn trọng Cài đặt Vận hành. */
class RecallScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function lead(OrgUnit $org, int $phutTruoc): Lead
    {
        $lead = Lead::create([
            'name' => 'KH', 'phone' => '0902' . random_int(100000, 999999), 'source_group' => Lead::SOURCE_MKT,
            'org_unit_id' => $org->id, 'owner_id' => User::factory()->create()->id, 'received_date' => now(),
        ]);
        $lead->forceFill([
            'pool_level' => Lead::POOL_PERSONAL, 'pipeline_phase' => Lead::PHASE_BOOKING,
            'assigned_at' => now()->subMinutes($phutTruoc), 'last_care_at' => null, 'skip_recall' => false,
        ])->save();

        return $lead;
    }

    /** Chạy đúng câu lệnh đã khai trong routes/console.php. */
    private function chayTheoLich(string $ten): void
    {
        $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains($e->command, $ten));
        $this->artisan(substr($event->command, strpos($event->command, $ten)))->assertExitCode(0);
    }

    public function test_lead_moi_chia_vai_gio_khong_bi_thu_hoi(): void
    {
        $org = OrgUnit::createNode(['name' => 'T', 'code' => 't']);
        $moi = $this->lead($org, 23 * 60);
        $cu = $this->lead($org, 25 * 60);

        $this->chayTheoLich('leads:recall-by-columns');

        $this->assertSame(Lead::POOL_PERSONAL, $moi->refresh()->pool_level);
        $this->assertSame(Lead::POOL_TEAM, $cu->refresh()->pool_level);
    }

    public function test_thu_hoi_hcm_theo_cai_dat_van_hanh(): void
    {
        $hcm = OrgUnit::createNode(['name' => 'HCM', 'code' => 'branch-hcm']);
        $team = OrgUnit::createNode(['name' => 'Booking', 'code' => 'team-a-booking'], $hcm);
        $lead = $this->lead($team, 2 * 1440 + 60);

        AppSetting::set('idle_booking_recall_enabled', '0');
        $this->chayTheoLich('leads:recall-idle-booking-hcm');
        $this->assertSame(Lead::POOL_PERSONAL, $lead->refresh()->pool_level);

        AppSetting::set('idle_booking_recall_enabled', '1');
        AppSetting::set('idle_booking_recall_days', '3');
        $this->chayTheoLich('leads:recall-idle-booking-hcm');
        $this->assertSame(Lead::POOL_PERSONAL, $lead->refresh()->pool_level);

        AppSetting::set('idle_booking_recall_days', '2');
        $this->chayTheoLich('leads:recall-idle-booking-hcm');
        $this->assertSame(Lead::POOL_TEAM, $lead->refresh()->pool_level);
    }
}

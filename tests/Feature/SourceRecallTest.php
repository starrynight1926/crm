<?php

namespace Tests\Feature;

use App\Models\BookingLog;
use App\Models\CallLog;
use App\Models\CustomField;
use App\Models\Lead;
use App\Models\LeadDistributionLog;
use App\Models\OrgUnit;
use App\Models\PoolUnit;
use App\Models\SourceFlow;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Một lệnh thu hồi duy nhất, theo luật từng nguồn trong source_flows. */
class SourceRecallTest extends TestCase
{
    use RefreshDatabase;

    private const NGAY = 1440;

    private OrgUnit $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->org = OrgUnit::createNode(['name' => 'T', 'code' => 't']);
        $kho = PoolUnit::createNode(['name' => 'CS', 'code' => 'cs-t', 'kind' => 'facility', 'is_active' => true]);
        DB::table('org_pool_map')->insert(['org_unit_id' => $this->org->id, 'pool_unit_id' => $kho->id]);
    }

    private function lead(string $source, int $phutTruoc, array $attrs = []): Lead
    {
        $lead = Lead::create([
            'name' => 'KH', 'phone' => '0902' . random_int(100000, 999999), 'source_group' => $source,
            'org_unit_id' => $this->org->id, 'owner_id' => User::factory()->create()->id, 'received_date' => now(),
        ]);
        $lead->forceFill($attrs + [
            'pool_level' => Lead::POOL_PERSONAL, 'assigned_at' => now()->subMinutes($phutTruoc),
        ])->save();

        return $lead;
    }

    private function goi(Lead $lead, int $phutTruoc): void
    {
        $call = CallLog::create([
            'lead_id' => $lead->id, 'user_id' => $lead->owner_id, 'called_at' => now(), 'status' => CallLog::STATUS_THANH_CONG,
        ]);
        DB::table('call_logs')->where('id', $call->id)->update(['created_at' => now()->subMinutes($phutTruoc)]);
    }

    private function biThuHoi(Lead $lead, bool $fast = false): bool
    {
        $this->artisan('leads:recall', $fast ? ['--fast' => true] : [])->assertSuccessful();

        return $lead->refresh()->owner_id === null;
    }

    public function test_nguon_ba_chua_goi_qua_1_ngay(): void
    {
        $moi = $this->lead('ba', self::NGAY - 60);
        $cu = $this->lead('ba', self::NGAY + 60);

        $this->assertTrue($this->biThuHoi($cu, fast: true));
        $this->assertSame(Lead::POOL_TEAM, $cu->pool_level);
        $this->assertNotNull($moi->refresh()->owner_id);
        $this->assertSame(1, LeadDistributionLog::where('lead_id', $cu->id)
            ->where('action', LeadDistributionLog::ACTION_RECALL)->where('reason', 'Nhận khách mà chưa gọi quá 1 ngày')->count());
    }

    public function test_mkt_chua_goi_qua_10_phut(): void
    {
        $this->assertFalse($this->biThuHoi($this->lead('mkt', 8), fast: true));
        $this->assertTrue($this->biThuHoi($this->lead('mkt', 12), fast: true));
    }

    public function test_mkt_goi_roi_thi_tinh_tu_cuoc_goi_cuoi(): void
    {
        $vuaGoi = $this->lead('mkt', 5 * self::NGAY);
        $this->goi($vuaGoi, 60);
        $goiLau = $this->lead('mkt', 5 * self::NGAY);
        $this->goi($goiLau, 4 * self::NGAY);

        $this->assertTrue($this->biThuHoi($goiLau));
        $this->assertNotNull($vuaGoi->refresh()->owner_id);
    }

    public function test_thieu_phan_loai_qua_3_ngay(): void
    {
        CustomField::create(['key' => 'phan_loai', 'label' => 'Phân loại', 'type' => 'text', 'active' => true, 'status' => CustomField::STATUS_ACTIVE]);
        $thieu = $this->lead('ba', 3 * self::NGAY + 60);
        $this->goi($thieu, 60);
        $du = $this->lead('ba', 3 * self::NGAY + 60);
        $this->goi($du, 60);
        $du->customValues()->create(['custom_field_id' => CustomField::firstWhere('key', 'phan_loai')->id, 'value' => 'Nóng']);

        $this->assertTrue($this->biThuHoi($thieu));
        $this->assertNotNull($du->refresh()->owner_id);
    }

    public static function nguonKhongThuHoi(): array
    {
        return [['sa'], ['bod'], ['wi'], ['hl']];
    }

    #[DataProvider('nguonKhongThuHoi')]
    public function test_nguon_tat_thu_hoi_thi_khong_bao_gio_bi_thu(string $source): void
    {
        $lead = $this->lead($source, 60 * self::NGAY, ['recall_at' => now()->subDay()]);

        $this->assertFalse($this->biThuHoi($lead));
    }

    public static function dienMien(): array
    {
        return [
            'lịch chờ duyệt' => [['booking_status' => Lead::BOOKING_CHO_DUYET]],
            'hẹn lại' => [['booking_status' => Lead::BOOKING_RESCHEDULED]],
            'tick không thu hồi' => [['skip_recall' => true]],
            'chia vĩnh viễn' => [['is_permanent_assignment' => true]],
        ];
    }

    #[DataProvider('dienMien')]
    public function test_dien_mien_thu_hoi(array $attrs): void
    {
        $lead = $this->lead('mkt', 60 * self::NGAY, $attrs + ['recall_at' => now()->subDay()]);

        $this->assertFalse($this->biThuHoi($lead));
    }

    public function test_da_dat_lich_chi_thu_sau_30_ngay_voi_mkt(): void
    {
        $bk = ['booking_status' => Lead::BOOKING_BOOKED];

        $this->assertFalse($this->biThuHoi($this->lead('mkt', 29 * self::NGAY, $bk)));
        $this->assertFalse($this->biThuHoi($this->lead('ba', 60 * self::NGAY, $bk)));
        $this->assertTrue($this->biThuHoi($this->lead('mkt', 31 * self::NGAY, $bk)));
    }

    public function test_han_rieng_luc_chia_tay_theo_dieu_kien_cua_phong(): void
    {
        $lead = $this->lead('ba', 60, ['recall_at' => now()->subMinute(), 'last_care_at' => now()]);
        DB::table('recall_policies')->insert(['org_unit_id' => $this->org->id, 'recall_conditions' => '["no_activity"]', 'allow_permanent_assignment' => true]);
        $this->assertFalse($this->biThuHoi($lead));

        DB::table('recall_policies')->delete();
        $this->assertTrue($this->biThuHoi($lead));
        $this->assertNull($lead->recall_at);
    }

    public function test_dry_run_khong_doi_gi(): void
    {
        $lead = $this->lead('ba', 2 * self::NGAY);

        $this->artisan('leads:recall', ['--dry-run' => true])->expectsOutputToContain('Sẽ thu hồi 1 khách')->assertSuccessful();
        $this->assertNotNull($lead->refresh()->owner_id);
    }

    public function test_doi_cau_hinh_la_lenh_chay_theo_ngay(): void
    {
        $lead = $this->lead('sa', 3 * 60);
        $this->assertFalse($this->biThuHoi($lead));

        SourceFlow::for('sa')->update(['recall_enabled' => true, 'recall_no_call' => 120]);
        $this->assertTrue($this->biThuHoi($lead));
    }

    public function test_lich_chay_goi_dung_lenh(): void
    {
        $lenh = collect(app(Schedule::class)->events())->map(fn ($e) => $e->expression . ' ' . $e->command)
            ->filter(fn ($c) => str_contains($c, 'recall'))->values();

        $this->assertCount(2, $lenh);
        $this->assertTrue($lenh->contains(fn ($c) => str_starts_with($c, '* * * * *') && str_ends_with($c, 'leads:recall --fast')));
        $this->assertTrue($lenh->contains(fn ($c) => str_starts_with($c, '*/10 * * * *') && str_ends_with($c, 'leads:recall')));
    }
}

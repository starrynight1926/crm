<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\Permission;
use App\Models\PoolUnit;
use App\Models\Role;
use App\Models\UpsDailyConfirm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Thu hồi phải hỏi thu về kho nào, và chỉ cho chọn kho trong địa điểm của người bấm. */
class RecallDialogTest extends TestCase
{
    use RefreshDatabase;

    private OrgUnit $root;
    private OrgUnit $orgHcm;
    private OrgUnit $orgHn;
    private PoolUnit $hcm;
    private PoolUnit $cs207;
    private PoolUnit $cs137;
    private PoolUnit $csHn;
    private Role $dm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = OrgUnit::createNode(['name' => 'Cty', 'code' => 'x-root']);
        $this->orgHcm = OrgUnit::createNode(['name' => 'HCM', 'code' => 'x-hcm'], $this->root);
        $this->orgHn = OrgUnit::createNode(['name' => 'HN', 'code' => 'x-hn'], $this->root);

        $cty = PoolUnit::createNode(['name' => 'Cty', 'code' => 'x-cty', 'kind' => 'company', 'is_active' => true]);
        $this->hcm = PoolUnit::createNode(['name' => 'Hồ Chí Minh', 'code' => 'x-b-hcm', 'kind' => 'branch', 'is_active' => true], $cty);
        $this->cs207 = PoolUnit::createNode(['name' => 'CS 207', 'code' => 'x-207', 'kind' => 'facility', 'is_active' => true], $this->hcm);
        $this->cs137 = PoolUnit::createNode(['name' => 'CS 137', 'code' => 'x-137', 'kind' => 'facility', 'is_active' => true], $this->hcm);
        PoolUnit::createNode(['name' => 'CS đã đóng', 'code' => 'x-off', 'kind' => 'facility', 'is_active' => false], $this->hcm);
        $hn = PoolUnit::createNode(['name' => 'Hà Nội', 'code' => 'x-b-hn', 'kind' => 'branch', 'is_active' => true], $cty);
        $this->csHn = PoolUnit::createNode(['name' => 'CS 59', 'code' => 'x-59', 'kind' => 'facility', 'is_active' => true], $hn);

        // Như dữ liệu thật: 137 chưa gắn phòng ban nào.
        foreach ([[$this->orgHcm, $this->hcm], [$this->orgHcm, $this->cs207], [$this->orgHn, $hn], [$this->orgHn, $this->csHn]] as [$o, $p]) {
            DB::table('org_pool_map')->insert(['org_unit_id' => $o->id, 'pool_unit_id' => $p->id]);
        }

        $this->dm = Role::create(['name' => 'DM thử', 'slug' => 'dm-thu']);
        foreach (['lead.recall', 'lead.view_team_pool', 'lead.view_pool', 'lead.view_self_owned'] as $key) {
            $this->dm->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['name' => $key, 'group' => 'lead']));
        }
    }

    private function user(OrgUnit $org): User
    {
        $u = User::factory()->create();
        Assignment::create(['user_id' => $u->id, 'org_unit_id' => $org->id, 'role_id' => $this->dm->id, 'data_scope' => Assignment::SCOPE_TEAM]);

        return $u;
    }

    private function lead(OrgUnit $org, ?PoolUnit $pool): Lead
    {
        $lead = Lead::create(['name' => 'Khách', 'phone' => '09' . random_int(10000000, 99999999), 'source_group' => 'ba', 'received_date' => now()]);
        $lead->forceFill([
            'org_unit_id' => $org->id, 'pool_unit_id' => $pool?->id, 'owner_id' => User::factory()->create()->id,
            'pool_level' => Lead::POOL_PERSONAL, 'assigned_at' => now(),
        ])->save();

        return $lead;
    }

    public function test_dm_hcm_chon_duoc_207_hoac_137(): void
    {
        $dm = $this->user($this->orgHcm);
        $lead = $this->lead($this->orgHcm, $this->cs207);

        Livewire::actingAs($dm)->test('leads.recall-dialog')->call('open', [$lead->id])
            ->assertSet('target', (string) $this->cs207->id)
            ->assertSee('CS 207')->assertSee('CS 137')
            ->assertDontSee('CS 59')->assertDontSee('CS đã đóng')->assertDontSee('Kho công ty')
            ->set('target', (string) $this->cs137->id)->call('confirm')
            ->assertDispatched('leads-recalled', message: 'Đã thu hồi Khách về kho cơ sở CS 137.')
            ->assertSet('ids', []);

        $lead->refresh();
        $this->assertNull($lead->owner_id);
        $this->assertSame($this->cs137->id, $lead->pool_unit_id);
        $this->assertTrue(Lead::visibleTo($dm)->whereKey($lead->id)->exists());
    }

    public function test_khong_chon_kho_ngoai_dia_diem_va_khach_ngoai_pham_vi(): void
    {
        $dm = $this->user($this->orgHcm);
        $lead = $this->lead($this->orgHcm, null);
        $khachHn = $this->lead($this->orgHn, $this->csHn);

        foreach (['', 'common', (string) $this->csHn->id] as $sai) {
            Livewire::actingAs($dm)->test('leads.recall-dialog')->call('open', [$lead->id])
                ->set('target', $sai)->call('confirm')->assertHasErrors('target');
        }
        $this->assertNotNull($lead->refresh()->owner_id);

        Livewire::actingAs($dm)->test('leads.recall-dialog')->call('open', [$khachHn->id])
            ->set('target', (string) $this->cs207->id)->call('confirm');
        $this->assertNotNull($khachHn->refresh()->owner_id);
    }

    public function test_nguoi_xem_ca_cong_ty_chuyen_sang_dia_diem_khac(): void
    {
        $sep = $this->user($this->root);
        [$a, $b] = [$this->lead($this->orgHn, $this->csHn), $this->lead($this->orgHn, $this->csHn)];

        Livewire::actingAs($sep)->test('leads.recall-dialog')->call('open', [$a->id])
            ->assertSee('Kho công ty')->set('target', (string) $this->cs137->id)->call('confirm');
        $this->assertSame($this->orgHcm->id, $a->refresh()->org_unit_id);
        $this->assertTrue(Lead::visibleTo($this->user($this->orgHcm))->whereKey($a->id)->exists());

        Livewire::actingAs($sep)->test('leads.recall-dialog')->call('open', [$b->id])->set('target', 'common')->call('confirm');
        $this->assertSame(Lead::POOL_COMMON, $b->refresh()->pool_level);
        $this->assertTrue(Lead::visibleTo($sep)->whereKey($b->id)->exists());
        $this->assertFalse(Lead::visibleTo($this->user($this->orgHcm))->whereKey($b->id)->exists());
    }

    public function test_khach_khoa_goi_lai_sau_va_nguoi_khong_co_quyen(): void
    {
        $dm = $this->user($this->orgHcm);
        $khoa = $this->lead($this->orgHcm, $this->cs207);
        $khoa->forceFill(['classification' => 'goi_lai_sau', 'recall_at' => now()->addHours(5)])->save();
        $thuong = $this->lead($this->orgHcm, $this->cs207);

        Livewire::actingAs($dm)->test('leads.recall-dialog')->call('open', [$khoa->id, $thuong->id])
            ->set('target', (string) $this->cs207->id)->call('confirm');
        $this->assertNotNull($khoa->refresh()->owner_id);
        $this->assertNull($thuong->refresh()->owner_id);

        Livewire::actingAs(User::factory()->create())->test('leads.recall-dialog')->call('open', [$khoa->id])->assertForbidden();
    }

    public function test_chia_ve_kho_chi_trong_dia_diem_cua_nguoi_bam(): void
    {
        foreach (['lead.view', 'lead.distribute'] as $key) {
            $this->dm->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key, 'group' => 'lead']));
        }
        $dm = $this->user($this->orgHcm);
        UpsDailyConfirm::create(['facility_pool_unit_id' => $this->cs207->id, 'work_date' => now()->toDateString(), 'confirmed_by' => $dm->id, 'confirmed_at' => now()]);
        $leads = collect(range(1, 3))->map(function () {
            $lead = $this->lead($this->orgHcm, $this->cs207);
            $lead->forceFill(['owner_id' => null, 'pool_level' => Lead::POOL_TEAM])->save();

            return $lead;
        });
        $ids = $leads->pluck('id')->map(fn ($id) => (string) $id)->all();

        $man = fn () => Livewire::actingAs($dm)->test('distribution.lead-pools')->set('tab', 'facility');

        $man()->call('startPool', $leads[0]->id)
            ->assertSee('CS 137')->assertDontSeeHtml('>CS 59<')->assertDontSeeHtml('value="common"');
        $man()->set('selected', $ids)->set('bulkMode', 'pool')
            ->assertSee('CS 137')->assertDontSeeHtml('>CS 59<')->assertDontSeeHtml('value="common"');

        // Gửi thẳng kho ngoài phạm vi cũng bị chặn.
        foreach (['', 'common', (string) $this->csHn->id] as $sai) {
            $man()->call('startPool', $leads[0]->id)->set('poolOrgId', $sai)->call('confirmPool')->assertHasErrors('poolOrgId');
            $man()->set('selected', $ids)->set('bulkMode', 'pool')->set('bulkOrgId', $sai)->call('bulkPool')->assertHasErrors('bulkOrgId');
        }
        $this->assertSame(3, Lead::where('pool_unit_id', $this->cs207->id)->count());

        $man()->call('startPool', $leads[0]->id)->set('poolOrgId', (string) $this->cs137->id)->call('confirmPool')->assertHasNoErrors();
        $this->assertSame($this->cs137->id, $leads[0]->refresh()->pool_unit_id);

        $man()->set('selected', array_slice($ids, 1))->set('bulkMode', 'pool')->set('bulkOrgId', (string) $this->cs137->id)->call('bulkPool')
            ->assertHasNoErrors()->assertSee('Đã chuyển 2 lead về kho cơ sở CS 137.');
        $this->assertSame(3, Lead::where('pool_unit_id', $this->cs137->id)->count());
    }
}

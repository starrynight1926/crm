<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Ô tìm ở Kho lead và bảng khách (Tất cả / Tele / Tiếp đón) ở Dashboard. */
class CustomerSearchTest extends TestCase
{
    use RefreshDatabase;

    private OrgUnit $org;
    private OrgUnit $other;

    protected function setUp(): void
    {
        parent::setUp();
        $root = OrgUnit::createNode(['name' => 'Cty', 'code' => 'x-root']);
        $this->org = OrgUnit::createNode(['name' => 'HCM', 'code' => 'x-hcm'], $root);
        $this->other = OrgUnit::createNode(['name' => 'HN', 'code' => 'x-hn'], $root);
    }

    private function user(array $perms, string $scope): User
    {
        $role = Role::create(['name' => 'R' . uniqid(), 'slug' => 'r-' . uniqid()]);
        foreach ($perms as $key) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['name' => $key, 'group' => 'lead']));
        }
        $u = User::factory()->create();
        Assignment::create(['user_id' => $u->id, 'org_unit_id' => $this->org->id, 'role_id' => $role->id, 'data_scope' => $scope]);

        return $u;
    }

    private function lead(string $name, string $phone, User $owner, string $phase, OrgUnit $org, int $daysAgo = 0): Lead
    {
        $lead = Lead::create(['name' => $name, 'phone' => $phone, 'source_group' => 'mkt', 'received_date' => now()->subDays($daysAgo)]);
        $lead->forceFill(['owner_id' => $owner->id, 'org_unit_id' => $org->id, 'pool_level' => Lead::POOL_PERSONAL, 'pipeline_phase' => $phase])->saveQuietly();

        return $lead;
    }

    public function test_dashboard_tat_ca_hien_moi_khach_cua_nguoi_xem(): void
    {
        $me = $this->user(['lead.view_self_owned'], Assignment::SCOPE_SELF);
        $this->lead('Khach Tele Cu', '0911111111', $me, Lead::PHASE_BOOKING, $this->org, 90);
        $this->lead('Khach Don Moi', '0922222222', $me, Lead::PHASE_SALE, $this->org);
        $this->lead('Khach Nguoi Khac', '0933333333', User::factory()->create(), Lead::PHASE_SALE, $this->org);

        Livewire::actingAs($me)->test('reports.dashboard-overview')
            ->assertSee('Khách của tôi')->assertSee('Khach Tele Cu')->assertSee('Khach Don Moi')->assertDontSee('Khach Nguoi Khac')
            ->set('fRole', 'tele')->assertSee('Khach Tele Cu')->assertDontSee('Khach Don Moi')
            ->set('fRole', 'sale')->assertSee('Khach Don Moi')->assertDontSee('Khach Tele Cu')
            ->set('fRole', '')->set('fSearch', '1111')->assertSee('Khach Tele Cu')->assertDontSee('Khach Don Moi');
    }

    public function test_quyen_xem_bao_cao_khong_mo_khach_ngoai_pham_vi(): void
    {
        $dm = $this->user(['report.view_all', 'lead.distribute', 'lead.view_self_owned'], Assignment::SCOPE_TEAM);
        $this->lead('Khach HCM', '0911111111', User::factory()->create(), Lead::PHASE_SALE, $this->org);
        $this->lead('Khach HN', '0922222222', User::factory()->create(), Lead::PHASE_SALE, $this->other);

        Livewire::actingAs($dm)->test('reports.dashboard-overview')->assertSee('Khach HCM')->assertDontSee('Khach HN');
    }

    public function test_kho_lead_tim_theo_ten_va_so_dien_thoai(): void
    {
        $dm = $this->user(['lead.distribute', 'lead.view_team_pool', 'lead.view_self_owned'], Assignment::SCOPE_TEAM);
        $a = $this->lead('Khach An', '0911111111', User::factory()->create(), Lead::PHASE_SALE, $this->org);
        $this->lead('Khach Binh', '0922222222', User::factory()->create(), Lead::PHASE_SALE, $this->org);

        Livewire::actingAs($dm)->test('distribution.lead-pools')->call('switchTab', 'personal')
            ->assertSee('Khach An')->assertSee('Khach Binh')
            ->set('selected', [$a->id])
            ->set('search', '+84 922 222 222')->assertSee('Khach Binh')->assertDontSee('Khach An')
            ->assertSet('selected', [])->assertViewHas('counts', fn ($c) => $c['personal'] === 1)
            ->set('search', 'khong co ai')->assertSee('Không có khách nào khớp');
    }
}

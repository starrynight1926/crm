<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\OrgUnit;
use App\Models\Permission;
use App\Models\Role;
use App\Models\SourceFlow;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Luật nguồn nạp sẵn phải đúng luật đã viết cứng trước đây, và trang sơ đồ sửa được. */
class SourceFlowTest extends TestCase
{
    use RefreshDatabase;

    private function userWith(string ...$keys): User
    {
        $org = OrgUnit::createNode(['name' => 'C', 'code' => 'c' . random_int(1, 99999)]);
        $role = Role::create(['name' => 'R' . random_int(1, 99999)]);
        foreach ($keys as $key) {
            $role->permissions()->attach(Permission::firstOrCreate(['key' => $key], ['label' => $key, 'group' => 'x'])->id);
        }
        $user = User::factory()->create();
        $user->assignments()->create(['org_unit_id' => $org->id, 'role_id' => $role->id, 'data_scope' => 'subtree']);

        return $user;
    }

    public function test_nap_san_dung_luat_cu(): void
    {
        $this->assertSame(['mkt'], SourceFlow::sourcesWithMode('ups'));
        $this->assertEqualsCanonicalizing(['mkt_br', 'sa', 'ba', 'hl'], SourceFlow::sourcesWithMode('self'));
        $this->assertEqualsCanonicalizing(['bdm', 'bod', 'wi'], SourceFlow::sourcesWithMode('manager'));

        foreach (array_keys(Lead::SOURCE_GROUPS) as $s) {
            $this->assertSame(in_array($s, ['mkt', 'mkt_br', 'bdm', 'ba']), Lead::isRecallableSource($s), $s);
            $this->assertSame(in_array($s, ['mkt', 'bdm', 'bod']) ? 1 : 3, Lead::startPhaseFor($s), $s);
            $this->assertSame(in_array($s, ['mkt', 'mkt_br', 'bdm']) ? 'booking' : 'sale', Lead::initialPipelineFor($s, null)[0], $s);
            $this->assertSame($s === 'wi', (new Lead(['source_group' => $s]))->canCreateBooking(), $s);
        }
        $this->assertFalse(Lead::isRecallableSource('la'));
    }

    public function test_luu_so_do(): void
    {
        $user = $this->userWith('rule.manage', 'role.manage');
        $sale = Role::create(['name' => 'Sale thử']);
        Permission::firstOrCreate(['key' => 'source.up.bod'], ['label' => 'bod', 'group' => 'x']);

        Livewire::actingAs($user)->test('settings.source-flow')
            ->call('pick', 'bod')
            ->set('roles', [(string) $sale->id])
            ->set('mode', 'ups')
            ->set('recallOn', true)
            ->set('recall.recall_no_call', ['on' => true, 'value' => 90, 'unit' => 'phut'])
            ->set('recall.recall_not_updated', ['on' => true, 'value' => 2, 'unit' => 'ngay'])
            ->call('save')->assertHasNoErrors()->assertSet('mode', 'ups');

        $flow = SourceFlow::for('bod');
        $this->assertSame(['ups', 'booking', true, 90, 2880, null], [
            $flow->distribute_mode, $flow->first_team, $flow->recall_enabled, $flow->recall_no_call, $flow->recall_not_updated, $flow->recall_after_call,
        ]);
        $this->assertTrue($sale->permissions()->where('key', 'source.up.bod')->exists());
        $this->assertSame(1, AuditLog::where('action', 'update_source_flow')->count());
        $this->assertSame('mkt', SourceFlow::for('mkt')->source_group);
    }

    public function test_bat_thu_hoi_ma_khong_chon_moc_thi_bao_loi(): void
    {
        $page = Livewire::actingAs($this->userWith('rule.manage'))->test('settings.source-flow')->call('pick', 'sa')->set('recallOn', true);
        foreach (array_keys(SourceFlow::RECALL_STEPS) as $col) {
            $page->set("recall.$col.on", false);
        }
        $page->call('save')->assertHasErrors('recallOn');
        $this->assertFalse(SourceFlow::for('sa')->recall_enabled);
    }

    public function test_so_phut_sai_thi_bao_loi(): void
    {
        Livewire::actingAs($this->userWith('rule.manage'))->test('settings.source-flow')
            ->set('recall.recall_no_call.value', 0)->call('save')->assertHasErrors('recall.recall_no_call.value');
        $this->assertSame(10, SourceFlow::for('mkt')->recall_no_call);
    }

    public function test_khong_co_quyen_vai_tro_thi_khong_doi_duoc_vai_tro(): void
    {
        $sale = Role::create(['name' => 'Sale thử']);
        Permission::firstOrCreate(['key' => 'source.up.mkt'], ['label' => 'mkt', 'group' => 'x']);

        Livewire::actingAs($this->userWith('rule.manage'))->test('settings.source-flow')
            ->set('roles', [(string) $sale->id])->set('needCall', false)->call('save')->assertHasNoErrors();

        $this->assertFalse(SourceFlow::for('mkt')->need_call);
        $this->assertFalse($sale->permissions()->exists());
    }

    public function test_trang_can_quyen(): void
    {
        $this->actingAs($this->userWith('lead.view'))->get('/settings/source-flow')->assertForbidden();
        $this->actingAs($this->userWith('rule.manage'))->get('/settings/source-flow')->assertOk()->assertSee('Sơ đồ luồng theo nguồn');
    }
}

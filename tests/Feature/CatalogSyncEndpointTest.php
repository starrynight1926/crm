<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SettingsMenu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** Booking báo vừa sửa danh mục, và menu Thiết lập chung hai app. */
class CatalogSyncEndpointTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_token_va_ten_bang_hop_le(): void
    {
        config(['services.booking.api_token' => 'tok']);
        User::factory()->create();

        $this->postJson('/api/sync/catalog', ['tables' => ['dich_vu']])->assertUnauthorized();
        $this->withToken('tok')->postJson('/api/sync/catalog', ['tables' => ['la']])->assertUnprocessable();
        $this->withToken('tok')->postJson('/api/sync/catalog', ['tables' => []])->assertUnprocessable();
    }

    public function test_moi_muc_menu_cua_data_deu_co_trang(): void
    {
        $menu = SettingsMenu::forApp(SettingsMenu::CRM, 'http://booking.test', 'hn', fn () => true);
        $this->assertCount(6, $menu);
        foreach (collect($menu)->flatten(1)->where('external', false) as $item) {
            $path = parse_url($item['url'], PHP_URL_PATH);
            $route = Route::getRoutes()->match(\Illuminate\Http\Request::create($path));
            $this->assertFalse($route->isFallback, $path);
        }
    }

    public function test_menu_an_muc_khong_co_quyen_va_muc_app_kia_khi_chua_noi(): void
    {
        $menu = collect(SettingsMenu::forApp(SettingsMenu::CRM, '', '', fn (?array $p) => $p === ['rule.manage']))->flatten(1);

        $this->assertContains('Sơ đồ luồng theo nguồn', $menu->pluck('label'));
        $this->assertFalse($menu->contains('external', true));
        $this->assertNotContains('Quy tắc vận hành', $menu->pluck('label'));
    }
}

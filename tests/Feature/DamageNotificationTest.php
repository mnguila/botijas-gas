<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StockDamageEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DamageNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_damage_notification_updates_after_supplier_replacement(): void
    {
        $owner = User::create(['name' => 'Administrador', 'username' => 'admin',
            'password' => 'password12345', 'is_active' => true]);
        $owner->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($owner);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9,
            'quantity' => 10, 'purchase_price' => 100]);
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 3, 'reason' => 'Válvula avariada'])
            ->assertSessionHas('success');
        $damage = StockDamageEvent::where('kind', 'detected')->firstOrFail();

        $this->get('/dashboard')->assertOk()
            ->assertSee('Notificações: 3 botijas avariadas aguardam reposição')
            ->assertSee('>3</span>', false)->assertSee($product->label);

        $this->post("/damages/{$damage->id}/replacements", ['quantity' => 2,
            'replacement_date' => now()->toDateString()])->assertSessionHas('success');
        $this->get('/dashboard')->assertOk()
            ->assertSee('Notificações: 1 botija avariada aguarda reposição')
            ->assertSee('>1</span>', false);

        $this->post("/damages/{$damage->id}/replacements", ['quantity' => 1,
            'replacement_date' => now()->toDateString()])->assertSessionHas('success');
        $this->get('/dashboard')->assertOk()
            ->assertSee('Não há botijas avariadas pendentes de reposição.')
            ->assertDontSee('notification-badge');
    }

    public function test_user_without_damage_permission_does_not_see_notification(): void
    {
        Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9,
            'quantity' => 3, 'damaged_quantity' => 2, 'purchase_price' => 100]);
        $seller = User::create(['name' => 'Vendedor', 'username' => 'vendedor',
            'password' => 'password12345', 'is_active' => true]);

        $this->actingAs($seller)->get('/dashboard')->assertOk()
            ->assertDontSee('<details class="topbar-notifications"', false)
            ->assertDontSee('2 botijas avariadas aguardam reposição');
    }
}

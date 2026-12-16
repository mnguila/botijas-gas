<?php

namespace Tests\Feature;

use App\Models\AllocationRequest;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use App\Services\InventoryBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AllocationLegacyStockTest extends TestCase
{
    use RefreshDatabase;

    public function test_request_flow_is_removed_while_historical_transit_remains_in_stock_accounting(): void
    {
        $owner = User::create(['name' => 'Administrador', 'username' => 'admin',
            'password' => 'password123', 'is_active' => true]);
        $owner->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($owner);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $legacy = AllocationRequest::create(['location_id' => $stand->id, 'status' => 'in_transit']);
        $legacy->items()->create(['product_id' => $product->id, 'quantity' => 3]);

        $this->assertSame(7, app(InventoryBalances::class)->centralQuantity($product));
        $this->get('/allocations')->assertOk()->assertSee('Em trânsito (histórico)')
            ->assertViewHas('inTransitTotal', 3)->assertDontSee('Pedidos, guia de saída');
        $this->get('/allocation-requests')->assertNotFound();
        $this->post('/allocation-requests', [])->assertNotFound();
        $this->post("/allocation-requests/{$legacy->id}/receive", [])->assertNotFound();
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 8])
            ->assertSessionHasErrors('quantity');
        $this->assertDatabaseHas('allocation_requests', ['id' => $legacy->id, 'status' => 'in_transit']);
        $this->assertDatabaseMissing('permissions', ['key' => 'allocations.request']);
    }
}

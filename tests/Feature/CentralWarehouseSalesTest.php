<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductSale;
use App\Models\ProductStandStock;
use App\Models\User;
use App\Services\InventoryBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CentralWarehouseSalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_wholesale_permission_without_assigned_point_requires_origin_selection(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $warehouse = Location::where('kind', 'warehouse')->firstOrFail();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9,
            'quantity' => 3, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $owner = User::create(['name' => 'Administrador', 'username' => 'admin',
            'password' => 'password12345', 'is_active' => true]);
        $owner->forceFill(['is_super_admin' => true])->save();
        $seller = User::create(['name' => 'Vendedor central', 'username' => 'central',
            'password' => 'password12345', 'is_active' => true]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.wholesale.create')->firstOrFail());
        $data = ['items' => [['product_id' => $product->id, 'quantity' => 1]],
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista'];

        $this->actingAs($seller)->get(route('sales.wholesale.index'))->assertOk()
            ->assertSee('data-sale-confirm="Venda a grosso"', false)
            ->assertSee('Armazém de origem');
        $this->post(route('sales.wholesale'), $data)->assertSessionHasErrors('location_id');
        $this->get('/dashboard')->assertViewHas('salesMetrics', null);

        $this->actingAs($owner)->patch(route('sales.points.update', $seller),
            ['sales_location_id' => $warehouse->id])->assertSessionHas('success');
        $this->actingAs($seller->fresh())->get(route('sales.wholesale.index'))->assertOk()
            ->assertSee('data-sale-confirm="Venda a grosso"', false);
        $this->post(route('sales.wholesale'), $data)->assertSessionHas('success');
        $this->assertSame(2, $product->fresh()->quantity);
    }

    public function test_warehouse_assignment_allows_unit_sales_from_central_stock_and_cancellation(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $warehouse = Location::where('kind', 'warehouse')->firstOrFail();
        $stand = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9,
            'quantity' => 10, 'empty_quantity' => 1, 'purchase_price' => 100,
            'reseller_price' => 140, 'unit_price' => 160, 'unit_no_exchange_price' => 230]);
        $owner = User::create(['name' => 'Administrador', 'username' => 'admin',
            'password' => 'password12345', 'is_active' => true]);
        $owner->forceFill(['is_super_admin' => true])->save();
        $seller = User::create(['name' => 'Armazém', 'username' => 'armazem',
            'password' => 'password12345', 'is_active' => true]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());
        $this->actingAs($owner);
        $this->post('/allocations', ['product_id' => $product->id,
            'location_id' => $stand->id, 'quantity' => 4])->assertSessionHas('success');
        $this->get(route('sales.points.index'))->assertOk()->assertSee('Armazém central');

        $this->actingAs($seller->fresh())->get(route('sales.unit.index'))->assertOk()
            ->assertSee('data-sale-confirm="Venda por unidade"', false)
            ->assertSee('Banca Norte');
        $this->get('/dashboard')->assertViewHas('salesMetrics', null);
        $saleData = ['location_id' => $warehouse->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'sale_mode' => 'exchange']]];
        $this->post(route('sales.unit'), ['items' => $saleData['items']])->assertSessionHasErrors('location_id');

        $this->actingAs($owner)->patch(route('sales.points.update', $seller),
            ['sales_location_id' => $warehouse->id])->assertSessionHas('success');
        $this->actingAs($seller->fresh())->get(route('sales.unit.index'))->assertOk()
            ->assertSee('data-sale-confirm="Venda por unidade"', false)
            ->assertSee('Armazém central')
            ->assertDontSee('<option value="'.$stand->id.'"', false);
        $this->post(route('sales.unit'), $saleData)->assertSessionHas('success');

        $sale = ProductSale::firstOrFail();
        $this->assertSame($warehouse->id, $sale->location_id);
        $this->assertSame(8, $product->fresh()->quantity);
        $this->assertSame(3, $product->fresh()->empty_quantity);
        $this->assertSame(4, app(InventoryBalances::class)->centralQuantity($product->fresh()));
        $this->assertSame(4, ProductStandStock::where('location_id', $stand->id)->firstOrFail()->quantity);
        $this->get(route('sales.unit.index'))->assertOk()->assertSee('Armazém central');
        $this->get(route('sales.history', ['location_id' => $warehouse->id]))->assertForbidden();
        $this->get(route('daily-closings.index'))->assertForbidden();
        $manager = User::create(['name' => 'Gestor do armazém', 'username' => 'gestor',
            'password' => 'password12345', 'is_active' => true]);
        $manager->directPermissions()->attach(Permission::where('key', 'sales.closings.manage')->firstOrFail());
        $this->actingAs($owner)->patch(route('sales.points.update', $manager),
            ['sales_location_id' => $warehouse->id])->assertSessionHas('success');
        $this->actingAs($manager->fresh())->get(route('daily-closings.index'))->assertOk()->assertSee('Banca Norte');
        $auditor = User::create(['name' => 'Auditor', 'username' => 'auditor',
            'password' => 'password12345', 'is_active' => true]);
        $auditor->directPermissions()->attach(Permission::where('key', 'sales.history.view')->firstOrFail());
        $this->actingAs($auditor)->get(route('sales.history', ['location_id' => $warehouse->id]))
            ->assertOk()->assertSee('Armazém central')->assertSee('320,00 MT');

        $this->actingAs($seller->fresh());
        $this->post(route('sales.cancel', $sale), ['cancellation_reason' => 'Registo incorreto'])->assertSessionHas('success');
        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertSame(1, $product->fresh()->empty_quantity);
        $this->assertSame(4, ProductStandStock::where('location_id', $stand->id)->firstOrFail()->quantity);
    }

    public function test_warehouse_unit_sale_without_exchange_uses_its_price_and_central_stock(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $warehouse = Location::where('kind', 'warehouse')->firstOrFail();
        $product = Product::create(['brand' => 'Galp', 'weight_kg' => 11,
            'quantity' => 2, 'empty_quantity' => 1, 'purchase_price' => 100,
            'reseller_price' => 140, 'unit_price' => 160, 'unit_no_exchange_price' => 240]);
        $seller = User::create(['name' => 'Vendedor central', 'username' => 'central',
            'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $warehouse->id]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());

        $this->actingAs($seller)->post(route('sales.unit'), [
            'location_id' => $warehouse->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'sale_mode' => 'no_exchange']],
        ])->assertSessionHas('success');

        $this->assertSame(240.0, (float) ProductSale::firstOrFail()->unit_price);
        $this->assertSame(1, $product->fresh()->quantity);
        $this->assertSame(1, $product->fresh()->empty_quantity);
        $this->assertSame(1, app(InventoryBalances::class)->centralQuantity($product->fresh()));
        $this->assertSame(0, ProductStandStock::count());
    }

    public function test_damaged_warehouse_sale_is_refunded_without_creating_stand_stock(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $warehouse = Location::where('kind', 'warehouse')->firstOrFail();
        $product = Product::create(['brand' => 'Galp', 'weight_kg' => 9,
            'quantity' => 1, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $seller = User::create(['name' => 'Vendedor central', 'username' => 'central',
            'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $warehouse->id]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());

        $this->actingAs($seller)->post(route('sales.unit'), [
            'location_id' => $warehouse->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'sale_mode' => 'exchange']],
        ])->assertSessionHas('success');
        $sale = ProductSale::firstOrFail();
        $this->post(route('sales.return', $sale), ['quantity' => 1, 'reason' => 'Fuga de gás'])
            ->assertSessionHas('success');

        $this->assertSame(1, $product->fresh()->quantity);
        $this->assertSame(0, $product->fresh()->empty_quantity);
        $this->assertSame(1, $product->fresh()->damaged_quantity);
        $this->assertSame(1, $sale->fresh()->refunded_quantity);
        $this->assertSame(0, ProductStandStock::count());
    }
}

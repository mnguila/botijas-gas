<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Product;
use App\Models\ProductSale;
use App\Models\ProductStandStock;
use App\Models\ProductStockEntry;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Services\InventoryBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GasStateInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_registered_products_show_cylinders_outside_warehouse_and_company_total(): void
    {
        $this->signIn();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9,
            'quantity' => 12, 'empty_quantity' => 5, 'damaged_quantity' => 2, 'purchase_price' => 100]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $product->id, 'location_id' => $stand->id,
            'quantity' => 4, 'empty_quantity' => 1]);
        $order = SupplierOrder::create(['status' => 'sent', 'created_by_user_id' => auth()->id()]);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 2, 'received_quantity' => 0]);

        $response = $this->get('/products')->assertOk()
            ->assertViewHas('outsideBalances', fn ($balances) => $balances[$product->id] === ['full' => 4, 'empty' => 3])
            ->assertSee('Fora do armazém')->assertSee('Total da empresa');
        preg_match('/<tr data-product-row[^>]*>(.*?)<\/tr>/s', $response->getContent(), $row);
        $this->assertMatchesRegularExpression('/<strong>6<\/strong>\s*<small class="sale-date">2 avariadas à parte<\/small>/', $row[1]);
        $this->assertStringContainsString('4 com gás · 3 vazias', $row[1]);
        $this->assertStringContainsString('<strong>17</strong>', $row[1]);
    }

    private function signIn(): void
    {
        $user = User::create(['name' => 'Administrador', 'username' => 'admin', 'password' => 'password12345', 'is_active' => true]);
        $user->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($user);
    }

    public function test_dashboard_warehouse_card_counts_physical_full_and_empty_cylinders(): void
    {
        $this->signIn();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 12,
            'empty_quantity' => 3, 'damaged_quantity' => 2, 'purchase_price' => 100]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $product->id, 'location_id' => $stand->id,
            'quantity' => 4, 'empty_quantity' => 1]);

        $this->get('/dashboard')->assertOk()
            ->assertViewHas('warehouseFull', 8)
            ->assertViewHas('warehouseEmpty', 2)
            ->assertViewHas('warehouseTotal', 10)
            ->assertViewHas('totalUnits', 10)
            ->assertSee('Botijas no armazém central</span>', false)
            ->assertSee('8 com gás (inclui avariadas) + 2 vazias')
            ->assertSee('<span class="metric-label">Botijas vazias</span>', false)
            ->assertDontSee('Investimento total</span>', false);
    }

    public function test_products_summary_counts_damaged_cylinders_in_the_central_warehouse(): void
    {
        $this->signIn();
        Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 12,
            'empty_quantity' => 3, 'damaged_quantity' => 2, 'purchase_price' => 100]);
        Product::create(['brand' => 'Galp', 'weight_kg' => 11, 'quantity' => 8,
            'empty_quantity' => 1, 'damaged_quantity' => 1, 'purchase_price' => 100]);

        $this->get('/products')->assertOk()->assertViewHas('warehouseDamaged', 3)
            ->assertSee('Botijas avariadas</span><strong>3</strong>', false);
    }

    public function test_registration_keeps_both_balances_in_one_product_row(): void
    {
        $this->signIn();
        $data = ['brand' => 'Petro Gas', 'weight_kg' => 9, 'description' => 'Botija doméstica',
            'full_quantity' => 12, 'empty_quantity' => 7,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160,
            'unit_no_exchange_price' => 240];
        $this->post('/products', $data)->assertSessionHas('success');

        $product = Product::firstOrFail();
        $this->assertSame(1, Product::count());
        $this->assertSame(12, $product->quantity);
        $this->assertSame(7, $product->empty_quantity);
        $this->assertSame(240.0, (float) $product->unit_no_exchange_price);
        $this->assertDatabaseHas('product_stock_entries', ['product_id' => $product->id,
            'stock_kind' => 'full', 'quantity_added' => 12]);
        $this->assertDatabaseHas('product_stock_entries', ['product_id' => $product->id,
            'stock_kind' => 'empty', 'quantity_added' => 7]);
        $this->assertSame(2, ProductStockEntry::count());

        $response = $this->get('/products')->assertOk()->assertViewHas('warehouseFull', 12)
            ->assertViewHas('warehouseEmpty', 7)->assertViewHas('warehouseDamaged', 0)
            ->assertSee('Vazias no armazém')->assertSee('Botijas avariadas');
        preg_match('/<h2>Produtos registados<\/h2>.*?<tbody>(.*?)<\/tbody>/s', $response->getContent(), $rows);
        $this->assertSame(1, substr_count($rows[1], 'data-product-row'));
        $this->assertSame(1, substr_count($rows[1], 'data-stock-open'));
        $this->assertSame(2, substr_count($response->getContent(), 'name="stock_kind"'));
        $response->assertSee('Adicionar estoque')->assertSee('Corrigir excesso')->assertSee('Com gás')->assertSee('Vazia');

        $this->post('/products/'.$product->id.'/stock', ['stock_kind' => 'empty', 'quantity_added' => 2])
            ->assertSessionHas('success');
        $this->assertSame(9, $product->fresh()->empty_quantity);
        $this->assertSame(12, $product->fresh()->quantity);
        $this->post('/products', $data)->assertSessionHasErrors('brand');
        $this->assertSame(1, Product::count());
    }

    public function test_full_sale_receives_empty_cylinders_in_the_same_product_and_cancellation_reverses_them(): void
    {
        $this->signIn();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 12,
            'empty_quantity' => 2, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id,
            'quantity' => 5])->assertSessionHas('success');

        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 2,
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João'])->assertSessionHas('success');
        $wholesale = ProductSale::where('channel', 'wholesale')->firstOrFail();
        $this->assertSame($product->id, $wholesale->empty_product_id);
        $this->assertSame([12, 10, 2, 4], [$wholesale->full_before, $wholesale->full_after,
            $wholesale->empty_before, $wholesale->empty_after]);
        $this->assertSame(4, app(InventoryBalances::class)->centralEmptyQuantity($product->fresh()));

        $this->post('/sales/unit', ['product_id' => $product->id, 'quantity' => 3,
            'location_id' => $stand->id])->assertSessionHas('success');
        $unit = ProductSale::where('channel', 'unit')->firstOrFail();
        $this->assertSame($product->id, $unit->empty_product_id);
        $this->assertSame([10, 7, 4, 7], [$unit->full_before, $unit->full_after,
            $unit->empty_before, $unit->empty_after]);
        $this->get('/products/'.$product->id.'/history')->assertOk()
            ->assertSee('Cheias: 12')->assertSee('Cheias: 10')
            ->assertSee('Vazias: 2')->assertSee('Vazias: 4');
        $this->assertSame(7, $product->fresh()->empty_quantity);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id,
            'location_id' => $stand->id, 'quantity' => 2, 'empty_quantity' => 3]);
        $this->assertSame(1, Product::count());

        $this->post('/sales/'.$unit->id.'/cancel', ['cancellation_reason' => 'Engano'])->assertSessionHas('success');
        $this->post('/sales/'.$wholesale->id.'/cancel', ['cancellation_reason' => 'Engano'])->assertSessionHas('success');
        $this->assertSame(12, $product->fresh()->quantity);
        $this->assertSame(2, $product->fresh()->empty_quantity);
    }

}

<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\OperationalExpense;
use App\Models\Customer;
use App\Models\DailyStandClosure;
use App\Models\Product;
use App\Models\ProductAllocation;
use App\Models\ProductSale;
use App\Models\ProductStandStock;
use App\Models\SaleOrder;
use App\Models\StockDamageEvent;
use App\Models\Permission;
use App\Models\AccessGroup;
use App\Models\User;
use App\Services\SalesMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SalesFlowTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $user = User::create(['name' => 'Administrador', 'username' => 'admin', 'password' => 'supersecret123', 'is_active' => true]);
        $user->is_super_admin = true;
        $user->save();
        return $user;
    }

    public function test_wholesale_and_unit_sales_can_use_a_previous_business_date(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 12,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $day = today()->subDay()->toDateString();

        $this->get(route('sales.wholesale.index'))->assertOk()->assertSee('name="sale_date"', false);
        $this->get(route('sales.unit.index'))->assertOk()->assertSee('name="sale_date"', false);
        $this->post('/allocations', ['allocation_date' => $day, 'product_id' => $product->id,
            'location_id' => $stand->id, 'quantity' => 3])->assertSessionHas('success');
        $this->post('/sales/wholesale', ['sale_date' => $day, 'product_id' => $product->id,
            'quantity' => 2, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João'])
            ->assertSessionHas('success');
        $this->post('/sales/unit', ['sale_date' => $day, 'product_id' => $product->id,
            'quantity' => 1, 'location_id' => $stand->id])->assertSessionHas('success');

        $this->assertSame([$day, $day], SaleOrder::orderBy('id')->get()->map(fn ($order) => $order->sold_at->toDateString())->all());
        $this->assertSame([$day, $day], ProductSale::orderBy('id')->get()->map(fn ($sale) => $sale->sold_at->toDateString())->all());
        $this->assertSame(1, ProductStandStock::firstOrFail()->empty_quantity);
        $this->get('/sales/history?period=day&date='.$day)->assertOk()->assertSee('440,00 MT');
        $this->post('/daily-closings', [
            'business_date' => $day, 'location_id' => $stand->id,
            'lines' => [$product->id => ['full_return' => 2, 'empty_return' => 0, 'empty_stock_return' => 1]],
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('daily_stand_closure_items', [
            'product_id' => $product->id, 'sent_quantity' => 3, 'digital_sold_quantity' => 1,
        ]);
    }

    public function test_history_lists_only_unit_sales_of_full_cylinders_without_empty_exchange(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 12,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160,
            'unit_no_exchange_price' => 300]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id,
            'quantity' => 5])->assertSessionHas('success');
        $this->post('/sales/unit', ['location_id' => $stand->id, 'items' => [
            ['product_id' => $product->id, 'quantity' => 2, 'sale_mode' => 'no_exchange'],
        ]])->assertSessionHas('success');
        $this->post('/sales/unit', ['location_id' => $stand->id, 'items' => [
            ['product_id' => $product->id, 'quantity' => 1, 'sale_mode' => 'exchange'],
        ]])->assertSessionHas('success');
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1,
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João'])->assertSessionHas('success');

        $this->get('/sales/history?period=day&date='.today()->toDateString())->assertOk()
            ->assertSee('Vendas de botija com gás · caução')
            ->assertViewHas('cautionSales', fn ($sales) => $sales->total() === 1
                && $sales->first()->channel === 'unit' && $sales->first()->quantity === 2)
            ->assertViewHas('cautionSummary', fn ($summary) => $summary['sales'] === 1
                && $summary['quantity'] === 2 && $summary['amount_cents'] === 60000);
        $this->get('/sales/history?period=day&date='.today()->subDay()->toDateString())->assertOk()
            ->assertViewHas('cautionSales', fn ($sales) => $sales->isEmpty());
    }

    public function test_sale_date_cannot_be_future_or_precede_later_stand_movements(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $day = today()->subDay()->toDateString();

        $this->post('/sales/wholesale', ['sale_date' => today()->addDay()->toDateString(),
            'product_id' => $product->id, 'quantity' => 1, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João'])
            ->assertSessionHasErrors('sale_date');
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id,
            'quantity' => 3])->assertSessionHas('success');
        $this->post('/sales/unit', ['sale_date' => $day, 'product_id' => $product->id,
            'quantity' => 1, 'location_id' => $stand->id])->assertSessionHasErrors('sale_date');
        $this->assertSame(0, SaleOrder::count());
    }

    public function test_sale_menus_open_separate_pages_for_each_permission(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $this->actingAs($this->owner());

        $this->get(route('sales.unit.index'))->assertOk()
            ->assertSee('data-sale-confirm="Venda por unidade"', false)
            ->assertDontSee('data-sale-confirm="Venda a grosso"', false)
            ->assertSee('<thead><tr><th>Data</th><th>Produtos</th><th class="num">Botijas</th><th class="num">Total</th></tr></thead>', false)
            ->assertSee('Histórico de vendas por unidade');
        $this->get(route('sales.wholesale.index'))->assertOk()
            ->assertSee('data-sale-confirm="Venda a grosso"', false)
            ->assertDontSee('data-sale-confirm="Venda por unidade"', false)
            ->assertSee('Histórico de vendas a grosso');

        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $seller = User::create(['name' => 'Vendedor', 'username' => 'vendedor', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $stand->id]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());
        $this->actingAs($seller);

        $this->get(route('sales.unit.index'))->assertOk()
            ->assertSee('href="'.route('sales.unit.index').'"', false)
            ->assertDontSee('href="'.route('sales.wholesale.index').'"', false);
        $this->get(route('sales.wholesale.index'))->assertForbidden();
    }

    public function test_seller_without_assigned_point_selects_origin_for_unit_and_wholesale_sales(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $warehouse = Location::where('kind', 'warehouse')->firstOrFail();
        $owner = $this->owner();
        $this->actingAs($owner)->post('/allocations', [
            'product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 3,
        ])->assertSessionHas('success');

        $seller = User::create(['name' => 'Vendedor sem posto', 'username' => 'sem_posto',
            'password' => 'password12345', 'is_active' => true]);
        $seller->directPermissions()->attach(Permission::whereIn('key', [
            'sales.unit.create', 'sales.wholesale.create',
        ])->pluck('id'));
        $this->actingAs($seller);

        $this->get(route('sales.unit.index'))->assertOk()->assertSee('Banca Centro')->assertSee($warehouse->name);
        $this->get(route('sales.wholesale.index'))->assertOk()->assertSee('Armazém de origem');
        $this->post(route('sales.unit'), [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('location_id');
        $this->post(route('sales.wholesale'), [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista',
        ])->assertSessionHasErrors('location_id');
        $this->post(route('sales.wholesale'), [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'location_id' => $stand->id,
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista',
        ])->assertSessionHasErrors('location_id');

        $this->post(route('sales.unit'), [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'location_id' => $stand->id,
        ])->assertSessionHas('success');
        $this->post(route('sales.wholesale'), [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'location_id' => $warehouse->id,
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista',
        ])->assertSessionHas('success');

        $this->assertDatabaseHas('sale_orders', [
            'channel' => 'unit', 'location_id' => $stand->id, 'created_by_user_id' => $seller->id,
        ]);
        $this->assertDatabaseHas('sale_orders', [
            'channel' => 'wholesale', 'location_id' => $warehouse->id, 'created_by_user_id' => $seller->id,
        ]);
        $this->assertSame(2, ProductSale::count());
        $this->assertSame(2, ProductStandStock::where('location_id', $stand->id)->firstOrFail()->quantity);
    }

    public function test_sales_permissions_limit_each_form_route_and_existing_sale_actions(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $unitPermission = Permission::where('key', 'sales.unit.create')->firstOrFail();
        $wholesalePermission = Permission::where('key', 'sales.wholesale.create')->firstOrFail();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->actingAs($this->owner());
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 3])->assertSessionHas('success');

        $seller = User::create(['name' => 'Vendedor', 'username' => 'vendedor', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $stand->id]);
        $seller->directPermissions()->attach([$unitPermission->id, Permission::where('key', 'sales.closings.manage')->firstOrFail()->id]);
        $this->actingAs($seller);
        $this->get('/dashboard')->assertSee('href="'.route('sales.unit.index').'"', false);
        $this->get('/sales')->assertOk()
            ->assertSee('Abrir fecho diário das bancas')
            ->assertDontSee('data-sale-confirm="Venda a grosso"', false)
            ->assertDontSee('Estoque central · grosso');
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1, 'truck_plate' => 'AAA-111', 'driver_name' => 'João'])->assertForbidden();
        $this->post('/sales/unit', ['product_id' => $product->id, 'quantity' => 1, 'location_id' => $stand->id])->assertSessionHas('success');
        $unitSale = ProductSale::latest('id')->firstOrFail();

        $seller->directPermissions()->sync([$wholesalePermission->id]);
        $this->get('/sales')->assertOk()
            ->assertSee('data-sale-confirm="Venda a grosso"', false)
            ->assertDontSee('data-sale-confirm="Venda por unidade"', false)
            ->assertDontSee('Banca Centro · unidade');
        $this->post('/sales/unit', ['product_id' => $product->id, 'quantity' => 1, 'location_id' => $stand->id])->assertForbidden();
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1, 'truck_plate' => 'AAA-111', 'driver_name' => 'João'])->assertSessionHas('success');
        $wholesaleSale = ProductSale::latest('id')->firstOrFail();
        $this->get("/sales/{$unitSale->id}/cancel")->assertForbidden();
        $this->post("/sales/{$unitSale->id}/cancel", ['cancellation_reason' => 'Teste'])->assertForbidden();
        $this->post("/sales/{$unitSale->id}/return", ['quantity' => 1, 'reason' => 'Avaria'])->assertForbidden();
        $this->get("/sales/{$wholesaleSale->id}/delivery-guide")->assertForbidden();
        $seller->directPermissions()->attach(Permission::where('key', 'documents.print')->firstOrFail());
        $this->get("/sales/{$wholesaleSale->id}/delivery-guide")->assertOk();

        $seller->directPermissions()->sync([$unitPermission->id]);
        $this->get("/sales/{$wholesaleSale->id}/delivery-guide")->assertForbidden();
        $this->get("/sales/{$wholesaleSale->id}/cancel")->assertForbidden();
        $this->post("/sales/{$wholesaleSale->id}/cancel", ['cancellation_reason' => 'Teste'])->assertForbidden();
    }

    public function test_user_assigned_to_a_stand_can_register_wholesale_sale_when_permitted(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $seller = User::create(['name' => 'Vendedor Centro', 'username' => 'centro',
            'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $stand->id]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.wholesale.create')->firstOrFail());

        $this->actingAs($seller)->get(route('sales.wholesale.index'))->assertOk()
            ->assertSee('data-sale-confirm="Venda a grosso"', false);
        $this->post(route('sales.wholesale'), [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva',
        ])->assertSessionHas('success');

        $sale = ProductSale::firstOrFail();
        $this->assertNull($sale->vehicle_location_id);
        $this->assertNull($sale->order->vehicle_location_id);
        $this->assertSame(8, $product->fresh()->quantity);
        $this->get(route('sales.wholesale.index'))->assertOk()->assertSee('ABC-123-MP');
        $this->get(route('sales.delivery-guide', $sale))->assertForbidden();
        $seller->directPermissions()->attach(Permission::where('key', 'documents.print')->firstOrFail());
        $this->get(route('sales.delivery-guide', $sale))->assertOk();
        $this->assertSame(28000, app(SalesMetrics::class)->build($seller)['wholesale']['revenue_cents']);
        $this->get('/dashboard')->assertViewHas('dailySalesRevenueCents', 28000);
    }

    public function test_seller_dashboard_shows_only_assigned_point_sales_without_product_investment(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $ownPoint = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $otherPoint = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        foreach ([$ownPoint, $otherPoint] as $point) {
            $order = SaleOrder::create(['channel' => 'unit', 'location_id' => $point->id, 'sold_at' => now()]);
            ProductSale::create([
                'sale_order_id' => $order->id, 'product_id' => $product->id, 'channel' => 'unit',
                'location_id' => $point->id, 'quantity' => $point->id === $ownPoint->id ? 2 : 5,
                'unit_price' => 160, 'unit_cost' => 100, 'sold_at' => now(),
            ]);
        }
        $previousOrder = SaleOrder::create(['channel' => 'unit', 'location_id' => $ownPoint->id, 'sold_at' => now()->subDay()]);
        ProductSale::create([
            'sale_order_id' => $previousOrder->id, 'product_id' => $product->id, 'channel' => 'unit',
            'location_id' => $ownPoint->id, 'quantity' => 1, 'unit_price' => 160,
            'unit_cost' => 100, 'sold_at' => now()->subDay(),
        ]);
        $seller = User::create(['name' => 'Vendedor Centro', 'username' => 'centro', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $ownPoint->id]);
        $seller->directPermissions()->attach(Permission::whereIn('key', ['sales.unit.create', 'sales.profit.view'])->pluck('id'));
        ProductStandStock::create(['product_id' => $product->id, 'location_id' => $ownPoint->id,
            'quantity' => 5, 'empty_quantity' => 2, 'damaged_quantity' => 1]);
        ProductStandStock::create(['product_id' => $product->id, 'location_id' => $otherPoint->id,
            'quantity' => 9, 'empty_quantity' => 7]);

        $this->actingAs($seller)->get('/dashboard')->assertOk()
            ->assertViewHas('visibleSalesChannels', ['unit'])
            ->assertViewHas('salesMetrics', fn ($metrics) => $metrics['unit']['quantity'] === 3 && $metrics['unit']['revenue_cents'] === 48000)
            ->assertViewHas('dailySalesRevenueCents', 32000)
            ->assertViewHas('dailySalesQuantity', 2)
            ->assertSee('Vendas de hoje · Banca Centro')
            ->assertDontSee('Vendas por tipo')
            ->assertViewHas('assignedStandAvailable', 4)
            ->assertViewHas('assignedStandEmpty', 2)
            ->assertViewHas('assignedStandDamaged', 1)
            ->assertSee('Botijas na Banca Centro')
            ->assertDontSee('Botijas na Banca Norte')
            ->assertSee('Banca Centro')->assertSee('320,00 MT')->assertDontSee('480,00 MT')
            ->assertDontSee('800,00 MT')->assertDontSee('Investimento total')
            ->assertDontSee('Custo fornecedor')->assertDontSee('Lucro potencial do estoque');
    }

    public function test_dashboard_without_assigned_point_shows_current_stock_for_each_stand(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $first = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $second = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $product->id, 'location_id' => $first->id,
            'quantity' => 5, 'empty_quantity' => 2, 'damaged_quantity' => 1]);
        ProductStandStock::create(['product_id' => $product->id, 'location_id' => $second->id,
            'quantity' => 4, 'empty_quantity' => 1]);
        $seller = User::create(['name' => 'Vendedor sem posto', 'username' => 'sem_posto',
            'password' => 'password12345', 'is_active' => true]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());

        $this->actingAs($seller)->get('/dashboard')->assertOk()
            ->assertSee('Botijas alocadas por banca')
            ->assertViewHas('standOverview', function ($rows) use ($first, $second) {
                return $rows->count() === 2
                    && $rows[0]['location']->id === $first->id
                    && $rows[0]['available'] === 4 && $rows[0]['empty'] === 2
                    && $rows[0]['damaged'] === 1 && $rows[0]['total'] === 7
                    && $rows[1]['location']->id === $second->id
                    && $rows[1]['available'] === 4 && $rows[1]['empty'] === 1
                    && $rows[1]['total'] === 5;
            });

        $seller->update(['sales_location_id' => $first->id]);
        $this->actingAs($seller->fresh())->get('/dashboard')->assertOk()
            ->assertSee('Botijas na Banca Centro')
            ->assertDontSee('Botijas alocadas por banca');
    }

    public function test_dashboard_bank_cards_show_todays_net_unit_sales_per_bank(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $first = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $second = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $addSale = function (Location $stand, string $channel, int $quantity, int $price, $date, bool $cancelled = false) use ($product): ProductSale {
            $order = SaleOrder::create([
                'channel' => $channel, 'location_id' => $stand->id, 'sold_at' => $date,
                'cancelled_at' => $cancelled ? now() : null,
            ]);

            return ProductSale::create([
                'sale_order_id' => $order->id, 'product_id' => $product->id,
                'channel' => $channel, 'location_id' => $stand->id,
                'quantity' => $quantity, 'unit_price' => $price, 'unit_cost' => 100,
                'sold_at' => $date,
            ]);
        };
        $firstSale = $addSale($first, 'unit', 2, 160, now());
        $addSale($second, 'unit', 1, 200, now());
        $addSale($first, 'unit', 3, 160, now(), true);
        $addSale($first, 'unit', 2, 160, now()->subDay());
        $addSale($first, 'wholesale', 1, 140, now());
        StockDamageEvent::create([
            'product_id' => $product->id, 'product_sale_id' => $firstSale->id,
            'location_id' => $first->id, 'kind' => 'refund', 'quantity' => 1,
            'refund_cents' => 16000, 'reason' => 'Devolução',
        ]);
        $seller = User::create(['name' => 'Vendedor sem posto', 'username' => 'sem_posto',
            'password' => 'password12345', 'is_active' => true]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());

        $this->actingAs($seller)->get('/dashboard')->assertOk()
            ->assertSee('Botijas alocadas por banca')->assertDontSee('160,00 MT')
            ->assertViewHas('standOverview', fn ($rows) => $rows[0]['daily_revenue_cents'] === null);
        $seller->directPermissions()->attach(Permission::where('key', 'dashboard.stands.sales.view')->firstOrFail());
        $this->actingAs($seller)->get('/dashboard')->assertOk()
            ->assertSee('Vendas de hoje')->assertSee('160,00 MT')->assertSee('200,00 MT')
            ->assertViewHas('standOverview', fn ($rows) =>
                $rows[0]['daily_revenue_cents'] === 16000
                && $rows[1]['daily_revenue_cents'] === 20000);
    }

    public function test_product_without_both_sale_prices_stays_in_stock_but_cannot_be_allocated_or_sold(): void
    {
        $this->actingAs($this->owner());
        $stand = Location::create(['name' => 'Banca 1', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/products', [
            'brand' => 'Nova Gás', 'weight_kg' => 9, 'quantity' => 8, 'purchase_price' => 100,
        ])->assertSessionHas('success');
        $product = Product::firstOrFail();
        $this->assertSame(8, $product->quantity);
        $this->assertSame(0.0, (float) $product->reseller_price);
        $this->assertSame(0.0, (float) $product->unit_price);
        $this->get('/products')->assertOk()->assertSee('Pendente de preços');
        $this->get('/sales')->assertOk()->assertViewHas('sellableProducts', fn ($products) => $products->isEmpty());
        $this->get('/allocations')->assertOk()->assertViewHas('allocatableProducts', fn ($products) => $products->isEmpty());

        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 2])
            ->assertSessionHasErrors('product_id');
        $this->post('/sales/wholesale', [
            'product_id' => $product->id, 'quantity' => 1,
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista',
        ])->assertSessionHasErrors('items.0.product_id');
        $this->post('/sales/unit', [
            'product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 1,
        ])->assertSessionHasErrors('items.0.product_id');
        $this->assertSame(8, $product->fresh()->quantity);
        $this->assertSame(0, ProductAllocation::count());
        $this->assertSame(0, ProductSale::count());

        $this->patch("/products/{$product->id}", [
            'brand' => 'Nova Gás', 'weight_kg' => 9, 'purchase_price' => 100,
            'reseller_price' => 130,
        ])->assertSessionHas('success');
        $this->get('/sales')->assertViewHas('sellableProducts', fn ($products) => $products->isEmpty());

        $this->patch("/products/{$product->id}", [
            'brand' => 'Nova Gás', 'weight_kg' => 9, 'purchase_price' => 100,
            'reseller_price' => 130, 'unit_price' => 150,
        ])->assertSessionHas('success');
        $this->get('/sales')->assertViewHas('sellableProducts', fn ($products) => $products->pluck('id')->all() === [$product->id]);
        $this->get('/allocations')->assertViewHas('allocatableProducts', fn ($products) => $products->pluck('id')->all() === [$product->id]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 2])
            ->assertSessionHas('success');
        $this->post('/sales/unit', [
            'product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 1,
        ])->assertSessionHas('success');
        $this->assertSame(1, ProductSale::count());
    }

    public function test_allocation_wholesale_and_unit_sales_keep_location_balances_and_history(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca 1', 'kind' => 'physical', 'is_sales_point' => true]);

        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 8])->assertSessionHas('success');
        $this->assertSame(20, $product->fresh()->quantity);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 8]);
        $this->assertSame(1, ProductAllocation::count());

        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 5, 'truck_plate' => 'abc-123-mp', 'driver_name' => 'João Silva'])->assertSessionHas('success');
        $this->assertSame(15, $product->fresh()->quantity);
        $this->assertDatabaseHas('product_sales', ['product_id' => $product->id, 'channel' => 'wholesale', 'quantity' => 5, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva', 'unit_price' => 140, 'unit_cost' => 100, 'created_by_user_id' => $owner->id]);

        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 3])->assertSessionHas('success');
        $this->assertSame(12, $product->fresh()->quantity);
        $this->assertSame(5, ProductStandStock::firstOrFail()->quantity);
        $this->assertDatabaseHas('product_sales', ['product_id' => $product->id, 'channel' => 'unit', 'location_id' => $stand->id, 'quantity' => 3, 'unit_price' => 160, 'unit_cost' => 100]);

        $this->get('/sales/history?period=day&date='.today()->toDateString())->assertOk()
            ->assertSee('Estoque por tipo de botija')
            ->assertSee('Total antes')->assertSee('Total depois')
            ->assertViewHas('stockByProduct', function ($rows) {
                $row = $rows->first();
                return $rows->count() === 1 && $row['quantity'] === 8
                    && $row['full_before'] === 20 && $row['full_after'] === 12
                    && $row['empty_before'] === 0 && $row['empty_after'] === 8;
            });
        $this->get('/sales/history?period=day&date='.today()->subDay()->toDateString())->assertOk()
            ->assertViewHas('stockByProduct', fn ($rows) => $rows->isEmpty());
        $this->get('/sales/history?period=day&date='.today()->toDateString().'&location_id='.$stand->id)
            ->assertOk()->assertViewHas('stockByProduct', fn ($rows) => $rows->count() === 1 && $rows->first()['quantity'] === 8);

        $metrics = app(SalesMetrics::class)->build();
        $this->assertSame(70000, $metrics['wholesale']['revenue_cents']);
        $this->assertSame(20000, $metrics['wholesale']['margin_cents']);
        $this->assertSame(48000, $metrics['unit']['revenue_cents']);
        $this->assertSame(18000, $metrics['unit']['margin_cents']);
        $this->get('/sales')->assertOk()->assertSee('ABC-123-MP')->assertSee('João Silva')
            ->assertSee('700,00 MT')->assertSee('480,00 MT')
            ->assertSee('data-sale-confirm="Venda a grosso"', false)
            ->assertSee('Abrir fecho diário das bancas')
            ->assertSee('data-sale-confirm-dialog', false)->assertSee('Confirmar venda')
            ->assertDontSee('Estoque para venda')->assertDontSee('Vendas acumuladas · hoje');
        $this->get('/dashboard')->assertOk()->assertSee('Vendas de hoje')->assertSee('1.180,00 MT')->assertDontSee('Vendas por tipo');
        $this->get('/allocations')->assertOk()->assertSee('Banca 1');

        $this->post("/products/{$product->id}/stock", ['quantity_added' => 4])->assertSessionHas('success');
        $this->assertSame(16, $product->fresh()->quantity);
        $this->get('/allocations')->assertOk()->assertViewHas('centralStock', fn ($stock) => $stock[$product->id] === 11);

        $product->update(['reseller_price' => 200, 'unit_price' => 220, 'purchase_price' => 120]);
        $this->assertSame(140.0, (float) ProductSale::where('channel', 'wholesale')->firstOrFail()->unit_price);
        $this->assertSame(100.0, (float) ProductSale::where('channel', 'unit')->firstOrFail()->unit_cost);
        $product->delete();
        $this->get('/sales')->assertOk()->assertSee('ABC-123-MP')->assertSee('João Silva');
        $this->get('/dashboard')->assertOk()->assertSee('1.180,00 MT');
    }

    public function test_sales_page_shows_only_sale_cards_above_recent_history(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $productA = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $productB = Product::create(['brand' => 'Galp', 'weight_kg' => 6, 'quantity' => 7, 'purchase_price' => 80, 'reseller_price' => 100, 'unit_price' => 120]);
        $standA = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $standB = Location::create(['name' => 'Banca Sul', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $productA->id, 'location_id' => $standA->id, 'quantity' => 5]);
        ProductStandStock::create(['product_id' => $productB->id, 'location_id' => $standA->id, 'quantity' => 2]);
        ProductStandStock::create(['product_id' => $productA->id, 'location_id' => $standB->id, 'quantity' => 3]);

        $this->actingAs($this->owner());
        $response = $this->get('/sales')->assertOk()
            ->assertSee('Venda a grosso')->assertSee('Vendas por unidade')->assertSee('<h2>Histórico de vendas</h2>', false)
            ->assertDontSee('Estoque para venda')->assertDontSee('Vendas acumuladas · hoje')
            ->assertViewHas('centralStock', fn ($stock) => $stock[$productA->id] === 12 && $stock[$productB->id] === 5)
            ->assertViewHas('standStock', fn ($stock) => $stock[$standA->id][$productA->id] === 5
                && $stock[$standA->id][$productB->id] === 2 && $stock[$standB->id][$productA->id] === 3);
        $this->assertLessThan(
            strpos($response->getContent(), '<h2>Histórico de vendas</h2>'),
            strpos($response->getContent(), 'class="operation-grid ')
        );

        $seller = User::create(['name' => 'Banca Norte', 'username' => 'norte', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $standA->id]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());
        $this->actingAs($seller);
        $this->get('/sales')->assertOk()->assertSee('Vendas por unidade')->assertDontSee('<h2>Venda a grosso</h2>', false)
            ->assertDontSee('Estoque para venda')->assertDontSee('Banca Sul')
            ->assertViewHas('standStock', fn ($stock) => $stock->has($standA->id) && ! $stock->has($standB->id));
    }

    public function test_sales_page_no_longer_shows_accumulated_metrics_for_a_point_seller(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $north = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $south = Location::create(['name' => 'Banca Sul', 'kind' => 'physical', 'is_sales_point' => true]);
        $seller = User::create(['name' => 'Vendedor Norte', 'username' => 'vendedor-norte', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $north->id]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());
        $seller->directPermissions()->attach(Permission::where('key', 'sales.profit.view')->firstOrFail());

        foreach ([[$north, 2, now()], [$north, 4, now()->subDay()], [$south, 3, now()]] as [$location, $quantity, $soldAt]) {
            $order = SaleOrder::create(['channel' => 'unit', 'location_id' => $location->id, 'sold_at' => $soldAt]);
            ProductSale::create([
                'sale_order_id' => $order->id, 'product_id' => $product->id, 'channel' => 'unit',
                'location_id' => $location->id, 'quantity' => $quantity, 'unit_price' => 160,
                'unit_cost' => 100, 'sold_at' => $soldAt,
            ]);
        }

        $this->actingAs($seller)->get('/sales')->assertOk()
            ->assertSee('Vendas por unidade')->assertSee('<h2>Histórico de vendas</h2>', false)
            ->assertDontSee('Vendas acumuladas · hoje')->assertDontSee('Margem do dia');
    }

    public function test_allocation_stock_table_shows_total_quantity_for_each_location(): void
    {
        $this->actingAs($this->owner());
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Galp', 'weight_kg' => 6, 'quantity' => 10, 'purchase_price' => 80, 'reseller_price' => 100, 'unit_price' => 120]);
        $north = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $south = Location::create(['name' => 'Banca Sul', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $first->id, 'location_id' => $north->id, 'quantity' => 5]);
        ProductStandStock::create(['product_id' => $second->id, 'location_id' => $north->id, 'quantity' => 2]);
        ProductStandStock::create(['product_id' => $first->id, 'location_id' => $south->id, 'quantity' => 3]);
        ProductStandStock::create(['product_id' => $second->id, 'location_id' => $south->id, 'quantity' => 1]);

        $response = $this->get('/allocations')->assertOk()
            ->assertViewHas('centralTotal', 19)
            ->assertViewHas('overallTotal', 30)
            ->assertViewHas('standTotals', fn ($totals) => $totals[$north->id] === 7 && $totals[$south->id] === 4)
            ->assertSee('Total por local');
        $this->assertMatchesRegularExpression(
            '/<tr class="allocation-totals">\s*<th scope="row">Total por local<\/th>\s*<th class="num">19<\/th>\s*<th class="num">7<\/th>\s*<th class="num">4<\/th>\s*<th class="num">30<\/th>/s',
            $response->getContent()
        );
    }

    public function test_new_permissions_can_be_assigned_to_existing_group_and_user(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $owner = $this->owner();
        $sales = Permission::where('key', 'sales.unit.create')->firstOrFail();
        $allocations = Permission::where('key', 'allocations.manage')->firstOrFail();
        $group = AccessGroup::create(['name' => 'Vendedores']);
        $seller = User::create(['name' => 'Vendedor', 'username' => 'vendedor', 'password' => 'vendedor12345', 'is_active' => true]);
        $seller->groups()->attach($group);

        $this->actingAs($owner);
        $this->get("/access/groups/{$group->id}/edit")->assertOk()->assertSee('Registar vendas por unidade');
        $this->patch("/access/groups/{$group->id}", ['name' => 'Vendedores', 'permissions' => [$sales->id]])->assertSessionHas('success');
        $this->get("/access/users/{$seller->id}/edit")->assertOk()->assertSee('Alocar botijas às bancas');
        $this->patch("/access/users/{$seller->id}", ['name' => 'Vendedor', 'username' => 'vendedor', 'is_active' => 1, 'groups' => [$group->id], 'permissions' => [$allocations->id]])->assertSessionHas('success');

        $this->actingAs($seller->fresh());
        $this->get('/sales')->assertOk();
        $this->get('/allocations')->assertOk();
        $this->get('/dashboard')->assertOk()->assertDontSee('Investimento total');
        $this->get('/access/users')->assertForbidden();
    }

    public function test_sales_page_shows_only_shared_group_history_and_general_history_requires_permission(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $warehouse = Location::where('kind', 'warehouse')->firstOrFail();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $salesPermission = Permission::where('key', 'sales.wholesale.create')->firstOrFail();
        $historyPermission = Permission::where('key', 'sales.history.view')->firstOrFail();
        $groupA = AccessGroup::create(['name' => 'Equipa A']);
        $groupB = AccessGroup::create(['name' => 'Equipa B']);
        $groupA->permissions()->attach($salesPermission);
        $groupB->permissions()->attach($salesPermission);

        $sellerA = User::create(['name' => 'Vendedor A', 'username' => 'vendedora', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $warehouse->id]);
        $colleagueA = User::create(['name' => 'Colega A', 'username' => 'colegaa', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $warehouse->id]);
        $sellerB = User::create(['name' => 'Vendedor B', 'username' => 'vendedorb', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $warehouse->id]);
        $auditor = User::create(['name' => 'Auditor', 'username' => 'auditor', 'password' => 'password12345', 'is_active' => true]);
        $sellerA->groups()->attach($groupA);
        $colleagueA->groups()->attach($groupA);
        $sellerB->groups()->attach($groupB);
        $auditor->directPermissions()->attach($historyPermission);

        foreach ([[$sellerA, 'AAA-111', 'Motorista A'], [$colleagueA, 'AAB-222', 'Motorista Colega'], [$sellerB, 'BBB-333', 'Motorista B']] as [$seller, $plate, $driver]) {
            $this->actingAs($seller);
            $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1, 'truck_plate' => $plate, 'driver_name' => $driver])
                ->assertSessionHas('success');
        }

        $otherSale = SaleOrder::where('created_by_user_id', $sellerB->id)->firstOrFail()->items()->firstOrFail();
        $this->actingAs($sellerA);
        $this->get('/sales')->assertOk()->assertSee('AAA-111')->assertSee('AAB-222')->assertDontSee('BBB-333');
        $this->get('/sales/history')->assertForbidden();
        $this->post("/sales/{$otherSale->id}/cancel")->assertForbidden();
        $this->get("/sales/{$otherSale->id}/delivery-guide")->assertForbidden();

        $auditor->directPermissions()->attach(Permission::where('key', 'documents.print')->firstOrFail());
        $this->actingAs($auditor);
        $this->get('/')->assertRedirect('/dashboard');
        $this->get('/sales')->assertForbidden();
        $this->get('/sales/history')->assertOk()->assertSee('AAA-111')->assertSee('AAB-222')->assertSee('BBB-333')
            ->assertDontSee('Registar venda a grosso')->assertDontSee('Cancelar');
        $this->get('/dashboard')->assertOk()->assertSee('href="'.route('sales.history').'"', false);
    }

    public function test_general_history_filters_daily_weekly_monthly_and_exports_matching_pdf(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $owner = $this->owner();
        $auditor = User::create(['name' => 'Auditor', 'username' => 'auditor', 'password' => 'password12345', 'is_active' => true]);
        $auditor->directPermissions()->attach(Permission::where('key', 'sales.history.view')->firstOrFail());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);

        foreach ([
            ['2026-09-30 12:00:00', 'wholesale', 1, 140, false],
            ['2026-10-19 09:00:00', 'wholesale', 2, 140, false],
            ['2026-10-22 14:00:00', 'unit', 3, 160, false],
            ['2026-10-22 15:00:00', 'unit', 5, 160, true],
        ] as [$date, $channel, $quantity, $price, $cancelled]) {
            $order = SaleOrder::create([
                'channel' => $channel, 'location_id' => $channel === 'unit' ? $stand->id : null,
                'truck_plate' => $channel === 'wholesale' ? 'ABC-123-MP' : null,
                'driver_name' => $channel === 'wholesale' ? 'Motorista' : null,
                'created_by_user_id' => $owner->id, 'sold_at' => $date,
                'cancelled_at' => $cancelled ? $date : null,
            ]);
            ProductSale::create([
                'sale_order_id' => $order->id, 'product_id' => $product->id,
                'channel' => $channel, 'location_id' => $channel === 'unit' ? $stand->id : null,
                'quantity' => $quantity, 'unit_price' => $price, 'unit_cost' => 100,
                'created_by_user_id' => $owner->id, 'sold_at' => $date,
            ]);
        }

        foreach ([
            ['2026-09-30', 'approved', 1000],
            ['2026-10-20', 'approved', 1200],
            ['2026-10-22', 'approved', 5000],
            ['2026-10-22', 'pending', 2000],
            ['2026-10-22', 'rejected', 3000],
            ['2026-10-22', 'cancelled', 4000],
        ] as [$date, $status, $amountCents]) {
            OperationalExpense::create([
                'expense_date' => $date, 'category' => 'Outros',
                'description' => 'Despesa operacional de teste', 'amount_cents' => $amountCents,
                'status' => $status, 'created_by_user_id' => $owner->id,
            ]);
        }

        $auditor->directPermissions()->attach(Permission::where('key', 'documents.print')->firstOrFail());
        $this->actingAs($auditor);
        $this->get('/sales/history?period=day&date=2026-10-22')->assertOk()
            ->assertSee('Vendas diárias')->assertSee('Exportar este período em PDF')
            ->assertSee('data-products-by-point-open', false)
            ->assertSee('id="products-by-point-dialog"', false)
            ->assertSee('data-products-by-point-close', false)
            ->assertSee('<div class="tablewrap"><table>', false)
            ->assertSee('Dia 22/10/2026')->assertSee('480,00 MT')
            ->assertSee('Despesas operacionais')->assertSee('50,00 MT')
            ->assertDontSee('Lucro:')->assertDontSee('Lucro total:')
            ->assertViewHas('expenseSummary', fn ($expenses) => $expenses['count'] === 1 && $expenses['amount_cents'] === 5000)
            ->assertViewHas('summary', fn ($summary) => $summary['unit']['orders'] === 1
                && $summary['unit']['quantity'] === 3 && $summary['unit']['revenue_cents'] === 48000
                && $summary['unit']['margin_cents'] === 18000)
            ->assertViewHas('orders', fn ($orders) => $orders->total() === 1);
        $this->get('/sales/history?period=week&date=2026-10-25')->assertOk()
            ->assertSee('Semana de 19/10/2026 a 25/10/2026')
            ->assertViewHas('expenseSummary', fn ($expenses) => $expenses['count'] === 2 && $expenses['amount_cents'] === 6200)
            ->assertViewHas('orders', fn ($orders) => $orders->total() === 2);
        $this->get('/sales/history?period=month&date=2026-10-01')->assertOk()
            ->assertSee('Mês de 10/2026')
            ->assertViewHas('expenseSummary', fn ($expenses) => $expenses['count'] === 2 && $expenses['amount_cents'] === 6200)
            ->assertViewHas('orders', fn ($orders) => $orders->total() === 2);
        $this->get('/sales/history')->assertOk()
            ->assertViewHas('expenseSummary', fn ($expenses) => $expenses['count'] === 3 && $expenses['amount_cents'] === 7200)
            ->assertViewHas('orders', fn ($orders) => $orders->total() === 3);
        $this->get('/sales/history?period=year&date=2026-10-22')->assertSessionHasErrors('period');
        $this->get('/sales/history?period=day&date=invalida')->assertSessionHasErrors('date');

        $pdf = $this->get('/sales/history/pdf?period=day&date=2026-10-22')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('private', $pdf->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        $this->assertStringContainsString('historico-vendas-day-2026-10-22.pdf', $pdf->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-1.4', $pdf->getContent());
        $this->assertStringContainsString('Banca Centro', $pdf->getContent());
        $this->assertStringNotContainsString('ABC-123-MP', $pdf->getContent());
        $this->assertStringNotContainsString('Lucro:', $pdf->getContent());
        $this->assertStringNotContainsString('MARGEM', $pdf->getContent());
        $this->assertStringContainsString('Despesas operacionais aprovadas: 50,00 MT', $pdf->getContent());

        $auditor->directPermissions()->attach(Permission::where('key', 'sales.profit.view')->firstOrFail());
        $this->get('/sales/history')->assertOk()
            ->assertViewHas('summary', fn ($summary) => $summary['wholesale']['margin_cents'] === 12000
                && $summary['unit']['margin_cents'] === 18000)
            ->assertSee('Lucro: 120,00 MT')->assertSee('Lucro: 180,00 MT')
            ->assertSee('Lucro total: 300,00 MT');
        $profitPdf = $this->get('/sales/history/pdf')->assertOk()->getContent();
        $this->assertStringContainsString('Lucro: 120,00 MT', $profitPdf);
        $this->assertStringContainsString('Lucro: 180,00 MT', $profitPdf);
        $this->assertStringContainsString('Lucro: 300,00 MT', $profitPdf);

        $outsider = User::create(['name' => 'Sem acesso', 'username' => 'semacesso', 'password' => 'password12345', 'is_active' => true]);
        $this->actingAs($outsider);
        $this->get('/sales/history/pdf?period=day&date=2026-10-22')->assertForbidden();
    }

    public function test_general_history_pdf_includes_sales_beyond_the_first_page(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 100, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        for ($number = 1; $number <= 52; $number++) {
            $order = SaleOrder::create([
                'channel' => 'wholesale', 'truck_plate' => 'ABC-123-MP',
                'driver_name' => 'Motorista', 'sold_at' => '2026-10-22 09:00:00',
            ]);
            ProductSale::create([
                'sale_order_id' => $order->id, 'product_id' => $product->id,
                'channel' => 'wholesale', 'quantity' => 1,
                'unit_price' => 140, 'unit_cost' => 100, 'sold_at' => $order->sold_at,
            ]);
        }

        $this->get('/sales/history?period=day&date=2026-10-22')->assertOk()
            ->assertViewHas('orders', fn ($orders) => $orders->total() === 52 && $orders->count() === 50)
            ->assertSee('period=day&amp;date=2026-10-22&amp;page=2', false);
        $pdf = $this->get('/sales/history/pdf?period=day&date=2026-10-22')->assertOk()->getContent();
        $this->assertStringContainsString('#000001', $pdf);
        $this->assertStringContainsString('#000052', $pdf);
        $this->assertMatchesRegularExpression('/\/Count (?:[2-9]|[1-9][0-9]+)/', $pdf);
    }

    public function test_general_history_shows_daily_sales_for_each_physical_point(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $owner = $this->owner();
        $auditor = User::create(['name' => 'Auditor', 'username' => 'auditor', 'password' => 'password12345', 'is_active' => true]);
        $auditor->directPermissions()->attach(Permission::where('key', 'sales.history.view')->firstOrFail());
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Nova Gás', 'weight_kg' => 6, 'quantity' => 20, 'purchase_price' => 50, 'reseller_price' => 75, 'unit_price' => 90]);
        $north = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $south = Location::create(['name' => 'Banca Sul', 'kind' => 'physical', 'is_sales_point' => true]);
        $empty = Location::create(['name' => 'Banca Vazia', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $first->id, 'location_id' => $north->id, 'quantity' => 4]);
        ProductStandStock::create(['product_id' => $second->id, 'location_id' => $north->id, 'quantity' => 2]);
        ProductStandStock::create(['product_id' => $first->id, 'location_id' => $south->id, 'quantity' => 5]);

        foreach ([
            [$north, '2026-10-22 10:00:00', false, [[$first, 2, 160, 100], [$second, 1, 90, 50]]],
            [$south, '2026-10-22 11:00:00', false, [[$first, 3, 160, 100]]],
            [$south, '2026-10-22 12:00:00', true, [[$first, 5, 160, 100]]],
            [$north, '2026-10-23 09:00:00', false, [[$first, 4, 160, 100]]],
        ] as [$point, $date, $cancelled, $items]) {
            $order = SaleOrder::create([
                'channel' => 'unit', 'location_id' => $point->id, 'created_by_user_id' => $owner->id,
                'sold_at' => $date, 'cancelled_at' => $cancelled ? $date : null,
            ]);
            foreach ($items as [$product, $quantity, $price, $cost]) {
                ProductSale::create([
                    'sale_order_id' => $order->id, 'product_id' => $product->id,
                    'channel' => 'unit', 'location_id' => $point->id, 'quantity' => $quantity,
                    'unit_price' => $price, 'unit_cost' => $cost, 'sold_at' => $date,
                ]);
            }
        }

        $this->actingAs($auditor)->get('/sales/history?period=day&date=2026-10-22')->assertOk()
            ->assertSee('Vendas por posto · 22/10/2026')->assertSee('Banca Vazia')
            ->assertSee('Total das bancas')->assertDontSee('<th class="num">Margem</th>', false)
            ->assertViewHas('pointDaily', function ($daily) use ($north, $south, $empty) {
                $rows = collect($daily['rows'])->keyBy(fn ($row) => $row['location']->id);
                return $rows[$north->id]['orders'] === 1 && $rows[$north->id]['quantity'] === 3
                    && $rows[$north->id]['revenue_cents'] === 41000 && $rows[$north->id]['margin_cents'] === 16000
                    && $rows[$south->id]['orders'] === 1 && $rows[$south->id]['quantity'] === 3
                    && $rows[$south->id]['revenue_cents'] === 48000
                    && $rows[$empty->id]['orders'] === 0 && $rows[$empty->id]['revenue_cents'] === 0
                    && $daily['totals']['orders'] === 2 && $daily['totals']['quantity'] === 6
                    && $daily['totals']['revenue_cents'] === 89000;
            });

        $auditor->directPermissions()->attach(Permission::where('key', 'sales.profit.view')->firstOrFail());
        $this->get('/sales/history?period=day&date=2026-10-22')->assertOk()
            ->assertSee('<th class="num">Margem</th>', false)
            ->assertSee('340,00 MT');
        $this->get('/sales/history?period=week&date=2026-10-25')->assertOk()
            ->assertViewHas('pointDaily', fn ($daily) => $daily['label'] === '25/10/2026'
                && $daily['totals']['orders'] === 0);

        $filtered = $this->get('/sales/history?period=day&date=2026-10-22&location_id='.$north->id)->assertOk()
            ->assertSee('Estoque disponível')->assertSee('Produtos por posto')->assertSee('O alerta de estoque mínimo');
        $filtered->assertViewHas('summary', fn ($summary) => $summary['unit']['orders'] === 1
                && $summary['unit']['revenue_cents'] === 41000 && $summary['wholesale']['orders'] === 0)
            ->assertViewHas('pointDaily', fn ($daily) => count($daily['rows']) === 1
                && $daily['rows'][0]['location']->id === $north->id
                && count($daily['rows'][0]['products']) === 2
                && collect($daily['rows'][0]['products'])->pluck('stock')->sort()->values()->all() === [2, 4])
            ->assertViewHas('orders', fn ($orders) => $orders->total() === 1);

        $this->get('/sales/history?period=day&date=2026-10-23&location_id='.$north->id)->assertOk()
            ->assertViewHas('previousSummary', fn ($previous) => $previous['summary']['unit']['revenue_cents'] === 41000)
            ->assertSee('dia anterior');

        $auditor->directPermissions()->attach(Permission::where('key', 'documents.print')->firstOrFail());
        $pdf = $this->get('/sales/history/pdf?period=day&date=2026-10-22&location_id='.$north->id)->assertOk()->getContent();
        $this->assertStringContainsString('VENDAS POR POSTO', $pdf);
        $this->assertStringContainsString('Banca Norte', $pdf);
        $this->assertStringNotContainsString('Banca Sul', $pdf);
        $this->assertStringContainsString('MARGEM', $pdf);
    }

    public function test_seller_is_restricted_to_assigned_stand_or_vehicle(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $owner = $this->owner();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $standOne = Location::create(['name' => 'Banca 1', 'kind' => 'physical', 'is_sales_point' => true]);
        $standTwo = Location::create(['name' => 'Banca 2', 'kind' => 'physical', 'is_sales_point' => true]);
        $vehicle = Location::create(['name' => 'Carro A', 'kind' => 'vehicle', 'plate' => 'ABC-123-MP', 'is_sales_point' => true]);
        $this->actingAs($owner);
        foreach ([$standOne, $standTwo] as $stand) {
            $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 4])->assertSessionHas('success');
        }
        $unitSales = Permission::where('key', 'sales.unit.create')->firstOrFail();
        $wholesaleSales = Permission::where('key', 'sales.wholesale.create')->firstOrFail();
        $standSeller = User::create(['name' => 'Banca Um', 'username' => 'banca1', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $standOne->id]);
        $standSeller->directPermissions()->attach($unitSales);
        $vehicleSeller = User::create(['name' => 'Motorista', 'username' => 'motorista', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $vehicle->id]);
        $vehicleSeller->directPermissions()->attach($wholesaleSales);

        $this->actingAs($standSeller);
        $this->get('/sales')->assertOk()->assertSee('Banca 1')->assertDontSee('Registar venda a grosso');
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $standTwo->id, 'quantity' => 1])->assertForbidden();
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João'])->assertForbidden();
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $standOne->id, 'quantity' => 1])->assertSessionHas('success');

        $this->actingAs($vehicleSeller);
        $this->get('/sales')->assertOk()->assertDontSee('Registar venda por unidade');
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $standOne->id, 'quantity' => 1])->assertForbidden();
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1, 'truck_plate' => 'OUTRA-111', 'driver_name' => 'João'])->assertSessionHasErrors('truck_plate');
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1, 'truck_plate' => 'abc-123-mp', 'driver_name' => 'João'])->assertSessionHas('success');
        $this->assertDatabaseHas('product_sales', ['channel' => 'wholesale', 'vehicle_location_id' => $vehicle->id, 'truck_plate' => 'ABC-123-MP']);
        $this->get('/sales')->assertOk()->assertDontSee('Banca Um');
        $this->assertSame(18, $product->fresh()->quantity);
    }

    public function test_insufficient_stock_and_invalid_stand_do_not_change_balances(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca 1', 'kind' => 'physical', 'is_sales_point' => true]);
        $truck = Location::create(['name' => 'Carro A', 'kind' => 'vehicle', 'is_sales_point' => true]);

        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 8])->assertSessionHas('success');
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 3])->assertSessionHasErrors('quantity');
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $truck->id, 'quantity' => 1])->assertSessionHasErrors('location_id');
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 3, 'truck_plate' => 'ABC-123', 'driver_name' => 'João'])->assertSessionHasErrors('items.0.quantity');
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1, 'truck_plate' => '', 'driver_name' => 'João'])->assertSessionHasErrors('truck_plate');
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 9])->assertSessionHasErrors('items.0.quantity');
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $truck->id, 'quantity' => 1])->assertSessionHasErrors('location_id');

        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertSame(8, ProductStandStock::firstOrFail()->quantity);
        $this->assertSame(0, ProductSale::count());
        $this->assertSame(1, ProductAllocation::count());
    }

    public function test_cancellation_restores_the_correct_stock_and_removes_sales_from_metrics(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca 1', 'kind' => 'physical', 'is_sales_point' => true]);

        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 8])->assertSessionHas('success');
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 5, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva'])->assertSessionHas('success');
        $wholesale = ProductSale::where('channel', 'wholesale')->firstOrFail();
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 3])->assertSessionHas('success');
        $unit = ProductSale::where('channel', 'unit')->firstOrFail();
        $this->assertSame(12, $product->fresh()->quantity);

        $this->get('/sales')->assertOk()->assertSee('data-cancel-sale-dialog', false)
            ->assertSee('Motivo do cancelamento')->assertDontSee("onsubmit=\"return confirm('Cancelar esta venda", false);
        $this->get("/sales/{$unit->id}/cancel")->assertOk()
            ->assertSee('Cancelar venda')->assertSee('Motivo do cancelamento')
            ->assertSee('action="'.route('sales.cancel', $unit).'"', false);
        $this->assertNull($unit->fresh()->cancelled_at);
        $this->post("/sales/{$unit->id}/cancel")->assertSessionHasErrors('cancellation_reason');
        $this->post("/sales/{$unit->id}/cancel", ['cancellation_reason' => '   '])->assertSessionHasErrors('cancellation_reason');
        $this->assertSame(12, $product->fresh()->quantity);
        $this->assertNull($unit->fresh()->cancelled_at);
        $this->post("/sales/{$unit->id}/cancel", ['cancellation_reason' => ' Cliente desistiu '])->assertSessionHas('success');
        $this->assertSame(15, $product->fresh()->quantity);
        $this->assertSame(8, ProductStandStock::firstOrFail()->quantity);
        $this->assertNotNull($unit->fresh()->cancelled_at);
        $this->assertSame($owner->id, $unit->fresh()->cancelled_by_user_id);
        $this->assertSame('Cliente desistiu', $unit->order->fresh()->cancellation_reason);
        $this->get("/sales/{$unit->id}/cancel")->assertOk()
            ->assertSee('Esta venda já foi cancelada.')
            ->assertDontSee('Confirmar cancelamento');
        $this->assertSame(0, app(SalesMetrics::class)->build()['unit']['revenue_cents']);
        $this->post("/sales/{$unit->id}/cancel", ['cancellation_reason' => 'Duplicado'])->assertStatus(409);
        $this->assertSame(15, $product->fresh()->quantity);

        $product->delete();
        $this->post("/sales/{$wholesale->id}/cancel", ['cancellation_reason' => 'Erro no carregamento'])->assertSessionHas('success');
        $this->assertSame(20, $product->fresh()->quantity);
        $this->assertSame(8, ProductStandStock::firstOrFail()->quantity);
        $this->assertSame(0, app(SalesMetrics::class)->build()['wholesale']['revenue_cents']);
        $this->get('/sales')->assertOk()->assertSee('João Silva')->assertSee('Cliente desistiu')
            ->assertDontSee('<th class="num">Margem</th>', false)
            ->assertDontSee('<th>Estado</th>', false)
            ->assertDontSee('Cancelada');
        $this->get("/sales/{$wholesale->id}/delivery-guide")->assertStatus(409);
    }

    public function test_confirmed_daily_closure_hides_cancellation_and_direct_link_explains_why(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 3])->assertSessionHas('success');
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 1])->assertSessionHas('success');
        $sale = ProductSale::firstOrFail();
        DailyStandClosure::create([
            'location_id' => $stand->id,
            'business_date' => $sale->sold_at->toDateString(),
            'created_by_user_id' => $owner->id,
        ]);

        $this->get('/sales/unit')->assertOk()->assertSee('Ver fecho')
            ->assertDontSee('data-cancel-url="'.route('sales.cancel', $sale).'"', false);
        $this->get("/sales/{$sale->id}/cancel")->assertOk()
            ->assertSee('fecho confirmado')->assertSee('Abrir fecho diário desta banca')
            ->assertDontSee('Confirmar cancelamento');
        $this->post("/sales/{$sale->id}/cancel", ['cancellation_reason' => 'Erro'])
            ->assertStatus(409);
        $this->assertNull($sale->fresh()->cancelled_at);
    }

    public function test_wholesale_guide_can_be_downloaded_and_is_limited_to_the_assigned_vehicle(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $owner = $this->owner();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $vehicle = Location::create(['name' => 'Carro A', 'kind' => 'vehicle', 'plate' => 'ABC-123-MP', 'is_sales_point' => true]);
        $otherVehicle = Location::create(['name' => 'Carro B', 'kind' => 'vehicle', 'plate' => 'DEF-456-MP', 'is_sales_point' => true]);
        $salesPermission = Permission::where('key', 'sales.wholesale.create')->firstOrFail();
        $driver = User::create(['name' => 'Motorista', 'username' => 'motorista', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $vehicle->id]);
        $driver->directPermissions()->attach([$salesPermission->id, Permission::where('key', 'documents.print')->firstOrFail()->id]);
        $otherDriver = User::create(['name' => 'Outro', 'username' => 'outro', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $otherVehicle->id]);
        $otherDriver->directPermissions()->attach($salesPermission);

        $this->actingAs($driver);
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 2, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva', 'generate_delivery_guide' => 1])
            ->assertRedirect();
        $sale = ProductSale::firstOrFail();
        $response = $this->get("/sales/{$sale->id}/delivery-guide")->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-1.4', $response->getContent());
        $this->assertStringContainsString('ABC-123-MP', $response->getContent());
        $this->assertStringContainsString(iconv('UTF-8', 'Windows-1252', 'João Silva'), $response->getContent());
        $this->assertStringContainsString('guia-entrega-000001.pdf', $response->headers->get('Content-Disposition'));
        $this->get('/sales')->assertOk()->assertSee('Guia PDF')->assertSee('Cancelar');

        $this->actingAs($otherDriver);
        $this->get("/sales/{$sale->id}/delivery-guide")->assertForbidden();
        $this->post("/sales/{$sale->id}/cancel")->assertForbidden();
        $this->assertSame(8, $product->fresh()->quantity);

        $this->actingAs($owner);
        $this->post("/sales/{$sale->id}/cancel", ['cancellation_reason' => 'Venda anulada'])->assertSessionHas('success');
        $this->assertSame(10, $product->fresh()->quantity);
    }

    public function test_multi_item_sales_cancel_all_items_and_keep_their_prices(): void
    {
        $this->actingAs($this->owner());
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Galp', 'weight_kg' => 11, 'quantity' => 20, 'purchase_price' => 180, 'reseller_price' => 240, 'unit_price' => 260]);
        $stand = Location::create(['name' => 'Banca 1', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $first->id, 'location_id' => $stand->id, 'quantity' => 5])->assertSessionHas('success');
        $this->post('/allocations', ['product_id' => $second->id, 'location_id' => $stand->id, 'quantity' => 6])->assertSessionHas('success');
        $this->get('/sales')->assertOk()->assertSee('Adicionar produto à mesma venda')
            ->assertSee('Todos ficarão na mesma venda e guia.')
            ->assertSee('data-sale-item-count', false);

        $this->post('/sales/wholesale', [
            'items' => [['product_id' => $first->id, 'quantity' => 3], ['product_id' => $second->id, 'quantity' => 4]],
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva', 'generate_delivery_guide' => 1,
        ])->assertRedirect();
        $order = SaleOrder::firstOrFail();
        $this->assertSame(2, $order->items()->count());
        $this->assertSame(17, $first->fresh()->quantity);
        $this->assertSame(16, $second->fresh()->quantity);
        $this->assertSame(138000, app(SalesMetrics::class)->build()['wholesale']['revenue_cents']);
        $guide = $this->get('/sales/'.$order->items()->firstOrFail()->id.'/delivery-guide')->assertOk();
        $this->assertStringContainsString('Petro Gas', $guide->getContent());
        $this->assertStringContainsString('Galp', $guide->getContent());
        $this->assertStringContainsString('1.380,00 MT', $guide->getContent());
        $this->get('/sales')->assertOk()->assertSee('Petro Gas')->assertSee('Galp')->assertSee('1.380,00 MT');

        $this->post('/sales/'.$order->items()->orderByDesc('id')->firstOrFail()->id.'/cancel', ['cancellation_reason' => 'Erro nos itens'])->assertSessionHas('success');
        $this->assertSame(20, $first->fresh()->quantity);
        $this->assertSame(20, $second->fresh()->quantity);
        $this->assertNotNull($order->fresh()->cancelled_at);
        $this->assertSame(2, $order->items()->whereNotNull('cancelled_at')->count());
        $this->assertSame(0, app(SalesMetrics::class)->build()['wholesale']['revenue_cents']);

        $this->post('/sales/unit', [
            'location_id' => $stand->id,
            'items' => [['product_id' => $first->id, 'quantity' => 2], ['product_id' => $second->id, 'quantity' => 3]],
        ])->assertSessionHas('success');
        $unitOrder = SaleOrder::where('channel', 'unit')->firstOrFail();
        $this->assertSame(18, $first->fresh()->quantity);
        $this->assertSame(17, $second->fresh()->quantity);
        $this->assertSame(3, ProductStandStock::where('product_id', $first->id)->value('quantity'));
        $this->assertSame(3, ProductStandStock::where('product_id', $second->id)->value('quantity'));
        $this->assertSame(110000, app(SalesMetrics::class)->build()['unit']['revenue_cents']);

        $this->post('/sales/'.$unitOrder->items()->firstOrFail()->id.'/cancel', ['cancellation_reason' => 'Cliente devolveu'])->assertSessionHas('success');
        $this->assertSame(20, $first->fresh()->quantity);
        $this->assertSame(20, $second->fresh()->quantity);
        $this->assertSame(5, ProductStandStock::where('product_id', $first->id)->value('quantity'));
        $this->assertSame(6, ProductStandStock::where('product_id', $second->id)->value('quantity'));
        $this->assertSame(0, app(SalesMetrics::class)->build()['unit']['revenue_cents']);
    }

    public function test_invalid_multi_item_sale_rolls_back_every_product(): void
    {
        $this->actingAs($this->owner());
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Galp', 'weight_kg' => 11, 'quantity' => 1, 'purchase_price' => 180, 'reseller_price' => 240, 'unit_price' => 260]);
        $this->post('/sales/wholesale', [
            'items' => [['product_id' => $first->id, 'quantity' => 2], ['product_id' => $second->id, 'quantity' => 2]],
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva',
        ])->assertSessionHasErrors('items.1.quantity');
        $this->assertSame(10, $first->fresh()->quantity);
        $this->assertSame(1, $second->fresh()->quantity);
        $this->assertSame(0, SaleOrder::count());
        $this->assertSame(0, ProductSale::count());

        $this->post('/sales/wholesale', [
            'items' => [['product_id' => $first->id, 'quantity' => 1], ['product_id' => $first->id, 'quantity' => 1]],
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva',
        ])->assertSessionHasErrors('items.0.product_id');
        $this->assertSame(0, SaleOrder::count());

        $stand = Location::create(['name' => 'Banca 1', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $first->id, 'location_id' => $stand->id, 'quantity' => 4])->assertSessionHas('success');
        $this->post('/allocations', ['product_id' => $second->id, 'location_id' => $stand->id, 'quantity' => 1])->assertSessionHas('success');
        $this->post('/sales/unit', [
            'location_id' => $stand->id,
            'items' => [['product_id' => $first->id, 'quantity' => 1], ['product_id' => $second->id, 'quantity' => 2]],
        ])->assertSessionHasErrors('items.1.quantity');
        $this->assertSame(10, $first->fresh()->quantity);
        $this->assertSame(1, $second->fresh()->quantity);
        $this->assertSame(4, ProductStandStock::where('product_id', $first->id)->value('quantity'));
        $this->assertSame(1, ProductStandStock::where('product_id', $second->id)->value('quantity'));
        $this->assertSame(0, SaleOrder::count());
    }

    public function test_delivery_guide_has_all_items_across_pages(): void
    {
        $this->actingAs($this->owner());
        $items = [];
        for ($number = 1; $number <= 12; $number++) {
            $product = Product::create(['brand' => 'Marca '.$number, 'weight_kg' => 9, 'quantity' => 2, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
            $items[] = ['product_id' => $product->id, 'quantity' => 1];
        }
        $this->post('/sales/wholesale', ['items' => $items, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva'])->assertSessionHas('success');
        $order = SaleOrder::firstOrFail();
        $content = $this->get('/sales/'.$order->items()->firstOrFail()->id.'/delivery-guide')->assertOk()->getContent();
        $this->assertStringContainsString('/Count 2', $content);
        foreach (range(1, 12) as $number) {
            $this->assertStringContainsString('Marca '.$number, $content);
        }
    }

    public function test_sales_accept_registered_or_generic_customer_and_keep_customer_in_history_and_guide(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca 1', 'kind' => 'physical', 'is_sales_point' => true]);
        $customer = Customer::create(['name' => 'Empresa Cliente', 'type' => 'organization', 'nuit' => '400123459', 'physical_address' => 'Maputo', 'is_active' => true]);
        $inactive = Customer::create(['name' => 'Cliente Inactivo', 'type' => 'person', 'nuit' => '400123460', 'physical_address' => 'Matola', 'is_active' => false]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 6])->assertSessionHas('success');

        $this->get('/sales')->assertOk()->assertSee('Cliente genérico')->assertSee('Empresa Cliente')
            ->assertDontSee('Cliente Inactivo');
        $this->post('/sales/wholesale', [
            'product_id' => $product->id, 'quantity' => 2,
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva', 'customer_id' => $customer->id,
        ])->assertSessionHas('success');
        $wholesale = SaleOrder::where('channel', 'wholesale')->firstOrFail();
        $this->assertSame($customer->id, $wholesale->customer_id);
        $guide = $this->get('/sales/'.$wholesale->items()->firstOrFail()->id.'/delivery-guide')->assertOk()->getContent();
        $this->assertStringContainsString('Empresa Cliente', $guide);
        $this->assertStringContainsString('400123459', $guide);

        $this->post('/sales/unit', [
            'product_id' => $product->id, 'quantity' => 1, 'location_id' => $stand->id,
            'customer_id' => $customer->id,
        ])->assertSessionHas('success');
        $this->assertSame($customer->id, SaleOrder::where('channel', 'unit')->firstOrFail()->customer_id);
        $this->post('/sales/unit', [
            'product_id' => $product->id, 'quantity' => 1, 'location_id' => $stand->id,
            'customer_id' => '',
        ])->assertSessionHas('success');
        $this->assertNull(SaleOrder::where('channel', 'unit')->latest('id')->firstOrFail()->customer_id);

        $this->post('/sales/unit', [
            'product_id' => $product->id, 'quantity' => 1, 'location_id' => $stand->id,
            'customer_id' => $inactive->id,
        ])->assertSessionHasErrors('customer_id');
        $this->assertSame(3, SaleOrder::count());
        $customer->update(['is_active' => false]);
        $this->get('/sales')->assertOk()->assertSee('Empresa Cliente')->assertSee('Cliente genérico');
    }

    public function test_warehouse_damage_is_registered_separately_from_product_stock_entries(): void
    {
        $this->actingAs($this->owner());
        $this->post('/products', [
            'brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 5,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160,
        ])->assertSessionHas('success');
        $product = Product::firstOrFail();
        $this->assertSame(5, $product->quantity);
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 2, 'reason' => 'Avaria na chegada'])->assertSessionHas('success');
        $this->assertSame(2, $product->fresh()->damaged_quantity);
        $dashboard = $this->get('/dashboard')->assertViewHas('totalUnits', 3)
            ->assertViewHas('damagedUnits', 2)->assertViewHas('warehouseTotal', 5);
        $this->assertMatchesRegularExpression('/<span class="metric-label">Botijas disponíveis<\/span>\s*<strong>3<\/strong>/', $dashboard->getContent());
        $productsPage = $this->get('/products')->assertSee('Cheias disponíveis');
        $this->assertMatchesRegularExpression('/<strong>3<\/strong>\s*<small class="sale-date">2 avariadas à parte<\/small>/', $productsPage->getContent());
        $this->get('/allocations')->assertViewHas('centralTotal', 3)->assertViewHas('overallTotal', 3);
        $this->assertDatabaseHas('product_stock_entries', ['product_id' => $product->id, 'quantity_added' => 5, 'damaged_quantity_added' => 0]);
        $this->post('/products', ['brand' => 'Outra', 'weight_kg' => 6, 'quantity' => 1, 'damaged_quantity' => 1, 'purchase_price' => 100])->assertSessionHasErrors('damaged_quantity');
        $this->get('/sales')->assertOk()->assertViewHas('centralStock', fn ($stock) => $stock[$product->id] === 3);
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 4, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista'])->assertSessionHasErrors('items.0.quantity');

        $this->post("/products/{$product->id}/stock", ['quantity_added' => 3])->assertSessionHas('success');
        $this->post("/products/{$product->id}/stock", ['quantity_added' => 1, 'damaged_quantity_added' => 1])->assertSessionHasErrors('damaged_quantity_added');
        $this->assertSame(8, $product->fresh()->quantity);
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 1, 'reason' => 'Válvula danificada'])->assertSessionHas('success');
        $this->assertSame(3, $product->fresh()->damaged_quantity);
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 2, 'reason' => 'Válvula danificada'])->assertSessionHas('success');
        $this->get('/sales')->assertViewHas('centralStock', fn ($stock) => $stock[$product->id] === 3);
        $this->get('/dashboard')->assertViewHas('damagedUnits', 5)->assertViewHas('totalUnits', 3);
        $this->assertSame(3, StockDamageEvent::where('product_id', $product->id)->count());
    }

    public function test_damage_registration_only_deducts_central_stock(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 4])->assertSessionHas('success');
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 2, 'reason' => 'Fuga'])->assertSessionHas('success');
        $this->post('/damages', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 1, 'reason' => 'Válvula'])->assertSessionHasErrors('location_id');
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 5, 'reason' => 'Excesso'])->assertSessionHasErrors('quantity');
        $this->assertSame(2, $product->fresh()->damaged_quantity);
        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 4, 'damaged_quantity' => 0]);
        $this->get('/sales')->assertOk()->assertViewHas('centralStock', fn ($stock) => $stock[$product->id] === 4)
            ->assertViewHas('standStock', fn ($stock) => $stock[$stand->id][$product->id] === 4);
        $this->get('/damages')->assertOk()->assertViewHas('centralDamaged', 2)->assertSee('Registar troca do fornecedor');
        $damage = StockDamageEvent::where('kind', 'detected')->firstOrFail();
        $this->post("/damages/{$damage->id}/replacements", [])->assertSessionHasErrors(['quantity', 'replacement_date']);
    }

    public function test_supplier_replacement_restores_available_stock_without_increasing_physical_stock(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9,
            'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 3, 'reason' => 'Válvulas avariadas'])
            ->assertSessionHas('success');
        $damage = StockDamageEvent::where('kind', 'detected')->firstOrFail();
        $url = "/damages/{$damage->id}/replacements";
        $date = now()->subDay()->toDateString();
        $replacement = ['quantity' => 2,
            'replacement_date' => $date, 'supplier_name' => 'Fornecedor A',
            'reference' => 'TR-42', 'note' => 'Botijas recebidas com gás'];

        $this->post($url, [...$replacement, 'quantity' => 4])->assertSessionHasErrors('quantity');
        $this->post($url, [...$replacement, 'replacement_date' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors('replacement_date');
        $this->assertSame(3, $product->fresh()->damaged_quantity);

        $this->post($url, $replacement)->assertSessionHas('success');
        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertSame(1, $product->fresh()->damaged_quantity);
        $this->get('/sales')->assertViewHas('centralStock', fn ($stock) => $stock[$product->id] === 9);
        $productsPage = $this->get('/products')->assertViewHas('warehouseFull', 10)->assertViewHas('warehouseDamaged', 1);
        $this->assertMatchesRegularExpression('/<strong>9<\/strong>\s*<small class="sale-date">1 avariada à parte<\/small>/', $productsPage->getContent());
        $this->assertDatabaseHas('stock_damage_events', ['product_id' => $product->id,
            'kind' => 'supplier_replacement', 'quantity' => 2, 'source_damage_event_id' => $damage->id,
            'supplier_name' => 'Fornecedor A', 'reference' => 'TR-42']);
        $this->assertSame($date, StockDamageEvent::where('kind', 'supplier_replacement')->firstOrFail()->replacement_date->toDateString());
        $this->get('/damages')->assertOk()->assertSee('Troca do fornecedor')->assertSee('TR-42')
            ->assertSee('Observação: Botijas recebidas com gás');

        $this->post("/damages/{$damage->id}/cancel", ['cancellation_reason' => 'Erro'])->assertStatus(409);
        $this->post($url, $replacement)->assertSessionHasErrors('quantity');
        $this->post($url, [...$replacement, 'quantity' => 1])->assertSessionHas('success');
        $this->assertSame(0, $product->fresh()->damaged_quantity);
        $this->assertSame(10, $product->fresh()->quantity);
    }

    public function test_replacement_is_linked_to_one_occurrence_and_other_occurrences_remain_cancellable(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9,
            'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 2, 'reason' => 'Primeira avaria'])->assertSessionHas('success');
        $first = StockDamageEvent::where('kind', 'detected')->firstOrFail();
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 2, 'reason' => 'Segunda avaria'])->assertSessionHas('success');
        $second = StockDamageEvent::where('kind', 'detected')->latest('id')->firstOrFail();
        $page = $this->get('/damages')->assertOk()->assertSee('data-damage-replacement-source', false);
        preg_match('/<h2>Avariadas por produto<\/h2>.*?<\/section>/s', $page->getContent(), $balanceSection);
        preg_match('/<h2>Histórico de ocorrências<\/h2>.*?<\/section>/s', $page->getContent(), $historySection);
        $this->assertSame(1, substr_count($balanceSection[0], 'data-damage-replace-open'));
        $this->assertStringNotContainsString('data-damage-replace-open', $historySection[0]);

        $this->post("/damages/{$first->id}/replacements", ['quantity' => 1, 'replacement_date' => now()->toDateString()])
            ->assertSessionHas('success');
        $this->post("/damages/{$first->id}/replacements", ['quantity' => 2, 'replacement_date' => now()->toDateString()])
            ->assertSessionHasErrors('quantity');
        $this->post("/damages/{$first->id}/cancel", ['cancellation_reason' => 'Erro'])->assertStatus(409);
        $this->assertSame(3, $product->fresh()->damaged_quantity);
        $this->get('/damages')->assertOk()->assertSee('1 trocadas · 1 pendentes')
            ->assertSee('0 trocadas · 2 pendentes');

        $this->post("/damages/{$second->id}/cancel", ['cancellation_reason' => 'Registo duplicado'])
            ->assertSessionHas('success');
        $this->assertSame(1, $product->fresh()->damaged_quantity);
        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertDatabaseHas('stock_damage_events', ['kind' => 'supplier_replacement',
            'source_damage_event_id' => $first->id, 'quantity' => 1]);
    }

    public function test_existing_stand_damage_moves_to_central_without_changing_available_balances(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 4, 'damaged_quantity' => 2]);
        StockDamageEvent::create(['product_id' => $product->id, 'location_id' => $stand->id,
            'kind' => 'detected', 'quantity' => 2, 'reason' => 'Registo anterior', 'created_by_user_id' => auth()->id()]);

        $migration = require database_path('migrations/2026_12_13_000001_centralize_damaged_stock.php');
        $migration->up();

        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertSame(2, $product->fresh()->damaged_quantity);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id, 'location_id' => $stand->id,
            'quantity' => 2, 'damaged_quantity' => 0]);
        $this->assertDatabaseHas('stock_damage_events', ['product_id' => $product->id,
            'location_id' => $stand->id, 'reason' => 'Registo anterior']);
        $this->get('/sales')->assertViewHas('centralStock', fn ($stock) => $stock[$product->id] === 6)
            ->assertViewHas('standStock', fn ($stock) => $stock[$stand->id][$product->id] === 2);
    }

    public function test_damage_registration_only_uses_existing_central_stock(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 3, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->get('/damages')->assertOk()->assertDontSee('Como foi encontrada')->assertDontSee('Local onde foi encontrada');
        $this->post('/damages', [
            'source' => 'receipt', 'product_id' => $product->id,
            'quantity' => 3, 'reason' => 'Três válvulas danificadas na entrega',
        ])->assertSessionHasErrors('source');
        $this->assertSame(3, $product->fresh()->quantity);
        $this->assertSame(0, $product->fresh()->damaged_quantity);
        $this->post('/damages', [
            'product_id' => $product->id, 'quantity' => 4, 'reason' => 'Válvulas danificadas',
        ])->assertSessionHasErrors('quantity');
        $this->post('/damages', [
            'product_id' => $product->id, 'quantity' => 3, 'reason' => 'Três válvulas danificadas na entrega',
        ])->assertSessionHas('success');
        $this->assertSame(3, $product->fresh()->quantity);
        $this->assertSame(3, $product->fresh()->damaged_quantity);
        $this->assertSame(0, \App\Models\ProductStockEntry::count());
        $this->assertDatabaseHas('stock_damage_events', ['product_id' => $product->id, 'kind' => 'detected', 'quantity' => 3]);
        $this->get('/sales')->assertOk()->assertViewHas('centralStock', fn ($stock) => $stock[$product->id] === 0);
        $damage = StockDamageEvent::where('kind', 'detected')->firstOrFail();
        $this->post("/damages/{$damage->id}/replacements", [])->assertSessionHasErrors(['quantity', 'replacement_date']);
        $this->assertSame(3, $product->fresh()->quantity);
        $this->assertSame(3, $product->fresh()->damaged_quantity);
        $this->get('/sales')->assertViewHas('centralStock', fn ($stock) => $stock[$product->id] === 0);
        $this->get('/dashboard')->assertViewHas('totalUnits', 0)->assertViewHas('damagedUnits', 3);
    }

    public function test_additional_damage_is_a_new_occurrence_and_existing_occurrences_cannot_be_edited(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 5, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 2, 'reason' => 'Fuga'])->assertSessionHas('success');
        $event = StockDamageEvent::firstOrFail();
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 1, 'reason' => 'Válvula'])->assertSessionHas('success');
        $this->assertSame(3, $product->fresh()->damaged_quantity);
        $this->assertSame(2, StockDamageEvent::where('kind', 'detected')->count());
        $this->assertDatabaseHas('stock_damage_events', ['id' => $event->id, 'quantity' => 2, 'reason' => 'Fuga']);
        $this->patch("/damages/{$event->id}", ['product_id' => $product->id, 'quantity' => 5, 'reason' => 'Alterar'])->assertNotFound();
        $this->assertSame(3, $product->fresh()->damaged_quantity);
        $this->get('/damages')->assertOk()->assertSee('Cancelar')->assertDontSee('data-damage-edit-open');

        $event->revisions()->create([
            'changed_by_user_id' => auth()->id(), 'old_product_id' => $product->id,
            'new_product_id' => $product->id, 'old_quantity' => 1, 'new_quantity' => 2,
            'old_reason' => 'Avaria', 'new_reason' => 'Fuga',
        ]);
        $this->get('/damages')->assertOk()->assertSee('Ver 1 correção');
    }

    public function test_manual_damage_cancellation_requires_reason_and_restores_central_availability_once(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 5, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 2, 'reason' => 'Fuga'])->assertSessionHas('success');
        $event = StockDamageEvent::firstOrFail();
        $this->post("/damages/{$event->id}/cancel", [])->assertSessionHasErrors('cancellation_reason');
        $this->post("/damages/{$event->id}/cancel", ['cancellation_reason' => '  Erro de contagem  '])->assertSessionHas('success');
        $this->assertSame(0, $product->fresh()->damaged_quantity);
        $this->assertSame(5, app(\App\Services\InventoryBalances::class)->centralQuantity($product->fresh()));
        $this->assertSame('Erro de contagem', $event->fresh()->cancellation_reason);
        $this->post("/damages/{$event->id}/cancel", ['cancellation_reason' => 'Novamente'])->assertStatus(409);
        $this->patch("/damages/{$event->id}", ['product_id' => $product->id, 'quantity' => 1, 'reason' => 'Editar'])->assertNotFound();
        $this->get('/damages')->assertOk()->assertSee('Erro de contagem');
    }

    public function test_sale_damage_events_cannot_be_changed_from_damage_history(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 1, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1,
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista'])->assertSessionHas('success');
        $sale = ProductSale::firstOrFail();
        $this->post("/sales/{$sale->id}/return", ['quantity' => 1, 'reason' => 'Fuga'])->assertSessionHas('success');
        $event = StockDamageEvent::firstOrFail();
        $this->patch("/damages/{$event->id}", ['product_id' => $product->id, 'quantity' => 1, 'reason' => 'Alterar'])->assertNotFound();
        $this->post("/damages/{$event->id}/cancel", ['cancellation_reason' => 'Alterar'])->assertForbidden();
        $this->assertSame(1, $product->fresh()->damaged_quantity);
    }

    public function test_damaged_return_exchanges_available_units_and_refunds_the_remainder(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 3])->assertSessionHas('success');
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 2])->assertSessionHas('success');
        $item = ProductSale::firstOrFail();
        $this->assertSame(1, ProductStandStock::firstOrFail()->available_quantity);

        $url = "/sales/{$item->id}/return";
        $this->post($url, ['quantity' => 2])->assertSessionHasErrors('reason');
        $this->assertSame(0, StockDamageEvent::count());
        $this->post($url, ['quantity' => 2, 'reason' => 'Botijas com fuga'])->assertSessionHas('success');
        $this->assertSame(9, $product->fresh()->quantity);
        $this->assertSame(2, $product->fresh()->damaged_quantity);
        $this->assertSame(0, ProductStandStock::firstOrFail()->quantity);
        $this->assertSame(0, ProductStandStock::firstOrFail()->damaged_quantity);
        $this->assertSame(1, $item->fresh()->refunded_quantity);
        $this->assertDatabaseHas('stock_damage_events', ['product_sale_id' => $item->id, 'kind' => 'exchange', 'quantity' => 1, 'refund_cents' => 0]);
        $this->assertDatabaseHas('stock_damage_events', ['product_sale_id' => $item->id, 'kind' => 'refund', 'quantity' => 1, 'refund_cents' => 16000]);
        $this->post($url, ['quantity' => 2, 'reason' => 'Outra avaria'])->assertSessionHasErrors('quantity');
        $this->post("/sales/{$item->id}/cancel", ['cancellation_reason' => 'Anular'])->assertStatus(409);
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 1])->assertSessionHasErrors('items.0.quantity');

        $metrics = app(SalesMetrics::class)->build();
        $this->assertSame(1, $metrics['unit']['quantity']);
        $this->assertSame(16000, $metrics['unit']['revenue_cents']);
        $this->assertSame(6000, $metrics['unit']['margin_cents']);
        $this->get('/sales')->assertOk()->assertSee('Troca / reembolso')->assertDontSee('Reembolsos hoje: 160,00 MT');
        $date = now()->toDateString();
        $this->get('/sales/history?period=day&date='.$date)->assertOk()
            ->assertViewHas('summary', fn ($summary) => $summary['unit']['revenue_cents'] === 16000 && $summary['unit']['refund_cents'] === 16000)
            ->assertViewHas('pointDaily', fn ($daily) => $daily['totals']['revenue_cents'] === 16000)
            ->assertSee('Reembolsos realizados');
        $pdf = $this->get('/sales/history/pdf?period=day&date='.$date)->assertOk()->getContent();
        $this->assertStringContainsString('REEMBOLSOS', $pdf);
        $this->assertStringContainsString('160,00 MT', $pdf);
    }

    public function test_wholesale_damaged_return_is_fully_refunded_when_central_stock_is_empty(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 1, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista'])->assertSessionHas('success');
        $item = ProductSale::firstOrFail();
        $this->post("/sales/{$item->id}/return", ['quantity' => 1, 'reason' => 'Válvula avariada'])->assertSessionHas('success');
        $this->assertSame(1, $product->fresh()->quantity);
        $this->assertSame(1, $product->fresh()->damaged_quantity);
        $this->assertSame(0, app(SalesMetrics::class)->build()['wholesale']['revenue_cents']);
        $this->assertDatabaseHas('stock_damage_events', ['product_sale_id' => $item->id, 'kind' => 'refund', 'refund_cents' => 14000]);
    }

    public function test_seller_cannot_register_central_damage_without_warehouse_permission(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $ownStand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $otherStand = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        foreach ([$ownStand, $otherStand] as $stand) {
            $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 3])->assertSessionHas('success');
        }
        $seller = User::create(['name' => 'Vendedor Centro', 'username' => 'centro', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $ownStand->id]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());
        $this->actingAs($seller);

        $this->get('/damages')->assertForbidden();
        $this->post('/damages', ['product_id' => $product->id, 'location_id' => $otherStand->id, 'quantity' => 1, 'reason' => 'Fuga'])->assertForbidden();
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 2, 'reason' => 'Válvula avariada'])->assertForbidden();
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id, 'location_id' => $ownStand->id, 'quantity' => 3, 'damaged_quantity' => 0]);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id, 'location_id' => $otherStand->id, 'quantity' => 3, 'damaged_quantity' => 0]);
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $ownStand->id, 'quantity' => 2])->assertSessionHas('success');
    }

    public function test_refund_is_counted_on_its_own_date_in_daily_history(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 1, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->post('/sales/wholesale', ['product_id' => $product->id, 'quantity' => 1, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista'])->assertSessionHas('success');
        $item = ProductSale::firstOrFail();
        $yesterday = now()->subDay();
        $item->order->update(['sold_at' => $yesterday]);
        $item->update(['sold_at' => $yesterday]);
        $this->post("/sales/{$item->id}/return", ['quantity' => 1, 'reason' => 'Botija com fuga'])->assertSessionHas('success');

        $this->get('/sales/history?period=day&date='.now()->toDateString())->assertOk()
            ->assertViewHas('summary', fn ($summary) => $summary['wholesale']['revenue_cents'] === -14000 && $summary['wholesale']['refund_cents'] === 14000);
        $this->get('/sales/history?period=day&date='.$yesterday->toDateString())->assertOk()
            ->assertViewHas('summary', fn ($summary) => $summary['wholesale']['revenue_cents'] === 14000 && $summary['wholesale']['refund_cents'] === 0);
    }

    public function test_dashboard_ranks_monthly_customer_purchases_and_respects_history_permission(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $this->actingAs($this->owner());
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Nova Gás', 'weight_kg' => 6, 'quantity' => 20, 'purchase_price' => 70, 'reseller_price' => 100, 'unit_price' => 120]);
        $currentMonth = now()->startOfMonth()->addDay();
        $previousMonth = $currentMonth->copy()->subMonth();
        $addSale = function (Product $product, string $channel, int $quantity, $date, bool $cancelled = false): ProductSale {
            $order = SaleOrder::create(['channel' => $channel, 'sold_at' => $date, 'cancelled_at' => $cancelled ? $date : null]);
            return ProductSale::create([
                'sale_order_id' => $order->id, 'product_id' => $product->id,
                'channel' => $channel, 'quantity' => $quantity,
                'unit_price' => 160, 'unit_cost' => 100, 'sold_at' => $date,
            ]);
        };
        $firstSale = $addSale($first, 'wholesale', 6, $currentMonth);
        $addSale($first, 'unit', 3, $currentMonth);
        $addSale($second, 'unit', 5, $currentMonth);
        $addSale($second, 'unit', 20, $previousMonth);
        $addSale($second, 'wholesale', 10, $currentMonth, true);
        StockDamageEvent::create([
            'product_id' => $first->id, 'product_sale_id' => $firstSale->id,
            'kind' => 'refund', 'quantity' => 2, 'refund_cents' => 32000, 'reason' => 'Botijas avariadas',
        ]);

        $this->get('/dashboard?month='.$currentMonth->format('Y-m'))->assertOk()
            ->assertSee('Botijas mais compradas')->assertSee('purchased-chart', false)
            ->assertDontSee('Como é calculado')
            ->assertViewHas('topPurchased', fn ($rows) => $rows->count() === 2
                && $rows[0]['product']->id === $first->id && $rows[0]['wholesale'] === 4
                && $rows[0]['unit'] === 3 && $rows[0]['total'] === 7
                && $rows[1]['product']->id === $second->id && $rows[1]['total'] === 5);
        $this->get('/dashboard?month='.$previousMonth->format('Y-m'))->assertOk()
            ->assertViewHas('topPurchased', fn ($rows) => $rows->count() === 1
                && $rows[0]['product']->id === $second->id && $rows[0]['total'] === 20);

        $stockManager = User::create(['name' => 'Gestor de estoque', 'username' => 'gestorestoque', 'password' => 'password12345', 'is_active' => true]);
        $stockManager->directPermissions()->attach(Permission::where('key', 'products.manage')->firstOrFail());
        $this->actingAs($stockManager)->get('/dashboard')->assertOk()
            ->assertViewHas('canViewSalesHistory', false)
            ->assertDontSee('purchased-chart', false);
    }
}

<?php

namespace Tests\Feature;

use App\Models\AccessGroup;
use App\Models\Location;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductAllocation;
use App\Models\ProductStandStock;
use App\Models\ProductStockEntry;
use App\Models\SupplierOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CatalogAndAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_history_combines_stock_allocations_and_supplier_receipts_without_prices(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 5, 'empty_quantity' => 3, 'purchase_price' => 100]);
        $opening = ProductStockEntry::create(['product_id' => $product->id, 'created_by_user_id' => $owner->id,
            'quantity_added' => 5, 'quantity_before' => 0, 'quantity_after' => 5, 'source' => 'initial', 'stock_kind' => 'full']);
        $opening->forceFill(['created_at' => now()->subDays(2)])->save();
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductAllocation::create(['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 2, 'created_by_user_id' => $owner->id]);
        $order = SupplierOrder::create(['status' => 'received', 'created_by_user_id' => $owner->id]);
        $item = $order->items()->create(['product_id' => $product->id, 'quantity' => 1, 'received_quantity' => 1]);
        $item->receipts()->create(['quantity' => 1, 'created_by_user_id' => $owner->id, 'received_at' => now()]);

        $this->get('/products')->assertOk()->assertSee(route('products.history', $product));
        $this->get(route('products.history', $product))->assertOk()
            ->assertSee('Entrada de estoque')->assertSee('Alocação à banca')
            ->assertSee('Encomenda ao fornecedor')->assertSee('Receção da encomenda')
            ->assertSee('Saldo anterior')->assertSee('Saldo depois')
            ->assertSee('<th class="num">Saldo anterior</th>', false)->assertSee('<th class="num">Saldo depois</th>', false)
            ->assertSee('Imprimir histórico')
            ->assertSee('Banca Centro')->assertDontSee('100,00 MT');
        $this->get(route('products.history.print', $product))->assertOk()
            ->assertSee('Imprimir / guardar PDF')->assertSee('Receção da encomenda')
            ->assertSee('Banca Centro')->assertDontSee('100,00 MT');
        $today = now()->toDateString();
        $filtered = $this->get(route('products.history', ['product' => $product, 'from' => $today, 'to' => $today]))->assertOk()
            ->assertSee('Receção da encomenda')->assertDontSee('Entrada de estoque');
        $filtered->assertSee('from='.$today.'&amp;to='.$today, false);
        $this->get(route('products.history.print', ['product' => $product, 'from' => $today, 'to' => $today]))->assertOk()
            ->assertSee('Período:')->assertSee('Receção da encomenda')->assertDontSee('Entrada de estoque');
        $this->get(route('products.history', ['product' => $product, 'from' => $today]))->assertOk()->assertDontSee('Entrada de estoque');
        $this->get(route('products.history', ['product' => $product, 'to' => now()->subDay()->toDateString()]))
            ->assertOk()->assertSee('Entrada de estoque')->assertDontSee('Receção da encomenda');
        $this->get(route('products.history', ['product' => $product, 'from' => $today, 'to' => now()->subDay()->toDateString()]))
            ->assertSessionHasErrors('to');

        $operator = User::create(['name' => 'Gestor de produtos', 'username' => 'gestor_produtos',
            'password' => 'password12345', 'is_active' => true]);
        $operator->directPermissions()->attach(Permission::firstOrCreate(['key' => 'products.manage'], ['label' => 'Gerir produtos e estoque']));
        $this->actingAs($operator)->get(route('products.history', $product))->assertOk()->assertDontSee('Imprimir histórico');
        $this->get(route('products.history.print', $product))->assertForbidden();
    }

    private function owner(): User
    {
        $user = User::create(['name' => 'Administrador', 'username' => 'admin', 'password' => 'supersecret123', 'is_active' => true]);
        $user->is_super_admin = true;
        $user->save();
        return $user;
    }

    public function test_old_sales_permission_is_split_for_existing_users_and_groups(): void
    {
        $legacy = Permission::create(['key' => 'sales.create', 'label' => 'Registar vendas a grosso e por unidade']);
        $group = AccessGroup::create(['name' => 'Vendedores']);
        $group->permissions()->attach($legacy);
        $groupSeller = User::create(['name' => 'Grupo', 'username' => 'grupo', 'password' => 'password12345', 'is_active' => true]);
        $groupSeller->groups()->attach($group);
        $directSeller = User::create(['name' => 'Direto', 'username' => 'direto', 'password' => 'password12345', 'is_active' => true]);
        $directSeller->directPermissions()->attach($legacy);

        $migration = require database_path('migrations/2026_11_26_000001_split_sales_create_permission.php');
        $migration->up();

        $this->assertDatabaseMissing('permissions', ['key' => 'sales.create']);
        foreach ([$groupSeller, $directSeller] as $seller) {
            $this->assertTrue($seller->hasPermission('sales.wholesale.create'));
            $this->assertTrue($seller->hasPermission('sales.unit.create'));
        }
    }

    public function test_new_menu_permissions_are_independent_and_existing_grants_can_be_migrated(): void
    {
        $listedKeys = collect(config('access.areas'))->flatMap(fn (array $area) => collect($area['sections'])->flatten())->all();
        $assignableKeys = array_values(array_filter(array_keys(config('access.permissions')),
            fn (string $key) => ! str_starts_with($key, 'access.grant.')));
        $this->assertEqualsCanonicalizing($assignableKeys, $listedKeys);
        $this->artisan('db:seed')->assertSuccessful();
        $owner = $this->owner();
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $seller = User::create(['name' => 'Vendedora', 'username' => 'vendedora', 'password' => 'password12345',
            'is_active' => true, 'sales_location_id' => $stand->id]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());

        $this->actingAs($seller);
        $this->get('/sales')->assertOk()->assertDontSee('Abrir fecho diário das bancas');
        $this->get('/daily-closings')->assertForbidden();
        $this->get('/damages')->assertForbidden();

        $this->actingAs($owner);
        $this->get('/access/groups')->assertOk()->assertSee('Fecho diário das bancas')
            ->assertSee('Registar e consultar avarias no armazém central')
            ->assertDontSee('Confirmar trocas de botijas avariadas pelo fornecedor');
        $group = AccessGroup::create(['name' => 'Armazém']);
        $group->permissions()->attach(Permission::where('key', 'products.manage')->firstOrFail());
        $warehouse = User::create(['name' => 'Armazém', 'username' => 'armazem', 'password' => 'password12345', 'is_active' => true]);
        $warehouse->groups()->attach($group);

        $migration = require database_path('migrations/2026_12_12_000006_add_menu_permissions.php');
        $migration->up();
        $replacementMigration = require database_path('migrations/2026_12_12_000007_add_damage_replacement_permission.php');
        $replacementMigration->up();
        $centralMigration = require database_path('migrations/2026_12_13_000001_centralize_damaged_stock.php');
        $centralMigration->up();
        $this->assertTrue($seller->fresh()->hasPermission('sales.closings.manage'));
        $this->assertFalse($seller->fresh()->hasPermission('damages.central.manage'));
        $this->assertTrue($warehouse->fresh()->hasPermission('damages.central.manage'));
        $this->assertFalse($warehouse->fresh()->hasPermission('sales.closings.manage'));
        $this->assertDatabaseMissing('permissions', ['key' => 'damages.replace']);

        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 2, 'purchase_price' => 100]);
        $this->post('/damages', ['product_id' => $product->id, 'quantity' => 1, 'reason' => 'Fuga'])->assertSessionHas('success');
        $damageId = DB::table('stock_damage_events')->value('id');

        $this->actingAs($seller);
        $this->get('/daily-closings')->assertOk();
        $this->get('/damages')->assertForbidden();
        $this->post("/damages/{$damageId}/replacements", [])->assertForbidden();

        $this->actingAs($warehouse);
        $this->get('/damages')->assertOk()->assertSee('<h2>Registar avaria</h2>', false)
            ->assertSee('Registar troca do fornecedor');
        $this->post("/damages/{$damageId}/replacements", [])->assertSessionHasErrors(['quantity', 'replacement_date']);
    }

    public function test_catalog_access_sales_and_allocation_pages_are_available(): void
    {
        $this->actingAs($this->owner());
        $this->get('/')->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertSee('Vendas de hoje');
        $this->get('/products')->assertOk()->assertSee('href="'.route('products.create').'"', false)
            ->assertDontSee('name="brand"', false);
        $this->get('/products/create')->assertOk()->assertSee('name="brand"', false)
            ->assertSee('name="empty_quantity"', false)
            ->assertSee('name="allow_model_exchange" value="1"', false);
        $this->get('/locations')->assertOk()->assertSee('Adicionar local de venda');
        $this->get('/access/users')->assertOk()->assertSee('Adicionar utilizador');
        $this->get('/access/groups')->assertOk()->assertSee('Adicionar grupo');
        $this->get('/sales')->assertOk()->assertSee('Venda a grosso');
        $this->get('/allocations')->assertOk()->assertSee('Alocar botijas às bancas');
        foreach (['/stock', '/movements'] as $path) $this->get($path)->assertNotFound();
        $this->assertFalse(Schema::hasTable('stock_movements'));
        $this->assertTrue(Schema::hasColumn('users', 'sales_location_id'));
    }

    public function test_product_and_sales_location_registration(): void
    {
        $this->actingAs($this->owner());
        $this->post('/products', ['brand' => 'Petro Gas', 'weight_kg' => 9, 'description' => 'Botija doméstica de 9 kg', 'quantity' => 50, 'purchase_price' => 680, 'reseller_price' => 750, 'unit_price' => 790, 'allow_model_exchange' => 1])->assertSessionHas('success');
        $this->assertSame(1, Product::count());
        $this->assertSame(50, Product::firstOrFail()->quantity);
        $this->assertSame('Botija doméstica de 9 kg', Product::firstOrFail()->description);
        $this->assertTrue(Product::firstOrFail()->allow_model_exchange);
        $this->get('/products/'.Product::firstOrFail()->id.'/edit')->assertOk()->assertSee('Botija doméstica de 9 kg');
        $this->patch('/products/'.Product::firstOrFail()->id, [
            'brand' => 'Petro Gas', 'weight_kg' => 9, 'description' => 'Botija doméstica de 9 kg',
            'purchase_price' => 680, 'reseller_price' => 750, 'unit_price' => 790,
            'allow_model_exchange' => 0,
        ])->assertSessionHas('success');
        $this->assertFalse(Product::firstOrFail()->allow_model_exchange);
        $this->assertDatabaseHas('product_stock_entries', ['product_id' => Product::firstOrFail()->id, 'quantity_added' => 50, 'quantity_before' => 0, 'quantity_after' => 50, 'source' => 'initial']);
        $this->post('/products', ['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 50, 'purchase_price' => 680, 'reseller_price' => 750, 'unit_price' => 790])->assertSessionHasErrors('brand');
        $this->get('/locations')->assertOk()->assertSee('Nome do local físico')
            ->assertDontSee('Carro')->assertDontSee('name="plate"', false)
            ->assertDontSee('name="kind"', false);
        $this->post('/locations', ['name' => 'Carro A', 'kind' => 'vehicle'])->assertSessionHasErrors('kind');
        $this->post('/locations', ['name' => 'Local com matrícula', 'plate' => 'ABC-123-MP'])->assertSessionHasErrors('plate');
        $this->post('/locations', ['name' => 'Banca 1'])->assertSessionHas('success');
        $this->assertDatabaseHas('locations', ['name' => 'Banca 1', 'kind' => 'physical', 'plate' => null, 'is_sales_point' => true]);
        $this->assertSame(1, Location::where('kind', 'physical')->count());
    }

    public function test_product_description_is_last_and_minimum_stock_is_removed(): void
    {
        $this->actingAs($this->owner());
        $data = ['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 5,
            'description' => 'Botija doméstica', 'purchase_price' => 100, 'reseller_price' => 130, 'unit_price' => 150];
        $this->assertFalse(Schema::hasColumn('products', 'minimum_stock'));
        $page = $this->get('/products/create')->assertOk()->assertDontSee('name="minimum_stock"', false);
        $this->assertGreaterThan(strpos($page->getContent(), 'name="empty_quantity"'), strpos($page->getContent(), 'name="description"'));
        $this->post('/products', [...$data, 'minimum_stock' => 5])->assertSessionHasErrors('minimum_stock');
        $this->post('/products', $data)->assertSessionHas('success');
        $product = Product::firstOrFail();
        $this->assertSame('Botija doméstica', $product->description);
        $this->get("/products/{$product->id}/edit")->assertOk()->assertDontSee('name="minimum_stock"', false);
        $this->patch("/products/{$product->id}", [...$data, 'minimum_stock' => 5])->assertSessionHasErrors('minimum_stock');
        $this->get('/dashboard')->assertOk()->assertDontSee('Estoque baixo');
    }

    public function test_products_page_keeps_orphaned_stock_history_visible_without_failing(): void
    {
        $this->actingAs($this->owner());
        DB::statement('PRAGMA defer_foreign_keys = ON');
        ProductStockEntry::create([
            'product_id' => 999999, 'quantity_added' => 2,
            'quantity_before' => 0, 'quantity_after' => 2,
            'source' => 'opening', 'note' => 'Saldo histórico',
        ]);

        $this->get('/products')->assertOk()->assertSee('Produto removido #999999')->assertSee('Saldo histórico');
    }

    public function test_sales_location_can_only_be_deactivated_after_allocated_stock_is_regularized(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10, 'purchase_price' => 100, 'reseller_price' => 130, 'unit_price' => 150]);
        $stand = Location::create(['name' => 'Banca Antiga', 'kind' => 'physical', 'is_sales_point' => true]);
        $other = Location::create(['name' => 'Banca Outra', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 4])->assertSessionHas('success');

        $this->patch("/locations/{$stand->id}", ['name' => ' '.$other->name.' '])->assertSessionHasErrors('name');
        $this->patch("/locations/{$stand->id}", ['name' => 'Banca Centro'])->assertSessionHas('success');
        $this->assertSame('Banca Centro', $stand->fresh()->name);
        $this->get('/locations')->assertOk()->assertSee('id="location-stock-dialog"', false)
            ->assertSee('data-full="4"', false);
        $this->patch("/locations/{$stand->id}/status", ['_location_status_id' => $stand->id])
            ->assertSessionHasErrors('location_status');
        $this->assertTrue($stand->fresh()->is_active);
        $allocation = ProductAllocation::firstOrFail();
        $this->post("/allocations/{$allocation->id}/cancel", ['cancellation_reason' => 'Alocação registada por engano'])
            ->assertSessionHas('success');
        $this->patch("/locations/{$stand->id}/status")->assertSessionHas('success');
        $this->assertFalse($stand->fresh()->is_active);
        $this->get('/locations')->assertOk()->assertSee('Banca Centro')->assertSee('Inativo')->assertSee('Ativar');
        $this->get('/allocations')->assertOk()->assertSee('Banca Centro (inativo)')->assertViewHas('standTotals', fn ($totals) => $totals[$stand->id] === 0);
        $this->get('/sales')->assertOk()->assertViewHas('stands', fn ($stands) => ! $stands->contains('id', $stand->id));
        $this->get('/sales/points')->assertOk()->assertViewHas('salesPoints', fn ($points) => ! $points->contains('id', $stand->id));
        $this->get('/sales/history')->assertOk()->assertViewHas('points', fn ($points) => $points->contains('id', $stand->id));
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 1])->assertSessionHasErrors('location_id');
        $this->post('/allocation-requests', ['location_id' => $stand->id, 'quantities' => [$product->id => 1]])->assertNotFound();
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 1])->assertSessionHasErrors('location_id');
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 0]);

        $this->patch("/locations/{$stand->id}/status")->assertSessionHas('success');
        $this->assertTrue($stand->fresh()->is_active);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 1])->assertSessionHas('success');
        $this->post('/sales/unit', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 1])->assertSessionHas('success');
    }

    public function test_empty_cylinders_and_outstanding_debts_also_block_deactivation(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 0,
            'purchase_price' => 100, 'reseller_price' => 130, 'unit_price' => 150]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $stock = ProductStandStock::create(['product_id' => $product->id, 'location_id' => $stand->id,
            'quantity' => 0, 'empty_quantity' => 2, 'debt_quantity' => 0]);

        $this->patch("/locations/{$stand->id}/status")->assertSessionHasErrors('location_status');
        $stock->update(['empty_quantity' => 0, 'debt_quantity' => 1]);
        $this->patch("/locations/{$stand->id}/status")->assertSessionHasErrors('location_status');
        $stock->update(['debt_quantity' => 0]);
        $this->patch("/locations/{$stand->id}/status")->assertSessionHas('success');
        $this->assertFalse($stand->fresh()->is_active);
    }

    public function test_dashboard_shows_investment_per_active_product_and_totals(): void
    {
        $this->actingAs($this->owner());
        Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 3, 'purchase_price' => 100.25, 'reseller_price' => 130, 'unit_price' => 150]);
        Product::create(['brand' => 'Galp', 'weight_kg' => 11, 'quantity' => 2, 'purchase_price' => 200, 'reseller_price' => 240, 'unit_price' => 260]);
        Product::create(['brand' => 'Sem custo', 'weight_kg' => 19, 'quantity' => 4, 'purchase_price' => 0, 'reseller_price' => 0, 'unit_price' => 0]);
        $archived = Product::create(['brand' => 'Antigo', 'weight_kg' => 48, 'quantity' => 10, 'purchase_price' => 500, 'reseller_price' => 600, 'unit_price' => 700]);
        $archived->delete();

        $this->get('/dashboard')->assertOk()
            ->assertViewHas('totalInvestmentCents', 70075)
            ->assertViewHas('totalUnits', 9)
            ->assertViewHas('productCount', 3)
            ->assertViewHas('warehouseEmpty', 0)
            ->assertSee('Botijas vazias</span>', false)
            ->assertDontSee('Produtos com estoque')
            ->assertViewHas('unpricedCount', 1)
            ->assertViewHas('resellerProfitCents', 16925)
            ->assertViewHas('unitProfitCents', 26925)
            ->assertSee('700,75 MT')->assertSee('300,75 MT')->assertSee('400,00 MT')
            ->assertDontSee('Lucro potencial do estoque')->assertSee('169,25')->assertSee('269,25')
            ->assertSee('Sem custo')->assertDontSee('Botija 48Kg · Antigo');
    }

    public function test_profit_projection_excludes_incomplete_prices_and_shows_possible_loss(): void
    {
        $this->actingAs($this->owner());
        Product::create(['brand' => 'Completo', 'weight_kg' => 9, 'quantity' => 3, 'purchase_price' => 100, 'reseller_price' => 120, 'unit_price' => 150]);
        Product::create(['brand' => 'Sem preço unitário', 'weight_kg' => 11, 'quantity' => 4, 'purchase_price' => 100, 'reseller_price' => 120, 'unit_price' => 0]);
        Product::create(['brand' => 'Margem negativa', 'weight_kg' => 6, 'quantity' => 2, 'purchase_price' => 100, 'reseller_price' => 90, 'unit_price' => 110]);

        $this->get('/dashboard')->assertOk()
            ->assertViewHas('resellerProfitCents', 4000)
            ->assertViewHas('unitProfitCents', 17000)
            ->assertSee('-20,00 MT')->assertSee('40,00')->assertSee('170,00');
    }

    public function test_legacy_vehicle_is_not_offered_as_a_new_sales_location(): void
    {
        $this->actingAs($this->owner());
        $vehicle = Location::create([
            'name' => 'Carro legado', 'kind' => 'vehicle',
            'plate' => 'ABC-123-MP', 'is_sales_point' => true,
        ]);
        $this->get('/locations')->assertOk()->assertDontSee('Carro legado');
        $this->get('/access/users')->assertOk()->assertDontSee('Carro legado');
        $this->post('/access/users', [
            'name' => 'Vendedor', 'username' => 'vendedor',
            'password' => 'password12345', 'password_confirmation' => 'password12345',
            'is_active' => 1, 'sales_location_id' => $vehicle->id,
        ])->assertSessionHasErrors('sales_location_id');
        $this->assertDatabaseHas('locations', ['id' => $vehicle->id, 'kind' => 'vehicle']);
    }

    public function test_product_with_stock_entry_history_cannot_be_archived(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 50, 'purchase_price' => 680, 'reseller_price' => 750, 'unit_price' => 790]);
        $this->get("/products/{$product->id}/edit")->assertOk()->assertSee('Quantidade atual:');
        $this->patch("/products/{$product->id}", ['brand' => 'Petro Gas', 'weight_kg' => 9, 'description' => 'Botija para uso doméstico', 'quantity' => 35, 'purchase_price' => 690, 'reseller_price' => 760, 'unit_price' => 800])->assertRedirect('/products');
        $this->assertDatabaseHas('products', ['id' => $product->id, 'description' => 'Botija para uso doméstico', 'quantity' => 50, 'purchase_price' => 690]);
        $this->post("/products/{$product->id}/stock", ['quantity_added' => 15, 'note' => 'Fornecedor'])->assertSessionHas('success');
        $this->post("/products/{$product->id}/stock", ['quantity_added' => 5])->assertSessionHas('success');
        $this->post("/products/{$product->id}/stock", ['quantity_added' => 0])->assertSessionHasErrors('quantity_added');
        $this->assertSame(70, $product->fresh()->quantity);
        $this->assertDatabaseHas('product_stock_entries', ['product_id' => $product->id, 'quantity_added' => 15, 'quantity_before' => 50, 'quantity_after' => 65, 'note' => 'Fornecedor']);
        $this->assertDatabaseHas('product_stock_entries', ['product_id' => $product->id, 'quantity_added' => 5, 'quantity_before' => 65, 'quantity_after' => 70]);

        $this->delete("/products/{$product->id}")->assertSessionHasErrors('product');
        $this->assertNotSoftDeleted('products', ['id' => $product->id]);
        $this->get('/products')->assertOk()->assertSee('Não pode apagar')->assertSee('Botija 9Kg · Petro Gas');
        $this->get("/products/{$product->id}/edit")->assertOk()->assertSee('Botija para uso doméstico');
        $this->assertSame($product->id, ProductStockEntry::firstOrFail()->product->id);
        $this->post('/products', ['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 1, 'purchase_price' => 690, 'reseller_price' => 760, 'unit_price' => 800])->assertSessionHasErrors('brand');
        $stockWithoutHistory = Product::create(['brand' => 'Com saldo', 'weight_kg' => 11, 'quantity' => 1, 'purchase_price' => 100, 'reseller_price' => 120, 'unit_price' => 130]);
        $this->delete("/products/{$stockWithoutHistory->id}")->assertSessionHasErrors('product');
        $empty = Product::create(['brand' => 'Sem estoque', 'weight_kg' => 6, 'quantity' => 0, 'purchase_price' => 100, 'reseller_price' => 120, 'unit_price' => 130]);
        $this->delete("/products/{$empty->id}")->assertSessionHas('success');
        $this->assertSoftDeleted('products', ['id' => $empty->id]);
        $this->patch("/products/{$empty->id}/restore")->assertSessionHas('success');
        $this->assertNotSoftDeleted('products', ['id' => $empty->id]);
    }

    public function test_group_and_user_registration_control_access(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $owner = $this->owner();
        $products = Permission::where('key', 'products.manage')->firstOrFail();
        $this->actingAs($owner);
        $this->post('/access/groups', ['name' => 'Catálogo', 'permissions' => [$products->id]])->assertSessionHas('success');
        $group = AccessGroup::where('name', 'Catálogo')->firstOrFail();
        $this->post('/access/users', [
            'name' => 'Operador', 'username' => 'operador', 'password' => 'operador12345',
            'password_confirmation' => 'operador12345', 'is_active' => 1, 'groups' => [$group->id],
        ])->assertSessionHas('success');
        $operator = User::where('username', 'operador')->firstOrFail();
        $this->assertNotSame('operador12345', $operator->password);
        $this->actingAs($operator);
        $this->get('/dashboard')->assertOk();
        $this->get('/products')->assertOk();
        $this->get('/locations')->assertForbidden();
        $this->get('/access/users')->assertForbidden();
    }

    public function test_users_can_be_searched_by_name_or_username(): void
    {
        $owner = $this->owner();
        $ana = User::create(['name' => 'Ana Manuel', 'username' => 'ana', 'password' => 'password12345', 'is_active' => true]);
        $bruno = User::create(['name' => 'Bruno Costa', 'username' => 'balcao.norte', 'password' => 'password12345', 'is_active' => true]);
        $this->actingAs($owner);

        $this->get('/access/users?q=Ana')->assertOk()
            ->assertSee('value="Ana"', false)
            ->assertViewHas('users', fn ($users) => $users->total() === 1 && $users->first()->id === $ana->id);
        $this->get('/access/users?q=balcao')->assertOk()
            ->assertViewHas('users', fn ($users) => $users->total() === 1 && $users->first()->id === $bruno->id);
        $this->get('/access/users?q=inexistente')->assertOk()->assertSee('Nenhum utilizador corresponde à pesquisa.');
        $this->get('/access/users')->assertOk()->assertViewHas('users', fn ($users) => $users->total() === 3);
    }

    public function test_sales_point_assignment_is_managed_in_the_sales_module(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $owner = $this->owner();
        $seller = User::create(['name' => 'Vendedora', 'username' => 'vendedora', 'password' => 'password12345', 'is_active' => true]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());
        $stand = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $vehicle = Location::create(['name' => 'Carro antigo', 'kind' => 'vehicle', 'is_sales_point' => true]);

        $this->actingAs($owner);
        $this->get('/access/users')->assertOk()->assertDontSee('name="sales_location_id"', false);
        $this->get(route('access.users.edit', $seller))->assertOk()->assertDontSee('name="sales_location_id"', false);
        $this->patch(route('access.users.update', $seller), [
            'name' => $seller->name, 'username' => $seller->username, 'is_active' => 1,
            'sales_location_id' => $stand->id,
        ])->assertSessionHasErrors('sales_location_id');
        $this->get('/sales/points')->assertOk()->assertSee('Vendedora')->assertSee('Banca Norte');
        $this->patch(route('sales.points.update', $seller), ['sales_location_id' => $vehicle->id])->assertSessionHasErrors('sales_location_id');
        $this->patch(route('sales.points.update', $seller), ['sales_location_id' => $stand->id])->assertSessionHas('success');
        $this->assertSame($stand->id, $seller->fresh()->sales_location_id);
        $this->patch(route('sales.points.update', $seller), ['sales_location_id' => ''])->assertSessionHas('success');
        $this->assertNull($seller->fresh()->sales_location_id);

        $this->actingAs($seller);
        $this->get('/sales/points')->assertForbidden();
    }

    public function test_access_manager_can_grant_only_authorized_module_permissions(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $owner = $this->owner();
        $access = Permission::where('key', 'access.manage')->firstOrFail();
        $botijasGrant = Permission::where('key', 'access.grant.botijas')->firstOrFail();
        $sales = Permission::where('key', 'sales.unit.create')->firstOrFail();
        $customers = Permission::where('key', 'customers.manage')->firstOrFail();
        $manager = User::create(['name' => 'Gestor de acessos', 'username' => 'gestor-acessos', 'password' => 'password12345', 'is_active' => true]);
        $manager->directPermissions()->attach([$access->id, $botijasGrant->id]);
        $target = User::create(['name' => 'Operador', 'username' => 'operador', 'password' => 'password12345', 'is_active' => true]);
        $protected = User::create(['name' => 'Gestor de clientes', 'username' => 'gestor-clientes', 'password' => 'password12345', 'is_active' => true]);
        $protected->directPermissions()->attach($customers);

        $this->actingAs($manager);
        $this->get('/access/users')->assertOk()->assertSee('Registar vendas por unidade')
            ->assertViewHas('permissions', fn ($permissions) => $permissions->contains('id', $sales->id) && ! $permissions->contains('id', $customers->id));
        $this->post('/access/users', [
            'name' => 'Novo', 'username' => 'novo', 'password' => 'password12345',
            'password_confirmation' => 'password12345', 'is_active' => 1,
            'permissions' => [$customers->id],
        ])->assertSessionHasErrors('permissions.0');
        $this->post('/access/groups', ['name' => 'Clientes', 'permissions' => [$customers->id]])
            ->assertSessionHasErrors('permissions.0');
        $this->patch(route('access.users.update', $target), [
            'name' => $target->name, 'username' => $target->username, 'is_active' => 1,
            'permissions' => [$sales->id],
        ])->assertSessionHas('success');
        $this->assertTrue($target->fresh()->hasPermission('sales.unit.create'));
        $this->get(route('access.users.edit', $protected))->assertForbidden();
        $this->patch(route('access.users.update', $protected), [
            'name' => $protected->name, 'username' => $protected->username,
            'password' => 'hijack12345', 'password_confirmation' => 'hijack12345',
        ])->assertForbidden();
        $this->assertFalse($protected->fresh()->hasPermission('sales.unit.create'));

        $this->actingAs($owner);
        $this->get('/access/users')->assertOk()->assertSee('Atribuir acessos da área Vendas de botijas');
    }

    public function test_username_login_and_inactive_account(): void
    {
        $owner = $this->owner();
        $this->get('/products')->assertRedirect('/login');
        $this->post('/login', ['username' => 'ADMIN', 'password' => 'supersecret123'])->assertRedirect('/dashboard');
        $this->post('/logout')->assertRedirect('/login');
        $owner->is_active = false;
        $owner->save();
        $this->post('/login', ['username' => 'admin', 'password' => 'supersecret123'])->assertSessionHasErrors('username');
    }

    public function test_single_menu_shows_only_authorized_links_and_dashboard_is_available_to_everyone(): void
    {
        $this->get('/dashboard')->assertRedirect('/login');
        $this->artisan('db:seed')->assertSuccessful();

        $owner = $this->owner();
        $this->actingAs($owner);
        $this->get('/modules')->assertRedirect('/dashboard');
        $this->get('/dashboard')->assertOk()->assertSee('VENDAS DE BOTIJAS')
            ->assertSee('GESTÃO DE ACESSOS')
            ->assertDontSee('Processos Aduaneiros')
            ->assertSee('href="'.route('dashboard.index').'"', false)
            ->assertSee('href="'.route('access.users').'"', false)
            ->assertDontSee('Escolher módulo');
        $this->get('/sales')->assertOk()->assertSee('VENDAS DE BOTIJAS')
            ->assertSee('href="'.route('allocations.index').'"', false)
            ->assertSee('href="'.route('products.index').'"', false)
            ->assertSee('href="'.route('locations.index').'"', false)
            ->assertSee('href="'.route('access.users').'"', false)
            ->assertSee('href="'.route('customers.index').'"', false);
        $this->get('/access/users')->assertOk()->assertSee('Gestão de acessos')
            ->assertSee('href="'.route('access.groups').'"', false)
            ->assertSee('href="'.route('sales.unit.index').'"', false)
            ->assertSee('href="'.route('sales.wholesale.index').'"', false)
            ->assertSee('href="'.route('products.index').'"', false);
        $this->get('/profile')->assertOk()->assertSee('href="'.route('sales.unit.index').'"', false)
            ->assertSee('href="'.route('sales.wholesale.index').'"', false)
            ->assertSee('href="'.route('access.users').'"', false);

        $seller = User::create(['name' => 'Vendedor', 'username' => 'vendedor', 'password' => 'password12345', 'is_active' => true]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.unit.create')->firstOrFail());
        $this->actingAs($seller);
        $this->get('/dashboard')->assertOk()->assertSee('href="'.route('sales.unit.index').'"', false)
            ->assertDontSee('href="'.route('sales.wholesale.index').'"', false)
            ->assertDontSee('href="'.route('access.users').'"', false)
            ->assertDontSee('Investimento total')->assertDontSee('Custo fornecedor');
        $this->get('/sales')->assertOk()->assertSee('Vendas')->assertDontSee('href="'.route('access.users').'"', false);
        $this->get('/access/users')->assertForbidden();

        $accessManager = User::create(['name' => 'Gestor de acessos', 'username' => 'gestor', 'password' => 'password12345', 'is_active' => true]);
        $accessManager->directPermissions()->attach(Permission::where('key', 'access.manage')->firstOrFail());
        $this->actingAs($accessManager);
        $this->get('/dashboard')->assertOk()->assertSee('href="'.route('access.users').'"', false)
            ->assertDontSee('href="'.route('sales.unit.index').'"', false)
            ->assertDontSee('href="'.route('sales.wholesale.index').'"', false);
        $this->get('/access/groups')->assertOk()->assertSee('GESTÃO DE ACESSOS')
            ->assertSee('href="'.route('access.users').'"', false)
            ->assertDontSee('href="'.route('sales.unit.index').'"', false)
            ->assertDontSee('href="'.route('sales.wholesale.index').'"', false);
        $this->get('/sales')->assertForbidden();

        $withoutAccess = User::create(['name' => 'Sem acesso', 'username' => 'semacesso', 'password' => 'password12345', 'is_active' => true]);
        $this->actingAs($withoutAccess);
        $this->get('/dashboard')->assertOk()->assertSee('Visão geral')->assertDontSee('Acesso rápido');
        $this->get('/sales')->assertForbidden();
    }

    public function test_customs_module_is_removed_without_dropping_historical_tables(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $this->actingAs($this->owner());

        $this->get('/dashboard')->assertOk()->assertDontSee('Processos Aduaneiros');
        $this->get('/access/groups')->assertOk()->assertDontSee('Processos Aduaneiros');
        $this->get('/customs-processes')->assertNotFound();
        $this->post('/customs-processes', [])->assertNotFound();
        $this->assertDatabaseMissing('permissions', ['key' => 'customs.manage']);
        $this->assertDatabaseMissing('permissions', ['key' => 'access.grant.aduaneiros']);
        $this->assertTrue(Schema::hasTable('customs_processes'));
    }

    public function test_sales_profit_is_visible_only_with_individual_permission(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $owner = $this->owner();
        $salesPermission = Permission::where('key', 'sales.unit.create')->firstOrFail();
        $dashboardPermission = Permission::where('key', 'products.manage')->firstOrFail();
        $profitPermission = Permission::where('key', 'sales.profit.view')->firstOrFail();
        $group = AccessGroup::create(['name' => 'Vendedores']);
        $group->permissions()->attach([$salesPermission->id, $dashboardPermission->id]);
        Product::create(['brand' => 'Produto de teste', 'weight_kg' => 9, 'quantity' => 2, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $point = Location::create(['name' => 'Banca 1', 'kind' => 'physical', 'is_sales_point' => true]);
        $seller = User::create([
            'name' => 'Vendedor', 'username' => 'vendedor', 'password' => 'password12345',
            'is_active' => true, 'sales_location_id' => $point->id,
        ]);
        $seller->groups()->attach($group);

        $this->actingAs($seller);
        $this->get('/sales')->assertOk()->assertDontSee('margem')->assertDontSee('Margem');
        $this->get('/dashboard')->assertOk()->assertDontSee('Margem')->assertDontSee('Lucro potencial')->assertDontSee('Lucro revendedor');
        $this->assertFalse($seller->canViewSalesProfit());

        $this->actingAs($owner);
        $this->get('/access/users')->assertOk()->assertSee('Ver margem de lucro das vendas');
        $this->get('/access/groups')->assertOk()->assertDontSee('Ver margem de lucro das vendas');
        $this->post('/access/groups', ['name' => 'Lucros', 'permissions' => [$profitPermission->id]])
            ->assertSessionHasErrors('permissions.0');
        $this->post('/access/users', [
            'name' => 'Gestor', 'username' => 'gestor', 'password' => 'password12345',
            'password_confirmation' => 'password12345', 'is_active' => 1,
            'permissions' => [$profitPermission->id],
        ])->assertSessionHas('success');
        $this->assertTrue(User::where('username', 'gestor')->firstOrFail()->canViewSalesProfit());

        $this->patch(route('access.users.update', $seller), [
            'name' => $seller->name, 'username' => $seller->username, 'is_active' => 1,
            'groups' => [$group->id],
            'permissions' => [$profitPermission->id],
        ])->assertSessionHas('success');
        $this->actingAs($seller);
        $this->get('/sales')->assertOk()->assertDontSee('margem')->assertDontSee('Margem');
        $this->get('/dashboard')->assertOk()->assertSee('Vendas de hoje')->assertDontSee('Vendas por tipo')->assertDontSee('Lucro potencial do estoque');

        $this->actingAs($owner);
        $this->patch(route('access.users.update', $seller), [
            'name' => $seller->name, 'username' => $seller->username, 'is_active' => 1,
            'groups' => [$group->id],
        ])->assertSessionHas('success');
        $this->actingAs($seller);
        $this->get('/sales')->assertOk()->assertDontSee('margem')->assertDontSee('Margem');
        $this->get('/dashboard')->assertOk()->assertDontSee('Margem')->assertDontSee('Lucro potencial')->assertDontSee('Lucro revendedor');
    }
}

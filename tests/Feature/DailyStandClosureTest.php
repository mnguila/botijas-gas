<?php

namespace Tests\Feature;

use App\Models\DailyStandClosure;
use App\Models\Location;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductAllocation;
use App\Models\ProductSale;
use App\Models\ProductStandStock;
use App\Models\SaleOrder;
use App\Models\User;
use App\Services\InventoryBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DailyStandClosureTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $user = User::create(['name' => 'Administrador', 'username' => 'admin', 'password' => 'password12345', 'is_active' => true]);
        $user->forceFill(['is_super_admin' => true])->save();
        return $user;
    }

    private function prepare(): array
    {
        $this->actingAs($this->owner());
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20, 'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 10])->assertSessionHas('success');
        return [$stand, $product];
    }

    private function closingData(Location $stand, Product $product, int $full = 4, int $empty = 6): array
    {
        return [
            'business_date' => now()->toDateString(), 'location_id' => $stand->id,
            'lines' => [$product->id => ['full_return' => $full, 'empty_return' => $empty]],
        ];
    }

    public function test_previous_day_must_be_closed_before_next_closure_or_allocation(): void
    {
        [$stand, $product] = $this->prepare();
        $previousDate = now()->toDateString();
        $this->travel(1)->days();

        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 2])
            ->assertSessionHasErrors('location_id');
        $this->assertSame(1, ProductAllocation::count());
        $this->get('/daily-closings?location_id='.$stand->id)->assertOk()
            ->assertSee('Existe um fecho anterior por concluir.')
            ->assertSee('Abrir o fecho pendente');
        $this->post('/daily-closings', $this->closingData($stand, $product))
            ->assertSessionHasErrors('business_date');
        $this->assertSame(0, DailyStandClosure::count());

        $this->post('/daily-closings', [
            ...$this->closingData($stand, $product, 3, 6),
            'business_date' => $previousDate,
            'difference_reason' => 'Uma botija continua na banca',
        ])->assertRedirect(route('daily-closings.index', [
            'date' => $previousDate, 'history_date' => $previousDate, 'location_id' => $stand->id,
        ]));
        $this->assertSame($previousDate, DailyStandClosure::firstOrFail()->business_date->toDateString());

        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 2])
            ->assertSessionHas('success');
        $this->assertSame(2, ProductAllocation::count());
    }

    public function test_closure_exchanges_full_cylinder_for_another_models_empty_and_can_reverse_it(): void
    {
        [$stand, $petro] = $this->prepare();
        $petro->update(['allow_model_exchange' => true]);
        $galp = Product::create(['brand' => 'Galp', 'weight_kg' => 9, 'quantity' => 3,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);

        $this->get('/daily-closings?location_id='.$stand->id)->assertOk()
            ->assertSee('Adicionar troca de modelo')->assertSee($galp->label);
        $this->post('/daily-closings', [
            ...$this->closingData($stand, $petro, 9, 0),
            'exchanges' => [['sold_product_id' => $petro->id, 'returned_product_id' => $galp->id, 'quantity' => 1]],
        ])->assertSessionHas('success');

        $closure = DailyStandClosure::firstOrFail();
        $this->assertSame(19, $petro->fresh()->quantity);
        $this->assertSame(3, $galp->fresh()->quantity);
        $this->assertSame(1, $galp->fresh()->empty_quantity);
        $this->assertSame(23, $petro->fresh()->quantity + $galp->fresh()->quantity + $galp->fresh()->empty_quantity);
        $this->assertDatabaseHas('daily_stand_closure_exchanges', ['daily_stand_closure_id' => $closure->id,
            'sold_product_id' => $petro->id, 'returned_product_id' => $galp->id, 'quantity' => 1]);
        $this->assertDatabaseHas('product_sales', ['product_id' => $petro->id, 'empty_product_id' => $galp->id,
            'quantity' => 1, 'unit_price' => 160, 'full_before' => 20, 'full_after' => 19,
            'received_empty_before' => 0, 'received_empty_after' => 1]);
        $this->get('/daily-closings')->assertOk()->assertSee('Troca: '.$petro->label.' → '.$galp->label.' vazia (1)');
        $this->get('/daily-closings/print?date='.now()->toDateString())->assertOk()
            ->assertSee('Troca: '.$petro->label.' → '.$galp->label.' vazia');
        $this->get('/products/'.$galp->id.'/history')->assertOk()
            ->assertSee('Entrada de vazias por troca na venda')->assertSee($petro->label)
            ->assertSee('Vazias: 0')->assertSee('Vazias: 1');

        $this->post('/daily-closings/'.$closure->id.'/cancel', ['cancellation_reason' => 'Correção'])
            ->assertSessionHas('success');
        $this->assertSame(20, $petro->fresh()->quantity);
        $this->assertSame(0, $galp->fresh()->empty_quantity);
        $this->assertSame(10, ProductStandStock::where('product_id', $petro->id)->firstOrFail()->quantity);
    }

    public function test_closure_rejects_exchange_with_different_weight(): void
    {
        [$stand, $petro] = $this->prepare();
        $petro->update(['allow_model_exchange' => true]);
        $other = Product::create(['brand' => 'Galp', 'weight_kg' => 12, 'quantity' => 3,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->post('/daily-closings', [
            ...$this->closingData($stand, $petro, 9, 0),
            'exchanges' => [['sold_product_id' => $petro->id, 'returned_product_id' => $other->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('exchanges.0.returned_product_id');
        $this->assertSame(20, $petro->fresh()->quantity);
        $this->assertSame(0, DailyStandClosure::count());
    }

    public function test_cross_model_exchange_is_hidden_and_rejected_when_product_has_no_permission(): void
    {
        [$stand, $petro] = $this->prepare();
        $galp = Product::create(['brand' => 'Galp', 'weight_kg' => 9, 'quantity' => 3,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);

        $this->get('/daily-closings?location_id='.$stand->id)->assertOk()
            ->assertDontSee('Adicionar troca de modelo');
        $this->post('/daily-closings', [
            ...$this->closingData($stand, $petro, 9, 0),
            'exchanges' => [['sold_product_id' => $petro->id, 'returned_product_id' => $galp->id, 'quantity' => 1]],
        ])->assertSessionHasErrors('exchanges.0.sold_product_id');
        $this->assertSame(0, DailyStandClosure::count());
    }

    public function test_closure_never_accepts_more_cylinders_than_the_stand_has(): void
    {
        [$stand, $product] = $this->prepare();
        $this->get('/daily-closings?location_id='.$stand->id)->assertOk()
            ->assertDontSee('As quantidades excedem o saldo da banca. Corrija antes de registar o fecho.');

        $this->post('/daily-closings', $this->closingData($stand, $product, 11, 0))
            ->assertSessionHasErrors('lines.'.$product->id.'.full_return');
        $this->assertSame(10, ProductStandStock::firstOrFail()->quantity);
        $this->assertSame(0, DailyStandClosure::count());
    }

    public function test_printable_daily_report_separates_stand_sales_and_central_wholesale(): void
    {
        [$stand, $product] = $this->prepare();
        $this->post('/daily-closings', $this->closingData($stand, $product))->assertSessionHas('success');
        $wholesale = SaleOrder::create(['channel' => 'wholesale', 'created_by_user_id' => auth()->id(), 'sold_at' => now()]);
        ProductSale::create(['sale_order_id' => $wholesale->id, 'product_id' => $product->id,
            'channel' => 'wholesale', 'quantity' => 2, 'unit_price' => 140, 'unit_cost' => 100,
            'sold_at' => now(), 'created_by_user_id' => auth()->id()]);
        $cancelled = SaleOrder::create(['channel' => 'wholesale', 'created_by_user_id' => auth()->id(),
            'sold_at' => now(), 'cancelled_at' => now()]);
        ProductSale::create(['sale_order_id' => $cancelled->id, 'product_id' => $product->id,
            'channel' => 'wholesale', 'quantity' => 5, 'unit_price' => 140, 'unit_cost' => 100,
            'sold_at' => now(), 'created_by_user_id' => auth()->id()]);

        $date = now()->toDateString();
        $this->get('/daily-closings')->assertOk()->assertSee('Imprimir resumo do dia');
        $this->get('/daily-closings/print?date='.$date)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertViewHas('totalCents', 124000)
            ->assertViewHas('wholesale', fn ($rows) => $rows->sum('quantity') === 2)
            ->assertSee('Banca · '.$stand->name)
            ->assertSee('Estoque da banca antes das vendas')
            ->assertSee('<th class="num">Cheias</th><th class="num">Vazias</th><th class="num">Avariadas</th>', false)
            ->assertSee('Armazém central · Vendas a grosso')
            ->assertSee('Impresso por: Administrador')
            ->assertSee('Imprimir / guardar PDF');
        $this->get('/daily-closings/print?date='.now()->addDay()->toDateString())->assertSessionHasErrors('date');

        $clerk = User::create(['name' => 'Banca', 'username' => 'banca', 'password' => 'password12345',
            'is_active' => true, 'sales_location_id' => $stand->id]);
        $clerk->directPermissions()->attach(Permission::firstOrCreate(
            ['key' => 'sales.closings.manage'], ['label' => config('access.permissions')['sales.closings.manage']]
        ));
        $this->actingAs($clerk)->get('/daily-closings/print?date='.$date)->assertForbidden();
        $clerk->directPermissions()->attach(Permission::firstOrCreate(
            ['key' => 'documents.print'], ['label' => config('access.permissions')['documents.print']]
        ));
        $this->actingAs($clerk)->get('/daily-closings/print?date='.$date)->assertOk()
            ->assertViewHas('totalCents', 96000)
            ->assertSee('Impresso por: Banca')
            ->assertDontSee('Armazém central · Vendas a grosso');
    }

    public function test_daily_report_shows_company_stock_before_wholesale_sale_when_recorded(): void
    {
        [$stand, $product] = $this->prepare();
        $this->post('/sales/wholesale', [
            'items' => [['product_id' => $product->id, 'quantity' => 2]],
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista',
        ])->assertSessionHas('success');

        $this->get('/daily-closings/print?date='.now()->toDateString())->assertOk()
            ->assertViewHas('wholesale', fn ($rows) => $rows->first()['company_stock_before'] === 20)
            ->assertSee('Cheias antes da 1.ª venda')
            ->assertSee('O saldo antes da venda a grosso representa todas as cheias desse produto na empresa');
    }

    public function test_closing_form_only_offers_sales_without_exchange_when_product_has_a_price(): void
    {
        [$stand, $product] = $this->prepare();
        $url = '/daily-closings?location_id='.$stand->id;
        $this->get($url)->assertOk()
            ->assertSee('name="lines['.$product->id.'][empty_return]"', false)
            ->assertDontSee('name="lines['.$product->id.'][no_exchange_quantity]"', false);

        $product->update(['unit_no_exchange_price' => 250]);
        $this->get($url)->assertOk()
            ->assertSee('name="lines['.$product->id.'][no_exchange_quantity]"', false);
    }

    public function test_closure_history_defaults_to_today_and_can_filter_another_day(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $current = DailyStandClosure::create([
            'location_id' => $stand->id, 'business_date' => $today,
            'created_by_user_id' => $owner->id,
        ]);
        $previous = DailyStandClosure::create([
            'location_id' => $stand->id, 'business_date' => $yesterday,
            'created_by_user_id' => $owner->id, 'cancelled_at' => now(),
        ]);

        $this->get('/daily-closings')->assertOk()
            ->assertSee('name="history_date"', false)
            ->assertViewHas('historyDate', $today)
            ->assertViewHas('history', fn ($history) => $history->count() === 1 && $history->first()->id === $current->id);
        $this->get('/daily-closings?history_date='.$yesterday)->assertOk()
            ->assertViewHas('historyDate', $yesterday)
            ->assertViewHas('history', fn ($history) => $history->count() === 1 && $history->first()->id === $previous->id);
        $this->get('/daily-closings?date='.$yesterday)->assertOk()
            ->assertViewHas('date', $yesterday)
            ->assertViewHas('historyDate', $today)
            ->assertViewHas('history', fn ($history) => $history->count() === 1 && $history->first()->id === $current->id);
        $this->get('/daily-closings?history_date='.now()->addDay()->toDateString())
            ->assertSessionHasErrors('history_date');
    }

    public function test_daily_closure_records_unit_sales_returns_full_stock_and_keeps_empty_stock_separate(): void
    {
        [$stand, $product] = $this->prepare();
        $this->get('/daily-closings?location_id='.$stand->id)->assertOk()->assertSee('Botijas enviadas')
            ->assertSee('Banca Centro')->assertDontSee('Vendidas no papel')->assertDontSee('name="paper"', false);
        $data = $this->closingData($stand, $product);
        $this->post('/daily-closings', $data)->assertSessionHas('success');

        $closure = DailyStandClosure::firstOrFail();
        $this->assertDatabaseHas('daily_stand_closure_items', [
            'daily_stand_closure_id' => $closure->id, 'product_id' => $product->id,
            'sent_quantity' => 10, 'sold_quantity' => 6,
            'full_return_quantity' => 4, 'empty_return_quantity' => 6,
        ]);
        $this->assertSame(14, $product->fresh()->quantity);
        $this->assertSame(6, $product->fresh()->empty_quantity);
        $this->assertSame(0, ProductStandStock::firstOrFail()->quantity);
        $this->assertSame(14, app(InventoryBalances::class)->centralQuantity($product->fresh()));
        $this->assertDatabaseHas('product_sales', ['channel' => 'unit', 'location_id' => $stand->id, 'quantity' => 6, 'unit_price' => 160]);
        $this->get('/sales/history')->assertOk()->assertSee('960,00 MT');
        $this->assertNull($closure->paper_path);
        $this->post('/daily-closings', $data)->assertSessionHasErrors('business_date');
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 1])->assertSessionHasErrors('location_id');
        $this->assertSame(1, DailyStandClosure::count());
        $this->assertSame(1, SaleOrder::count());
    }

    public function test_closure_confirms_digital_sales_and_returns_cylinders_without_selling_them_twice(): void
    {
        [$stand, $product] = $this->prepare();
        $this->post('/sales/unit', [
            'location_id' => $stand->id,
            'items' => [['product_id' => $product->id, 'quantity' => 1, 'sale_mode' => 'no_exchange']],
        ])->assertSessionHasErrors('items.0.sale_mode');
        $product->update(['unit_no_exchange_price' => 250]);
        $this->get('/sales')->assertOk()->assertSee('Registar venda por unidade')
            ->assertSee('data-item-sale-mode', false);
        $this->post('/sales/unit', [
            'location_id' => $stand->id,
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'sale_mode' => 'exchange']],
        ])->assertSessionHas('success');
        $this->post('/sales/unit', [
            'location_id' => $stand->id,
            'items' => [['product_id' => $product->id, 'quantity' => 2, 'sale_mode' => 'no_exchange']],
        ])->assertSessionHas('success');

        $this->assertSame(15, $product->fresh()->quantity);
        $this->assertSame(3, $product->fresh()->empty_quantity);
        $this->assertSame(10, app(InventoryBalances::class)->centralQuantity($product->fresh()));
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id,
            'location_id' => $stand->id, 'quantity' => 5, 'empty_quantity' => 3]);
        $this->get('/daily-closings?location_id='.$stand->id)->assertOk()
            ->assertSee('5</strong> já vendidas no sistema', false)
            ->assertSee('980,00 MT');

        $this->post('/daily-closings', [
            'business_date' => now()->toDateString(), 'location_id' => $stand->id,
            'lines' => [$product->id => ['full_return' => 5, 'empty_return' => 0,
                'no_exchange_quantity' => 0, 'empty_stock_return' => 2]],
        ])->assertSessionHasErrors('difference_reason');

        $this->post('/daily-closings', [
            'business_date' => now()->toDateString(), 'location_id' => $stand->id,
            'lines' => [$product->id => ['full_return' => 5, 'empty_return' => 0,
                'no_exchange_quantity' => 0, 'empty_stock_return' => 3]],
        ])->assertSessionHas('success');
        $closure = DailyStandClosure::firstOrFail();
        $this->assertNull($closure->sale_order_id);
        $this->assertSame(2, SaleOrder::count());
        $this->assertSame(2, ProductSale::count());
        $this->assertDatabaseHas('daily_stand_closure_items', [
            'daily_stand_closure_id' => $closure->id, 'product_id' => $product->id,
            'sold_quantity' => 0, 'digital_sold_quantity' => 5,
            'digital_no_exchange_quantity' => 2, 'digital_sales_total' => 980,
            'full_return_quantity' => 5, 'empty_stock_return_quantity' => 3,
        ]);
        $this->assertSame(15, $product->fresh()->quantity);
        $this->assertSame(15, app(InventoryBalances::class)->centralQuantity($product->fresh()));
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id,
            'location_id' => $stand->id, 'quantity' => 0, 'empty_quantity' => 0]);
        $sale = ProductSale::whereNull('empty_product_id')->firstOrFail();
        $this->post('/sales/'.$sale->id.'/cancel', ['cancellation_reason' => 'Erro'])->assertStatus(409);
        $this->post('/daily-closings/'.$closure->id.'/cancel', ['cancellation_reason' => 'Corrigir fecho'])
            ->assertSessionHas('success');
        $this->assertSame(15, $product->fresh()->quantity);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id,
            'location_id' => $stand->id, 'quantity' => 5, 'empty_quantity' => 3]);
    }

    public function test_closure_registers_only_paper_sales_alongside_existing_digital_sales(): void
    {
        [$stand, $product] = $this->prepare();
        $product->update(['unit_no_exchange_price' => 250]);
        $this->post('/sales/unit', [
            'location_id' => $stand->id,
            'items' => [['product_id' => $product->id, 'quantity' => 3, 'sale_mode' => 'exchange']],
        ])->assertSessionHas('success');

        $this->post('/daily-closings', [
            'business_date' => now()->toDateString(), 'location_id' => $stand->id,
            'lines' => [$product->id => ['full_return' => 4, 'empty_return' => 2,
                'no_exchange_quantity' => 1, 'empty_stock_return' => 3]],
        ])->assertSessionHas('success');

        $closure = DailyStandClosure::firstOrFail();
        $this->assertSame(3, ProductSale::count());
        $this->assertSame(2, SaleOrder::count());
        $this->assertDatabaseHas('daily_stand_closure_items', [
            'daily_stand_closure_id' => $closure->id, 'product_id' => $product->id,
            'digital_sold_quantity' => 3, 'sold_quantity' => 3,
            'empty_return_quantity' => 2, 'no_exchange_quantity' => 1,
            'opening_full_quantity' => 10, 'opening_empty_quantity' => 0, 'opening_damaged_quantity' => 0,
        ]);
        $this->assertSame(14, $product->fresh()->quantity);
        $this->assertSame(14, app(InventoryBalances::class)->centralQuantity($product->fresh()));
        $this->get('/daily-closings?location_id='.$stand->id)->assertSee('1.050,00 MT');
        $report = $this->get('/daily-closings/print?date='.now()->toDateString())->assertOk()
            ->assertSee('Estoque da banca antes das vendas')
            ->assertSee('<th>Produto</th><th class="num">Cheias</th><th class="num">Vazias</th><th class="num">Avariadas</th>', false);
        $this->assertMatchesRegularExpression('/<td class="num">10<\/td>\s*<td class="num">0<\/td>\s*<td class="num">0<\/td>/', $report->getContent());
    }

    public function test_all_unsold_cylinders_return_without_creating_a_sale(): void
    {
        [$stand, $product] = $this->prepare();
        $this->post('/daily-closings', $this->closingData($stand, $product, 10, 0))->assertSessionHas('success');

        $this->assertSame(20, $product->fresh()->quantity);
        $this->assertSame(0, $product->fresh()->empty_quantity);
        $this->assertSame(0, ProductStandStock::firstOrFail()->quantity);
        $this->assertSame(20, app(InventoryBalances::class)->centralQuantity($product->fresh()));
        $this->assertSame(0, SaleOrder::count());
        $this->assertNull(DailyStandClosure::firstOrFail()->sale_order_id);
    }

    public function test_closure_records_sales_with_and_without_empty_exchange_at_their_own_prices(): void
    {
        [$stand, $product] = $this->prepare();
        $data = $this->closingData($stand, $product, 4, 3);
        $data['lines'][$product->id]['no_exchange_quantity'] = 3;
        $this->post('/daily-closings', $data)->assertSessionHasErrors('lines.'.$product->id.'.no_exchange_quantity');

        $product->update(['unit_no_exchange_price' => 250]);
        $short = $data;
        $short['lines'][$product->id]['full_return'] = 3;
        $this->post('/daily-closings', $short)->assertSessionHasErrors('difference_reason');
        $this->post('/daily-closings', $data)->assertSessionHas('success');
        $closure = DailyStandClosure::firstOrFail();
        $this->assertDatabaseHas('daily_stand_closure_items', [
            'daily_stand_closure_id' => $closure->id, 'product_id' => $product->id,
            'sent_quantity' => 10, 'sold_quantity' => 6, 'full_return_quantity' => 4,
            'empty_return_quantity' => 3, 'no_exchange_quantity' => 3,
            'no_exchange_unit_price' => 250,
        ]);
        $this->assertSame(14, $product->fresh()->quantity);
        $this->assertSame(3, $product->fresh()->empty_quantity);
        $this->assertSame(0, ProductStandStock::firstOrFail()->quantity);
        $this->assertSame(2, ProductSale::count());
        $this->assertDatabaseHas('product_sales', ['sale_order_id' => $closure->sale_order_id,
            'quantity' => 3, 'unit_price' => 160, 'empty_product_id' => $product->id]);
        $this->assertDatabaseHas('product_sales', ['sale_order_id' => $closure->sale_order_id,
            'quantity' => 3, 'unit_price' => 250, 'empty_product_id' => null]);
        $this->get('/daily-closings?location_id='.$stand->id)->assertSee('1.230,00 MT');

        $this->post('/daily-closings/'.$closure->id.'/cancel', ['cancellation_reason' => 'Corrigir contagem'])
            ->assertSessionHas('success');
        $this->assertSame(20, $product->fresh()->quantity);
        $this->assertSame(0, $product->fresh()->empty_quantity);
        $this->assertSame(10, ProductStandStock::firstOrFail()->quantity);
    }

    public function test_closure_can_record_only_sales_without_exchange_and_receives_no_empty_cylinders(): void
    {
        [$stand, $product] = $this->prepare();
        $product->update(['unit_no_exchange_price' => 250]);
        $data = $this->closingData($stand, $product, 8, 0);
        $data['lines'][$product->id]['no_exchange_quantity'] = 2;

        $this->post('/daily-closings', $data)->assertSessionHas('success');
        $this->assertSame(18, $product->fresh()->quantity);
        $this->assertSame(0, $product->fresh()->empty_quantity);
        $this->assertSame(0, ProductStandStock::firstOrFail()->quantity);
        $this->assertDatabaseHas('daily_stand_closure_items', ['product_id' => $product->id,
            'sold_quantity' => 2, 'empty_return_quantity' => 0, 'no_exchange_quantity' => 2,
            'empty_product_id' => null]);
        $this->assertDatabaseHas('product_sales', ['product_id' => $product->id,
            'quantity' => 2, 'unit_price' => 250, 'empty_product_id' => null]);
    }

    public function test_one_daily_closure_can_reconcile_multiple_products(): void
    {
        [$stand, $first] = $this->prepare();
        $second = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 13, 'quantity' => 8, 'purchase_price' => 150, 'reseller_price' => 190, 'unit_price' => 220]);
        $this->post('/allocations', ['product_id' => $second->id, 'location_id' => $stand->id, 'quantity' => 5])->assertSessionHas('success');

        $data = $this->closingData($stand, $first, 4, 6);
        $data['lines'][$second->id] = ['full_return' => 3, 'empty_return' => 2];
        $this->post('/daily-closings', $data)->assertSessionHas('success');

        $this->assertSame(1, DailyStandClosure::count());
        $this->assertSame(1, SaleOrder::count());
        $this->assertSame(2, ProductSale::count());
        $this->assertSame(14, $first->fresh()->quantity);
        $this->assertSame(6, $second->fresh()->quantity);
        $this->assertSame(2, $second->fresh()->empty_quantity);
    }

    public function test_empty_stock_already_at_a_stand_returns_to_the_warehouse_with_the_same_product(): void
    {
        [$stand, $product] = $this->prepare();
        $product->update(['empty_quantity' => 5]);
        ProductStandStock::where('product_id', $product->id)->where('location_id', $stand->id)
            ->update(['empty_quantity' => 4]);

        $this->post('/daily-closings', [
            'business_date' => now()->toDateString(), 'location_id' => $stand->id,
            'lines' => [$product->id => ['full_return' => 7, 'empty_return' => 3,
                'empty_stock_return' => 5]],
        ])->assertSessionHasErrors('lines.'.$product->id.'.empty_stock_return');
        $this->post('/daily-closings', [
            'business_date' => now()->toDateString(), 'location_id' => $stand->id,
            'lines' => [$product->id => ['full_return' => 7, 'empty_return' => 3,
                'empty_stock_return' => 4]],
        ])->assertSessionHas('success');

        $this->assertSame(17, $product->fresh()->quantity);
        $this->assertSame(8, $product->fresh()->empty_quantity);
        $this->assertSame(8, app(InventoryBalances::class)->centralEmptyQuantity($product->fresh()));
        $this->assertDatabaseHas('product_sales', ['product_id' => $product->id,
            'empty_product_id' => $product->id, 'quantity' => 3, 'unit_price' => 160]);

        $closure = DailyStandClosure::firstOrFail();
        $this->post('/daily-closings/'.$closure->id.'/cancel',
            ['cancellation_reason' => 'Corrigir contagem'])->assertSessionHas('success');
        $this->assertSame(20, $product->fresh()->quantity);
        $this->assertSame(5, $product->fresh()->empty_quantity);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $product->id,
            'location_id' => $stand->id, 'empty_quantity' => 4]);
    }

    public function test_page_requires_stand_selection_before_showing_its_closing_form(): void
    {
        [$north, $product] = $this->prepare();
        $south = Location::create(['name' => 'Banca Sul', 'kind' => 'physical', 'is_sales_point' => true]);
        Location::create(['name' => 'Banca Sem Envio', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $south->id, 'quantity' => 4])->assertSessionHas('success');

        $this->get('/daily-closings')->assertOk()->assertViewHas('closingStands', fn ($rows) => $rows->count() === 2)
            ->assertViewHas('sentTotal', 14)
            ->assertSee('data-closure-card="'.$north->id.'"', false)
            ->assertSee('data-closure-card="'.$south->id.'"', false)
            ->assertSee('location_id='.$north->id, false)
            ->assertDontSee('<select name="location_id"', false)
            ->assertDontSee('<dialog class="daily-closure-dialog"', false)
            ->assertDontSee('Registar fecho de '.$north->name)
            ->assertDontSee('Banca Sem Envio');
        $this->get('/daily-closings?location_id='.$north->id)->assertOk()
            ->assertSee('aria-current="true"', false)
            ->assertSee('<dialog class="daily-closure-dialog"', false)
            ->assertSee('data-daily-closure-close', false)
            ->assertSee('data-closure-confirm-dialog', false)
            ->assertSee('Deseja continuar e registar este fecho?')
            ->assertSee('Continuar e registar')
            ->assertSee('Quantidades por produto')
            ->assertSee('Cheias devolvidas')
            ->assertSee('Vendidas sem troca')
            ->assertDontSee('As vendas já lançadas na banca foram descontadas do saldo.')
            ->assertSee('Registar fecho de '.$north->name)->assertDontSee('Registar fecho de Banca Sul');
        $this->get('/daily-closings?location_id='.$south->id)->assertOk()
            ->assertSee('Registar fecho de Banca Sul')->assertDontSee('Registar fecho de '.$north->name);

        $this->post('/daily-closings', $this->closingData($north, $product))->assertSessionHas('success');
        $this->get('/daily-closings?location_id='.$north->id)->assertOk()->assertViewHas('closedCount', 1)
            ->assertSee('Fecho concluído')->assertDontSee('Registar fecho de Banca Sul')
            ->assertDontSee('Registar fecho de '.$north->name);
        $this->assertSame(1, DailyStandClosure::count());
    }

    public function test_daily_closure_requires_a_difference_reason_and_can_be_cancelled(): void
    {
        [$stand, $product] = $this->prepare();
        $this->post('/daily-closings', $this->closingData($stand, $product, 3, 6))->assertSessionHasErrors('difference_reason');
        $this->post('/daily-closings', [...$this->closingData($stand, $product, 3, 6), 'difference_reason' => '   '])->assertSessionHasErrors('difference_reason');
        $this->assertSame(20, $product->fresh()->quantity);
        $this->assertSame(0, DailyStandClosure::count());

        $this->post('/daily-closings', $this->closingData($stand, $product))->assertSessionHas('success');
        $closure = DailyStandClosure::firstOrFail();
        $this->post('/daily-closings/'.$closure->id.'/cancel')->assertSessionHasErrors('cancellation_reason');
        $this->post('/sales/'.ProductSale::firstOrFail()->id.'/cancel', ['cancellation_reason' => 'Correção'])->assertStatus(409);
        $this->post('/daily-closings/'.$closure->id.'/cancel', ['cancellation_reason' => 'Erro de contagem'])->assertSessionHas('success');
        $this->assertSame(20, $product->fresh()->quantity);
        $this->assertSame(0, $product->fresh()->empty_quantity);
        $this->assertSame(10, ProductStandStock::firstOrFail()->quantity);
        $this->assertNotNull($closure->fresh()->cancelled_at);
        $this->assertNotNull($closure->fresh()->saleOrder->cancelled_at);
        $this->post('/daily-closings', $this->closingData($stand, $product))->assertSessionHas('success');
        $this->assertSame(2, DailyStandClosure::count());
    }

    public function test_difference_remains_at_the_stand_and_can_be_returned_on_a_later_day(): void
    {
        [$stand, $product] = $this->prepare();
        $this->post('/daily-closings', [
            ...$this->closingData($stand, $product, 3, 6),
            'difference_reason' => 'Uma botija ainda não chegou ao armazém',
        ])->assertSessionHas('success');
        $first = DailyStandClosure::firstOrFail();
        $this->assertSame(1, ProductStandStock::firstOrFail()->quantity);
        $this->assertSame(1, ProductStandStock::firstOrFail()->debt_quantity);
        $this->assertSame(14, $product->fresh()->quantity);
        $this->assertSame(13, app(InventoryBalances::class)->centralQuantity($product->fresh()));
        $this->assertSame('Uma botija ainda não chegou ao armazém', $first->difference_reason);
        $this->assertDatabaseHas('daily_stand_closure_items', ['daily_stand_closure_id' => $first->id,
            'debt_before_quantity' => 0, 'debt_after_quantity' => 1]);
        $this->get('/dashboard')->assertSee('Notificações: 1 botija em dívida na banca')->assertSee($stand->name);
        $this->get('/daily-closings')->assertOk()->assertSee('Uma botija ainda não chegou ao armazém');
        $this->get('/daily-closings?location_id='.$stand->id)->assertOk()
            ->assertSee('1 botija continua alocada à banca');
        $this->get('/allocations')->assertOk()->assertSee($stand->name.' · 1 já alocada')
            ->assertSee('data-stand-current="'.$product->id.'"', false);

        $this->travel(1)->days();
        $this->get('/daily-closings?location_id='.$stand->id)->assertOk()
            ->assertDontSee('<th class="num">Enviadas hoje</th>', false)
            ->assertDontSee('<th class="num">Já vendidas no sistema</th>', false)
            ->assertDontSee('<th class="num">Saldo na banca</th>', false)
            ->assertSee('data-balance=', false)
            ->assertSee('name="lines['.$product->id.'][full_return]" data-closure-full min="0" max="1" inputmode="numeric" value="1"', false);
        $this->post('/daily-closings', [
            ...$this->closingData($stand, $product, 1, 0),
        ])->assertSessionHas('success');
        $this->get('/daily-closings')->assertOk()->assertViewHas('closingStands', fn ($rows) => $rows->count() === 1)
            ->assertViewHas('closedCount', 1);
        $this->assertSame(0, ProductStandStock::firstOrFail()->quantity);
        $this->assertSame(0, ProductStandStock::firstOrFail()->debt_quantity);
        $this->assertSame(14, app(InventoryBalances::class)->centralQuantity($product->fresh()));
        $this->get('/dashboard')->assertDontSee('botija em dívida na banca');

        $second = DailyStandClosure::latest('id')->firstOrFail();
        $this->post('/daily-closings/'.$first->id.'/cancel', ['cancellation_reason' => 'Correção'])->assertStatus(409);
        $this->post('/daily-closings/'.$second->id.'/cancel', ['cancellation_reason' => 'Correção'])->assertSessionHas('success');
        $this->assertSame(1, ProductStandStock::firstOrFail()->debt_quantity);
        $this->post('/daily-closings/'.$first->id.'/cancel', ['cancellation_reason' => 'Correção'])->assertSessionHas('success');
        $this->assertSame(0, ProductStandStock::firstOrFail()->debt_quantity);
        $this->assertSame(10, ProductStandStock::firstOrFail()->quantity);
        $this->assertSame(20, $product->fresh()->quantity);
    }

    public function test_closure_cannot_be_cancelled_after_full_returns_leave_the_warehouse(): void
    {
        [$stand, $product] = $this->prepare();
        $this->post('/daily-closings', $this->closingData($stand, $product))->assertSessionHas('success');
        $otherStand = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $otherStand->id, 'quantity' => 11])->assertSessionHas('success');
        $closure = DailyStandClosure::firstOrFail();
        $this->post('/daily-closings/'.$closure->id.'/cancel', ['cancellation_reason' => 'Correção'])->assertSessionHasErrors('cancellation_reason');
        $this->assertNull($closure->fresh()->cancelled_at);
        $this->assertSame(6, $product->fresh()->empty_quantity);
    }

    public function test_closure_is_limited_to_the_users_assigned_stand(): void
    {
        [$stand, $product] = $this->prepare();
        $owner = auth()->user();
        $otherStand = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $seller = User::create(['name' => 'Vendedor', 'username' => 'vendedor', 'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $otherStand->id]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.closings.manage')->firstOrFail());
        $this->actingAs($seller)->post('/daily-closings', $this->closingData($stand, $product))->assertForbidden();
        $this->get('/daily-closings?location_id='.$stand->id)->assertForbidden();
        $this->actingAs($owner)->post('/daily-closings', $this->closingData($stand, $product))->assertSessionHas('success');
        $closure = DailyStandClosure::firstOrFail();
        $this->actingAs($seller)->post('/daily-closings/'.$closure->id.'/cancel', ['cancellation_reason' => 'Teste'])->assertForbidden();
    }

    public function test_stand_debt_notification_is_limited_to_the_assigned_stand(): void
    {
        [$stand, $product] = $this->prepare();
        $owner = auth()->user();
        $this->post('/daily-closings', [
            ...$this->closingData($stand, $product, 3, 6),
            'difference_reason' => 'Uma botija por devolver',
        ])->assertSessionHas('success');
        $other = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $seller = User::create(['name' => 'Vendedor', 'username' => 'vendedor',
            'password' => 'password12345', 'is_active' => true, 'sales_location_id' => $other->id]);
        $seller->directPermissions()->attach(Permission::where('key', 'sales.closings.manage')->firstOrFail());

        $this->actingAs($seller)->get('/dashboard')->assertOk()
            ->assertDontSee('Notificações: 1 botija em dívida na banca');
        $this->actingAs($owner)->get('/dashboard')->assertOk()
            ->assertSee('Notificações: 1 botija em dívida na banca');
    }
}

<?php

namespace Tests\Feature;

use App\Models\AllocationDispatch;
use App\Models\AccessGroup;
use App\Models\DailyStandClosure;
use App\Models\Location;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductAllocation;
use App\Models\ProductStandStock;
use App\Models\User;
use App\Services\InventoryBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AllocationDispatchTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $user = User::create(['name' => 'Administrador', 'username' => 'admin',
            'password' => 'password12345', 'is_active' => true]);
        $user->forceFill(['is_super_admin' => true])->save();

        return $user;
    }

    public function test_previous_day_distribution_can_be_closed_on_its_actual_date(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $yesterday = today()->subDay()->toDateString();

        $this->get('/allocations')->assertOk()->assertSee('name="allocation_date"', false);
        $this->post('/allocations', [
            'allocation_date' => $yesterday, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João',
            'stand_allocations' => [['location_id' => $stand->id, 'quantities' => [$product->id => 3]]],
        ])->assertSessionHas('success');
        $allocation = ProductAllocation::firstOrFail();
        $this->assertSame($yesterday, $allocation->allocation_date->toDateString());
        $this->assertSame(today()->toDateString(), $allocation->created_at->toDateString());
        $this->get('/daily-closings?date='.$yesterday.'&location_id='.$stand->id)->assertOk()
            ->assertSee('Banca Centro');
        $this->post('/daily-closings', [
            'business_date' => $yesterday, 'location_id' => $stand->id,
            'lines' => [$product->id => ['full_return' => 3, 'empty_return' => 0]],
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('daily_stand_closure_items', ['product_id' => $product->id, 'sent_quantity' => 3]);
        $this->assertSame(0, ProductStandStock::firstOrFail()->quantity);
    }

    public function test_historical_distribution_rejects_future_dates_and_later_stand_movements(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $data = ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 2];

        $this->post('/allocations', [...$data, 'allocation_date' => today()->addDay()->toDateString()])
            ->assertSessionHasErrors('allocation_date');
        $this->post('/allocations', $data)->assertSessionHas('success');
        $this->post('/allocations', [...$data, 'allocation_date' => today()->subDay()->toDateString()])
            ->assertSessionHasErrors('location_id');
        $this->assertSame(1, ProductAllocation::count());
    }

    public function test_user_with_allocation_group_permission_can_register_trip_but_cannot_correct_it(): void
    {
        $this->artisan('db:seed')->assertSuccessful();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $group = AccessGroup::create(['name' => 'Distribuição']);
        $group->permissions()->attach(Permission::where('key', 'allocations.manage')->firstOrFail());
        $worker = User::create(['name' => 'Distribuidor', 'username' => 'distribuidor',
            'password' => 'password12345', 'is_active' => true]);
        $worker->groups()->attach($group);

        $this->actingAs($worker)->get('/allocations')->assertOk()
            ->assertSee('Registar distribuição')
            ->assertSee('data-allocation-trip', false);
        $this->post('/allocations', [
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'Motorista',
            'stand_allocations' => [['location_id' => $stand->id, 'quantities' => [$product->id => 2]]],
        ])->assertSessionHas('success');

        $allocation = ProductAllocation::firstOrFail();
        $this->assertSame($worker->id, $allocation->created_by_user_id);
        $this->assertSame(2, ProductStandStock::firstOrFail()->quantity);
        $this->get('/allocations')->assertDontSee('id="allocation-edit-dialog"', false);
        $this->patch("/allocations/{$allocation->id}", [])->assertForbidden();
        $this->post("/allocations/{$allocation->id}/cancel", [])->assertForbidden();

        $other = User::create(['name' => 'Sem acesso', 'username' => 'sem_acesso',
            'password' => 'password12345', 'is_active' => true]);
        $this->actingAs($other)->get('/allocations')->assertForbidden();
        $this->post('/allocations', [])->assertForbidden();
    }

    public function test_one_truck_trip_allocates_multiple_products_to_multiple_stands(): void
    {
        $this->actingAs($this->owner());
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Galp', 'weight_kg' => 6, 'quantity' => 5,
            'purchase_price' => 80, 'reseller_price' => 100, 'unit_price' => 120]);
        $north = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $south = Location::create(['name' => 'Banca Sul', 'kind' => 'physical', 'is_sales_point' => true]);

        $this->get('/allocations')->assertOk()->assertSee('Matrícula do camião')
            ->assertSee('Adicionar outra banca')->assertSee('Distribuição por banca');
        $this->post('/allocations', [
            'truck_plate' => ' abc-123-mp ', 'driver_name' => ' João Silva ', 'note' => 'Rota da manhã',
            'lines' => [
                ['product_id' => $first->id, 'location_id' => $north->id, 'quantity' => 3],
                ['product_id' => $first->id, 'location_id' => $south->id, 'quantity' => 2],
                ['product_id' => $second->id, 'location_id' => $south->id, 'quantity' => 1],
            ],
        ])->assertSessionHas('success');

        $dispatch = AllocationDispatch::firstOrFail();
        $this->assertSame('ABC-123-MP', $dispatch->truck_plate);
        $this->assertSame('João Silva', $dispatch->driver_name);
        $this->assertSame(3, $dispatch->allocations()->count());
        $this->assertSame(3, ProductAllocation::where('allocation_dispatch_id', $dispatch->id)->count());
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $first->id, 'location_id' => $north->id, 'quantity' => 3]);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $first->id, 'location_id' => $south->id, 'quantity' => 2]);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $second->id, 'location_id' => $south->id, 'quantity' => 1]);
        $this->assertSame(5, app(InventoryBalances::class)->centralQuantity($first->fresh()));
        $this->get('/daily-closings')->assertViewHas('closingStands', fn ($rows) =>
            $rows->firstWhere('stand.id', $north->id)['sent'][$first->id] === 3
            && $rows->firstWhere('stand.id', $south->id)['sent'][$first->id] === 2
            && $rows->firstWhere('stand.id', $south->id)['sent'][$second->id] === 1);
        $this->get('/allocations')->assertOk()->assertSee('ABC-123-MP')->assertSee('João Silva')
            ->assertSee('id="allocation-edit-dialog"', false)->assertSee('id="allocation-cancel-dialog"', false)
            ->assertSee('data-allocation-edit-open', false)->assertSee('data-allocation-cancel-open', false);
    }

    public function test_recent_allocations_are_grouped_by_stand_and_can_be_cancelled_together(): void
    {
        $this->actingAs($this->owner());
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Galp', 'weight_kg' => 6, 'quantity' => 8,
            'purchase_price' => 80, 'reseller_price' => 100, 'unit_price' => 120]);
        $north = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $south = Location::create(['name' => 'Banca Sul', 'kind' => 'physical', 'is_sales_point' => true]);
        foreach ([[$first, $north, 3], [$second, $north, 2], [$first, $south, 1]] as [$product, $stand, $quantity]) {
            $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id,
                'quantity' => $quantity])->assertSessionHas('success');
        }
        $this->get('/allocations')->assertOk()->assertSee('Cancelar todas da banca')
            ->assertSee('data-allocation-id="stand-'.$north->id.'"', false)
            ->assertSee('data-allocation-cancel-open', false);
        $this->post('/allocations/stands/'.$north->id.'/cancel', [])->assertSessionHasErrors('cancellation_reason');
        $this->post('/allocations/stands/'.$north->id.'/cancel', ['cancellation_reason' => 'Viagem anulada'])
            ->assertSessionHas('success');
        $this->assertSame(2, ProductAllocation::where('location_id', $north->id)->whereNotNull('cancelled_at')->count());
        $this->assertSame(1, ProductAllocation::where('location_id', $south->id)->whereNull('cancelled_at')->count());
        $this->assertSame(0, ProductStandStock::where('location_id', $north->id)->sum('quantity'));
        $this->assertSame(1, ProductStandStock::where('location_id', $south->id)->sum('quantity'));
        $this->assertSame(9, app(InventoryBalances::class)->centralQuantity($first->fresh()));
        $this->assertSame(8, app(InventoryBalances::class)->centralQuantity($second->fresh()));
    }

    public function test_cancelling_every_allocation_is_atomic_when_a_stand_has_a_closure(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 2])->assertSessionHas('success');
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 3])->assertSessionHas('success');
        DailyStandClosure::create(['location_id' => $stand->id, 'business_date' => today()->toDateString(),
            'created_by_user_id' => $owner->id]);

        $this->post('/allocations/stands/'.$stand->id.'/cancel', ['cancellation_reason' => 'Engano'])
            ->assertSessionHasErrors('quantity');
        $this->assertSame(2, ProductAllocation::where('location_id', $stand->id)->whereNull('cancelled_at')->count());
        $this->assertSame(5, ProductStandStock::where('location_id', $stand->id)->sum('quantity'));
    }

    public function test_grouped_form_allocates_several_products_per_stand_and_rejects_duplicate_stands(): void
    {
        $this->actingAs($this->owner());
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Galp', 'weight_kg' => 6, 'quantity' => 5,
            'purchase_price' => 80, 'reseller_price' => 100, 'unit_price' => 120]);
        $north = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $south = Location::create(['name' => 'Banca Sul', 'kind' => 'physical', 'is_sales_point' => true]);

        $trip = ['truck_plate' => 'ABC-123-MP', 'driver_name' => 'João', 'stand_allocations' => [
            ['location_id' => $north->id, 'quantities' => [$first->id => 3, $second->id => 2]],
            ['location_id' => $south->id, 'quantities' => [$first->id => 2, $second->id => '']],
        ]];
        $this->post('/allocations', $trip)->assertSessionHas('success');
        $this->assertSame(3, ProductAllocation::count());
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $second->id, 'location_id' => $north->id, 'quantity' => 2]);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $first->id, 'location_id' => $south->id, 'quantity' => 2]);

        $trip['stand_allocations'][1]['location_id'] = $north->id;
        $this->post('/allocations', $trip)->assertSessionHasErrors('stand_allocations.1.location_id');
        $this->assertSame(3, ProductAllocation::count());
    }

    public function test_trip_requires_truck_and_rolls_back_when_combined_quantity_exceeds_stock(): void
    {
        $this->actingAs($this->owner());
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 5,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $north = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $south = Location::create(['name' => 'Banca Sul', 'kind' => 'physical', 'is_sales_point' => true]);
        $lines = [
            ['product_id' => $product->id, 'location_id' => $north->id, 'quantity' => 3],
            ['product_id' => $product->id, 'location_id' => $south->id, 'quantity' => 3],
        ];
        $this->post('/allocations', ['lines' => $lines])->assertSessionHasErrors(['truck_plate', 'driver_name']);
        $this->post('/allocations', ['truck_plate' => 'ABC-123-MP', 'driver_name' => 'João', 'lines' => $lines])
            ->assertSessionHasErrors('lines');
        $this->assertSame(0, AllocationDispatch::count());
        $this->assertSame(0, ProductAllocation::count());
        $this->assertSame(0, ProductStandStock::count());
    }

    public function test_allocation_can_be_corrected_and_cancelled_without_losing_history(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Galp', 'weight_kg' => 6, 'quantity' => 7,
            'purchase_price' => 80, 'reseller_price' => 100, 'unit_price' => 120]);
        $north = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $south = Location::create(['name' => 'Banca Sul', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $first->id, 'location_id' => $north->id, 'quantity' => 4])
            ->assertSessionHas('success');
        $allocation = ProductAllocation::firstOrFail();

        $this->patch("/allocations/{$allocation->id}", [
            'product_id' => $second->id, 'location_id' => $south->id,
            'quantity' => 3, 'reason' => 'Produto e banca trocados no registo',
        ])->assertSessionHas('success');
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $first->id, 'location_id' => $north->id, 'quantity' => 0]);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $second->id, 'location_id' => $south->id, 'quantity' => 3]);
        $this->assertSame(10, app(InventoryBalances::class)->centralQuantity($first->fresh()));
        $this->assertSame(4, app(InventoryBalances::class)->centralQuantity($second->fresh()));
        $this->assertDatabaseHas('product_allocation_revisions', [
            'product_allocation_id' => $allocation->id, 'old_quantity' => 4, 'new_quantity' => 3,
            'old_product_id' => $first->id, 'new_product_id' => $second->id,
        ]);
        $this->post("/allocations/{$allocation->id}/cancel", [])->assertSessionHasErrors('cancellation_reason');
        $this->post("/allocations/{$allocation->id}/cancel", ['cancellation_reason' => 'Entrega não realizada'])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('product_allocations', ['id' => $allocation->id, 'quantity' => 3, 'cancellation_reason' => 'Entrega não realizada']);
        $this->assertDatabaseHas('product_stand_stocks', ['product_id' => $second->id, 'location_id' => $south->id, 'quantity' => 0]);
        $this->assertSame(7, app(InventoryBalances::class)->centralQuantity($second->fresh()));
        $this->post("/allocations/{$allocation->id}/cancel", ['cancellation_reason' => 'Outra vez'])->assertStatus(409);
        $this->get('/daily-closings')->assertViewHas('closingStands', fn ($rows) => $rows->isEmpty());
        $this->get('/allocations')->assertSee('Entrega não realizada')->assertSee('Produto e banca trocados no registo');
    }

    public function test_allocation_cannot_be_changed_after_stand_closure(): void
    {
        $owner = $this->owner();
        $this->actingAs($owner);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 5,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 3])
            ->assertSessionHas('success');
        $allocation = ProductAllocation::firstOrFail();
        DailyStandClosure::create(['location_id' => $stand->id, 'business_date' => today(), 'created_by_user_id' => $owner->id]);

        $this->post("/allocations/{$allocation->id}/cancel", ['cancellation_reason' => 'Erro'])->assertSessionHasErrors('quantity');
        $this->patch("/allocations/{$allocation->id}", [
            'product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 2, 'reason' => 'Erro',
        ])->assertSessionHasErrors('quantity');
        $this->assertSame(3, $allocation->fresh()->quantity);
        $this->assertSame(3, ProductStandStock::firstOrFail()->quantity);
    }
}

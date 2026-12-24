<?php

namespace Tests\Feature;

use App\Models\DailyStandClosure;
use App\Models\Location;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductAllocation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PendingStandClosureNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_allocations_without_active_closure_alert_the_authorized_user(): void
    {
        $admin = User::create(['name' => 'Administrador', 'username' => 'admin', 'password' => 'password12345', 'is_active' => true]);
        $admin->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($admin);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 12,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $date = now()->subDay()->toDateString();
        $allocation = ProductAllocation::create(['product_id' => $product->id, 'location_id' => $stand->id,
            'quantity' => 3, 'created_by_user_id' => $admin->id]);
        $allocation->forceFill(['created_at' => now()->subDay()])->save();
        ProductAllocation::create(['product_id' => $product->id, 'location_id' => $stand->id,
            'quantity' => 1, 'created_by_user_id' => $admin->id]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('1 fecho diário pendente')->assertSee('Banca Centro')
            ->assertSee('date='.$date.'&amp;location_id='.$stand->id, false)
            ->assertSee('Notificações: 1 fecho diário pendente');

        $closure = DailyStandClosure::create(['location_id' => $stand->id, 'business_date' => $date,
            'created_by_user_id' => $admin->id]);
        $this->get('/dashboard')->assertOk()->assertDontSee('fecho diário pendente');
        $closure->update(['cancelled_at' => now()]);
        $this->get('/dashboard')->assertOk()->assertSee('1 fecho diário pendente');
        $allocation->update(['cancelled_at' => now()]);
        $this->get('/dashboard')->assertOk()->assertDontSee('fecho diário pendente');
    }

    public function test_pending_closures_respect_stand_assignment_and_permission(): void
    {
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10]);
        $own = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $other = Location::create(['name' => 'Banca Norte', 'kind' => 'physical', 'is_sales_point' => true]);
        foreach ([$own, $other] as $stand) {
            $allocation = ProductAllocation::create(['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 2]);
            $allocation->forceFill(['created_at' => now()->subDay()])->save();
        }
        $seller = User::create(['name' => 'Operador', 'username' => 'operador', 'password' => 'password12345',
            'is_active' => true, 'sales_location_id' => $own->id]);
        $this->actingAs($seller)->get('/dashboard')->assertOk()->assertDontSee('fecho diário pendente');
        $seller->directPermissions()->attach(Permission::firstOrCreate(['key' => 'sales.closings.manage'],
            ['label' => 'Registar e corrigir fecho diário das bancas']));
        $this->get('/dashboard')->assertOk()->assertSee('1 fecho diário pendente')
            ->assertSee('Banca Centro')->assertDontSee('Banca Norte');
    }
}

<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductSale;
use App\Models\SaleOrder;
use App\Models\User;
use App\Services\SalesMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CustomerDiscountTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_discount_can_be_limited_to_selected_products(): void
    {
        $this->actingAs($this->owner());
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Galp', 'weight_kg' => 6, 'quantity' => 10,
            'purchase_price' => 80, 'reseller_price' => 100, 'unit_price' => 120]);
        $this->post('/customers', [
            'name' => 'Cliente seletivo', 'type' => 'organization', 'nuit' => '400987654',
            'physical_address' => 'Maputo', 'is_active' => 1, 'wholesale_discount' => 20,
            'discount_scope' => 'selected', 'discount_product_ids' => [$first->id],
            'contacts' => [['type' => 'mobile', 'value' => '+258 841234567']],
        ])->assertSessionHas('success');
        $customer = Customer::firstOrFail();
        $this->assertFalse($customer->wholesale_discount_all_products);
        $this->assertSame([$first->id], $customer->discountProducts()->pluck('products.id')->all());
        $this->get('/sales/wholesale')->assertOk()->assertSee('data-discount-products="'.$first->id.'"', false);

        $this->post('/sales/wholesale', ['customer_id' => $customer->id,
            'items' => [['product_id' => $first->id, 'quantity' => 2], ['product_id' => $second->id, 'quantity' => 3]],
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva',
        ])->assertSessionHas('success');
        $order = SaleOrder::firstOrFail();
        $this->assertSame('20.00', $order->items()->where('product_id', $first->id)->firstOrFail()->unit_discount);
        $this->assertSame('0.00', $order->items()->where('product_id', $second->id)->firstOrFail()->unit_discount);
        $this->assertSame(540.0, (float) $order->items->sum(fn ($item) => $item->quantity * $item->unit_price));
    }

    private function owner(): User
    {
        $user = User::create(['name' => 'Administrador', 'username' => 'admin', 'password' => 'password12345', 'is_active' => true]);
        $user->forceFill(['is_super_admin' => true])->save();
        return $user;
    }

    public function test_customer_discount_is_applied_per_wholesale_cylinder_and_saved_with_the_sale(): void
    {
        $this->actingAs($owner = $this->owner());
        $customer = Customer::create(['name' => 'Mercado Central', 'type' => 'organization', 'nuit' => '400123456',
            'physical_address' => 'Maputo', 'is_active' => true, 'wholesale_discount' => 20]);
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 20,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Galp', 'weight_kg' => 6, 'quantity' => 10,
            'purchase_price' => 80, 'reseller_price' => 100, 'unit_price' => 120]);

        $this->get('/sales')->assertOk()->assertSee('data-discount="20.00"', false);
        $this->post('/sales/wholesale', ['customer_id' => $customer->id,
            'items' => [['product_id' => $first->id, 'quantity' => 2], ['product_id' => $second->id, 'quantity' => 3]],
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva',
        ])->assertSessionHas('success');

        $order = SaleOrder::firstOrFail();
        $this->assertSame(120.0, (float) $order->items()->where('product_id', $first->id)->firstOrFail()->unit_price);
        $this->assertSame(80.0, (float) $order->items()->where('product_id', $second->id)->firstOrFail()->unit_price);
        $this->assertSame('20.00', $order->items()->firstOrFail()->unit_discount);
        $metrics = app(SalesMetrics::class)->build($owner);
        $this->assertSame(48000, $metrics['wholesale']['revenue_cents']);
        $this->assertSame(4000, $metrics['wholesale']['margin_cents']);
        $this->get('/sales/history')->assertOk()->assertSee('Desconto: 20,00 MT por botija')->assertSee('480,00 MT');
        $guide = $this->get('/sales/'.$order->items()->firstOrFail()->id.'/delivery-guide')->assertOk()->getContent();
        $this->assertStringContainsString('DESCONTO', $guide);
        $this->assertStringContainsString('100,00 MT', $guide);
        $this->assertStringContainsString('480,00 MT', $guide);

        $customer->update(['wholesale_discount' => 5]);
        $first->update(['reseller_price' => 200]);
        $this->assertSame(120.0, (float) $order->items()->where('product_id', $first->id)->firstOrFail()->unit_price);
        $this->assertSame('20.00', $order->items()->firstOrFail()->unit_discount);

        $this->post('/sales/wholesale', ['customer_id' => $customer->id, 'product_id' => $first->id, 'quantity' => 1,
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva'])->assertSessionHas('success');
        $this->assertDatabaseHas('product_sales', ['product_id' => $first->id, 'quantity' => 1,
            'unit_price' => 195, 'unit_discount' => 5]);
        $this->post('/sales/wholesale', ['product_id' => $second->id, 'quantity' => 1,
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva'])->assertSessionHas('success');
        $this->assertDatabaseHas('product_sales', ['product_id' => $second->id, 'quantity' => 1,
            'unit_price' => 100, 'unit_discount' => 0]);

        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        $this->post('/allocations', ['product_id' => $second->id, 'location_id' => $stand->id, 'quantity' => 1])->assertSessionHas('success');
        $this->post('/sales/unit', ['customer_id' => $customer->id, 'product_id' => $second->id,
            'location_id' => $stand->id, 'quantity' => 1])->assertSessionHas('success');
        $this->assertDatabaseHas('product_sales', ['channel' => 'unit', 'product_id' => $second->id,
            'unit_price' => 120, 'unit_discount' => 0]);
    }

    public function test_discount_above_a_product_price_rejects_the_whole_sale(): void
    {
        $this->actingAs($this->owner());
        $customer = Customer::create(['name' => 'Cliente', 'type' => 'person', 'nuit' => '400123457',
            'physical_address' => 'Maputo', 'is_active' => true, 'wholesale_discount' => 120]);
        $first = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 5,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $second = Product::create(['brand' => 'Galp', 'weight_kg' => 6, 'quantity' => 5,
            'purchase_price' => 80, 'reseller_price' => 100, 'unit_price' => 120]);

        $this->post('/sales/wholesale', ['customer_id' => $customer->id,
            'items' => [['product_id' => $first->id, 'quantity' => 1], ['product_id' => $second->id, 'quantity' => 1]],
            'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva',
        ])->assertSessionHasErrors('items.1.product_id');
        $this->assertSame(0, SaleOrder::count());
        $this->assertSame(0, ProductSale::count());
        $this->assertSame(5, $first->fresh()->quantity);
        $this->assertSame(5, $second->fresh()->quantity);
    }

    public function test_refund_uses_the_discounted_price_saved_on_the_wholesale_sale(): void
    {
        $this->actingAs($owner = $this->owner());
        $customer = Customer::create(['name' => 'Cliente', 'type' => 'person', 'nuit' => '400123458',
            'physical_address' => 'Maputo', 'is_active' => true, 'wholesale_discount' => 20]);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 1,
            'purchase_price' => 100, 'reseller_price' => 140, 'unit_price' => 160]);
        $this->post('/sales/wholesale', ['customer_id' => $customer->id, 'product_id' => $product->id,
            'quantity' => 1, 'truck_plate' => 'ABC-123-MP', 'driver_name' => 'João Silva'])->assertSessionHas('success');
        $sale = ProductSale::firstOrFail();
        $customer->update(['wholesale_discount' => 0]);

        $this->post('/sales/'.$sale->id.'/return', ['quantity' => 1, 'reason' => 'Botija avariada'])->assertSessionHas('success');
        $this->assertDatabaseHas('stock_damage_events', ['product_sale_id' => $sale->id,
            'kind' => 'refund', 'quantity' => 1, 'refund_cents' => 12000]);
        $metrics = app(SalesMetrics::class)->build($owner);
        $this->assertSame(0, $metrics['wholesale']['revenue_cents']);
        $this->assertSame(0, $metrics['wholesale']['margin_cents']);
    }
}

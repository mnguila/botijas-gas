<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Product;
use App\Models\ProductStandStock;
use App\Models\ProductStockEntry;
use App\Models\SupplierOrder;
use App\Models\User;
use App\Services\InventoryBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductStockCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private function signIn(): User
    {
        $user = User::create(['name' => 'Gestor', 'username' => 'gestor', 'password' => 'password12345', 'is_active' => true]);
        $user->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($user);

        return $user;
    }

    public function test_initial_full_stock_can_be_corrected_without_erasing_the_original_entry(): void
    {
        $user = $this->signIn();
        $this->post('/products', ['brand' => 'Petro Gas', 'weight_kg' => 9, 'full_quantity' => 10,
            'empty_quantity' => 0, 'purchase_price' => 100])->assertSessionHas('success');
        $product = Product::firstOrFail();

        $this->post("/products/{$product->id}/stock/corrections", [
            'stock_kind' => 'full', 'quantity_removed' => 5, 'reason' => 'Erro no inventário inicial',
        ])->assertSessionHas('success');

        $this->assertSame(5, $product->fresh()->quantity);
        $this->assertDatabaseHas('product_stock_entries', ['product_id' => $product->id, 'source' => 'initial', 'quantity_added' => 10]);
        $this->assertDatabaseHas('product_stock_entries', ['product_id' => $product->id, 'source' => 'correction',
            'stock_kind' => 'full', 'quantity_added' => 0, 'quantity_removed' => 5,
            'quantity_before' => 10, 'quantity_after' => 5, 'created_by_user_id' => $user->id,
            'note' => 'Erro no inventário inicial']);
        $this->assertSame(2, ProductStockEntry::count());
        $this->get('/products')->assertOk()->assertSee('Corrigir excesso')->assertSee('Histórico de movimentos de estoque')
            ->assertSee('−5')->assertViewHas('warehouseFull', 5);
    }

    public function test_full_correction_cannot_remove_allocated_or_damaged_cylinders(): void
    {
        $this->signIn();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'empty_quantity' => 0, 'damaged_quantity' => 2, 'purchase_price' => 100]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 4, 'empty_quantity' => 0]);

        $this->post("/products/{$product->id}/stock/corrections", [
            'stock_kind' => 'full', 'quantity_removed' => 5, 'reason' => 'Erro no saldo inicial',
        ])->assertSessionHasErrors('quantity_removed');
        $this->assertSame(10, $product->fresh()->quantity);
        $this->assertSame(0, ProductStockEntry::count());

        $this->post("/products/{$product->id}/stock/corrections", [
            'stock_kind' => 'full', 'quantity_removed' => 4, 'reason' => 'Erro no saldo inicial',
        ])->assertSessionHas('success');
        $this->assertSame(6, $product->fresh()->quantity);
        $this->assertSame(0, app(InventoryBalances::class)->centralQuantity($product->fresh()));
    }

    public function test_empty_correction_protects_stand_and_supplier_balances(): void
    {
        $user = $this->signIn();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 0,
            'empty_quantity' => 10, 'damaged_quantity' => 0, 'purchase_price' => 100]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $product->id, 'location_id' => $stand->id, 'quantity' => 0, 'empty_quantity' => 3]);
        $order = SupplierOrder::create(['status' => 'sent', 'created_by_user_id' => $user->id, 'sent_by_user_id' => $user->id, 'sent_at' => now()]);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 4, 'received_quantity' => 0]);

        $this->post("/products/{$product->id}/stock/corrections", [
            'stock_kind' => 'empty', 'quantity_removed' => 4, 'reason' => 'Contagem física corrigida',
        ])->assertSessionHasErrors('quantity_removed');
        $this->post("/products/{$product->id}/stock/corrections", [
            'stock_kind' => 'empty', 'quantity_removed' => 3, 'reason' => 'Contagem física corrigida',
        ])->assertSessionHas('success');
        $this->assertSame(7, $product->fresh()->empty_quantity);
        $this->assertSame(0, app(InventoryBalances::class)->centralEmptyQuantity($product->fresh()));
    }

    public function test_correction_requires_reason_and_product_permission(): void
    {
        $this->signIn();
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 10,
            'empty_quantity' => 0, 'damaged_quantity' => 0, 'purchase_price' => 100]);
        $this->post("/products/{$product->id}/stock/corrections", [
            'stock_kind' => 'full', 'quantity_removed' => 5,
        ])->assertSessionHasErrors('reason');
        $this->assertSame(10, $product->fresh()->quantity);

        $seller = User::create(['name' => 'Vendedor', 'username' => 'vendedor', 'password' => 'password12345', 'is_active' => true]);
        $this->actingAs($seller)->post("/products/{$product->id}/stock/corrections", [
            'stock_kind' => 'full', 'quantity_removed' => 5, 'reason' => 'Erro no inventário inicial',
        ])->assertForbidden();
        $this->assertSame(10, $product->fresh()->quantity);
    }
}

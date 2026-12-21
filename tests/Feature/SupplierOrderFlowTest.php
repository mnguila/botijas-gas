<?php

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductStandStock;
use App\Models\Location;
use App\Models\SupplierOrder;
use App\Models\SupplierOrderReceipt;
use App\Models\User;
use App\Models\AccessGroup;
use App\Services\InventoryBalances;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupplierOrderFlowTest extends TestCase
{
    use RefreshDatabase;

    private function user(bool $admin = true): User
    {
        $user = User::create(['name' => $admin ? 'Gestor' : 'Operador', 'username' => $admin ? 'gestor' : 'operador',
            'password' => 'password12345', 'is_active' => true]);
        if ($admin) $user->forceFill(['is_super_admin' => true])->save();

        return $user;
    }

    private function product(string $brand = 'Petro Gas', int $empty = 10): Product
    {
        return Product::create(['brand' => $brand, 'weight_kg' => 9, 'quantity' => 2,
            'empty_quantity' => $empty, 'damaged_quantity' => 0, 'purchase_price' => 100]);
    }

    public function test_blank_quantities_are_ignored_but_at_least_one_quantity_is_required(): void
    {
        $this->actingAs($this->user());
        $a = $this->product('Petro Gas', 10);
        $b = $this->product('Galp', 5);

        $this->get('/supplier-orders')->assertOk()
            ->assertSee('name="quantities['.$a->id.']" min="0" max="10" value=""', false)
            ->assertSee('name="quantities['.$b->id.']" min="0" max="5" value=""', false);
        $this->post('/supplier-orders', ['quantities' => [$a->id => '', $b->id => '']])
            ->assertSessionHasErrors('quantities');
        $this->post('/supplier-orders', ['quantities' => [$a->id => '3', $b->id => '']])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('supplier_order_items', ['product_id' => $a->id, 'quantity' => 3]);
        $this->assertDatabaseMissing('supplier_order_items', ['product_id' => $b->id]);
    }

    public function test_order_send_partial_receipts_and_warehouse_balances(): void
    {
        $this->actingAs($this->user());
        $a = $this->product('Petro Gas', 10);
        $b = $this->product('Galp', 5);
        $stand = Location::create(['name' => 'Banca A', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $a->id, 'location_id' => $stand->id, 'quantity' => 0, 'empty_quantity' => 2]);
        $balances = app(InventoryBalances::class);

        $this->get('/supplier-orders')->assertOk()->assertDontSee('name="supplier_name"', false)
            ->assertDontSee('name="reference"', false)->assertDontSee('name="note"', false)
            ->assertSee('name="quantities['.$a->id.']" min="0" max="8" value=""', false);
        $this->post('/supplier-orders', ['quantities' => [$a->id => 6, $b->id => 3]])
            ->assertRedirect();
        $order = SupplierOrder::firstOrFail();
        $this->assertSame('draft', $order->status);
        $this->assertNull($order->supplier_name);
        $this->get('/dashboard')->assertSee('Notificações: 1 encomenda pendente')
            ->assertSee('Encomenda #'.$order->id.' · por enviar');
        $this->assertSame(8, $balances->centralEmptyQuantity($a->fresh()));
        $this->post("/supplier-orders/{$order->id}/send")->assertSessionHas('success');
        $this->get('/dashboard')->assertSee('Encomenda #'.$order->id.' · por receber');
        $this->assertSame(2, $balances->centralEmptyQuantity($a->fresh()));
        $this->assertSame(6, $balances->atSupplierQuantity($a->fresh()));
        $this->get('/products')->assertViewHas('warehouseEmpty', 4);
        $this->get('/supplier-orders')->assertOk()->assertSee('Vazias no fornecedor')->assertSee('9');

        $itemA = $order->items()->where('product_id', $a->id)->firstOrFail();
        $itemB = $order->items()->where('product_id', $b->id)->firstOrFail();
        $this->post("/supplier-orders/{$order->id}/items/{$itemA->id}/receipts", ['quantity' => 2])->assertSessionHas('success');
        $this->assertSame('partial', $order->fresh()->status);
        $this->assertSame(4, $a->fresh()->quantity);
        $this->assertSame(8, $a->fresh()->empty_quantity);
        $this->assertSame(2, $balances->centralEmptyQuantity($a->fresh()));
        $this->assertSame(4, $balances->atSupplierQuantity($a->fresh()));
        $this->assertSame(1, SupplierOrderReceipt::count());
        $this->post("/supplier-orders/{$order->id}/items/{$itemA->id}/receipts", ['quantity' => 5])->assertSessionHasErrors('quantity');
        $this->post("/supplier-orders/{$order->id}/items/{$itemA->id}/receipts", ['quantity' => 4])->assertSessionHas('success');
        $this->post("/supplier-orders/{$order->id}/items/{$itemB->id}/receipts", ['quantity' => 3])->assertSessionHas('success');
        $this->assertSame('received', $order->fresh()->status);
        $this->get('/dashboard')->assertDontSee('notification-badge');
        $this->assertSame(0, $balances->atSupplierQuantity($a->fresh()));
        $this->assertSame(2, $balances->centralEmptyQuantity($a->fresh()));
        $this->assertSame(8, $a->fresh()->quantity);
        $this->assertSame(4, $a->fresh()->empty_quantity);
        $this->get("/supplier-orders/{$order->id}")->assertOk()->assertSee('Receções registadas');
    }

    public function test_send_checks_current_stock_and_draft_can_be_cancelled(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $this->post('/supplier-orders', ['quantities' => [$product->id => 8]])->assertRedirect();
        $order = SupplierOrder::firstOrFail();
        $product->update(['empty_quantity' => 7]);
        $this->post("/supplier-orders/{$order->id}/send")->assertSessionHasErrors('order');
        $this->assertSame('draft', $order->fresh()->status);
        $this->post("/supplier-orders/{$order->id}/cancel")->assertSessionHas('success');
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(7, app(InventoryBalances::class)->centralEmptyQuantity($product->fresh()));
    }

    public function test_permission_limits_order_access(): void
    {
        $operator = $this->user(false);
        $product = $this->product();
        $this->actingAs($operator)->get('/supplier-orders')->assertForbidden();
        $this->post('/supplier-orders', ['quantities' => [$product->id => 2]])->assertForbidden();
        $permission = Permission::where('key', 'supplier-orders.request')->firstOrFail();
        $operator->directPermissions()->attach($permission);
        $this->get('/supplier-orders')->assertOk()->assertSee('Preparar encomenda');
        $this->post('/supplier-orders', ['quantities' => [$product->id => 2]])->assertRedirect();
        $order = SupplierOrder::firstOrFail();
        $item = $order->items()->firstOrFail();
        $this->get("/supplier-orders/{$order->id}")->assertDontSee('Confirmar envio')->assertDontSee('Registar receção');
        $this->post("/supplier-orders/{$order->id}/send")->assertForbidden();
        $this->post("/supplier-orders/{$order->id}/items/{$item->id}/receipts", ['quantity' => 1])->assertForbidden();

        $warehouse = User::create(['name' => 'Armazém', 'username' => 'armazem', 'password' => 'password12345', 'is_active' => true]);
        $warehouse->directPermissions()->attach(Permission::where('key', 'supplier-orders.warehouse')->firstOrFail());
        $this->actingAs($warehouse)->get('/supplier-orders')->assertOk()->assertDontSee('Preparar encomenda');
        $this->post('/supplier-orders', ['quantities' => [$product->id => 2]])->assertForbidden();
        $this->post("/supplier-orders/{$order->id}/cancel")->assertForbidden();
        $this->get("/supplier-orders/{$order->id}")->assertSee('Confirmar envio')->assertDontSee('Cancelar encomenda');
        $this->post("/supplier-orders/{$order->id}/send")->assertSessionHas('success');
        $this->get("/supplier-orders/{$order->id}")->assertSee('Registar receção');
        $this->post("/supplier-orders/{$order->id}/items/{$item->id}/receipts", ['quantity' => 2])->assertSessionHas('success');
        $this->assertSame('received', $order->fresh()->status);
    }

    public function test_legacy_order_access_becomes_request_only_for_users_and_groups(): void
    {
        $legacy = Permission::create(['key' => 'supplier-orders.manage', 'label' => 'Acesso antigo']);
        $user = $this->user(false);
        $user->directPermissions()->attach($legacy);
        $group = AccessGroup::create(['name' => 'Gestores']);
        $group->permissions()->attach($legacy);

        $migration = require database_path('migrations/2026_12_20_000003_split_supplier_order_permissions.php');
        $migration->up();

        $this->assertDatabaseMissing('permissions', ['key' => 'supplier-orders.manage']);
        $this->assertTrue($user->hasPermission('supplier-orders.request'));
        $this->assertFalse($user->hasPermission('supplier-orders.warehouse'));
        $this->assertTrue($group->permissions()->where('key', 'supplier-orders.request')->exists());
        $this->assertFalse($group->permissions()->where('key', 'supplier-orders.warehouse')->exists());
    }

    public function test_order_notification_is_visible_only_with_permission(): void
    {
        $admin = $this->user();
        $product = $this->product();
        $this->actingAs($admin)->post('/supplier-orders', ['quantities' => [$product->id => 2]])->assertRedirect();
        $operator = $this->user(false);
        $this->actingAs($operator)->get('/dashboard')->assertDontSee('Encomenda #1 · por enviar');
    }

    public function test_order_note_can_be_printed_with_all_items_and_is_permission_limited(): void
    {
        $manager = $this->user();
        $first = $this->product('Petro Gas', 8);
        $second = $this->product('Galp', 5);
        $this->actingAs($manager)->post('/supplier-orders', ['quantities' => [$first->id => 4, $second->id => 3]])->assertRedirect();
        $order = SupplierOrder::firstOrFail();
        $response = $this->get("/supplier-orders/{$order->id}/print")->assertOk()
            ->assertSee('Nota de encomenda')->assertSee($first->label)->assertSee($second->label)
            ->assertSee('Quantidade de botijas vazias')->assertSee('Imprimir / guardar PDF')
            ->assertDontSee('Custo fornecedor')->assertDontSee('Preço');
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->get("/supplier-orders/{$order->id}")->assertSee('Imprimir nota de encomenda');

        $this->actingAs($this->user(false))->get("/supplier-orders/{$order->id}/print")->assertForbidden();
        $this->actingAs($manager)->post("/supplier-orders/{$order->id}/cancel")->assertSessionHas('success');
        $this->get("/supplier-orders/{$order->id}/print")->assertStatus(409);
    }
}

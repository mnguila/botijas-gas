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

    public function test_history_button_opens_all_orders_and_can_filter_by_status(): void
    {
        $manager = $this->user();
        $this->actingAs($manager);
        $product = $this->product();
        foreach (['sent', 'received', 'cancelled'] as $status) {
            $order = SupplierOrder::create(['status' => $status, 'created_by_user_id' => $manager->id]);
            $order->items()->create(['product_id' => $product->id, 'quantity' => 2,
                'received_quantity' => $status === 'received' ? 2 : 0]);
        }

        $this->get('/supplier-orders')->assertOk()
            ->assertSee('href="'.route('supplier-orders.history').'"', false)
            ->assertSee('Encomendas por receber')
            ->assertSee('href="'.route('supplier-orders.show', 1).'"', false)
            ->assertDontSee('href="'.route('supplier-orders.show', 2).'"', false)
            ->assertDontSee('href="'.route('supplier-orders.show', 3).'"', false);
        $this->get('/supplier-orders/history')->assertOk()
            ->assertSee('href="'.route('supplier-orders.show', 1).'"', false)
            ->assertSee('href="'.route('supplier-orders.show', 2).'"', false)
            ->assertSee('href="'.route('supplier-orders.show', 3).'"', false);
        $this->get('/supplier-orders/history?status=received')->assertOk()
            ->assertViewHas('orders', fn ($orders) => $orders->count() === 1 && $orders->first()->id === 2);
        $this->get('/supplier-orders/history?status=invalid')->assertSessionHasErrors('status');
        $this->actingAs($this->user(false))->get('/supplier-orders/history')->assertForbidden();
    }

    public function test_blank_quantities_are_ignored_but_at_least_one_quantity_is_required(): void
    {
        $this->actingAs($this->user());
        $a = $this->product('Petro Gas', 10);
        $b = $this->product('Galp', 5);

        $this->get('/supplier-orders')->assertOk()
            ->assertSee('id="supplier-product-search"', false)
            ->assertSee('data-supplier-product="'.$a->label.'"', false)
            ->assertSee('name="quantities['.$a->id.']" min="0" max="10" value=""', false)
            ->assertSee('name="quantities['.$b->id.']" min="0" max="5" value=""', false);
        $this->post('/supplier-orders', ['quantities' => [$a->id => '', $b->id => '']])
            ->assertSessionHasErrors('quantities');
        $this->post('/supplier-orders', ['quantities' => [$a->id => '3', $b->id => '']])
            ->assertSessionHas('success');
        $this->assertDatabaseHas('supplier_order_items', ['product_id' => $a->id, 'quantity' => 3]);
        $this->assertDatabaseMissing('supplier_order_items', ['product_id' => $b->id]);
    }

    public function test_order_creation_partial_receipts_and_warehouse_balances(): void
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
        $this->assertSame('sent', $order->status);
        $this->assertNull($order->supplier_name);
        $this->get('/dashboard')->assertSee('Notificações: 1 encomenda pendente')
            ->assertSee('Encomenda #'.$order->id.' · por receber');
        $this->assertSame(2, $balances->centralEmptyQuantity($a->fresh()));
        $this->assertSame(6, $balances->atSupplierQuantity($a->fresh()));
        $this->get('/products')->assertViewHas('warehouseEmpty', 4);
        $this->get('/supplier-orders')->assertOk()->assertSee('Vazias no fornecedor')->assertSee('9');

        $itemA = $order->items()->where('product_id', $a->id)->firstOrFail();
        $itemB = $order->items()->where('product_id', $b->id)->firstOrFail();
        $this->get("/supplier-orders/{$order->id}")->assertOk()
            ->assertSee('data-supplier-receive-open', false)
            ->assertSee('id="supplier-receive-dialog"', false)
            ->assertSee('name="receipt_date" max="'.today()->toDateString().'" value="" required', false)
            ->assertSee('N.º da guia de entrega do fornecedor');
        $receiveA = "/supplier-orders/{$order->id}/items/{$itemA->id}/receipts";
        $this->post($receiveA, ['quantity' => 2])->assertSessionHasErrors('supplier_guide_reference');
        $this->post($receiveA, ['quantity' => 2, 'supplier_guide_reference' => 'GD-001'])->assertSessionHasErrors('receipt_date');
        $this->post($receiveA, ['quantity' => 2, 'receipt_date' => today()->addDay()->toDateString(), 'supplier_guide_reference' => 'GD-001'])->assertSessionHasErrors('receipt_date');
        $this->post($receiveA, ['quantity' => 2, 'receipt_date' => today()->toDateString(), 'supplier_guide_reference' => '   '])->assertSessionHasErrors('supplier_guide_reference');
        $this->assertSame(0, SupplierOrderReceipt::count());
        $receiptDate = today()->subDay()->toDateString();
        $this->post($receiveA, ['quantity' => 2, 'receipt_date' => $receiptDate, 'supplier_guide_reference' => '  GD-001  '])->assertSessionHas('success');
        $this->assertSame('partial', $order->fresh()->status);
        $this->assertSame($receiptDate, SupplierOrderReceipt::firstOrFail()->received_at->toDateString());
        $this->get("/supplier-orders/{$order->id}")->assertSee(today()->subDay()->format('d/m/Y'));
        $this->get('/supplier-orders')->assertDontSee('data-url="'.route('supplier-orders.cancel', $order).'"', false);
        $this->post("/supplier-orders/{$order->id}/cancel", ['cancellation_reason' => 'Pedido duplicado'])->assertSessionHasErrors('order');
        $this->assertSame('partial', $order->fresh()->status);
        $this->assertSame(4, $a->fresh()->quantity);
        $this->assertSame(8, $a->fresh()->empty_quantity);
        $this->assertSame(2, $balances->centralEmptyQuantity($a->fresh()));
        $this->assertSame(4, $balances->atSupplierQuantity($a->fresh()));
        $this->assertSame(1, SupplierOrderReceipt::count());
        $this->assertDatabaseHas('supplier_order_receipts', ['supplier_order_item_id' => $itemA->id,
            'quantity' => 2, 'supplier_guide_reference' => 'GD-001',
            'full_before' => 2, 'full_after' => 4, 'empty_before' => 10, 'empty_after' => 8]);
        $this->get("/supplier-orders/{$order->id}")->assertSee('GD-001');
        $this->get(route('products.history', $a))->assertSee('Guia GD-001');
        $this->get(route('products.history', $a))->assertSee('Cheias: 2')->assertSee('Vazias: 10')
            ->assertSee('Cheias: 4')->assertSee('Vazias: 8');
        $this->post($receiveA, ['quantity' => 5, 'receipt_date' => $receiptDate, 'supplier_guide_reference' => 'GD-002'])->assertSessionHasErrors('quantity');
        $this->post($receiveA, ['quantity' => 4, 'receipt_date' => $receiptDate, 'supplier_guide_reference' => 'GD-002'])->assertSessionHas('success');
        $this->post("/supplier-orders/{$order->id}/items/{$itemB->id}/receipts", ['quantity' => 3, 'receipt_date' => $receiptDate, 'supplier_guide_reference' => 'GD-002'])->assertSessionHas('success');
        $this->assertSame('received', $order->fresh()->status);
        $this->assertSame($receiptDate, $order->fresh()->received_at->toDateString());
        $this->get('/dashboard')->assertDontSee('notification-badge');
        $this->assertSame(0, $balances->atSupplierQuantity($a->fresh()));
        $this->assertSame(2, $balances->centralEmptyQuantity($a->fresh()));
        $this->assertSame(8, $a->fresh()->quantity);
        $this->assertSame(4, $a->fresh()->empty_quantity);
        $this->get("/supplier-orders/{$order->id}")->assertOk()->assertSee('Receções registadas');
    }

    public function test_creation_checks_stock_and_pending_order_can_be_cancelled_from_list(): void
    {
        $this->actingAs($this->user());
        $product = $this->product();
        $this->post('/supplier-orders', ['quantities' => [$product->id => 11]])->assertSessionHasErrors('quantities.'.$product->id);
        $this->assertDatabaseCount('supplier_orders', 0);
        $this->post('/supplier-orders', ['quantities' => [$product->id => 8]])
            ->assertRedirect('/supplier-orders/1');
        $order = SupplierOrder::firstOrFail();
        $this->assertSame('sent', $order->status);
        $this->assertSame(2, app(InventoryBalances::class)->centralEmptyQuantity($product->fresh()));
        $this->get('/supplier-orders')->assertSee('data-url="'.route('supplier-orders.cancel', $order).'"', false);
        $this->post("/supplier-orders/{$order->id}/cancel")->assertSessionHasErrors('cancellation_reason');
        $this->post("/supplier-orders/{$order->id}/cancel", ['cancellation_reason' => '   '])->assertSessionHasErrors('cancellation_reason');
        $this->assertSame('sent', $order->fresh()->status);
        $this->post("/supplier-orders/{$order->id}/cancel", ['cancellation_reason' => '  Pedido duplicado  '])->assertSessionHas('success');
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->get("/supplier-orders/{$order->id}/print")->assertStatus(409);
        $this->assertSame('Pedido duplicado', $order->fresh()->cancellation_reason);
        $this->assertSame(auth()->id(), $order->fresh()->cancelled_by_user_id);
        $this->assertSame(10, app(InventoryBalances::class)->centralEmptyQuantity($product->fresh()));
        $this->get('/supplier-orders')->assertDontSee('data-url="'.route('supplier-orders.cancel', $order).'"', false);
        $this->get("/supplier-orders/{$order->id}")->assertSee('Pedido duplicado');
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
        $this->get("/supplier-orders/{$order->id}")->assertSee('Cancelar encomenda')->assertDontSee('Registar receção');
        $this->post("/supplier-orders/{$order->id}/send")->assertNotFound();
        $this->post("/supplier-orders/{$order->id}/items/{$item->id}/receipts", ['quantity' => 1])->assertForbidden();

        $warehouse = User::create(['name' => 'Armazém', 'username' => 'armazem', 'password' => 'password12345', 'is_active' => true]);
        $warehouse->directPermissions()->attach(Permission::where('key', 'supplier-orders.warehouse')->firstOrFail());
        $this->actingAs($warehouse)->get('/supplier-orders')->assertOk()->assertDontSee('Preparar encomenda');
        $this->post('/supplier-orders', ['quantities' => [$product->id => 2]])->assertForbidden();
        $this->post("/supplier-orders/{$order->id}/cancel")->assertForbidden();
        $this->get("/supplier-orders/{$order->id}")->assertSee('Registar receção')->assertDontSee('Cancelar encomenda');
        $this->get("/supplier-orders/{$order->id}")->assertSee('Registar receção');
        $this->post("/supplier-orders/{$order->id}/items/{$item->id}/receipts", ['quantity' => 2, 'receipt_date' => today()->toDateString(), 'supplier_guide_reference' => 'GD-003'])->assertSessionHas('success');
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
        $this->actingAs($operator)->get('/dashboard')->assertDontSee('Encomenda #1 · por receber');
    }

    public function test_order_note_can_be_printed_with_all_items_and_is_permission_limited(): void
    {
        $manager = $this->user();
        $first = $this->product('Petro Gas', 8);
        $second = $this->product('Galp', 5);
        $this->actingAs($manager)->post('/supplier-orders', ['quantities' => [$first->id => 4, $second->id => 3]])->assertRedirect();
        $order = SupplierOrder::firstOrFail();
        $this->get("/supplier-orders/{$order->id}")->assertDontSee('Imprimir nota de encomenda');
        $this->get("/supplier-orders/{$order->id}/print")->assertStatus(409);
        $firstItem = $order->items()->where('product_id', $first->id)->firstOrFail();
        $secondItem = $order->items()->where('product_id', $second->id)->firstOrFail();
        $this->post("/supplier-orders/{$order->id}/items/{$firstItem->id}/receipts", ['quantity' => 4, 'receipt_date' => today()->toDateString(), 'supplier_guide_reference' => 'GUIA-001'])->assertSessionHas('success');
        $this->get("/supplier-orders/{$order->id}/print")->assertStatus(409);
        $this->post("/supplier-orders/{$order->id}/items/{$secondItem->id}/receipts", ['quantity' => 3, 'receipt_date' => today()->toDateString(), 'supplier_guide_reference' => 'GUIA-002'])->assertSessionHas('success');
        $response = $this->get("/supplier-orders/{$order->id}/print")->assertOk()
            ->assertSee('Nota de encomenda')->assertSee($first->label)->assertSee($second->label)
            ->assertSee('Quantidade de botijas vazias')->assertSee('Imprimir / guardar PDF')
            ->assertSee('GUIA-001')->assertSee('GUIA-002')->assertSee('Produtos recebidos')
            ->assertDontSee('Custo fornecedor')->assertDontSee('Preço');
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->get("/supplier-orders/{$order->id}")->assertSee('Imprimir nota de encomenda');

        $this->actingAs($this->user(false))->get("/supplier-orders/{$order->id}/print")->assertForbidden();
    }
}

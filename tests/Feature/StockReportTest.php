<?php

namespace Tests\Feature;

use App\Models\Location;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductStandStock;
use App\Models\SupplierOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StockReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_counts_warehouse_stands_and_supplier_without_double_counting(): void
    {
        $owner = User::create(['name' => 'Administrador', 'username' => 'admin', 'password' => 'password12345', 'is_active' => true]);
        $owner->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($owner);
        $product = Product::create(['brand' => 'Petro Gas', 'weight_kg' => 9, 'quantity' => 12,
            'empty_quantity' => 10, 'damaged_quantity' => 2, 'purchase_price' => 100]);
        $stand = Location::create(['name' => 'Banca Centro', 'kind' => 'physical', 'is_sales_point' => true]);
        ProductStandStock::create(['product_id' => $product->id, 'location_id' => $stand->id,
            'quantity' => 4, 'empty_quantity' => 1, 'damaged_quantity' => 0, 'debt_quantity' => 1]);
        $order = SupplierOrder::create(['status' => 'sent', 'created_by_user_id' => $owner->id, 'sent_by_user_id' => $owner->id, 'sent_at' => now()]);
        $order->items()->create(['product_id' => $product->id, 'quantity' => 3, 'received_quantity' => 0]);

        $this->get('/products')->assertOk()->assertSee('Imprimir relatório de estoque');
        $response = $this->get('/products/stock-report.pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringContainsString('relatorio-estoque-', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $pdf = $response->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString('Petro Gas', $pdf);
        $this->assertStringContainsString('Banca Centro', $pdf);
        $this->assertStringContainsString('217 394 Td (6) Tj', $pdf); // gás disponível no armazém
        $this->assertStringContainsString('278 394 Td (2) Tj', $pdf); // avariadas no armazém
        $this->assertStringContainsString('336 394 Td (6) Tj', $pdf); // vazias no armazém
        $this->assertStringContainsString('395 394 Td (4) Tj', $pdf); // gás nas bancas
        $this->assertStringContainsString('455 394 Td (1) Tj', $pdf); // vazias nas bancas
        $this->assertStringContainsString('517 394 Td (3) Tj', $pdf); // vazias no fornecedor
        $this->assertStringContainsString('640 394 Td (22) Tj', $pdf); // total da empresa
        $this->assertStringContainsString('1.200,00 MT', $pdf);
    }

    public function test_report_hides_investment_without_individual_profit_permission(): void
    {
        $user = User::create(['name' => 'Gestor', 'username' => 'gestor', 'password' => 'password12345', 'is_active' => true]);
        Product::create(['brand' => 'Galp', 'weight_kg' => 11, 'quantity' => 5, 'empty_quantity' => 2,
            'damaged_quantity' => 0, 'purchase_price' => 100]);
        $this->actingAs($user)->get('/products/stock-report.pdf')->assertForbidden();
        $user->directPermissions()->attach(Permission::firstOrCreate(['key' => 'products.manage'], ['label' => 'Gerir produtos']));
        $this->get('/products')->assertDontSee('Imprimir relatório de estoque');
        $this->get('/products/stock-report.pdf')->assertForbidden();
        $user->directPermissions()->attach(Permission::firstOrCreate(['key' => 'documents.print'], ['label' => 'Imprimir documentos e relatórios']));
        $pdf = $this->get('/products/stock-report.pdf')->assertOk()->getContent();
        $this->assertStringNotContainsString('INVEST.', $pdf);
        $this->assertStringNotContainsString('500,00 MT', $pdf);

        $user->directPermissions()->attach(Permission::firstOrCreate(['key' => 'sales.profit.view'], ['label' => 'Ver lucros']));
        $pdf = $this->get('/products/stock-report.pdf')->assertOk()->getContent();
        $this->assertStringContainsString('INVEST.', $pdf);
        $this->assertStringContainsString('500,00 MT', $pdf);
    }

    public function test_report_includes_all_products_across_multiple_pages(): void
    {
        $owner = User::create(['name' => 'Administrador', 'username' => 'admin', 'password' => 'password12345', 'is_active' => true]);
        $owner->forceFill(['is_super_admin' => true])->save();
        $this->actingAs($owner);
        foreach (range(1, 20) as $number) {
            Product::create(['brand' => sprintf('Marca%02d', $number), 'weight_kg' => 9,
                'quantity' => 1, 'empty_quantity' => 0, 'damaged_quantity' => 0, 'purchase_price' => 100]);
        }

        $pdf = $this->get('/products/stock-report.pdf')->assertOk()->getContent();
        $this->assertStringContainsString('Marca01', $pdf);
        $this->assertStringContainsString('Marca20', $pdf);
        $this->assertMatchesRegularExpression('/\/Count [2-9][0-9]* >>/', $pdf);
    }
}

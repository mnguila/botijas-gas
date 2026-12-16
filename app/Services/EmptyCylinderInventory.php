<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductStandStock;
use Illuminate\Validation\ValidationException;

class EmptyCylinderInventory
{
    public function __construct(private readonly InventoryBalances $balances) {}

    public function receive(Product $product, int $quantity, ?int $locationId = null): Product
    {
        $product = $this->balances->lockProduct($product->id);
        if ($product->empty_quantity > 1000000000 - $quantity) {
            throw ValidationException::withMessages(['quantity' => 'O estoque de botijas vazias ultrapassaria o limite permitido.']);
        }
        $product->increment('empty_quantity', $quantity);
        if ($locationId !== null) {
            ProductStandStock::firstOrCreate(
                ['product_id' => $product->id, 'location_id' => $locationId], ['quantity' => 0, 'empty_quantity' => 0]
            )->increment('empty_quantity', $quantity);
        }

        return $product;
    }

    public function reverse(int $productId, int $quantity, ?int $locationId = null): void
    {
        $product = $this->balances->lockProduct($productId, true);
        if ($product->empty_quantity < $quantity) {
            throw ValidationException::withMessages(['quantity' => 'Não há botijas vazias suficientes para reverter a venda.']);
        }
        if ($locationId === null) {
            if ($this->balances->centralEmptyQuantity($product) < $quantity) {
                throw ValidationException::withMessages(['quantity' => 'As botijas vazias recebidas já saíram do armazém central.']);
            }
        } else {
            $stock = ProductStandStock::where('product_id', $productId)
                ->where('location_id', $locationId)->lockForUpdate()->first();
            if (! $stock || $stock->empty_quantity < $quantity) {
                throw ValidationException::withMessages(['quantity' => 'As botijas vazias recebidas já saíram desta banca.']);
            }
            $stock->decrement('empty_quantity', $quantity);
        }
        $product->decrement('empty_quantity', $quantity);
    }
}

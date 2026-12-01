<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Warehouse;
use App\Services\Warehouse\WarehouseRemainingStockClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class WarehouseStockController extends Controller
{
    public function show(Request $request, string $code, WarehouseRemainingStockClient $stock): JsonResponse
    {
        $validated = $request->validate([
            'product_code' => ['required_without:variant_id', 'string', 'max:100'],
            'variant_id' => ['required_without:product_code', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:2147483647'],
        ]);
        $warehouse = Warehouse::active()->where('code', $code)->firstOrFail();
        if (isset($validated['variant_id'])) {
            $variant = ProductVariant::where('status', 'active')->whereHas('product', fn ($query) => $query->where('status', 'active'))
                ->when(isset($validated['product_code']), fn ($query) => $query->whereHas('product', fn ($parent) => $parent->where('product_code', $validated['product_code'])))
                ->findOrFail($validated['variant_id']);
            $product = $variant->product;
        } else {
            $product = Product::where('product_code', $validated['product_code'])->where('status', 'active')->firstOrFail();
            $variants = $product->variants()->where('status', 'active')->get();
            if ($variants->count() !== 1) {
                throw ValidationException::withMessages(['variant_id' => 'Pilih variant_id untuk memeriksa stok varian yang tepat.']);
            }
            $variant = $variants->sole();
        }
        $externalCode = $variant->stockCode();
        $reportedQuantity = $stock->quantity($warehouse->code, $externalCode);
        $availableQuantity = max(0, $reportedQuantity);

        return response()->json([
            'success' => true, 'message' => 'Sisa stok berhasil diperiksa. Stok belum direservasi.',
            'data' => [
                'warehouse_code' => $warehouse->code, 'product_code' => $product->product_code,
                'variant_id' => $variant->id, 'sku' => $variant->sku, 'external_product_code' => $externalCode,
                'requested_quantity' => (int) $validated['quantity'], 'reported_quantity' => $reportedQuantity,
                'available_quantity' => $availableQuantity,
                'sufficient' => $availableQuantity >= $validated['quantity'], 'reserved' => false,
                'checked_at' => now()->toIso8601String(),
            ],
        ]);
    }
}

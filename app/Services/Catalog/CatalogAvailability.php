<?php

namespace App\Services\Catalog;

use App\Models\Product;
use App\Models\ProductBundle;
use App\Models\ProductBundleItem;
use App\Models\ProductVariant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Request-scoped, batched snapshot reader. Never contacts the warehouse API. */
class CatalogAvailability
{
    private array $variants = [];

    private array $snapshots = [];

    private array $warehouses = [];

    private CarbonImmutable $now;

    public function __construct()
    {
        $this->now = CarbonImmutable::now();
    }

    public function preload(Collection $variants): void
    {
        $this->now = CarbonImmutable::now();
        $this->variants = $variants->unique('id')->keyBy('id')->all();
        $this->snapshots = $this->warehouses = [];
        if ($variants->isEmpty() || ! config('services.warehouse_remaining_stock.enabled')) {
            return;
        }
        // A LEFT JOIN also returns warehouses with no observations: missing is unknown.
        $rows = DB::table('warehouses as w')->where('w.is_active', true)->where('w.is_listed', true)
            ->whereBetween('w.latitude', [-90, 90])->whereBetween('w.longitude', [-180, 180])
            ->leftJoin('warehouse_product_stock_snapshots as s', fn ($join) => $join->on('s.warehouse_id', '=', 'w.id')
                ->whereIn('s.product_variant_id', array_keys($this->variants)))
            ->get(['w.id as warehouse_id', 's.product_variant_id', 's.external_product_code',
                's.status', 's.available_quantity', 's.checked_at']);
        foreach ($rows as $row) {
            $this->warehouses[$row->warehouse_id] = true;
            if ($row->product_variant_id !== null) {
                $this->snapshots[$row->product_variant_id][$row->warehouse_id] = $row;
            }
        }
    }

    public function variant(ProductVariant $variant): array
    {
        return $this->requirements([$variant->id => 1]);
    }

    public function product(Product $product): array
    {
        return $this->productId($product->id);
    }

    private function productId(int $id): array
    {
        $states = [];
        foreach ($this->variants as $variant) {
            if ((int) $variant->product_id === $id) {
                $states[] = $this->variant($variant);
            }
        }
        if ($states === []) {
            return $this->payload('unknown', null);
        }
        $status = collect($states)->contains('status', 'available') ? 'available'
            : (collect($states)->every(fn ($state) => $state['status'] === 'out_of_stock') ? 'out_of_stock' : 'unknown');
        $evidence = collect($states)->when($status === 'available', fn ($rows) => $rows->where('status', 'available'))->pluck('checked_at')->filter();
        $checked = $status === 'out_of_stock' ? $evidence->min() : $evidence->max();

        return $this->payload($status, $checked);
    }

    public function bundle(ProductBundle $bundle): array
    {
        $requirements = [];
        foreach ($bundle->items as $item) {
            $requirements[$item->product_variant_id] = ($requirements[$item->product_variant_id] ?? 0) + $item->quantity;
        }

        return $this->requirements($requirements);
    }

    public function attachToCatalog(Collection $items): void
    {
        if ($items->isEmpty()) {
            $this->preload(collect());

            return;
        }
        $productIds = $items->where('type', 'product')->pluck('item_id');
        $bundleIds = $items->where('type', 'bundle')->pluck('item_id');
        $components = $bundleIds->isEmpty() ? collect() : ProductBundleItem::whereIn('product_bundle_id', $bundleIds)->get();
        $variants = CatalogVisibility::variants(ProductVariant::query())->where(fn ($query) => $query
            ->whereIn('product_id', $productIds)->orWhereIn('id', $components->pluck('product_variant_id')))->get();
        $this->preload($variants);
        foreach ($items as $item) {
            if ($item->type === 'product') {
                $item->availability = $this->productId((int) $item->item_id);
            } else {
                $requirements = [];
                foreach ($components->where('product_bundle_id', $item->item_id) as $component) {
                    $requirements[$component->product_variant_id] = ($requirements[$component->product_variant_id] ?? 0) + $component->quantity;
                }
                $item->availability = $this->requirements($requirements);
            }
        }
    }

    private function requirements(array $requirements): array
    {
        if ($requirements === []) {
            return $this->payload('unknown', null);
        }
        $checked = [];
        $availableChecked = [];
        $emptyChecked = [];
        $states = [];
        $cutoff = $this->now->subSeconds(max(1, (int) config('catalog.stock_snapshot_max_age_seconds', 7200)));
        foreach ($this->warehouses as $warehouseId => $_) {
            $unknown = false;
            $shortage = false;
            $warehouseChecked = [];
            $shortageChecked = [];
            foreach ($requirements as $variantId => $quantity) {
                $variant = $this->variants[$variantId] ?? null;
                $snapshot = $this->snapshots[$variantId][$warehouseId] ?? null;
                $at = $snapshot?->checked_at ? CarbonImmutable::parse($snapshot->checked_at) : null;
                if ($at && $at->lte($this->now) && $variant && $snapshot->external_product_code === $variant->external_product_code) {
                    $checked[] = $at->toIso8601String();
                }
                if (! $variant || ! $snapshot || $snapshot->external_product_code !== $variant->external_product_code
                    || $snapshot->status !== 'succeeded' || $snapshot->available_quantity === null
                    || ! $at || $at->lt($cutoff) || $at->gt($this->now)) {
                    $unknown = true;

                    continue;
                }
                $warehouseChecked[] = $at->toIso8601String();
                if (max(0, (int) $snapshot->available_quantity) < $quantity) {
                    $shortage = true;
                    $shortageChecked[] = $at->toIso8601String();
                }
            }
            $states[] = $shortage ? 'out_of_stock' : ($unknown ? 'unknown' : 'available');
            if ($shortage) {
                $emptyChecked[] = max($shortageChecked);
            } elseif (! $unknown) {
                $availableChecked[] = min($warehouseChecked);
            }
        }
        $status = $requirements === [] || $states === [] || in_array('unknown', $states, true) ? 'unknown' : 'out_of_stock';
        if ($requirements !== [] && in_array('available', $states, true)) {
            $status = 'available';
        }

        $at = match ($status) {
            'available' => max($availableChecked),
            'out_of_stock' => min($emptyChecked),
            default => $checked === [] ? null : max($checked),
        };

        return $this->payload($status, $at);
    }

    private function payload(string $status, ?string $checkedAt): array
    {
        return [
            'status' => $status,
            'label' => match ($status) {
                'available' => 'Tersedia', 'out_of_stock' => 'Habis', default => 'Perlu cek stok'
            },
            'can_purchase' => $status === 'available',
            'checked_at' => $checkedAt,
            'source' => 'warehouse_snapshot',
            'scope' => 'eligible_warehouses',
            'requires_checkout_check' => true,
        ];
    }
}

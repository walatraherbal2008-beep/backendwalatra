<?php

namespace App\Services\Catalog;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/** SQL predicates shared by paginated lists, detail pages and category counts. */
class CatalogVisibility
{
    public static function variants(Builder|Relation $query): Builder
    {
        $query = $query instanceof Relation ? $query->getQuery() : $query;

        return $query->where('product_variants.status', 'active')->where('product_variants.price', '>', 0)
            ->whereHas('externalStockProduct', fn ($entry) => $entry->where('is_listed', true));
    }

    public static function products(Builder|Relation $query): Builder
    {
        $query = $query instanceof Relation ? $query->getQuery() : $query;

        return $query->where('products.status', 'active')
            ->whereHas('categories', fn ($category) => $category->where('categories.status', 'active'))
            ->whereHas('variants', fn ($variants) => self::variants($variants));
    }

    public static function images(Builder|Relation $query): Builder
    {
        $query = $query instanceof Relation ? $query->getQuery() : $query;

        return $query->where('collection_name', 'images')->where('mime_type', 'like', 'image/%');
    }

    public static function productListings(Builder|Relation $query): Builder
    {
        $query = $query instanceof Relation ? $query->getQuery() : $query;

        return $query->where('store_product_listings.status', 'active')
            ->whereHas('store', fn ($store) => $store->eligibleForMarketplace())
            ->whereHas('product', fn ($product) => self::products($product))
            ->where(fn ($images) => $images->whereHas('media', fn ($media) => self::images($media))
                ->orWhereHas('product.media', fn ($media) => self::images($media)));
    }

    public static function bundles(Builder|Relation $query): Builder
    {
        $query = $query instanceof Relation ? $query->getQuery() : $query;

        return $query->where('product_bundles.status', 'active')->purchasable()
            ->whereDoesntHave('items', fn ($items) => $items->whereDoesntHave('variant', fn ($variants) => self::variants($variants)
                ->whereHas('product', fn ($product) => self::products($product))));
    }

    public static function bundleListings(Builder|Relation $query): Builder
    {
        $query = $query instanceof Relation ? $query->getQuery() : $query;

        return $query->where('store_bundle_listings.status', 'active')
            ->whereHas('store', fn ($store) => $store->eligibleForMarketplace())
            ->whereHas('bundle', fn ($bundle) => self::bundles($bundle))
            ->where(fn ($images) => $images->whereHas('media', fn ($media) => self::images($media))
                ->orWhereHas('bundle.items', fn ($items) => $items
                    ->where('product_bundle_items.id', function ($first) {
                        $first->selectRaw('min(first_item.id)')->from('product_bundle_items as first_item')
                            ->whereColumn('first_item.product_bundle_id', 'product_bundle_items.product_bundle_id')
                            ->whereNull('first_item.deleted_at');
                    })->whereHas('variant.product.media', fn ($media) => self::images($media))));
    }
}

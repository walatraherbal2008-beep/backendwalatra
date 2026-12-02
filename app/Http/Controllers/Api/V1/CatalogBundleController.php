<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CatalogBundleIndexRequest;
use App\Http\Resources\Api\V1\BundleDetailResource;
use App\Http\Resources\Api\V1\BundleListingResource;
use App\Models\ProductBundle;
use App\Models\StoreBundleListing;
use App\Services\Catalog\CatalogAvailability;
use App\Services\Catalog\CatalogVisibility;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class CatalogBundleController extends Controller
{
    public function index(CatalogBundleIndexRequest $request): AnonymousResourceCollection
    {
        $query = $this->activeListingQuery()
            ->when($request->filled('store'), function (Builder $listingQuery) use ($request): void {
                $listingQuery->whereHas(
                    'store',
                    fn (Builder $storeQuery): Builder => $storeQuery->where('slug', $request->string('store')->toString()),
                );
            })
            ->when($request->filled('q'), function (Builder $listingQuery) use ($request): void {
                $keyword = trim($request->string('q')->toString());
                $tokens = collect(preg_split('/\s+/', $keyword) ?: [])
                    ->map(fn ($token): string => trim((string) $token))
                    ->filter(fn ($token): bool => $token !== '')
                    ->take(10)
                    ->values();

                foreach ($tokens as $token) {
                    $search = '%'.$token.'%';

                    $listingQuery->where(function (Builder $query) use ($search): void {
                        $query
                            ->whereHas('bundle', fn (Builder $bundleQuery): Builder => $bundleQuery
                                ->whereLike('name', $search)
                                ->orWhereLike('code', $search))
                            ->orWhereHas('store', fn (Builder $storeQuery): Builder => $storeQuery->whereLike('name', $search))
                            ->orWhereLike('store_bundle_listings.description', $search)
                            // Samakan dengan unified: cari SKU + nama varian komponen bundle.
                            ->orWhereHas('bundle.items.variant', fn (Builder $variantQuery): Builder => $variantQuery
                                ->whereLike('sku', $search)
                                ->orWhereLike('name', $search))
                            // Cari nama produk komponen bundle.
                            ->orWhereHas('bundle.items.variant.product', fn (Builder $productQuery): Builder => $productQuery
                                ->whereLike('name', $search));
                    });
                }
            });

        $this->applySort($query, $request->string('sort', 'latest')->toString());

        $page = $query->paginate(
            perPage: min(max($request->integer('per_page', 15), 1), 50),
            page: max($request->integer('page', 1), 1),
        );
        $this->prepareComponents($page->getCollection()->flatMap(fn ($listing) => $listing->bundle->items->pluck('variant')));

        return BundleListingResource::collection($page)
            ->additional([
                'success' => true,
                'message' => 'Katalog bundle berhasil diambil.',
            ]);
    }

    public function show(string $slug): JsonResource
    {
        $bundle = CatalogVisibility::bundles(ProductBundle::query())
            ->whereHas('storeListings', fn ($listing) => CatalogVisibility::bundleListings($listing))
            ->where('slug', $slug)
            ->where('status', 'active')
            ->with([
                'items.variant.product',
                'items.variant',
                'storeListings' => fn ($query) => CatalogVisibility::bundleListings($query)
                    ->where('status', 'active')
                    ->whereHas('store', fn (Builder $storeQuery): Builder => $storeQuery->eligibleForMarketplace())
                    ->with(['store', 'media']),
            ])
            ->first();

        abort_if(! $bundle || ! $bundle->isPurchasable(), 404, 'Bundle tidak ditemukan.');

        $this->prepareComponents($bundle->items->pluck('variant'));

        return (new BundleDetailResource($bundle))->additional([
            'success' => true,
            'message' => 'Detail bundle berhasil diambil.',
        ]);
    }

    private function activeListingQuery(): Builder
    {
        return CatalogVisibility::bundleListings(StoreBundleListing::query())
            ->where('store_bundle_listings.status', 'active')
            ->whereHas('store', fn (Builder $query): Builder => $query->eligibleForMarketplace())
            ->whereHas('bundle', function (Builder $query): void {
                $query
                    ->where('status', 'active')
                    ->purchasable();
            })
            ->with([
                'bundle.items.variant.product',
                'bundle.items.variant',
                'store',
                'media',
            ]);
    }

    private function prepareComponents(Collection $variants): void
    {
        $variants = $variants->filter()->unique('id');
        $models = $variants->concat($variants->pluck('product')->filter()->unique('id'));
        if ($models->isNotEmpty()) {
            // Load variant and parent images together rather than one query per morph type.
            $media = Media::query()->where(function ($query) use ($models): void {
                foreach ($models->groupBy(fn ($model) => $model->getMorphClass()) as $type => $owners) {
                    $query->orWhere(fn ($group) => $group->where('model_type', $type)->whereIn('model_id', $owners->pluck('id')));
                }
            })->orderBy('order_column')->get();
            foreach ($models as $model) {
                $model->setRelation('media', $media->where('model_type', $model->getMorphClass())->where('model_id', $model->id)->values());
            }
        }
        app(CatalogAvailability::class)->preload($variants);
    }

    private function applySort(Builder $query, string $sort): void
    {
        if ($sort === 'name_asc' || $sort === 'name_desc') {
            $query
                ->join('product_bundles as catalog_bundles', 'catalog_bundles.id', '=', 'store_bundle_listings.product_bundle_id')
                ->select('store_bundle_listings.*')
                ->orderBy('catalog_bundles.name', $sort === 'name_asc' ? 'asc' : 'desc');

            return;
        }

        if ($sort === 'price_asc' || $sort === 'price_desc') {
            $query
                ->join('product_bundles as catalog_bundles', 'catalog_bundles.id', '=', 'store_bundle_listings.product_bundle_id')
                ->select('store_bundle_listings.*')
                ->orderBy('catalog_bundles.price', $sort === 'price_asc' ? 'asc' : 'desc');

            return;
        }

        $query->latest('store_bundle_listings.created_at');
    }
}

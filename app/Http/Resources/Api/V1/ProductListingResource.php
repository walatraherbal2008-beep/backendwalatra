<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Catalog\CatalogAvailability;
use App\Support\ListingImageConversions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductListingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'listing_id' => $this->id,
            'product' => [
                'id' => $this->product->id,
                'name' => $this->product->name,
                'slug' => $this->product->slug,
                'product_code' => $this->product->product_code,
                'bpom_number' => $this->product->bpom_number,
                'categories' => $this->product->categories->map(fn ($category): array => [
                    'id' => $category->id,
                    'name' => $category->name,
                    'slug' => $category->slug,
                ])->values(),
            ],
            'store' => [
                'id' => $this->store->id,
                'name' => $this->store->name,
                'slug' => $this->store->slug,
                'code' => $this->store->code,
                'city' => $this->store->city,
                'province' => $this->store->province,
            ],
            'description' => $this->description,
            'status' => $this->status,
            'sort_order' => $this->sort_order,
            'images' => ListingImageConversions::gallery($this->resource, $this->product)
                ->map(fn ($media): array => array_merge(
                    ['id' => $media->id, 'name' => $media->name, 'order' => $media->order_column],
                    ListingImageConversions::urls($media),
                ))->values(),
            'availability' => app(CatalogAvailability::class)->product($this->product),
            'variants' => $this->product->variants->map(fn ($variant): array => [
                'id' => $variant->id,
                'name' => $variant->name,
                'sku' => $variant->sku,
                'image_url' => $variant->getFirstMediaUrl('image') ?: null,
                'price' => $variant->price,
                'weight_grams' => $variant->weight_grams,
                'attributes' => $variant->attributes,
                'availability' => app(CatalogAvailability::class)->variant($variant),
            ])->values(),
            'published_at' => $this->published_at,
        ];
    }
}

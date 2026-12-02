<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Catalog\CatalogAvailability;
use App\Support\ListingImageConversions;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BundleListingResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'availability' => app(CatalogAvailability::class)->bundle($this->bundle),
            'listing_id' => $this->id,
            'bundle' => [
                'id' => $this->bundle->id,
                'name' => $this->bundle->name,
                'slug' => $this->bundle->slug,
                'code' => $this->bundle->code,
                'price' => $this->bundle->price,
                'items' => BundleItemsResource::collection($this->bundle->items),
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
            'images' => ListingImageConversions::gallery(
                $this->resource,
                $this->bundle->items->first()?->variant?->product,
            )->map(fn ($media): array => array_merge(
                ['id' => $media->id, 'name' => $media->name, 'order' => $media->order_column],
                ListingImageConversions::urls($media),
            ))->values(),
            'published_at' => $this->published_at?->toIso8601String(),
        ];
    }
}

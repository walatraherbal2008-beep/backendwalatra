<?php

namespace App\Http\Resources\Api\V1;

use App\Services\Catalog\CatalogAvailability;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BundleItemsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'product' => $this->variant?->product ? [
                'id' => $this->variant->product->id,
                'name' => $this->variant->product->name,
                'slug' => $this->variant->product->slug,
                'product_code' => $this->variant->product->product_code,
            ] : null,
            'variant' => $this->variant ? [
                'id' => $this->variant->id,
                'name' => $this->variant->name,
                'sku' => $this->variant->sku,
                'image_url' => $this->variant->getFirstMediaUrl('image') ?: null,
                'price' => $this->variant->price,
                'weight_grams' => $this->variant->weight_grams,
                'availability' => $this->when($request->is('api/v1/catalog*'), fn () => app(CatalogAvailability::class)->variant($this->variant)),
            ] : null,
            'quantity' => $this->quantity,
        ];
    }
}

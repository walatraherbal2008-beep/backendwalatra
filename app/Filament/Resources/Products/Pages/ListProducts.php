<?php

namespace App\Filament\Resources\Products\Pages;

use App\Filament\Pages\ReplaceCatalog;
use App\Filament\Resources\Products\ProductResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProducts extends ListRecords
{
    protected static string $resource = ProductResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
            Action::make('syncExternal')->label('Katalog Walatra')
                ->url(fn () => ReplaceCatalog::getUrl()),
        ];
    }
}

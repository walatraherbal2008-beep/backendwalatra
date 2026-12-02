<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Storage;

trait ReadyCatalogFixtures
{
    protected function setUpReadyCatalogFixtures(): void
    {
        Storage::fake('public');
    }
}

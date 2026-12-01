<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class MapExistingStockProducts extends Command
{
    protected $signature = 'products:map-stock-codes';

    protected $description = 'Hubungkan kode lokal identik dengan kode API gudang tanpa reset katalog';

    public function handle(\App\Services\Warehouse\MapExistingStockProducts $mapper): int
    {
        $result = $mapper->map();
        $this->info("{$result['mapped']} varian dihubungkan; {$result['unmapped']} varian aktif belum terhubung.");
        if ($result['conflicts'] !== []) {
            $this->warn('Kode sudah dimiliki varian lain: '.implode(', ', $result['conflicts']));
        }

        return self::SUCCESS;
    }
}

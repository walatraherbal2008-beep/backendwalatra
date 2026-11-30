<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class SyncExternalProducts extends Command
{
    protected $signature = 'products:sync-external';

    protected $description = 'Sinkronkan daftar produk Walatra tanpa mereset data atau menimpa data dagang';

    public function handle(\App\Services\Catalog\SyncExternalProducts $sync): int
    {
        $result = $sync->sync();
        $this->info("{$result['received']} produk diterima, {$result['created']} draft baru, {$result['missing']} tidak lagi terdaftar.");

        return self::SUCCESS;
    }
}

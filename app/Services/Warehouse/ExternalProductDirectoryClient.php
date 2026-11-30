<?php

namespace App\Services\Warehouse;

use App\Exceptions\WarehouseUnavailableException;
use App\Services\ExternalApiActivityLogger;
use Illuminate\Support\Facades\Http;
use Throwable;

class ExternalProductDirectoryClient
{
    /** @return list<array{codename: string, realname: string, data_present: bool}> */
    public function products(bool $requireEnabled = true): array
    {
        if ($requireEnabled && ! config('services.product_directory.enabled')) {
            throw new WarehouseUnavailableException('API daftar produk belum diaktifkan.');
        }
        $url = rtrim(config('services.product_directory.base_url'), '/').config('services.product_directory.path');
        $logger = app(ExternalApiActivityLogger::class);
        $started = hrtime(true);
        $activity = $logger->start('product_directory', 'Daftar produk Walatra', 'GET', $url);
        try {
            $response = Http::acceptJson()->connectTimeout(3)
                ->timeout(config('services.product_directory.timeout', 10))->get($url);
            $payload = $response->json();
            if (! $response->successful() || ! is_array($payload)
                || ! array_key_exists('error', $payload) || ! in_array($payload['error'], ['', null], true)
                || ! is_array($payload['data'] ?? null) || ! array_is_list($payload['data']) || $payload['data'] === []) {
                throw new WarehouseUnavailableException('Respons daftar produk tidak valid atau kosong.');
            }
            $products = [];
            foreach ($payload['data'] as $row) {
                if (! is_array($row) || ! is_string($row['codename'] ?? null) || trim($row['codename']) === ''
                    || strlen($row['codename']) > 100 || ! is_string($row['realname'] ?? null)
                    || trim($row['realname']) === '' || mb_strlen($row['realname']) > 255
                    || ! is_bool($row['data_present'] ?? null)) {
                    throw new WarehouseUnavailableException('Baris daftar produk tidak valid.');
                }
                $code = trim($row['codename']);
                if (isset($products[$code])) {
                    throw new WarehouseUnavailableException('Kode produk API duplikat.');
                }
                $products[$code] = ['codename' => $code, 'realname' => trim($row['realname']), 'data_present' => $row['data_present']];
            }
            $logger->finish($activity, $started, 'succeeded', $response->status(), $payload);

            return array_values($products);
        } catch (Throwable $exception) {
            $logger->finish($activity, $started, 'failed', isset($response) ? $response->status() : null,
                exception: $exception);
            throw new WarehouseUnavailableException('Daftar produk Walatra tidak dapat dimuat: '.$exception->getMessage(), 0, $exception);
        }
    }
}

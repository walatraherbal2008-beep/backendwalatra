<?php

namespace App\Jobs;

use App\Models\WarehouseStockSyncRun;
use App\Services\Warehouse\WarehouseProductStockSnapshotSync;
use App\Services\Warehouse\WarehouseStockSyncCoordinator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class SyncWarehouseStockSnapshots implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $timeout = 45;

    public int $uniqueFor = 330;

    public function retryUntil(): \DateTimeInterface
    {
        return now()->addMinutes(16);
    }

    public function middleware(): array
    {
        return [new GuardCatalogJob];
    }

    public function __construct(public int $runId, public int $offset = 0) {}

    public function uniqueId(): string
    {
        return 'warehouse-stock-full-sync:'.$this->runId.':'.$this->offset;
    }

    public function handle(WarehouseProductStockSnapshotSync $sync): void
    {
        $run = WarehouseStockSyncRun::query()->find($this->runId);

        if (! $run || ! WarehouseStockSyncRun::whereKey($this->runId)->where('status', 'queued')
            ->where('checked', $this->offset)->update(['status' => 'running', 'started_at' => $run->started_at ?? now()])) {
            return;
        }

        $run->refresh();
        try {
            app(WarehouseStockSyncCoordinator::class)->assertReady();

            $total = 0;
            $previousSucceeded = $run->succeeded;
            $previousFailed = $run->failed;
            $result = $sync->sync(onProgress: function (int $count, int $checked, int $succeeded, int $failed) use ($run, &$total, $previousSucceeded, $previousFailed): void {
                $total = $count;
                $run->update([
                    'total' => $count,
                    'checked' => $this->offset + $checked,
                    'succeeded' => $previousSucceeded + $succeeded,
                    'failed' => $previousFailed + $failed,
                ]);
            }, offset: $this->offset, limit: 10);

            if ($this->offset + $result['checked'] < $total) {
                $run->update(['status' => 'queued']);
                self::dispatch($run->id, $this->offset + $result['checked']);
            } else {
                $run->refresh();
                $state = $run->succeeded === 0 ? 'failed' : ($run->failed > 0 ? 'partial' : 'completed');
                $run->update(['status' => $state, 'finished_at' => now(),
                    'error' => $state === 'failed' ? 'Seluruh pemeriksaan stok gagal. Periksa log API eksternal.' : null]);
            }
        } catch (Throwable $exception) {
            $run->update([
                'status' => 'failed',
                'error' => mb_substr($exception->getMessage(), 0, 2000),
                'finished_at' => now(),
            ]);

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        WarehouseStockSyncRun::query()
            ->whereKey($this->runId)
            ->whereIn('status', ['queued', 'running'])
            ->update([
                'status' => 'failed',
                'error' => mb_substr($exception?->getMessage() ?? 'Job sinkronisasi gagal.', 0, 2000),
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
    }
}

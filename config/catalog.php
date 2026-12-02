<?php

return [
    // Two hourly sync cycles; old or failed observations are never treated as zero stock.
    'stock_snapshot_max_age_seconds' => (int) env('CATALOG_STOCK_SNAPSHOT_MAX_AGE_SECONDS', 7200),
];

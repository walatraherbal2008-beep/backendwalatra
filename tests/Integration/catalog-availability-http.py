"""HTTP regression using a temporary SQLite database, local media and no live warehouse calls."""
import importlib.util
import json
import sqlite3
import sys
import urllib.error
import urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('catalog_fixture', ROOT / 'tests/browser/catalog-sync.py')
fixture = importlib.util.module_from_spec(spec)
spec.loader.exec_module(fixture)
fixture.SETUP += r'''
config(['services.warehouse_remaining_stock.enabled'=>true, 'filesystems.disks.public.root'=>getenv('WALATRA_BROWSER_TEMP').'/public', 'filesystems.disks.public.url'=>getenv('APP_URL').'/storage']);
$product=App\Models\Product::first(); $variant=$product->variants()->first();
$category=App\Models\Category::factory()->create(['slug'=>'ready-catalog']);
$product->categories()->attach($category->id);
$product->addMedia(Illuminate\Http\UploadedFile::fake()->image('ready.png',32,32))->toMediaCollection('images');
App\Models\ExternalStockProduct::create(['code'=>'QNC','name'=>'QNC','is_listed'=>true]);
$variant->update(['external_product_code'=>'QNC']);
$listing=App\Models\StoreProductListing::factory()->create(['product_id'=>$product->id]);
$warehouse=App\Models\Warehouse::create(['code'=>'W1','realname'=>'W1','codename'=>'W1','initial'=>'W1','area_group'=>'pulaujawa','latitude'=>-6.9,'longitude'=>107.6,'synced_at'=>now()]);
App\Models\WarehouseProductStockSnapshot::create(['warehouse_id'=>$warehouse->id,'product_id'=>$product->id,'product_variant_id'=>$variant->id,'external_product_code'=>'QNC','reported_quantity'=>5,'available_quantity'=>5,'status'=>'succeeded','checked_at'=>now()]);
$bundle=App\Models\ProductBundle::factory()->create(['slug'=>'ready-bundle']);
App\Models\ProductBundleItem::factory()->create(['product_bundle_id'=>$bundle->id,'product_variant_id'=>$variant->id,'quantity'=>2]);
App\Models\StoreBundleListing::factory()->create(['product_bundle_id'=>$bundle->id,'store_id'=>$listing->store_id]);
file_put_contents(getenv('WALATRA_BROWSER_TEMP').'/ready-meta.json',json_encode(['slug'=>$product->slug,'variant_id'=>$variant->id]));
'''
# Media serving remains inside the isolated fixture directory.
fixture.ROUTER = fixture.ROUTER.replace("'services.product_directory.enabled' => true,", "'services.product_directory.enabled' => true, 'services.warehouse_remaining_stock.enabled' => true,")
fixture.ROUTER = fixture.ROUTER.replace("$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);", """$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path,'/storage/')) {
    $directory=realpath(getenv('WALATRA_BROWSER_TEMP').'/public');
    $file=$directory ? realpath($directory.'/'.substr($path,9)) : false;
    if (!$file || !str_starts_with($file,$directory.DIRECTORY_SEPARATOR) || !is_file($file)) {http_response_code(404);return true;}
    header('Content-Type: '.mime_content_type($file));readfile($file);return true;
}
""")
ENV = {}


def check_http(base, out):
    meta = json.loads((Path(ENV['WALATRA_BROWSER_TEMP']) / 'ready-meta.json').read_text())
    def get(path, expected=200):
        request = urllib.request.Request(base + '/api/v1' + path, headers={'Accept': 'application/json'})
        try:
            with urllib.request.urlopen(request, timeout=15) as response:
                assert response.status == expected
                return json.load(response)
        except urllib.error.HTTPError as error:
            assert error.code == expected, (path, error.code, error.read().decode()[:500])
            return json.load(error)
    paths = ['/catalog', '/catalog/products', '/catalog/products/' + meta['slug'], '/catalog/categories',
             '/catalog/categories/ready-catalog', '/catalog/bundles', '/catalog/bundles/ready-bundle']
    for path in paths:
        payload = get(path)
        if 'categories' not in path:
            data = payload['data'][0] if isinstance(payload['data'], list) else payload['data']
            assert data['availability']['status'] == 'available', (path, data)
    products = get('/catalog/products')
    image = products['data'][0]['images'][0]['url']
    with urllib.request.urlopen(image, timeout=10) as response:
        assert response.status == 200 and response.headers.get_content_type().startswith('image/')
    for quantity, checked, status in [(0, None, 'out_of_stock'), (5, '2000-01-01 00:00:00', 'unknown')]:
        with sqlite3.connect(ENV['WALATRA_BROWSER_DB']) as database:
            database.execute('update warehouse_product_stock_snapshots set available_quantity=?', (quantity,))
            if checked:
                database.execute('update warehouse_product_stock_snapshots set checked_at=?', (checked,))
        assert get('/catalog/products')['data'][0]['availability']['status'] == status
        assert get('/catalog/bundles')['data'][0]['availability']['status'] == status
        assert get('/catalog/categories/ready-catalog')['data']['product_count'] == 1
    with sqlite3.connect(ENV['WALATRA_BROWSER_DB']) as database:
        database.execute('update product_variants set external_product_code=null where id=?', (meta['variant_id'],))
    for path in ['/catalog', '/catalog/products', '/catalog/bundles']:
        assert get(path)['data'] == []
    assert get('/catalog/categories/ready-catalog')['data']['product_count'] == 0
    get('/catalog/products/' + meta['slug'], 404)
    get('/catalog/bundles/ready-bundle', 404)
    with sqlite3.connect(ENV['WALATRA_BROWSER_DB']) as database:
        assert database.execute('select count(*) from external_api_activity_logs').fetchone()[0] == 0
    result = {'passed': True, 'endpoints': len(paths), 'states': ['available', 'out_of_stock', 'unknown'],
              'unmapped_hidden': True, 'category_count_consistent': True, 'image_http_ok': True,
              'warehouse_http_calls': 0, 'database': 'temporary isolated SQLite'}
    (out / 'results.json').write_text(json.dumps(result, indent=2))
    print(json.dumps(result), flush=True)


fixture.check_browser = check_http
if '--output' not in sys.argv:
    sys.argv += ['--output', '/tmp/catalog-availability-http']
if __name__ == '__main__':
    fixture.main(on_environment=lambda env: ENV.update(env))

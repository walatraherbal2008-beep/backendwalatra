"""Browser regression on a temporary SQLite database and mocked Walatra API.
Run: python3 tests/browser/catalog-sync.py [--output /tmp/walatra-catalog-browser-evidence]
Requires Python Playwright and Chromium. Never touches the configured application database.
"""
import argparse
import json
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import time
import urllib.request
from playwright.sync_api import sync_playwright

ROOT = Path(__file__).resolve().parents[2]

SETUP = r'''<?php
$root = getenv('WALATRA_BROWSER_ROOT');
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.stores.file.path' => getenv('WALATRA_BROWSER_TEMP').'/cache']);
if (config('database.default') !== 'sqlite' || config('database.connections.sqlite.database') !== getenv('WALATRA_BROWSER_DB')) {
    throw new RuntimeException('Browser test requires dedicated SQLite file.');
}
Illuminate\Support\Facades\Artisan::call('migrate:fresh', ['--force' => true]);
Spatie\Permission\Models\Role::findOrCreate('super_admin', 'web');
$user = App\Models\User::factory()->create(['name' => 'Catalog Test Admin', 'email' => 'catalog-browser@example.test', 'password' => Illuminate\Support\Facades\Hash::make('Browser-test-2026'), 'status' => 'active']);
$user->assignRole('super_admin');
$product = App\Models\Product::factory()->create(['name' => 'Produk QNC lama', 'product_code' => 'QNC']);
App\Models\ProductVariant::factory()->create(['product_id' => $product->id, 'name' => 'Varian lama']);
echo 'Isolated browser database ready.'.PHP_EOL;
'''

ROUTER = r'''<?php
$root = getenv('WALATRA_BROWSER_ROOT');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path !== '/' && is_file($root.'/public'.$path)) {
    return false;
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
config(['app.url' => getenv('APP_URL'), 'session.secure' => false, 'session.domain' => null,
    'session.files' => getenv('WALATRA_BROWSER_TEMP').'/sessions', 'cache.stores.file.path' => getenv('WALATRA_BROWSER_TEMP').'/cache',
    'services.product_directory.enabled' => true, 'filesystems.disks.local.root' => getenv('WALATRA_BROWSER_TEMP').'/private', 'filesystems.disks.public.root' => getenv('WALATRA_BROWSER_TEMP').'/public']);
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake(['*produk.list' => Illuminate\Support\Facades\Http::response(['error' => '', 'data' => [
    ['codename' => 'QNC', 'realname' => 'JELLY GAMAT QNC', 'data_present' => true],
    ['codename' => 'PFT', 'realname' => 'PROPOLIS PROFIT', 'data_present' => true],
]])]);
$request = Illuminate\Http\Request::capture();
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request, $response);
'''

def check_browser(base, out):
    with sync_playwright() as p:
        browser=p.chromium.launch(headless=True)
        page=browser.new_page(viewport={'width':1280,'height':900})
        errors=[]
        page.on('pageerror',lambda e: errors.append(str(e)))
        page.goto(base+'/superadmin/login')
        page.wait_for_load_state('networkidle')
        page.locator('input[type=email]').fill('catalog-browser@example.test')
        page.locator('input[type=password]').fill('Browser-test-2026')
        page.locator('button[type=submit]').click()
        page.wait_for_load_state('networkidle')
        page.wait_for_url('**/superadmin',timeout=15000)
        page.goto(base+'/superadmin/replace-catalog')
        page.wait_for_load_state('networkidle')
        page.get_by_role('button',name='Ambil preview penggantian').click()
        page.get_by_label('QNC — JELLY GAMAT QNC').wait_for()
        assert page.get_by_label('QNC — JELLY GAMAT QNC').input_value()
        page.screenshot(path=str(out/'desktop.png'),full_page=True)
        page.get_by_role('button',name='Ganti katalog dan reset data pengujian').click()
        page.get_by_role('alert').wait_for()
        page.get_by_label('Ketik RESET DATA PENGUJIAN').fill('RESET DATA PENGUJIAN')
        page.get_by_role('button',name='Ganti katalog dan reset data pengujian').click()
        page.get_by_text('Katalog berhasil diganti',exact=True).wait_for()
        page.get_by_role('button',name='Ambil preview penggantian').click()
        page.get_by_label('QNC — JELLY GAMAT QNC').wait_for()
        page.set_viewport_size({'width':390,'height':844})
        page.reload()
        page.wait_for_load_state('networkidle')
        page.get_by_role('button',name='Ambil preview penggantian').click()
        page.get_by_label('QNC — JELLY GAMAT QNC').wait_for()
        page.screenshot(path=str(out/'mobile.png'),full_page=True)
        assert page.evaluate('document.documentElement.scrollWidth <= window.innerWidth')
        assert not errors, errors
        (out/'results.json').write_text(json.dumps({'login':True,'preview':True,'mapping':True,'confirmation_validation':True,'replacement':True,'mobile_no_overflow':True,'page_errors':errors},indent=2))
        browser.close()

def main(queue_connection="sync", on_environment=None):
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--output', default='/tmp/walatra-catalog-browser-evidence')
    args = parser.parse_args()
    out = Path(args.output)
    out.mkdir(parents=True, exist_ok=True)
    with tempfile.TemporaryDirectory(prefix='walatra-catalog-browser-') as directory:
        temp = Path(directory)
        database = temp / 'browser.sqlite'
        database.touch()
        (temp / 'sessions').mkdir()
        setup, router = temp / 'setup.php', temp / 'router.php'
        setup.write_text(SETUP)
        router.write_text(ROUTER)
        with socket.socket() as sock:
            sock.bind(('127.0.0.1', 0))
            port = sock.getsockname()[1]
        base = f'http://127.0.0.1:{port}'
        env = {**os.environ, 'APP_ENV': 'testing', 'APP_URL': base, 'DB_CONNECTION': 'sqlite',
               'DB_DATABASE': str(database), 'DB_URL': '', 'CACHE_STORE': 'file', 'SESSION_DRIVER': 'file',
               'QUEUE_CONNECTION': queue_connection, 'PRODUCT_DIRECTORY_ENABLED': 'true', 'MIDTRANS_SERVER_KEY': '',
               'MAXCHAT_ENABLED': 'false', 'WALATRA_BROWSER_ROOT': str(ROOT),
               'WALATRA_BROWSER_DB': str(database), 'WALATRA_BROWSER_TEMP': str(temp)}
        if on_environment is not None:
            on_environment(env)
        subprocess.run(['php', str(setup)], cwd=ROOT, env=env, check=True, capture_output=True)
        with (out / 'server.log').open('w') as log:
            server = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', str(ROOT / 'public'), str(router)],
                                      cwd=ROOT, env=env, stdout=log, stderr=log)
            try:
                for _ in range(100):
                    try:
                        urllib.request.urlopen(base + '/up', timeout=2).close()
                        break
                    except OSError:
                        if server.poll() is not None:
                            raise RuntimeError('Browser test server exited; see server.log')
                        time.sleep(0.1)
                else:
                    raise RuntimeError('Browser test server did not start')
                check_browser(base, out)
            finally:
                server.terminate()
                server.wait(timeout=10)
    print('Browser checks passed; evidence:', out)

if __name__ == '__main__':
    main()

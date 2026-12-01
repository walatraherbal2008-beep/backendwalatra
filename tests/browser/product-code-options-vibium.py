"""Verify unused stock codes on variant create/edit using an isolated Vibium fixture."""
import importlib.util
import json
import os
from pathlib import Path
import re
import sqlite3
import subprocess
import sys
import uuid

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('product_codes_fixture', ROOT/'tests/browser/catalog-sync.py')
fixture = importlib.util.module_from_spec(spec)
spec.loader.exec_module(fixture)
fixture.SETUP += r'''
foreach (['QNC'=>'JELLY GAMAT QNC','PFT'=>'PROPOLIS PROFIT'] as $code=>$name) {
    App\Models\ExternalStockProduct::create(['code'=>$code,'name'=>$name,'is_listed'=>true]);
}
App\Models\ProductVariant::first()->update(['external_product_code'=>'QNC']);
'''
ENV = {}


def check_codes(base, out):
    session = 'product-codes-'+uuid.uuid4().hex[:12]
    commands = []
    result = {'tool':'Vibium CLI', 'api':'mocked', 'database':'temporary SQLite', 'passed':False}
    def vb(*args):
        response = subprocess.run(['vibium','--json',*args],env={**os.environ,'VIBIUM_SESSION':session},text=True,capture_output=True,timeout=45)
        commands.append({'command':args[0],'exit_code':response.returncode})
        if response.returncode: raise RuntimeError(response.stdout+response.stderr)
        try: return json.loads(response.stdout)
        except json.JSONDecodeError: return response.stdout.strip()
    def wait(expression): vb('wait','fn',expression,'--timeout','20s')
    def ref(*args):
        response = vb('find',*args)
        found = re.search(r'@e\d+',str(response))
        if not found: raise RuntimeError(str(response))
        return found.group()
    try:
        vb('start','--headless');vb('viewport','1280','900')
        vb('go',base+'/superadmin/login');wait("document.readyState==='complete' && !!window.Livewire")
        vb('fill','input[type=email]','catalog-browser@example.test');vb('fill','input[type=password]','Browser-test-2026')
        vb('click','button[type=submit]');wait("location.pathname==='/superadmin'")
        vb('go',base+'/superadmin/products/create');wait("document.readyState==='complete' && !!window.Livewire")
        wait("!document.body.innerText.includes('Kode stok API')")
        vb('fill',ref('label','Nama produk'),'Produk PFT browser')
        visible_map = vb('map')['result']
        primary = re.search(r'(@e\d+) \[button type="submit"\] "Buat"', visible_map)
        if not primary: raise RuntimeError('Primary create button not found: '+visible_map)
        vb('click',primary.group(1))
        wait("location.pathname.startsWith('/superadmin/products/') && location.pathname.endsWith('/edit')")
        result['manual_product_created_without_stock_mapping'] = True
        vb('click',ref('role','button','--name','Tambah Varian'))
        vb('click',ref('label','Kode stok API gudang'))
        wait("document.body.innerText.includes('PFT — PROPOLIS PROFIT') && !document.body.innerText.includes('QNC — JELLY GAMAT QNC')")
        result['used_code_hidden_on_variant_create'] = True
        vb('screenshot','-o',str(out/'available-code.png'),'--full-page')
        search = '[role="dialog"] input[placeholder="Ketik untuk mencari..."]'
        vb('fill',search,'QNC')
        wait("!document.body.innerText.includes('QNC — JELLY GAMAT QNC') && !document.body.innerText.includes('PFT — PROPOLIS PROFIT')")
        result['search_does_not_reoffer_used_code'] = True
        vb('fill',search,'');wait("document.body.innerText.includes('PFT — PROPOLIS PROFIT')")
        vb('click','[role="option"][data-value="PFT"]')
        vb('fill',ref('label','Nama varian'),'100 kapsul')
        vb('fill',ref('label','Harga dasar'),'125000')
        vb('fill',ref('label','Berat (gram)'),'100')
        (out/'variant-map.json').write_text(json.dumps(vb('map'),indent=2))
        primary = re.search(r'(@e\d+) \[button type="submit"\] "Buat"', vb('map')['result'])
        if not primary: raise RuntimeError('Variant submit not found')
        vb('click',primary.group(1))
        wait("!Array.from(document.querySelectorAll('[role=dialog]')).some(e=>e.getBoundingClientRect().height>0) && document.body.innerText.includes('100 kapsul')")
        with sqlite3.connect(ENV['WALATRA_BROWSER_DB']) as db:
            rows = db.execute('select id,external_product_code from product_variants order by id').fetchall()
            assert [row[1] for row in rows] == ['QNC','PFT'], rows
            variant_id = rows[-1][0]
            result['variant_id'] = variant_id
        result['variant_mapping_saved'] = True
        vb('click',ref('role','button','--name','Tambah Varian'))
        wait("document.body.innerText.includes('Semua kode API sudah digunakan')")
        result['all_codes_used_message'] = True
        vb('press','Escape')
        # Row edit should retain its own code although it is globally reserved.
        vb('click',ref('role','button','--name','Ubah'))
        vb('click',ref('label','Kode stok API gudang'))
        wait("document.body.innerText.includes('PFT — PROPOLIS PROFIT') && !document.body.innerText.includes('QNC — JELLY GAMAT QNC')")
        result['edit_retains_own_code'] = True
        vb('screenshot','-o',str(out/'edit-current-code.png'),'--full-page')
        vb('press','Escape');vb('press','Escape')
        vb('viewport','390','844');vb('reload');wait("document.readyState==='complete' && !!window.Livewire")
        wait('document.documentElement.scrollWidth<=innerWidth')
        vb('screenshot','-o',str(out/'mobile.png'),'--full-page')
        result['mobile_no_overflow'] = True
        result['passed'] = True
        print('Vibium warehouse product code dropdown: PASS',flush=True)
    except Exception:
        try:
            vb('screenshot','-o',str(out/'failure.png'),'--full-page')
            (out/'failure-page.json').write_text(json.dumps(vb('eval','document.body.innerText'),indent=2))
        except Exception: pass
        raise
    finally:
        vb('stop')
        (out/'results.json').write_text(json.dumps(result,indent=2))
        (out/'commands.json').write_text(json.dumps(commands,indent=2))

fixture.check_browser = check_codes
if '--output' not in sys.argv: sys.argv += ['--output','/tmp/walatra-product-codes-vibium']
if __name__ == '__main__': fixture.main(on_environment=lambda env:ENV.update(env))

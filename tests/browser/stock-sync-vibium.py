"""Verify the stock panel with Vibium and a real, isolated database queue worker."""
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
spec = importlib.util.spec_from_file_location('stock_fixture', ROOT/'tests/browser/catalog-sync.py')
fixture = importlib.util.module_from_spec(spec)
spec.loader.exec_module(fixture)
fixture.SETUP += r'''
for ($i=0;$i<12;$i++) {
    App\Models\Warehouse::create(['code'=>'WH-'.str_pad((string)$i,2,'0',STR_PAD_LEFT), 'realname'=>'Gudang uji '.$i,
    'codename'=>'WH'.$i,'initial'=>'W'.$i,'area_group'=>'pulaujawa','synced_at'=>now()]);
}
'''
fixture.ROUTER = fixture.ROUTER.replace("Http::fake(['*produk.list'", "Http::fake(['*gudang.stok.sisa' => Illuminate\\Support\\Facades\\Http::response(['error'=>'','data'=>['jumlah'=>498]]), '*produk.list'")
ENV = {}
WORKER = r'''<?php
$root=getenv('WALATRA_BROWSER_ROOT');require $root.'/vendor/autoload.php';
$app=require $root.'/bootstrap/app.php';$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(config('database.default')!=='sqlite' || config('database.connections.sqlite.database')!==getenv('WALATRA_BROWSER_DB')) throw new RuntimeException('Isolated DB required');
config(['cache.stores.file.path'=>getenv('WALATRA_BROWSER_TEMP').'/cache','services.warehouse_remaining_stock.enabled'=>true]);
Illuminate\Support\Facades\Http::preventStrayRequests();
Illuminate\Support\Facades\Http::fake(function () { usleep(300000);return Illuminate\Support\Facades\Http::response(['error'=>'','data'=>['jumlah'=>498]]);});
$exit=Illuminate\Support\Facades\Artisan::call('queue:work',['connection'=>'database','--queue'=>'default','--stop-when-empty'=>true,'--sleep'=>1,'--tries'=>3,'--timeout'=>60]);
echo Illuminate\Support\Facades\Artisan::output();exit($exit);
'''
# All fixture processes use the same temporary cache, queue database and mocked stock service.
fixture.ROUTER = fixture.ROUTER.replace("'services.product_directory.enabled' => true,", "'services.product_directory.enabled' => true, 'services.warehouse_remaining_stock.enabled' => true,")


def check_stock(base, out):
    session='stock-test-'+uuid.uuid4().hex[:12]
    events=[]
    worker=None
    def vb(*args):
        result=subprocess.run(['vibium','--json',*args],env={**os.environ,'VIBIUM_SESSION':session},text=True,capture_output=True,timeout=45)
        events.append({'command':args[0],'exit_code':result.returncode})
        if result.returncode: raise RuntimeError(result.stdout+result.stderr)
        try: return json.loads(result.stdout)
        except json.JSONDecodeError: return result.stdout.strip()
    def wait(expression): vb('wait','fn',expression,'--timeout','25s')
    def click(label):
        result=vb('find','role','button','--name',label)
        ref=re.search(r'@e\d+',str(result))
        if not ref: raise RuntimeError('Button not found: '+label+' '+str(result))
        vb('click',ref.group())
    result={'tool':'Vibium CLI','queue':'database with real worker','api':'mocked','passed':False}
    try:
        vb('start','--headless');vb('viewport','1280','900');vb('go',base+'/superadmin/login')
        wait("document.readyState==='complete' && !!window.Livewire")
        vb('fill','input[type=email]','catalog-browser@example.test');vb('fill','input[type=password]','Browser-test-2026');vb('click','button[type=submit]')
        wait("location.pathname==='/superadmin'")
        vb('go',base+'/superadmin/warehouse-stocks/warehouse-stock-snapshots')
        wait("document.readyState==='complete' && !!window.Livewire")
        (out/'initial-map.json').write_text(json.dumps(vb('map'),indent=2))
        vb('wait','text','Belum ada varian siap diperiksa')
        click('Sinkronisasi stok');click('Konfirmasi');vb('wait','text','Sinkronisasi belum dapat dijalankan')
        with sqlite3.connect(ENV['WALATRA_BROWSER_DB']) as db:
            assert db.execute('select count(*) from jobs').fetchone()[0]==0
        result['no_candidates_blocks_dispatch']=True
        click('Hubungkan kode varian');click('Konfirmasi');vb('wait','text','Pemetaan kode varian selesai')
        wait("document.body.innerText.includes('1 varian siap')")
        result['map_existing_product']=True
        click('Sinkronisasi stok');click('Konfirmasi');vb('wait','text','Sinkronisasi masuk antrean')
        wait("document.body.innerText.includes('Menunggu antrean')")
        vb('screenshot','-o',str(out/'queued.png'),'--full-page')
        result['queued_state_and_worker_guidance']=True
        worker_file=Path(ENV['WALATRA_BROWSER_TEMP'])/'worker.php';worker_file.write_text(WORKER)
        with (out/'worker.log').open('w') as log:
            worker=subprocess.Popen(['php',str(worker_file)],cwd=ROOT,env=ENV,stdout=log,stderr=log)
            # No reload: these changes must arrive through Livewire polling.
            wait("document.body.innerText.includes('12 dari 12 diperiksa') && document.body.innerText.includes('Selesai')")
            worker.wait(timeout=60)
            assert worker.returncode==0
        result['automatic_polling_after_worker']=True
        with sqlite3.connect(ENV['WALATRA_BROWSER_DB']) as db:
            row=db.execute('select status,checked,succeeded,failed,total from warehouse_stock_sync_runs order by id desc limit 1').fetchone()
            assert row==('completed',12,12,0,12),row
            assert db.execute('select count(*) from warehouse_product_stock_snapshots').fetchone()[0]==12
            assert db.execute('select count(*) from jobs').fetchone()[0]==0
            result['run']={'status':row[0],'checked':row[1],'succeeded':row[2],'failed':row[3],'total':row[4]}
        result['two_batches_completed']=True
        vb('screenshot','-o',str(out/'completed-desktop.png'),'--full-page')
        vb('viewport','390','844');vb('reload');vb('wait','text','12 dari 12 diperiksa')
        wait('document.documentElement.scrollWidth<=innerWidth')
        vb('screenshot','-o',str(out/'completed-mobile.png'),'--full-page')
        result['mobile_no_overflow']=True;result['passed']=True
        print('Vibium stock panel + real worker: PASS',flush=True)
    except Exception:
        try:
            vb('screenshot','-o',str(out/'failure.png'),'--full-page')
            (out/'failure-page.json').write_text(json.dumps(vb('eval','document.body.innerText'),indent=2))
        except Exception: pass
        raise
    finally:
        if worker and worker.poll() is None: worker.terminate();worker.wait(timeout=10)
        vb('stop')
        (out/'results.json').write_text(json.dumps(result,indent=2))
        (out/'commands.json').write_text(json.dumps(events,indent=2))

fixture.check_browser=check_stock
if '--output' not in sys.argv: sys.argv += ['--output','/tmp/walatra-stock-vibium']
if __name__=='__main__': fixture.main(queue_connection='database',on_environment=lambda env:ENV.update(env))

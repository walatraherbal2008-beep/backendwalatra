"""Exercise the isolated catalog fixture with Vibium CLI (no Playwright interactions)."""
import importlib.util
import json
import os
from pathlib import Path
import subprocess
import sys
import uuid

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location('catalog_fixture', ROOT/'tests/browser/catalog-sync.py')
fixture = importlib.util.module_from_spec(spec)
spec.loader.exec_module(fixture)


def check_vibium(base, out):
    session = 'catalog-test-'+uuid.uuid4().hex[:12]
    commands = []
    # Vibium v26.8.21 action commands honor VIBIUM_SESSION reliably;
    # passing --session before the action can incorrectly target the default session.
    def vb(*args):
        result = subprocess.run(['vibium', '--json', *args], env={**os.environ, 'VIBIUM_SESSION': session}, text=True, capture_output=True, timeout=45)
        commands.append({'command': args[0], 'exit_code': result.returncode})
        if result.returncode:
            raise RuntimeError('Vibium '+args[0]+': '+result.stdout+result.stderr)
        try:
            return json.loads(result.stdout)
        except json.JSONDecodeError:
            return result.stdout.strip()
    def wait(expression):
        return vb('wait', 'fn', expression, '--timeout', '15s')
    def install_error_capture():
        vb('eval', "window.__vibiumErrors=[]; window.addEventListener('error',e=>window.__vibiumErrors.push(e.message)); window.addEventListener('unhandledrejection',e=>window.__vibiumErrors.push(String(e.reason))); true")
    results = {'tool': 'Vibium CLI', 'session': session, 'api': 'mocked', 'database': 'temporary SQLite'}
    try:
        print('Starting Vibium', flush=True)
        results['version'] = subprocess.check_output(['vibium','version'],text=True).strip()
        print(vb('start', '--headless'), flush=True)
        vb('viewport', '1280', '900')
        vb('go', base+'/superadmin/login')
        wait("document.readyState==='complete' && !!window.Livewire && !!window.Alpine")
        (out/'login-map.json').write_text(json.dumps(vb('map'),indent=2))
        vb('fill', '@e1', 'catalog-browser@example.test')
        vb('fill', '@e2', 'Browser-test-2026')
        vb('click', '@e5')
        wait("location.pathname==='/superadmin'")
        results['login'] = True
        print('Login passed', flush=True)
        vb('go', base+'/superadmin/replace-catalog')
        wait("document.readyState==='complete' && !!window.Livewire")
        install_error_capture()
        vb('click', r'button[wire\:click="loadPreview"]')
        vb('wait', '#mapping-QNC', '--state', 'visible')
        wait("document.querySelector('#mapping-QNC').value!==''")
        results['preview_and_suggested_mapping'] = True
        (out/'desktop-map.json').write_text(json.dumps(vb('map'),indent=2))
        vb('screenshot', '-o', str(out/'desktop.png'), '--full-page')
        vb('click', r'button[wire\:click="replaceCatalog"]')
        vb('wait', '[role=alert]', '--state', 'visible')
        wait("document.querySelector('#mapping-QNC')!==null")
        results['empty_confirmation_blocks_reset'] = True
        vb('fill', '#catalog-confirmation', 'RESET DATA PENGUJIAN')
        vb('click', r'button[wire\:click="replaceCatalog"]')
        vb('wait', 'text', 'Katalog berhasil diganti')
        wait("document.querySelector('#mapping-QNC')===null")
        results['replacement'] = True
        print('Replacement passed', flush=True)
        vb('click', r'button[wire\:click="syncProducts"]')
        vb('wait', 'text', 'Sinkronisasi selesai')
        vb('wait', 'text', '0 produk baru sebagai draft')
        results['routine_sync_idempotent'] = True
        wait("window.__vibiumErrors.length===0")
        results['desktop_no_runtime_errors'] = True
        vb('viewport', '390', '844')
        vb('reload')
        wait("document.readyState==='complete' && !!window.Livewire")
        install_error_capture()
        vb('click', r'button[wire\:click="loadPreview"]')
        vb('wait', '#mapping-QNC', '--state', 'visible')
        wait("document.querySelector('dl dd').textContent.trim()==='2'")
        wait("document.documentElement.scrollWidth<=window.innerWidth")
        wait("window.__vibiumErrors.length===0")
        results['mobile_no_overflow'] = True
        results['two_products_after_repeat_sync'] = True
        results['mobile_no_runtime_errors'] = True
        vb('screenshot', '-o', str(out/'mobile.png'), '--full-page')
        (out/'mobile-map.json').write_text(json.dumps(vb('map'),indent=2))
        results['passed'] = True
        print('Vibium catalog checks passed',flush=True)
    except Exception:
        try:
            vb('screenshot','-o',str(out/'failure.png'),'--full-page')
            (out/'failure-page.json').write_text(json.dumps(vb('eval','document.body.innerText'),indent=2))
        except Exception:
            pass
        raise
    finally:
        try:
            vb('stop')
        finally:
            (out/'results.json').write_text(json.dumps(results,indent=2))
            (out/'commands.json').write_text(json.dumps(commands,indent=2))

fixture.check_browser=check_vibium
if '--output' not in sys.argv:
    sys.argv += ['--output','/tmp/walatra-vibium-evidence']
if __name__ == '__main__':
    fixture.main()

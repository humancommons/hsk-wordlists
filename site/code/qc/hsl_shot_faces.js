// hsl_* - promoted from var/ temp probes on 12-31 Ls-N5 housekeeping (reusable per-bus dual-viewport spot check).
const cp = require('child_process');
const fs = require('fs');
const OUT = 'a working output dir';
fs.mkdirSync(OUT, { recursive: true });
const CHROME = 'the local browser binary';
const PROF = 'a temp working dir';
const FACES = [['home', '/index.html'], ['changes', '/changes/index.html'], ['files', '/files/index.html']];
function shot(args) {
  return cp.spawnSync(CHROME, ['--headless=new', '--disable-gpu', '--no-sandbox', '--no-first-run', '--user-data-dir=' + PROF, '--timeout=25000', '--virtual-time-budget=6000', '--hide-scrollbars'].concat(args), { encoding: 'utf8', timeout: 120000 });
}
for (const [name, url] of FACES) {
  const dOut = OUT + '/' + name + '_1280.png';
  const mOut = OUT + '/' + name + '_390iframe.png';
  [dOut, mOut].forEach(p => { try { fs.unlinkSync(p); } catch (e) { } });
  const w = OUT + '/wrap_' + name + '.html';
  fs.writeFileSync(w, '<!doctype html><meta charset=utf-8><body style="margin:0;background:#333;display:flex;justify-content:center;padding:12px"><iframe src="http://127.0.0.1:8791' + url + '" style="width:390px;height:844px;border:0;background:#fff"></iframe></body>', 'utf8');
  const a = shot(['--window-size=1280,900', '--screenshot=' + dOut, 'http://127.0.0.1:8791' + url]);
  const b = shot(['--window-size=440,900', '--screenshot=' + mOut, 'file:///' + w.replace(/\\/g, '/')]);
  console.log(name, 'desk=' + (fs.existsSync(dOut) ? fs.statSync(dOut).size : 0), 'mob=' + (fs.existsSync(mOut) ? fs.statSync(mOut).size : 0));
}

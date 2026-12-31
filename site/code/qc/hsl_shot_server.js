// hsl_* - promoted from var/ temp probes on 12-31 Ls-N5 housekeeping (reusable per-bus dual-viewport spot check).
// standalone static server for release tree (runs detached so screenshots aren't blocked)
const fs = require('fs'), path = require('path'), http = require('http');
const ROOT = path.normalize('../release');
const MIME = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.xml': 'application/xml', '.svg': 'image/svg+xml', '.txt': 'text/plain; charset=utf-8', '.png': 'image/png', '.md': 'text/markdown; charset=utf-8' };
http.createServer((req, res) => {
  let u = decodeURIComponent(req.url.split('?')[0]);
  if (u.endsWith('/')) u += 'index.html';
  const f = path.normalize(path.join(ROOT, u.replace(/^\/+/, '')));
  if (!f.startsWith(ROOT) || !fs.existsSync(f) || fs.statSync(f).isDirectory()) { res.writeHead(404); res.end('nf'); return; }
  res.writeHead(200, { 'Content-Type': MIME[path.extname(f).toLowerCase()] || 'application/octet-stream' });
  res.end(fs.readFileSync(f));
}).listen(8791, '127.0.0.1', () => console.log('up'));

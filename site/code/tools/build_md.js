// build_md.js — hsklist markdown twins (ported from hsk G2 R2 制式, 12-25)
// Scans release/ for pages tagged rel=alternate type=text/markdown; generates the twin from VISIBLE body (main);
// self-proof: tagged == generated (mismatch = exit 1, 挂牌数=生成数).
// usage: node build_md.js [PKG_DIR]
const fs = require('fs');
const path = require('path');
const PKG = path.resolve(process.argv[2] || '../release');
const SITE = 'https://www.hsklist.com';

function walk(dir, out) {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    if (e.name.startsWith('.')) continue;
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else if (e.name === 'index.html') out.push(p);
  }
  return out;
}
function decodeEnt(s) {
  return s.replace(/&#x([0-9a-fA-F]+);/g, (_, h) => String.fromCodePoint(parseInt(h, 16)))
    .replace(/&#(\d+);/g, (_, d) => String.fromCodePoint(+d))
    .replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&').replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#39;/g, "'");
}
function inline(s) {
  return s
    .replace(/<a[^>]*href="([^"]*)"[^>]*>([\s\S]*?)<\/a>/gi, (_, h, x) => { const txt = raw(x); if (!txt.trim()) return ''; return '[' + txt.trim() + '](' + (/^https?:/.test(h) ? h : SITE + (h.startsWith('/') ? h : '/' + h)) + ')'; })
    .replace(/<(strong|b)[^>]*>([\s\S]*?)<\/\1>/gi, (_, __, x) => '**' + raw(x).trim() + '**')
    .replace(/<(em|i)[^>]*>([\s\S]*?)<\/\1>/gi, (_, __, x) => '*' + raw(x).trim() + '*')
    .replace(/<[^>]+>/g, '')
    .replace(/\s+/g, ' ');
}
function raw(s) { return decodeEnt(String(s)); }
function htmlToMd(html) {
  let t = html;
  const m = t.match(/<main[^>]*>([\s\S]*)<\/main>/i);
  if (m) t = m[1];
  t = t.replace(/<script[\s\S]*?<\/script>/gi, '').replace(/<style[\s\S]*?<\/style>/gi, '')
    .replace(/<svg[\s\S]*?<\/svg>/gi, '').replace(/<noscript[\s\S]*?<\/noscript>/gi, '')
    .replace(/<form[\s\S]*?<\/form>/gi, '').replace(/<button[\s\S]*?<\/button>/gi, '')
    .replace(/<!--[\s\S]*?-->/g, '');
  t = t.replace(/<table[^>]*>([\s\S]*?)<\/table>/gi, (_, tb) => {
    const rows = [...tb.matchAll(/<tr[^>]*>([\s\S]*?)<\/tr>/gi)].map(r =>
      [...r[1].matchAll(/<t([hd])([^>]*)>([\s\S]*?)<\/t\1>/gi)].map(c =>
        inline(c[3]).replace(/\|/g, '\\|').trim()));
    if (!rows.length) return '\n';
    let md = '\n| ' + rows[0].join(' | ') + ' |\n|' + rows[0].map(() => '---').join('|') + '|\n';
    for (let i = 1; i < rows.length; i++) md += '| ' + rows[i].join(' | ') + ' |\n';
    return md + '\n';
  });
  t = t.replace(/<(h[1-4])[^>]*>([\s\S]*?)<\/\1>/gi, (_, h, s) => '\n' + '#'.repeat(+h[1]) + ' ' + inline(s).trim() + '\n');
  t = t.replace(/<(p|blockquote)[^>]*>([\s\S]*?)<\/\1>/gi, (_, __, s) => '\n' + inline(s).trim() + '\n');
  t = t.replace(/<li[^>]*>([\s\S]*?)<\/li>/gi, (_, s) => '\n- ' + inline(s).trim());
  t = t.replace(/<(ul|ol|div|section|article|details|summary|dl|dt|dd|tr|figure|figcaption|nav|footer|header)[^>]*>/gi, '\n');
  t = t.replace(/<\/(ul|ol|div|section|article|details|summary|dl|dt|dd|tr|figure|figcaption|nav|footer|header)>/gi, '\n');
  t = inline(t);
  return t.split(/\n/).map(l => l.replace(/\s+/g, ' ').trim()).filter((l, i, a) => l !== '' || (i > 0 && a[i - 1] !== '')).join('\n').trim();
}

const files = walk(PKG, []);
let tagged = 0, made = 0, skipped = 0;
const problems = [];
for (const f of files) {
  const html = fs.readFileSync(f, 'utf8');
  const m = html.match(/<link rel="alternate" type="text\/markdown" href="([^"]+)"/);
  if (!m) { skipped++; continue; }
  tagged++;
  const relHref = decodeURIComponent(m[1]);
  const mdPath = path.join(PKG, relHref.replace(/^\//, ''));
  if (!mdPath.startsWith(PKG + path.sep)) { problems.push('escape ' + m[1]); continue; }
  const title = decodeEnt((html.match(/<title>([^<]*)<\/title>/) || [, ''])[1]);
  const lm = (html.match(/"dateModified":"([^"]+)"/) || html.match(/<meta property="article:modified_time" content="([^"]+)"/) || [, ''])[1];
  const body = htmlToMd(html);
  const srcUrl = relHref.replace(/index\.md$/, '');
  const doc = '# ' + title + '\n\n> Source: ' + SITE + srcUrl + (lm ? '\n> Last modified: ' + lm : '') + '\n\n' + body + '\n';
  const dir = path.dirname(mdPath);
  if (!fs.existsSync(dir)) fs.mkdirSync(dir, { recursive: true });
  fs.writeFileSync(mdPath, doc, 'utf8');
  if (fs.existsSync(mdPath) && fs.readFileSync(mdPath, 'utf8') === doc) made++; else problems.push('write ' + mdPath);
}
console.log('MD TWIN: pages-scanned=' + files.length + ' tagged=' + tagged + ' generated=' + made + ' untagged-skipped=' + skipped + (problems.length ? ' PROBLEMS=' + problems.slice(0, 5).join(';') : ''));
if (tagged !== made || problems.length) { console.log('MD-TWIN-FAIL'); process.exit(1); }

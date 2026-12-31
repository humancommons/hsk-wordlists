// promoted from var/hln3_gsc.js on 12-31 Ls-N5 (monthly GSC self-fetch; env-token only, SOCKS5:1080).
// HL-N3 GSC self-fetch for hsklist domain (ASCII only). Tokens live in env only, never printed.
const cp = require('child_process');
const fs = require('fs');
const PROXY = '(env HSK_PROXY)';

function curl(args) {
  const r = cp.spawnSync('curl.exe', ['-s', '-S', '-x', PROXY, '--max-time', '60'].concat(args), { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  if (r.error) throw r.error;
  return r.stdout || '';
}

// POST via stdin to keep secrets out of argv
function post(url, data, auth) {
  const args = ['-X', 'POST', '-H', 'Content-Type: application/json'];
  if (auth) args.push('-H', 'Authorization: Bearer ' + auth);
  args.push('--data-binary', '@-', url);
  const r = cp.spawnSync('curl.exe', ['-s', '-S', '-x', PROXY, '--max-time', '90'].concat(args), { input: data, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  return r.stdout || '';
}
function get(url, auth) {
  const args = ['-s', '-S', '-x', PROXY, '--max-time', '90', '-H', 'Authorization: Bearer ' + auth, url];
  const r = cp.spawnSync('curl.exe', args, { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
  return r.stdout || '';
}

function refresh() {
  const form = ['grant_type=refresh_token',
    'client_id=' + encodeURIComponent(process.env.GSC_CLIENT_ID || ''),
    'client_secret=' + encodeURIComponent(process.env.GSC_CLIENT_SECRET || ''),
    'refresh_token=' + encodeURIComponent(process.env.GSC_REFRESH_TOKEN || '')].join('&');
  const r = cp.spawnSync('curl.exe', ['-s', '-S', '-x', PROXY, '--max-time', '60', '-X', 'POST',
    '-H', 'Content-Type: application/x-www-form-urlencoded', '--data-binary', '@-',
    'https://oauth2.googleapis.com/token'], { input: form, encoding: 'utf8' });
  const j = JSON.parse((r.stdout || '{}'));
  if (!j.access_token) throw new Error('refresh_failed: ' + JSON.stringify({ error: j.error, desc: j.error_description }));
  return j.access_token;
}

const raw = { fetched_utc: new Date().toISOString() };
let tok = process.env.GSC_ACCESS_TOKEN || '';

// probe with existing access token; refresh once on 401
let sites = get('https://searchconsole.googleapis.com/webmasters/v3/sites', tok);
if (/"code":\s*401|"status":\s*401|"error":\s*"unauthorized"/i.test(sites)) {
  tok = refresh();
  sites = get('https://searchconsole.googleapis.com/webmasters/v3/sites', tok);
}
raw.sites = JSON.parse(sites);
const list = (raw.sites.siteEntry || []).map(s => s.siteUrl + ' :: ' + s.permissionLevel);
console.log('SITES(' + list.length + ')');
list.forEach(l => console.log('  ' + l));

const site = (raw.sites.siteEntry || []).map(s => s.siteUrl).find(u => /sc-domain:hsklist\.com$/i.test(u));
if (!site) { console.log('NO_HSKLIST_DOMAIN_PROPERTY'); process.exit(2); }
console.log('TARGET=' + site);
const enc = encodeURIComponent(site);
const END = process.argv[2] || '2026-12-29';
const START = process.argv[3] || '2026-12-02';

function q(dims, limit) {
  const body = JSON.stringify({ startDate: START, endDate: END, dimensions: dims, searchType: 'web', rowLimit: limit || 1000 });
  const out = post('https://searchconsole.googleapis.com/webmasters/v3/sites/' + enc + '/searchAnalytics/query', body, tok);
  try { return JSON.parse(out); } catch (e) { return { parse_error: true, head: out.slice(0, 300) }; }
}
raw.window = { start: START, end: END };
raw.byDate = q(['date'], 60);
raw.queries = q(['query'], 1000);
raw.pages = q(['page'], 1000);
raw.device = q(['device'], 20);

const rows = raw.queries.rows || [];
const pr = raw.pages.rows || [];
const db = raw.byDate.rows || [];
let ti = 0, tc = 0;
db.forEach(r => { ti += r.clicks; tc += r.impressions; });
console.log('DATE_ROWS=' + db.length + ' first=' + (db[0] && db[0].keys[0]) + ' last=' + (db[db.length - 1] && db[db.length - 1].keys[0]));
console.log('TOTALS_28d clicks=' + ti + ' impressions=' + tc);
console.log('TOP_QUERIES(25)');
rows.slice(0, 25).forEach(r => console.log('  ' + r.keys[0] + ' | imp ' + r.impressions + ' | clk ' + r.clicks + ' | pos ' + r.position.toFixed(2)));
console.log('TOP_PAGES(15)');
pr.slice(0, 15).forEach(r => console.log('  ' + r.keys[0] + ' | imp ' + r.impressions + ' | clk ' + r.clicks + ' | pos ' + r.position.toFixed(2)));
console.log('QUERY_ROWS=' + rows.length + ' PAGE_ROWS=' + pr.length);
fs.writeFileSync('../var/hln3_gsc_raw.json', JSON.stringify(raw, null, 1));
console.log('RAW_SAVED bytes=' + fs.statSync('../var/hln3_gsc_raw.json').size);

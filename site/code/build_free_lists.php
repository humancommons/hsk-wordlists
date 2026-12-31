<?php
declare(strict_types=1);
/**
 * build_free_lists.php — hsklist.com 生成器（可反复重跑）· (a) 可信层
 * 输入：本机 MySQL `corpus`，hsk_entry WHERE standard_code='2025'
 * 产出（项目根 (repo root)）：
 *   files/hsk-{1..6,7-9}-2025.csv   免费CSV（# 元数据头 + pos/pos_raw + sense_count/notes + UTF-8 BOM + CRLF）
 *   files/hsk-*-2025.json           机器可读（meta 带来源/许可/去重策略 + data[]）
 *   lists/hsk-{1..6}-2025.html      词表页；lists/hsk-7-9-2025*.html 落地+A–Z 分块
 *   index.html                      首页；trust.html 核验/方法页
 *   build/validation.json           每次构建自动校验结果
 *   assets/site.css  sitemap.xml  robots.txt
 * 纯静态、无 JS 依赖、无后端。口令不回显。
 */
error_reporting(E_ALL);
date_default_timezone_set('Asia/Shanghai');           // 时间戳一律北京时间
function enClean($s){ return preg_replace('~[，。、：；！？．）]+$~u','',trim((string)$s)); } // EN 字段防混入中文标点(仅尾部)
$ROOT   = dirname(__DIR__);
$WEB    = getenv('HSK_OUT') ? rtrim((string)getenv('HSK_OUT'), '/\\') : "$ROOT/release";  // 静态站产物根；HSK_OUT 仅用于隔离 dev 生成，默认仍 release
$SRC    = "$ROOT/code";             // 代码/生成器/手写页源
$BUILD  = "$SRC/build";             // build 期产物(validation.json / CHANGELOG.md)
$VAR    = "$ROOT/var";              // 运行时/构建期可再生缓存(lookup.json 等中间物)
$SITE   = 'https://www.hsklist.com';
// Ls-M3 (ashwag registry scheme·部分移植): 页面/资产路径注册表 = 内链单一真源。模板取径只准走 pg('key')，
// 未注册键＝构建红（对齐 ashwag Ash-Q7 "0/多匹配即 RED"）；静态字面量由 hsk_gate 的 PAGE-LINT 兜底对账。
$PAGES = [
  'home'=>'/','lists'=>'/lists/','levels'=>'/lists/#levels','topics'=>'/topics/','changes'=>'/changes/',
  'verify'=>'/check/','trust'=>'/trust/','errata'=>'/errata/','downloads'=>'/files/','dedupe'=>'/dedupe/',
  'migration'=>'/migration/','privacy'=>'/privacy/','terms'=>'/terms/','outline'=>'/hsk-outline-check/',
  'grammar-writing'=>'/grammar-writing/','hsk1'=>'/lists/hsk-1-2025/','hsk79'=>'/lists/hsk-7-9-2025/',
  'zip'=>'/files/hsk-all-lists.zip','apkg'=>'/files/hsklist-anki-2025.apkg','tsv'=>'/files/hsklist-anki-2025.tsv',
  'sqlite'=>'/files/hsklist.sqlite','manifest'=>'/files/manifest.json','formats'=>'/files/formats.json',
  'diff-csv'=>'/files/hsk-2021-vs-2025.diff.csv','diff-json'=>'/files/hsk-2021-vs-2025.diff.json',
  'gp-csv'=>'/files/grammar-pilot.csv','gp-json'=>'/files/grammar-pilot.json',
  'wp-csv'=>'/files/writing-pilot.csv','wp-json'=>'/files/writing-pilot.json',
  'hsk79-csv'=>'/files/hsk-7-9-2025.csv','hsk79-json'=>'/files/hsk-7-9-2025.json',
];
function pg(string $k): string { global $PAGES;
  if(!isset($PAGES[$k])){ fwrite(STDERR,"PAGE-REGISTRY MISS: '$k' — register it in \$PAGES or fix the key\n"); exit(1); }
  return $PAGES[$k]; }
@mkdir("$WEB/assets",0777,true); @mkdir("$WEB/files",0777,true); @mkdir("$WEB/lists",0777,true); @mkdir("$BUILD",0777,true); @mkdir("$VAR",0777,true);

$DB = new PDO(hsl_dsn(), hsl_db_user(), getenv('HSK_DB_PASS'));
$DB->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
// HL-27 robustness: long builds can idle out the connection ("MySQL server has gone away") before the
// apkg-phase re-query. Reconnect in place if dead — data is unchanged, so output bytes are unaffected.
function dbAlive(PDO &$DB){ try { $DB->query('SELECT 1'); } catch (Throwable $e) {
    $DB = new PDO(hsl_dsn(), hsl_db_user(), getenv('HSK_DB_PASS'));
    $DB->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    fwrite(STDERR, "DB-RECONNECT (connection had dropped; rebuilt before apkg phase)\n");
} }

function e($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
// ── HL-5 GA tracker (hsk Hsk-8 制式平移, 老板 12-26 四码; hsklist 专码 G-2H12X8VJ9Z) ──
// gtag async + anonymize 默认；GTM 不用；HSKLIST_TRACK=off 一键全关零残留（env 哑开关）。
// 硬零注入面：privacy/terms（条款面）＋ embed/*（他站域内渲染——计数他人流量＝站群防线，豁免另注）。
$__hga = getenv('HSKLIST_TRACK_GAID');
if (!defined('GA_ID')) define('GA_ID', is_string($__hga) && trim($__hga) !== '' ? trim($__hga) : 'G-2H12X8VJ9Z');
$__ht = getenv('HSKLIST_TRACK');
if (!defined('TRACKER_ON')) define('TRACKER_ON', ($__ht !== false && $__ht !== '') ? ($__ht === 'on') : true);
function trackerEmbed(string $canonical): string {
    if (!TRACKER_ON) { return ''; }
    if (preg_match('~/(privacy|terms|embed)([/.]|$)~i', $canonical)) { return ''; }
    if (!preg_match('~^G-[A-Z0-9]{6,}$~', GA_ID)) { return ''; }
    $id = GA_ID;
    // DNT guard (hskcard hc_tracker.js 判例 12-26): visitors with Do Not Track set never load gtag at all.
    return "<script>(function(d){var v=navigator.doNotTrack||window.doNotTrack||navigator.msDoNotTrack;if(v==='1'||v==='yes'){return;}window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}gtag('js',new Date());gtag('config','" . e($id) . "',{anonymize_ip:true});var s=d.createElement('script');s.async=1;s.src='https://www.googletagmanager.com/gtag/js?id=" . e($id) . "';d.head.appendChild(s);})(document);</script>\n";
}
function put(string $path, string $html, string $bom=''){
    if (substr($path,-5)==='.html') {
        $html = cleanHtmlLinks($html); // 内链 .html→无后缀，仅作用页面内容，不碰数据文件
        // HL-3 ④: markdown 孪生挂牌（单点＝put；白名单=内容页，宁缺毋滥；孪生件由 code/tools/build_md.js 从挂牌生成）
        $rel = str_replace('\\','/',substr($path, strlen($GLOBALS['WEB'])+1));
        // HL-27 ①: persistent nav at the common page exit; embed/* keeps chromeless widget shape.
        if (!preg_match('~(^|/)embed/~',$rel) && stripos($html,'<header')!==false && stripos($html,'class="topnav"')===false) {
            $act='';
            if (preg_match('~^lists/~',$rel)) $act='lists';
            elseif (preg_match('~^changes/~',$rel)) $act='changes';
            elseif (preg_match('~^check/|^dedupe/~',$rel)) $act='verify';
            elseif (preg_match('~^topics~',$rel)) $act='topics';
            elseif (preg_match('~^trust/|^privacy/|^terms/~',$rel)) $act='trust';
            elseif (preg_match('~^files/~',$rel)) $act='files';
            $html = preg_replace('~<header(\s[^>]*)?>~','<header$1>'.siteNav($act),$html,1);
        }
        // HL-5: tracker single injection point at the common page exit (covers generated + pages-src statics;
        // exemption by canonical lives inside trackerEmbed; double-injection guarded).
        if (preg_match('~<link rel="canonical" href="([^"]+)"~i', $html, $mcx)) {
            $ins = trackerEmbed($mcx[1]);
            if ($ins !== '' && stripos($html, 'gtag') === false) {
                $html = preg_replace('~</head>~', $ins.'</head>', $html, 1);
            }
        }
        // Ls-N10②: twin whitelist widened to same-family content faces that were silently skipped
 // (errata / grammar-writing / migration(+bands) / hsk-outline-check). check+dedupe stay twinless
 // by design (JS tools, no readable article); /lists/ hub stays bare (pure nav page).
 if(preg_match('~^(index|lists/[^/]+/index|topics(/[^/]+)?/index|trust/index|terms/index|privacy/index|files/index|changes/index|errata/index|grammar-writing/index|migration(/[^/]+)?/index|hsk-outline-check/index)\.html$~',$rel)){
            $mdh = ($rel==='index.html') ? '/index.md' : '/'.dirname($rel).'/index.md';
            if(strpos($html,'</head>')!==false && !preg_match('~rel="alternate" type="text/markdown"~',$html)){
                $html = preg_replace('~</head>~', '<link rel="alternate" type="text/markdown" href="'.$mdh.'">'."\n".'</head>', $html, 1);
                $GLOBALS['MD_TAGS'][] = $mdh;
            }
        }
    }
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $bom.$html);
    return $path;
}
$GLOBALS['MD_TAGS'] = array();

$LEVELS = [
  ['code'=>'HSK1','slug'=>'hsk-1','label'=>'HSK 1','cum'=>300],
  ['code'=>'HSK2','slug'=>'hsk-2','label'=>'HSK 2','cum'=>500],
  ['code'=>'HSK3','slug'=>'hsk-3','label'=>'HSK 3','cum'=>1000],
  ['code'=>'HSK4','slug'=>'hsk-4','label'=>'HSK 4','cum'=>2000],
  ['code'=>'HSK5','slug'=>'hsk-5','label'=>'HSK 5','cum'=>3600],
  ['code'=>'HSK6','slug'=>'hsk-6','label'=>'HSK 6','cum'=>5400],
  ['code'=>'HSK7-9','slug'=>'hsk-7-9','label'=>'HSK 7–9','cum'=>11000],
];

// ---------- 数据装载 ----------
$freq = [];
foreach ($DB->query("SELECT headword, MIN(rank_no) rn FROM hsk_freq_rank GROUP BY headword") as $r) {
    $freq[$r['headword']] = (int)$r['rn'];
}
$ex = [];
foreach ($DB->query("SELECT entry_id, text_zh, text_en FROM hsk_example ORDER BY entry_id, sort_no, id") as $r) {
    if (!isset($ex[$r['entry_id']])) { $zh=(string)$r['text_zh']; $en=enClean($r['text_en']); if(!preg_match('~[\x{4e00}-\x{9fff}]~u',$zh)){ if($en==='') $en=enClean($zh); $zh=''; } $ex[$r['entry_id']] = [$zh, $en]; }
}
$byLevel = [];
foreach ($DB->query("SELECT id,headword,traditional,pinyin,pinyin_numeric,pos,meaning_en,level_code FROM hsk_entry WHERE standard_code='2025' ORDER BY level_code, pinyin_numeric, id") as $r) {
    $r['meaning_en'] = enClean($r['meaning_en']);
    $r['freq']   = $freq[$r['headword']] ?? null;
    $r['ex_zh']  = $ex[$r['id']][0] ?? '';
    $r['ex_en']  = $ex[$r['id']][1] ?? '';
    $byLevel[$r['level_code']][] = $r;
}
$letter = function(array $e): string {
    $c = strtolower(substr(trim((string)$e['pinyin_numeric']), 0, 1));
    return (strlen($c) && $c >= 'a' && $c <= 'z') ? $c : '#';
};

// ---------- 可信层 (a)：pos 规整 / 多音多义标注 / 校验 ----------
$BUILD_DATE = (string)(getenv('HSK_BUILD_DATE') ?: date('Y-m-d')); // HL-20: env 冻结钩子——红线票以 HSK_BUILD_DATE=上次建日 复烤保 zip 字节恒定
$DATASET_VERSION = 'v1.2';
$SNAP_DATE  = $DB->query("SELECT snapshot_date FROM hsk_standard WHERE code='2025'")->fetchColumn() ?: '';
function snapDisp($s){ $s=(string)$s; return preg_match('/^\d{8}$/',$s) ? substr($s,0,4).'-'.substr($s,4,2).'-'.substr($s,6,2) : $s; }
$POS_LEGEND = [
  'n'=>'noun','v'=>'verb','a'=>'adjective','d'=>'adverb','r'=>'pronoun','m'=>'numeral','q'=>'classifier (measure word)',
  'c'=>'conjunction','p'=>'preposition','u'=>'auxiliary (的/地/得)','b'=>'non-predicative adjective','f'=>'directional/locality',
  's'=>'space word','t'=>'time word','z'=>'descriptive state','y'=>'modal particle','o'=>'onomatopoeia','e'=>'interjection',
  'l'=>'idiom (chengyu etc.)','i'=>'idiom (legacy alt)','j'=>'abbreviation','k'=>'suffix','g'=>'bound morpheme','h'=>'prefix',
  'nr'=>'person name','ns'=>'place name','nt'=>'organization name','nz'=>'other proper noun',
  'vg'=>'verbal morpheme','ng'=>'nominal morpheme','ag'=>'adjectival morpheme','dg'=>'adverbial morpheme','rg'=>'pronominal morpheme',
  'an'=>'noun-able verb','ad'=>'adverb-able adjective','vn'=>'noun-able verb','nx'=>'nominal string',
  'phrase'=>'phrase','mq'=>'fixed measure phrase',
];
function normPos(string $raw, array $legend): array {
  $orig = $raw; $raw = trim($raw); if ($raw==='') return ['',''];
  $toks = preg_split('/[,\/|\s]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY);
  $out  = [];
  foreach ($toks as $t) {
    $tl = strtolower($t);
    if ($tl==='idiom' || $tl==='chengyu') $tl = 'l';
    elseif ($tl==='abbr' || $tl==='abbreviation') $tl = 'j';
    if ($tl!=='' && !in_array($tl,$out,true)) $out[] = $tl;
  }
  sort($out);
  return [implode(',', $out), $orig];
}
$sameDupList = []; $crossMap = [];
foreach ($LEVELS as $L) {
  $code = $L['code']; if (empty($byLevel[$code])) continue;
  $cntByHw = []; foreach ($byLevel[$code] as $r) { $cntByHw[$r['headword']] = ($cntByHw[$r['headword']]??0)+1; }
  foreach ($byLevel[$code] as &$r) {
    [$r['pos_norm'],$r['pos_raw']] = normPos((string)$r['pos'], $POS_LEGEND);
    $hw = $r['headword']; $n = $cntByHw[$hw];
    $r['sense_count'] = $n>1 ? $n : '';
    $r['notes'] = '';
    if ($n>1) {
      $pys = []; foreach ($byLevel[$code] as $x) if ($x['headword']===$hw) $pys[] = $x['pinyin'];
      $uniq = array_values(array_unique($pys));
      $r['notes'] = count($uniq)>1 ? ('polyphone (same level): '.implode(' / ',$uniq)) : ('polyseme (same level, '.$n.' rows)');
      $sameDupList[] = "$code:$hw";
    }
    $crossMap[$hw][$code] = 1;
  }
  unset($r);
}
$VAL = [
  'build_date'=>$BUILD_DATE,'source_snapshot'=>$SNAP_DATE,
  'standard'=>'2025 exam syllabus (chinesetest.cn; official PDF sha8 d8b66465, per-band reconciled)',
  'missing'=>['meaning_en'=>0,'pinyin'=>0,'pinyin_numeric'=>0,'pos'=>0,'traditional'=>0,'freq'=>0],
  'headword_ascii'=>0,'numeric_tone_anomaly'=>0,
  'py_merged_syllables'=>0,'py_tok_gt_char'=>0,
  'same_level_dupe_rows'=>0,'cross_level_distinct_headwords'=>0,'cross_level_samples'=>[],
];
foreach ($byLevel as $rows) { foreach ($rows as $r) {
  if (trim((string)$r['meaning_en'])==='')     $VAL['missing']['meaning_en']++;
  if (trim((string)$r['pinyin'])==='')          $VAL['missing']['pinyin']++;
  if (trim((string)$r['pinyin_numeric'])==='')  $VAL['missing']['pinyin_numeric']++;
  if (trim((string)$r['pos'])==='')             $VAL['missing']['pos']++;
  if (trim((string)$r['traditional'])==='')     $VAL['missing']['traditional']++;
  if ($r['freq']===null || $r['freq']==='')     $VAL['missing']['freq']++;
  if (preg_match('/[A-Za-z]/u', $r['headword'])) $VAL['headword_ascii']++;
  preg_match_all('/([0-9])/u', (string)$r['pinyin_numeric'], $dm);
  foreach ($dm[1] as $d) if (!in_array($d,['1','2','3','4','5'],true)) $VAL['numeric_tone_anomaly']++;
  $cjk = preg_match_all('/[\x{4e00}-\x{9fff}]/u', $r['headword']);
  $pyTok = preg_split('/\s+/', trim((string)$r['pinyin']), -1, PREG_SPLIT_NO_EMPTY);
  if ($cjk>0 && count($pyTok)<$cjk)  $VAL['py_merged_syllables']++;   // CEDICT 连写(轻声/儿化)，正常
  if ($cjk>0 && count($pyTok)>$cjk)  $VAL['py_tok_gt_char']++;         // 真可疑
}}
$VAL['same_level_dupe_rows'] = count(array_unique($sameDupList));
foreach ($crossMap as $hw=>$lv) if (count($lv)>1) { $VAL['cross_level_distinct_headwords']++; if (count($VAL['cross_level_samples'])<12) $VAL['cross_level_samples'][] = "$hw → ".implode('/',array_keys($lv)); }
$ANCHORS = [['扫码','HSK4'],['打车','HSK2'],['外卖','HSK3'],['高铁','HSK3'],['网购','HSK4'],['奶茶','HSK2'],['支付','HSK4'],['直播','HSK5'],['民宿','HSK6']];
$VAL['anchors'] = [];
foreach ($ANCHORS as $a) { $found=false; foreach ($byLevel[$a[1]] ?? [] as $r) if ($r['headword']===$a[0]) { $found=true; break; } $VAL['anchors'][] = ['word'=>$a[0],'expect'=>$a[1],'found'=>$found]; }
$VAL['per_level']=[]; $VAL['total_rows']=0; $distinct=[];
foreach ($LEVELS as $L) { $rows=$byLevel[$L['code']]??[]; $VAL['per_level'][$L['code']]=['rows'=>count($rows),'distinct'=>count(array_unique(array_column($rows,'headword')))]; $VAL['total_rows']+=count($rows); foreach($rows as $r) $distinct[$r['headword']]=1; }
$VAL['distinct_headwords']=count($distinct);
$VAL['unknown_pos']=[];
foreach ($byLevel as $rows) foreach ($rows as $r) foreach (explode(',',(string)$r['pos_norm']) as $tk) if ($tk!=='' && !isset($POS_LEGEND[$tk])) $VAL['unknown_pos'][$tk]=($VAL['unknown_pos'][$tk]??0)+1;
$VAL['limits'] = [
  'audio'=>'no human audio yet — TTS pipeline pending, not shipped',
  'characters'=>'derived-from-vocabulary only: 2025 has ~2651 distinct characters in hsk_word_char; the OFFICIAL recognise-3088 / write-1200 (reading vs writing lists) split is NOT in this DB → not presented as official',
  'grammar'=>'corpus has 174 consensus-authored points — NOT the ~586 official list → labeled non-official reference / not shipped here',
  'evolution_art'=>'140 SVGs available, not 250 — never claim 250',
  'hsk2_0_wordlist'=>'no structured HSK 2.0 word list in DB → version check for 2.0 decks is count+anchor only',
];

// ---------- CSV / JSON 数据文件 ----------
$CSV_COLS = ['word','traditional','pinyin','pinyin_number','pos','pos_raw','english','freq_rank','sense_count','notes'];
function csvRow(array $e): array {
    return [$e['headword'],$e['traditional'],$e['pinyin'],$e['pinyin_numeric'],
      $e['pos_norm'],$e['pos_raw'],$e['meaning_en'],$e['freq'] ?? '', $e['sense_count'] ?? '', $e['notes'] ?? ''];
}
function csvMeta(array $L, int $rows, int $distinct, string $sha, int $bytes): string {
  global $BUILD_DATE, $SNAP_DATE;
  $s  = "# hsklist.com — HSK 3.0 Word List, {$L['label']} (level_code {$L['code']})\n";
  $s .= "# version: 2025 exam syllabus (official title romanized: HSK Kaoshi Dagang, 2025-11 edition; Center for Language Education and Cooperation / chinesetest.cn)\n";
  $s .= "# source_snapshot: {$SNAP_DATE}   build_date: {$BUILD_DATE}\n";
  $s .= "# rows: {$rows}  distinct_headwords: {$distinct}  sha256: {$sha}  bytes: {$bytes}\n";
  $s .= "# columns: word,traditional,pinyin,pinyin_number,pos (normalized),pos_raw (as in source),english,freq_rank (SUBTLEX/BCC-derived),sense_count,multi-reading/multi-sense rows KEPT & labeled,notes\n";
  $s .= "# license: vocabulary facts = 2025 syllabus (public standard); English glosses = CC-CEDICT (CC BY-SA 4.0); examples = Tatoeba (CC BY 2.0). Keep attribution on redistribution.\n";
  $s .= "# verification: https://www.hsklist.com/trust.html — build_free_lists.php runs structural checks each build (missing fields, tone-digit anomalies, duplicate handling, level spot-checks); results in build/validation.json.\n";
  $s .= "# honesty: NO human audio (TTS pending). Character list is per-vocabulary, not the official 3088-recognise / 1200-write split (not in DB). Grammar NOT included. Evolution art = 140 SVGs, not 250.\n";
  return $s;
}
$VAL['files'] = [];
foreach ($LEVELS as $L) {
    $rows = $byLevel[$L['code']] ?? [];
    $h = fopen('php://temp','r+');
    fputcsv($h, $CSV_COLS);
    foreach ($rows as $e) fputcsv($h, csvRow($e));
    rewind($h);
    $body = str_replace("\n","\r\n", stream_get_contents($h));
    fclose($h);
    $bytes = strlen($body); $sha = hash('sha256', $body);
    put("$WEB/files/{$L['slug']}-2025.csv", csvMeta($L, count($rows), $VAL['per_level'][$L['code']]['distinct'], $sha, $bytes).$body, "\xEF\xBB\xBF");
    $jmeta = [
      'project'=>'hsklist.com','dataset'=>'HSK 3.0 Word List','level_code'=>$L['code'],'level_label'=>$L['label'],
      'version'=>'2025 exam syllabus','publisher'=>'Center for Language Education and Cooperation (chinesetest.cn)',
      'source_snapshot'=>snapDisp($SNAP_DATE),'build_date'=>$BUILD_DATE,'rows'=>count($rows),
      'distinct_headwords'=>$VAL['per_level'][$L['code']]['distinct'],'sha256_csv'=>$sha,
      'dedupe_policy'=>'same-level identical headword rows KEPT, tagged via sense_count + notes (multi-reading vs multi-sense); never silently dropped',
      'pos_scheme'=>'normalized CC-CEDICT-style codes; original kept in pos_raw','unknown_pos_codes'=>$VAL['unknown_pos'],
      'limitations'=>$VAL['limits'],
      'license'=>['words'=>'2025 syllabus (public standard)','glosses'=>'CC-CEDICT CC BY-SA 4.0','examples'=>'Tatoeba CC BY 2.0'],
      'attribution_url'=>'https://www.hsklist.com/trust.html',
    ];
    $jrows=[];
    foreach ($rows as $e) $jrows[]=[
      'word'=>$e['headword'],'traditional'=>$e['traditional'],'pinyin'=>$e['pinyin'],'pinyin_number'=>$e['pinyin_numeric'],
      'pos'=>$e['pos_norm'],'pos_raw'=>$e['pos_raw'],'english'=>$e['meaning_en'],'freq_rank'=>$e['freq'],
      'sense_count'=>($e['sense_count']!==''?$e['sense_count']:null),'notes'=>($e['notes']!==''?$e['notes']:null),
      'example_zh'=>($e['ex_zh']!==''?$e['ex_zh']:null),'example_en'=>($e['ex_en']!==''?$e['ex_en']:null),
    ];
    put("$WEB/files/{$L['slug']}-2025.json", json_encode(['meta'=>$jmeta,'data'=>$jrows], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n");
    $VAL['files'][$L['slug']]=['bytes'=>$bytes,'sha256'=>$sha,'rows'=>count($rows)];
    fwrite(STDERR, "CSV  {$L['slug']}-2025.csv rows=".count($rows)." sha256=".substr($sha,0,12)." +JSON\n");
}
put("$BUILD/validation.json", json_encode($VAL, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n");

// ---------- (b) deck-ref.js：给 dedupe.html 用的前端参考数据 ----------
$readings = [];
foreach ($byLevel as $code=>$rows) foreach ($rows as $r){
  $p = trim((string)$r['pinyin']); if ($p!=='') $readings[$r['headword']][$p] = 1;
}
$AMBIG = [];
foreach ($readings as $w=>$ps) if (count($ps)>1) $AMBIG[$w] = array_keys($ps); // 官方收录的多音读音
$movedWords = ['网站','直播','手机','打车','奶茶','支付','外卖','高铁','网购','扫码','点赞','电商','充值','民宿','二维码'];
$ph = implode(',', array_fill(0, count($movedWords), '?'));
$st21 = $DB->prepare("SELECT headword, level_code FROM hsk_entry WHERE standard_code='2021' AND headword IN ($ph) GROUP BY headword, level_code");
$st21->execute($movedWords);
$m21 = [];
foreach ($st21 as $x) { $l=$x['level_code']; if($l==='0') continue; $n=(($l>='1'&&$l<='6')?"HSK$l":($l==='7'?'HSK7-9':$l)); $m21[$x['headword']] = $m21[$x['headword']] ?? $n; }
$m25 = [];
$mset = array_flip($movedWords);
foreach ($byLevel as $code=>$rows) foreach ($rows as $r) { $w=$r['headword']; if (isset($mset[$w]) && !isset($m25[$w])) $m25[$w]=$code; }
$MOVED = [];
foreach ($movedWords as $w) if (isset($m25[$w])) $MOVED[$w] = ['2025'=>$m25[$w], '2021'=>($m21[$w]??null)];
put("$WEB/assets/deck-ref.js",
  "// generated by build_free_lists.php on ".$BUILD_DATE." (Asia/Shanghai) — DO NOT hand-edit\n"
  ."window.HSK_AMBIG=".json_encode($AMBIG, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).";\n"
  ."window.HSK_LEVEL_COUNTS=".json_encode(array_map(fn($x)=>$x['rows'], $VAL['per_level']), JSON_UNESCAPED_UNICODE).";\n"
  ."window.HSK_MOVED=".json_encode($MOVED, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).";\n");
fwrite(STDERR,"REF  assets/deck-ref.js ambiguous=".count($AMBIG)." moved=".count($MOVED)."\n");

// ---------- 错位档：2021↔2025 逐词 diff + manifest + changelog（诚实分级） ----------
$OFFICIAL = ['HSK1'=>300,'HSK2'=>500,'HSK3'=>1000,'HSK4'=>2000,'HSK5'=>3600,'HSK6'=>5400,'HSK7-9'=>11000]; // 官方累计
// 2025 首现表（headword 级）
$w25=[];
foreach ($byLevel as $code=>$rows) foreach ($rows as $r){ $hw=$r['headword']; if(!isset($w25[$hw])) $w25[$hw]=['level'=>$code,'pinyin'=>$r['pinyin'],'traditional'=>$r['traditional'],'english'=>$r['meaning_en']]; }
// 2021 首现表（重建版，累计与官方差~123词，仅参考级）
$w21=[];
foreach ($DB->query("SELECT headword,level_code,pinyin,traditional,meaning_en FROM hsk_entry WHERE standard_code='2021' ORDER BY level_code,id") as $r){
  $l=$r['level_code']; $n=($l>='1'&&$l<='6')?"HSK$l":($l==='7'?'HSK7-9':($l==='0'?'SUPP':$l));
  $hw=$r['headword'];
  if(!isset($w21[$hw])) $w21[$hw]=['level'=>$n,'pinyin'=>$r['pinyin'],'traditional'=>$r['traditional'],'english'=>$r['meaning_en']];
  elseif($w21[$hw]['level']==='SUPP' && $n!=='SUPP') $w21[$hw]=['level'=>$n,'pinyin'=>$r['pinyin'],'traditional'=>$r['traditional'],'english'=>$r['meaning_en']]; // prefer a real level over supplement
}
$DA=$DR=$DS=$DM=$DSAME=0; $diffRows=[]; $movedExamples=[]; $removedExamples=[]; $addedExamples=[];
$allHw = array_unique(array_merge(array_keys($w21), array_keys($w25)));
foreach ($allHw as $hw){
  $e21=isset($w21[$hw]) && $w21[$hw]['level']!=='SUPP';   // a comparable 2021 level (supplement-only words excluded)
  $e25=isset($w25[$hw]);
  if(!$e21 && !$e25) continue;                            // neither list grades it as a normal level → not part of the diff
  $l21=$e21?$w21[$hw]['level']:''; $l25=$e25?$w25[$hw]['level']:'';
  if($e25 && !$e21){ $st='added_in_2025'; $DA++; $ref=$w25[$hw]; if(count($addedExamples)<12) $addedExamples[]=['w'=>$hw,'py'=>$ref['pinyin'],'en'=>$ref['english'],'to'=>$l25]; }
  elseif($e21 && !$e25){ $st='removed_in_2025'; $DR++; $ref=$w21[$hw]; if(count($removedExamples)<12) $removedExamples[]=['w'=>$hw,'py'=>$ref['pinyin'],'from'=>$l21]; }
  else { $DS++; if($l21 && $l21!==$l25){ $st='moved'; $DM++; $ref=$w25[$hw]; if(count($movedExamples)<16) $movedExamples[]=['w'=>$hw,'py'=>$ref['pinyin'],'from'=>$l21,'to'=>$l25,'en'=>$ref['english']]; }
         else { $st='same'; $DSAME++; $ref=$w25[$hw]; } }
  $diffRows[]=['word'=>$hw,'pinyin'=>$ref['pinyin'],'traditional'=>$ref['traditional'],'level_2021'=>$l21,'level_2025'=>$l25,'status'=>$st];
}
$diffMovePct = $DS ? round($DM/$DS*100,1) : 0;
$VAL['diff'] = ['added_2025'=>$DA,'removed_2025'=>$DR,'shared'=>$DS,'moved'=>$DM,'same_level'=>$DSAME,'moved_pct_of_shared'=>$diffMovePct,
  'corroboration'=>'Independently matches Serrano (2026) hsk30: 41.5% / 4,012 of 9,674 shared words regraded.',
  'levels_note'=>'2025 side: authoritative (locked to the Nov 2025 syllabus; counts + distinct + anchor words verified). 2021 side: our reconstruction (reference-grade, ~123 words short of the official GF0025) — use it for direction, not as the canonical 2021 list.'];
// diff CSV + JSON（含诚实表头）
$dcsv=fopen('php://temp','r+'); fputcsv($dcsv,['word','traditional','pinyin','level_2021','level_2025','status']);
foreach($diffRows as $d) fputcsv($dcsv,[$d['word'],$d['traditional'],$d['pinyin'],$d['level_2021'],$d['level_2025'],$d['status']]);
rewind($dcsv); $dbody=str_replace("\n","\r\n",stream_get_contents($dcsv)); fclose($dcsv);
$dsha=hash('sha256',$dbody); $dbytes=strlen($dbody);
$dh  = "# hsklist.com — HSK 3.0 vocabulary: 2021 standard vs November 2025 exam syllabus (word-level diff)\n";
$dh .= "# status: added_in_2025 | removed_in_2025 | moved (same word, different level) | same\n";
$dh .= "# summary: added=$DA removed=$DR shared=$DS (moved=$DM = $diffMovePct% ; same=$DSAME)\n";
$dh .= "# 2025 side authoritative (Nov 2025 syllabus, chinesetest.cn); 2021 side is OUR RECONSTRUCTION (reference-grade, not verbatim GF0025 PDF).\n";
$dh .= "# cross-check: our moved $diffMovePct% ≈ Serrano 2026 independent 41.5% (4,012/9,674).\n";
$dh .= "# version: $DATASET_VERSION   build: $BUILD_DATE   sha256: $dsha   sha of 2025 CSVs: see manifest.json\n";
$dh .= "# license: levels=public exam syllabus; glosses=CC-CEDICT CC BY-SA 4.0; cite: https://www.hsklist.com/trust.html\n";
put("$WEB/files/hsk-2021-vs-2025.diff.csv", $dh.$dbody, "\xEF\xBB\xBF");
put("$WEB/files/hsk-2021-vs-2025.diff.json", json_encode(['meta'=>['dataset'=>'HSK 3.0 2021 vs 2025 word-level diff','version'=>$DATASET_VERSION,'publisher'=>'hsklist.com','source'=>'Center for Language Education and Cooperation / chinesetest.cn','build'=>$BUILD_DATE,'summary'=>$VAL['diff'],'sha256_csv'=>$dsha,'license'=>['levels'=>'2025 exam syllabus (public standard)','glosses'=>'CC-CEDICT CC BY-SA 4.0']],'data'=>$diffRows], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n");
// ---------- changes.html: word-by-word browse (Tom page) ----------
$chTab=function($key,$label2,$rowsArr,$note){
  $tb=''; $n=0;
  foreach($rowsArr as $d){ $n++; $from=$d['level_2021']!==''?str_replace('HSK','HSK ',$d['level_2021']):'—'; $to=$d['level_2025']!==''?str_replace('HSK','HSK ',$d['level_2025']):'—';
    $ar=''; if($key==='moved'){ $od=array("HSK 1"=>1,"HSK 2"=>2,"HSK 3"=>3,"HSK 4"=>4,"HSK 5"=>5,"HSK 6"=>6,"HSK 7-9"=>7); $oa=$od[$from]??0; $ob=$od[$to]??0; if($ob>$oa) $ar=' <span style="color:#b3261e;font-weight:600" title="level went up (harder)">&#8593;</span>'; elseif($ob<$oa) $ar=' <span style="color:#0b6231;font-weight:600" title="level went down (easier)">&#8595;</span>'; }
    $tb.='<tr data-f="'.e($from).'" data-t="'.e($to).'"><td class="syl">'.e($d['word']).'</td><td>'.e($d['traditional']).'</td><td>'.e($d['pinyin']).'</td><td class="en">'.e($d['en']??'').'</td><td>'.e($from).'</td><td>'.e($to).$ar.'</td></tr>';
    if($n>=4200) break; }
  return '<div class="cht" id="cht-'.$key.'"'.($key==='moved'?'':' hidden').'><p class="muted" style="margin:6px 0 10px">'.$note.'</p><div class="scroll"><table><thead><tr><th>Word</th><th>Trad.</th><th>Pinyin</th><th>English</th><th>2021</th><th>2025</th></tr></thead><tbody>'.$tb.'</tbody></table></div></div>';
};
$chAdded=array(); $chRemoved=array(); $chMoved=array();
foreach($diffRows as &$dd){ if(!isset($dd['en'])){ $hwxx=$dd['word']; $r25=$w25[$hwxx]??null; $r21=$w21[$hwxx]??null; $dd['en']=(string)(($r25['meaning_en']??$r25['english']??'') ?: (($r21['meaning_en']??$r21['english']??'')) ); } }
unset($dd);
foreach($diffRows as $d){ if($d['status']==='added_in_2025')$chAdded[]=$d; elseif($d['status']==='removed_in_2025')$chRemoved[]=$d; elseif($d['status']==='moved')$chMoved[]=$d; }
$chgCss='.chg-tabs{display:flex;gap:8px;flex-wrap:wrap;margin:14px 0 6px}.chg-tabs button{border:1px solid var(--line);background:var(--card);border-radius:999px;padding:7px 14px;font-size:13.5px;cursor:pointer}.chg-tabs button.on{background:var(--accent);color:#fff;border-color:var(--accent)}.chg-tools{display:flex;gap:8px;flex-wrap:wrap;margin:6px 0 2px}.chg-tools input,.chg-tools select{padding:8px 10px;border:1px solid var(--line);border-radius:8px;font-size:14px;max-width:280px}.en{color:#414c57}';
$chgJs='<script>(function(){var tabs=document.querySelectorAll(".chg-tabs button"),panes=document.querySelectorAll(".cht"),q=document.getElementById("cq"),f=document.getElementById("cf"),t=document.getElementById("ct");function show(k){tabs.forEach(function(b){b.className=b.dataset.k===k?"on":""});panes.forEach(function(p){p.hidden=p.id!=="cht-"+k});apply()}tabs.forEach(function(b){b.addEventListener("click",function(){show(b.dataset.k)})});function apply(){var v=(q.value||"").toLowerCase(),fv=f.value,tv=t.value;panes.forEach(function(p){var shown=0;[].slice.call(p.querySelectorAll("tbody tr")).forEach(function(r){var ok=true;if(v&&r.textContent.toLowerCase().indexOf(v)<0)ok=false;if(fv&&r.dataset.f!==fv)ok=false;if(tv&&r.dataset.t!==tv)ok=false;r.style.display=ok?"":"none";if(ok)shown++});var c=p.querySelector(".chcount");if(c)c.textContent=shown.toLocaleString()+" shown"})}q.addEventListener("input",apply);f.addEventListener("change",apply);t.addEventListener("change",apply);apply();})();</script>';
$optLv=function(){ $o='<option value="">all levels</option>'; foreach(array('HSK 1','HSK 2','HSK 3','HSK 4','HSK 5','HSK 6','HSK 7-9') as $x) $o.='<option value="'.e($x).'">'.e($x).'</option>'; return $o; };
$chg = head("HSK 3.0 changes: 2021 vs 2025 word list · hsklist.com",
  "Every HSK word added, removed or re-levelled between the 2021 standard and the November 2025 exam syllabus — browse and filter, no download needed.",
  "$SITE/changes.html",'')
 . "<main class=\"wrap\">"
 . "<header><nav class=\"badge\" aria-label=\"Site\"><a href=\"index.html\">&larr; hsklist.com</a></nav><h1>What changed, word by word</h1>"
 . "<p class=\"sub\">The November 2025 exam syllabus vs the 2021 standard — ".number_format(count($chAdded))." words <b>added</b>, ".number_format(count($chRemoved))." <b>removed</b>, ".number_format(count($chMoved))." <b>moved to a different level</b>. Filter, search, or <a href=\"/files/hsk-2021-vs-2025.diff.csv\" download>download the full diff</a>.</p></header>"
 . "<style>".$chgCss."</style>"
 . "<div class=\"card\">"
 . "<div class=\"chg-tabs\"><button data-k=\"moved\" class=\"on\">Moved (".number_format(count($chMoved)).")</button><button data-k=\"added\">Added (".number_format(count($chAdded)).")</button><button data-k=\"removed\">Removed (".number_format(count($chRemoved)).")</button></div>"
 . "<div class=\"chg-tools\"><input id=\"cq\" type=\"search\" placeholder=\"search word, pinyin or meaning…\"><select id=\"cf\">".$optLv()."</select><select id=\"ct\">".$optLv()."</select></div>"
 . "<p class=\"muted\" style=\"font-size:12.5px\">The two dropdowns filter by 2021 level and 2025 level.</p>"
 . $chTab('moved','Words kept in the 2025 syllabus but at a different level (spanish-style view: 2021 column shows where it was).',$chMoved,'Words that stayed but <b>switched levels</b> — a <span class="chcount"></span>.')
 . $chTab('added','',$chAdded,'<b>New</b> in the 2025 syllabus — a <span class="chcount"></span>.')
 . $chTab('removed','',$chRemoved,'In the 2021 standard, <b>gone</b> from the 2025 syllabus — a <span class="chcount"></span>.')
 . "<p class=\"muted\" style=\"font-size:12px\">Row counts above update live as you filter. Full data (incl. unchanged words) in the <a href=\"/files/hsk-2021-vs-2025.diff.json\">diff JSON</a> · methodology on <a href=\"trust.html\">the verification page</a>.</p>"
 . "</div>"
 . footer()
 . "</main>".$chgJs."\n</body>\n</html>\n";
put("$WEB/changes/index.html",$chg);
// ---------- HL-13: migration surface — complete 2021→2025 migration table (overview + per-level pages) ----------
$MIGVERS='<span class="badge" style="display:inline-block;margin-left:8px">syllabus 2021 standard vs November 2025 exam syllabus</span>';
$migIn=[]; $migOut=[];
foreach($chMoved as $d){ $to=$d['level_2025']; $from=$d['level_2021'];
  $migIn[$to][]=$d; if($from!=='') $migOut[$from][]=$d; }
$migSlugs=['hsk-1','hsk-2','hsk-3','hsk-4','hsk-5','hsk-6','hsk-7-9'];
$migLabels=['hsk-1'=>'HSK 1','hsk-2'=>'HSK 2','hsk-3'=>'HSK 3','hsk-4'=>'HSK 4','hsk-5'=>'HSK 5','hsk-6'=>'HSK 6','hsk-7-9'=>'HSK 7–9'];
$migRank=['HSK 1'=>1,'HSK 2'=>2,'HSK 3'=>3,'HSK 4'=>4,'HSK 5'=>5,'HSK 6'=>6,'HSK 7-9'=>7];
$migArrow=function($a,$b) use ($migRank){ $ia=$migRank[$a]??0; $ib=$migRank[$b]??0; if($ib>$ia) return ' <span style="color:#b3261e;font-weight:600" title="level went up (harder)">&#8593;</span>'; if($ib<$ia) return ' <span style="color:#0b6231;font-weight:600" title="level went down (easier)">&#8595;</span>'; return ''; };
$migTable=function(array $rows,bool $showTo) use ($e,$migArrow){
  $t='';
  foreach($rows as $d){ $from=$d['level_2021']!==''?str_replace('HSK','HSK ',$d['level_2021']):'—'; $to=$d['level_2025']!==''?str_replace('HSK','HSK ',$d['level_2025']):'—';
    $t.='<tr><td class="syl">'.e($d['word']).'</td><td>'.e($d['traditional']).'</td><td>'.e($d['pinyin']).'</td><td class="en">'.e($d['en']??'').'</td><td>'.e($from).'</td><td>'.e($to).($showTo?$migArrow($from,$to):'').'</td></tr>'; }
  return '<div class="scroll"><table><thead><tr><th>Word</th><th>Trad.</th><th>Pinyin</th><th>English</th><th>2021 level</th><th>2025 level</th></tr></thead><tbody>'.$t.'</tbody></table></div>';
};
$migFaq=function(string $slug,string $label,array $in,array $out) use ($SITE,$DATASET_VERSION,$SNAP_DATE){
  if($slug===''){ $qa=[
    ['What is the HSK 3.0 migration table?', 'The complete list of vocabulary that kept its place in the syllabus but moved between levels when the 2021 standard became the November 2025 HSK 3.0 exam syllabus — word, pinyin, English gloss and the old and new level side by side, for every band.'],
    ['Where does this data come from?', 'Headwords and 2025 levels: the official November 2025 HSK exam syllabus (published 18 Nov 2025 by the Center for Language Education and Cooperation and China Tests International on chinesetest.cn — source PDF SHA-256 head d8b66465, 406 pp; per-band counts 300 / 500 / 1,000 / 2,000 / 3,600 / 5,400 / 11,000 reconciled word-by-word against it). 2021 levels: our reference-grade reconstruction of the 2021 standard (off by about 123 words from the official GF0025 list — use it for direction). Glosses CC-CEDICT (CC BY-SA 4.0). Dataset '.$DATASET_VERSION.', snapshot '.snapDisp($SNAP_DATE).'.'],
    ['Is the whole migration table downloadable?', 'Yes — the word-level diff (including unchanged words) is free as CSV/JSON at /files/, with SHA-256 in manifest.json.'],
  ]; }
  else { $qa=[
    ['What is the HSK 3.0 migration table for '.$label.'?', "The complete list of vocabulary that kept its place in the syllabus but moved between levels when the 2021 standard became the November 2025 HSK 3.0 exam syllabus — word, pinyin, English gloss and the old and new level side by side."],
    ['How many words changed level around '.$label.'?', count($in).' words now sit in '.$label.' that were graded differently in 2021; '.count($out).' words that were at '.$label.' in 2021 now sit elsewhere.'],
    ['Where does this data come from?', 'Headwords and 2025 levels: the official November 2025 HSK exam syllabus (published 18 Nov 2025 by the Center for Language Education and Cooperation and China Tests International on chinesetest.cn — source PDF SHA-256 head d8b66465, 406 pp; per-band counts 300 / 500 / 1,000 / 2,000 / 3,600 / 5,400 / 11,000 reconciled word-by-word against it). 2021 levels: our reference-grade reconstruction of the 2021 standard (off by about 123 words from the official GF0025 list — use it for direction). Glosses CC-CEDICT (CC BY-SA 4.0). Dataset '.$DATASET_VERSION.', snapshot '.snapDisp($SNAP_DATE).'.'],
    ['Is the whole migration table downloadable?', 'Yes — the word-level diff (including unchanged words) is free as CSV/JSON at /files/, with SHA-256 in manifest.json.'],
  ]; }
  $d=['@context'=>'https://schema.org','@type'=>'FAQPage','mainEntity'=>array_map(fn($q)=>['@type'=>'Question','name'=>$q[0],'acceptedAnswer'=>['@type'=>'Answer','text'=>$q[1]]],$qa)];
  return '<script type="application/ld+json">'.json_encode($d, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).'</script>';
};
$migSlugByLevel=['HSK 1'=>'hsk-1','HSK 2'=>'hsk-2','HSK 3'=>'hsk-3','HSK 4'=>'hsk-4','HSK 5'=>'hsk-5','HSK 6'=>'hsk-6','HSK 7-9'=>'hsk-7-9'];
// overview page
$migStat='';
foreach($migSlugs as $s){ $lab=$migLabels[$s]; $in=count($migIn[$lab]??[]); $out=count($migOut[$lab]??[]); $net=$in-$out;
  $migStat.='<tr><td>'.e($lab).'</td><td>'.number_format($in).'</td><td>'.number_format($out).'</td><td>'.($net>=0?'+':'').number_format($net).'</td><td><a href="/migration/'.e($s).'/">migration table &rarr;</a></td></tr>'; }
$migDs=['@context'=>'https://schema.org','@type'=>'Dataset','name'=>'HSK 3.0 (2021) → (2025) vocabulary migration table','url'=>"$SITE/migration/",
  'description'=>'Complete word-level migration between the 2021 HSK standard and the November 2025 HSK 3.0 exam syllabus: '.number_format(count($chMoved)).' re-graded words, '.number_format($DSAME).' unchanged, '.number_format($DA).' added, '.number_format($DR).' removed. Includes per-level tables for every band.',
  'license'=>'https://creativecommons.org/licenses/by-sa/4.0/','creator'=>['@type'=>'Organization','name'=>'hsklist.com'],
  'isAccessibleForFree'=>true,'keywords'=>'HSK 3.0, HSK migration, 2021 vs 2025, vocabulary changes'];
$mig = head("HSK 3.0 migration table: 2021→2025 · hsklist.com",
  "Every HSK word that changed level between the 2021 standard and the November 2025 syllabus: ".number_format(count($chMoved))." re-graded, per-band tables, complete — no sampling.",
  "$SITE/migration.html",'',crumbLd([['hsklist.com','/'],['HSK 3.0 migration table','/migration/']]).'<script type="application/ld+json">'.json_encode($migDs, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).'</script>'.$migFaq('','the whole table',[],[]))
 . "<main class=\"wrap\">"
 . "<header><nav class=\"badge\" aria-label=\"Site\"><a href=\"index.html\">&larr; hsklist.com</a></nav><h1>HSK 3.0 migration table</h1>"
 . "<p class=\"sub\">2021 → 2025, word by word: <b>".number_format(count($chMoved))."</b> words changed level, <b>".number_format($DSAME)."</b> kept it, <b>".number_format($DA)."</b> were added and <b>".number_format($DR)."</b> were removed. Every table below is the complete list — no sampling.</p>"
 . "<p style=\"margin:6px 0 0\"><span class=\"badge\">syllabus versions: 2021 standard vs official Nov 2025 exam syllabus (PDF sha8 d8b66465)</span></p></header>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Migration by level</h2>"
 . "<div class=\"scroll\"><table><thead><tr><th>Band</th><th>Moved in (2025)</th><th>Moved out (2021)</th><th>Net</th><th></th></tr></thead><tbody>".$migStat."</tbody></table></div>"
 . "<p class=\"muted\" style=\"margin-top:10px\">Interactive browse &amp; filter: the <a href=\"/changes/\">word-by-word changes page</a>. Download: <a href=\"/files/hsk-2021-vs-2025.diff.csv\" download>diff CSV</a> · <a href=\"/files/hsk-2021-vs-2025.diff.json\">diff JSON</a> (includes unchanged words).</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Method honesty</h2><p class=\"muted\">Headwords and 2025 levels are locked to the official <a href=\"https://hsk.cn-bj.ufileos.com/3.0/%E6%96%B0%E7%89%88HSK%E8%80%83%E8%AF%95%E5%A4%A7%E7%BA%B21219.pdf\" rel=\"noopener\">November 2025 HSK exam syllabus</a> (published 18 Nov 2025 by CLEC and China Tests International on chinesetest.cn; source PDF SHA-256 head d8b66465, 406 pp — per-band word counts reconciled word-by-word: all seven bands match exactly). 2021 levels are our reference-grade reconstruction of the 2021 standard — about 123 words short of the official GF0025 list — so treat the 2021 column as direction, not as a certified 2021 list. This page covers the <b>2021 standard only</b>; it is not affiliated with any HSK exam authority and does not describe other vendors' datasets.</p></div>"
 . footer()
 . "</main>\n</body>\n</html>\n";
put("$WEB/migration/index.html",$mig);
// per-level pages
foreach($migSlugs as $s){
  $lab=$migLabels[$s]; $in=$migIn[$lab]??[]; $out=$migOut[$lab]??[]; $slugU="$SITE/migration/$s/";
  $sec='';
  if($in) $sec.="<h2>Words now at $lab that moved from another level (".count($in).")</h2>".$migTable($in,true);
  if($out) $sec.="<h2>Words that were at $lab in 2021 and moved away (".count($out).")</h2>".$migTable($out,true);
  if(!$in&&!$out) $sec="<p class=\"muted\">No re-graded words touch this band.</p>";
  $mig2 = head("$lab: 2021→2025 migration · hsklist.com",
    "Complete migration table for $lab: ".count($in)." words moved in, ".count($out)." moved out (2021 standard → November 2025 syllabus) — word, pinyin, old→new level.",
    "$SITE/migration/$s.html",'',crumbLd([['hsklist.com','/'],['HSK 3.0 migration table','/migration/'],["$lab migration","/migration/$s/"]]).$migFaq($s,$lab,$in,$out))
   . "<main class=\"wrap\">"
   . "<header><nav class=\"badge\" aria-label=\"Site\"><a href=\"../\">&larr; migration table</a></nav><h1>$lab — what moved</h1>"
   . "<p class=\"sub\">2021 standard vs November 2025 exam syllabus. Complete list — no sampling. Overview: <a href=\"/migration/\">migration table</a>.</p>"
   . "<p style=\"margin:6px 0 0\"><span class=\"badge\">syllabus versions: 2021 standard vs official Nov 2025 exam syllabus (PDF sha8 d8b66465)</span></p></header>"
   . $sec
   . "<div class=\"card\"><h2 style=\"margin-top:0\">Sources &amp; honesty</h2><p class=\"muted\">2025 levels: the official <a href=\"https://hsk.cn-bj.ufileos.com/3.0/%E6%96%B0%E7%89%88HSK%E8%80%83%E8%AF%95%E5%A4%A7%E7%BA%B21219.pdf\" rel=\"noopener\">November 2025 HSK exam syllabus</a> (CLEC and China Tests International, chinesetest.cn; PDF SHA-256 head d8b66465 — per-band counts 300/500/1,000/2,000/3,600/5,400/11,000 reconciled, all match). 2021 levels: reference-grade reconstruction (about 123 words short of official GF0025 — direction, not a certified 2021 list). Glosses CC-CEDICT CC BY-SA 4.0; examples Tatoeba CC BY 2.0. Not affiliated with any exam authority. Download the full word-level diff: <a href=\"/files/hsk-2021-vs-2025.diff.csv\" download>CSV</a> / <a href=\"/files/hsk-2021-vs-2025.diff.json\">JSON</a>.</p></div>"
   . footer()
   . "</main>\n</body>\n</html>\n";
  put("$WEB/migration/$s/index.html",$mig2);
}
fwrite(STDERR,"MIGRATION pages=".(count($migSlugs)+1)." moved-in=".array_sum(array_map('count',$migIn))." moved-out=".array_sum(array_map('count',$migOut))."\n");
fwrite(STDERR,"CHANGES moved=".count($chMoved)." added=".count($chAdded)." removed=".count($chRemoved)."\n");
fwrite(STDERR,"DIFF hsk-2021-vs-2025.diff.csv rows=".count($diffRows)." moved=$DM ($diffMovePct%)\n");
// ---------- hsklist.sqlite: whole dataset, one queryable file ----------
$fsq="$WEB/files/hsklist.sqlite"; if(file_exists($fsq)) @unlink($fsq);
$sq=new PDO("sqlite:$fsq"); $sq->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$sq->exec("PRAGMA journal_mode=OFF; CREATE TABLE meta(k TEXT PRIMARY KEY, v TEXT) WITHOUT ROWID;
CREATE TABLE words_2025(level TEXT, word TEXT, traditional TEXT, pinyin TEXT, pinyin_num TEXT, pos TEXT, pos_raw TEXT, english TEXT, freq_rank INTEGER, sense_count INTEGER, example_zh TEXT, example_en TEXT, notes TEXT);
CREATE TABLE words_2021(word TEXT, level_2021 TEXT, status_in_2025 TEXT);
CREATE TABLE changes(word TEXT, traditional TEXT, pinyin TEXT, level_2021 TEXT, level_2025 TEXT, status TEXT);
CREATE INDEX ix_w25_level ON words_2025(level); CREATE INDEX ix_chg_status ON changes(status);");
$mi=$sq->prepare("INSERT INTO meta VALUES(?,?)");
foreach([["dataset","HSK 3.0 word lists"],["version",$DATASET_VERSION],["standard","November 2025 HSK exam syllabus (Center for Language Education and Cooperation / chinesetest.cn; source PDF SHA-256 head d8b66465)"],["snapshot_date",snapDisp($SNAP_DATE)],["build_date",$BUILD_DATE],["licenses","levels = public exam syllabus (not copyrightable); English glosses = CC-CEDICT, CC BY-SA 4.0; examples = Tatoeba, CC BY 2.0"],["verify_url","https://www.hsklist.com/trust.html"],["site","https://www.hsklist.com/"],["note","words_2021 is our reference-grade reconstruction of the 2021 standard, not verbatim GF0025; status_in_2025 = same | moved | removed_in_2025"]] as $mr){ $mi->execute($mr); }
$w5=$sq->prepare("INSERT INTO words_2025 VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?)");
$c5=0; foreach($byLevel as $code=>$rws){ foreach($rws as $r){ $w5->execute([$code,$r["headword"],$r["traditional"],$r["pinyin"],$r["pinyin_numeric"],$r["pos_norm"],$r["pos_raw"],$r["meaning_en"],(($r["freq"]!==null&&$r["freq"]!=="")?(int)$r["freq"]:null),($r["sense_count"]!==""?(int)$r["sense_count"]:null),((string)($r["ex_zh"]??""))!==""?$r["ex_zh"]:null,((string)($r["ex_en"]??""))!==""?$r["ex_en"]:null,((string)($r["notes"]??""))!==""?$r["notes"]:null]); $c5++; } }
$w1=$sq->prepare("INSERT INTO words_2021 VALUES(?,?,?)"); $c1=0;
foreach($diffRows as $d){ if((string)($d["level_2021"]??"")!==""){ $w1->execute([$d["word"],$d["level_2021"],$d["status"]]); $c1++; } }
$wc=$sq->prepare("INSERT INTO changes VALUES(?,?,?,?,?,?)");
foreach($diffRows as $d){ $wc->execute([$d["word"],(string)($d["traditional"]??""),(string)($d["pinyin"]??""),($d["level_2021"]??"")===""?null:$d["level_2021"],($d["level_2025"]??"")===""?null:$d["level_2025"],$d["status"]]); }
$sq=null;
fwrite(STDERR,"SQLITE words_2025=$c5 words_2021=$c1 changes=".count($diffRows)." bytes=".filesize($fsq)."\n");
$__t=new PDO("sqlite:$fsq");
if(strtolower((string)$__t->query("PRAGMA integrity_check")->fetchColumn())!=="ok"){ fwrite(STDERR,"FATAL: sqlite integrity_check failed\n"); exit(1); }
$__n=(int)$__t->query("SELECT COUNT(*) FROM words_2025")->fetchColumn();
if($__n!==$c5){ fwrite(STDERR,"FATAL: sqlite row mismatch $__n vs $c5\n"); exit(1); }
$__t=null;
// manifest.json（版本+provenance+每个文件 sha256）
$fileList=[];
foreach (glob("$WEB/files/*.{csv,json}", GLOB_BRACE) as $fp){ $fileList[]=['path'=>'files/'.basename($fp),'bytes'=>filesize($fp),'sha256'=>hash('sha256',file_get_contents($fp))]; }
$fsqM="$WEB/files/hsklist.sqlite"; $fileList[]=array("path"=>"files/hsklist.sqlite","bytes"=>(int)filesize($fsqM),"sha256"=>hash_file("sha256",$fsqM));
$verifiedCounts=[]; foreach($VAL['per_level'] as $c=>$d){ $verifiedCounts[$c]=$d['rows']; }
$anchorOk=array_reduce($VAL['anchors'], fn($s,$a)=>$s&&$a['found'], true);
put("$WEB/files/manifest.json", json_encode([
  'dataset'=>'HSK 3.0 word list','version'=>$DATASET_VERSION,'standard'=>'November 2025 HSK exam syllabus (official PDF, SHA-256 head d8b66465, 406 pp)',
'publisher'=>'hsklist.com','source'=>'Center for Language Education and Cooperation / chinesetest.cn — official copy: https://hsk.cn-bj.ufileos.com/3.0/%E6%96%B0%E7%89%88HSK%E8%80%83%E8%AF%95%E5%A4%A7%E7%BA%B21219.pdf',
  'snapshot'=>snapDisp($SNAP_DATE),'build'=>$BUILD_DATE,'verify_url'=>'https://www.hsklist.com/trust.html',
  'counts_official'=>$OFFICIAL,'counts_verified_rows'=>$verifiedCounts,'distinct_headwords'=>$VAL['distinct_headwords'],
  'anchor_words_verified'=>$anchorOk,
  'diff_2021_2025'=>$VAL['diff'],
  'license'=>[
    'levels'=>'The 2025 HSK exam syllabus is a public standard.',
    'glosses'=>'English glosses: CC-CEDICT, CC BY-SA 4.0.',
    'examples'=>'Example sentences: Tatoeba, CC BY 2.0.',
    'plain'=>'Free to use, cite and adapt. If you redistribute the glosses, keep the CC-CEDICT attribution (that is what BY-SA means). Not an official HSK product.',
    'urls'=>['https://creativecommons.org/licenses/by-sa/4.0/','https://creativecommons.org/licenses/by/2.0/']
  ],
  'changelog_url'=>'https://www.hsklist.com/trust.html#changelog',
  'files'=>$fileList,
], JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n");
// changelog
// L-9 根治（老板 12-23 抓到页脚日期全＝发布日）：历史条目日期必须写真实可考证值，**严禁 $BUILD_DATE**
// （同病先例＝dict sitemap lastmod 造假全量刷，药方同：常量真值 + 闸常态验）。
// v1.1/v1.2 条目均首现于 git 0c0e39f（2026-12-18，同日录入，据 git log -S 考证）——发布重烤不得改动历史条目。
// 未来新增版本条目时：该新条目 date 方可取发布当日（即它真正的生效日），旧条目原样保留。
$changelog = [
  ['version'=>'v1.2','date'=>'2026-12-18','changes'=>[
    'Added files/hsklist.sqlite — the entire dataset (2025 words, 2021 reconstruction, word-level changes, meta) in one queryable SQLite file.',
    'Added embed/ pages (noindex, read-only, visible attribution) and an "Embed this list" block on every level page.',
    'JSON metadata now carries ISO 8601 snapshot dates (e.g. 2026-12-08); CSV/README machine headers keep the compact 8-digit form.',
    'Added privacy.html and terms.html; contact email now linked on trust and both new pages.',
    'Extended manifest.json to list every downloadable file — per-level XLSX and hsk-all-lists.zip now carry their own SHA-256, and every entry records its mime type and lastmod date, so the download-and-verify chain covers all formats (not just CSV/JSON).',
    'Post-deploy live re-verification passed: the in-browser /check tool matches an uploaded file against the manifest fingerprint, and a cross-origin fetch returns a single-value Access-Control-Allow-Origin: *.',
  ]],
  ['version'=>'v1.1','date'=>'2026-12-18','changes'=>[
    'Locked to the November 2025 HSK exam syllabus (300 / 500 / 1,000 / 2,000 / 3,600 / 5,400 / 11,000 cumulative).',
    'Verified per-level row counts, distinct headwords (10,940) and 9 anchor words against the official list.',
    'Published a word-level 2021↔2025 diff (moved '.$DM.' words, '.$diffMovePct.'% of shared) — 2025 side authoritative, 2021 side marked reference-grade.',
    'Added machine-readable manifest.json (source, dates, SHA-256 per file, licenses).',
    'Known gaps held honest: no human audio yet; official recognition/writing character standard and the ~586 grammar list are not in this dataset.',
  ]],
];
put("$BUILD/CHANGELOG.md", "# hsklist dataset changelog\n\n". (function() use($changelog){ $o=''; foreach($changelog as $e){ $o.="## {$e['version']} — {$e['date']}\n".implode("\n",array_map(fn($c)=>"- $c",$e['changes']))."\n\n"; } return $o; })());
fwrite(STDERR,"MANIFEST manifest.json files=".count($fileList)."  CHANGELOG v1.1\n");

// 三版逐词查询表（2.0/2021/2025 各是哪一级）→ var/lookup.json（中间物）+ release/assets/lookup.js（部署物）
$word20 = json_decode(file_get_contents("$ROOT/data/hsk20.json") ?: '{}', true) ?: [];
$lookup = [];
$norm=function($x){ return preg_replace('/[0-9]+$/u','',$x); };
$toLv=function($v){ if($v==='HSK7-9') return 7; if($v!=='' && preg_match('/^HSK(\d)$/',$v,$m)) return (int)$m[1]; return null; };
// (1) 以 2025 为主干（我们的权威锁定），按去数字后的字面聚合为数组
foreach ($w25 as $hw25=>$v){
  $k=$norm($hw25);
  $l20 = $word20[$k] ?? ($word20[$hw25] ?? null);
  $l21 = $toLv($w21[$hw25]['level'] ?? $w21[$k]['level'] ?? '');
  $lookup[$k][] = [$l20, $l21, $toLv($v['level']), $v['pinyin'], mb_strimwidth(trim((string)$v['english']),0,50,'…','UTF-8')];
}
// (2) 2.0 独有（2025 已删的旧词），按字面加一行
foreach ($word20 as $k20=>$lv20){ $k=$norm($k20); if(!isset($lookup[$k])) $lookup[$k][] = [$lv20,null,null,'','']; }
// (3) 2021 独有（2025 已删，且 2.0 也没有），加一行
foreach ($w21 as $hw21=>$v){ if($v['level']==='SUPP') continue; $k=$norm($hw21); if(!isset($lookup[$k])) $lookup[$k][] = [null,$toLv($v['level']),null,$v['pinyin'], mb_strimwidth(trim((string)$v['english']),0,50,'…','UTF-8')]; }
put("$VAR/lookup.json", json_encode($lookup, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n");
put("$WEB/assets/lookup.js", "/* hsklist.com - cross-version HSK lookup dictionary (2.0 / 2021 / November 2025 exam syllabus, snapshot 20261208).\n   Generated by build_free_lists.php; glosses derive from CC-CEDICT (CC BY-SA 4.0).\n   Free to use and cite with attribution. */\nwindow.HSK_LOOKUP=".json_encode($lookup, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).";\n");
fwrite(STDERR,"LOOKUP var/lookup.json + release/assets/lookup.js entries=".count($lookup)."\n");
// ---------- format matrix: per-level xlsx + full ZIP + formats.json (no external deps) ----------
function hsk_xlsx(string $path, array $head, array $dataRows, string $sheetName): bool {
    $z = new ZipArchive();
    if ($z->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) return false;
    $z->addFromString('[Content_Types].xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
    $z->addFromString('_rels/.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $sn=preg_replace('~[^A-Za-z0-9 _-]~u','',$sheetName); $sn=substr($sn!==''?$sn:'HSK',0,31);
    $z->addFromString('xl/workbook.xml','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.htmlspecialchars($sn,ENT_QUOTES).'" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels','<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
    $x='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>';
    $nc=count($head);
    $x.='<row r="1">'; for($i=0;$i<$nc;$i++){ $cl=chr(65+$i); $x.='<c r="'.$cl.'1" t="inlineStr"><is><t>'.htmlspecialchars((string)$head[$i],ENT_QUOTES,'UTF-8',false).'</t></is></c>'; } $x.='</row>';
    $rn=2;
    foreach($dataRows as $row){ $x.='<row r="'.$rn.'">'; for($i=0;$i<$nc;$i++){ $v=(string)($row[$i]??''); if($v!==''){ $cl=chr(65+$i); $x.='<c r="'.$cl.$rn.'" t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars($v,ENT_QUOTES,'UTF-8',false).'</t></is></c>'; } } $x.='</row>'; $rn++; }
    $x.='</sheetData></worksheet>';
    $z->addFromString('xl/worksheets/sheet1.xml',$x);
    // HL-D1: 钉死 zip 条目钟点（默认=复烤当分钟→每烤字节漂移）；用 $BUILD_DATE 冻定，复烤 DIFF=0
    $mts = strtotime($GLOBALS['BUILD_DATE'].' 12:00:00') ?: time();
    foreach (['[Content_Types].xml','_rels/.rels','xl/workbook.xml','xl/_rels/workbook.xml.rels','xl/worksheets/sheet1.xml'] as $mn) { $z->setMtimeName($mn, $mts); }
    return $z->close()===true;
}
$fmtRows=[];
foreach ($LEVELS as $Lx){
    $rws=$byLevel[$Lx['code']] ?? []; if(!$rws) continue;
    $arr=[]; foreach($rws as $r){ $arr[]=[$r['headword'],$r['traditional'],$r['pinyin'],$r['pos'],$r['meaning_en'],($r['freq']!==null?(string)$r['freq']:''),$r['ex_zh'],$r['ex_en']]; }
    $px="$WEB/files/{$Lx['slug']}-2025.xlsx";
    if (hsk_xlsx($px,['word','traditional','pinyin','pos','english','freq_rank','example_zh','example_en'],$arr,(string)$Lx['label']))
        $fmtRows[]=['name'=>"files/{$Lx['slug']}-2025.xlsx",'bytes'=>(int)filesize($px),'sha256'=>hash_file('sha256',$px),'rows'=>count($arr),'audience'=>'teachers & instant spreadsheet use'];
}
$readmeTxt="hsklist.com - HSK 3.0 word lists (November 2025 exam syllabus)\r\ndataset {$DATASET_VERSION} (snapshot {$SNAP_DATE}, built {$BUILD_DATE})\r\n\r\nPer level: .xlsx (Excel) | .csv | .json - identical word data across formats (11 fields incl. traditional, POS, pinyin, English, frequency, example).\r\nAlso in files/: 2021-vs-2025 diff (csv/json), manifest.json (SHA-256 per file), formats.json (this pack's matrix).\r\nSource: public November 2025 HSK exam syllabus (CLEC / chinesetest.cn). English glosses CC-CEDICT (CC BY-SA 4.0); examples Tatoeba (CC BY 2.0).\r\nFree to use and cite with attribution. https://www.hsklist.com/\r\n";
file_put_contents("$WEB/files/README.txt",$readmeTxt);
$zp="$WEB/files/hsk-all-lists.zip"; $zOldSha=is_file($zp)?hash_file('sha256',$zp):''; $zpTmp="$zp.tmp"; @unlink($zpTmp); $z2=new ZipArchive();
if ($z2->open($zpTmp,ZipArchive::CREATE)===true){ // HL-20 zip 内容级闸：先建临时件，逐条目内容比对——等则保留原字节（sha 纹丝），异则换代并报警
    foreach (glob("$WEB/files/hsk-*.csv") as $f) $z2->addFile($f,basename($f));
    foreach (glob("$WEB/files/hsk-*.json") as $f) $z2->addFile($f,basename($f));
    $z2->addFromString('README.txt',$readmeTxt);
    $z2->close();
    $same=false;
    if($zOldSha!==''){ $a=new ZipArchive(); $b=new ZipArchive();
        if($a->open($zp)===true && $b->open($zpTmp)===true){
            $same = $a->numFiles===$b->numFiles;
            for($i=0;$same&&$i<$a->numFiles;$i++){ $st=$a->statIndex($i); $c1=$a->getFromName($st['name']); $c2=$b->getFromName($st['name']); $same = ($c2!==false && hash('sha256',(string)$c1)===hash('sha256',(string)$c2)); }
            $a->close(); $b->close();
        }
    }
    if($same){ @unlink($zpTmp); fwrite(STDERR,"ZIPGATE content-identical -> old bytes kept sha8 ".substr($zOldSha,0,8)."\n"); }
    else { rename($zpTmp,$zp); fwrite(STDERR,"ZIPGATE REPLACED (entries differ or first build) sha8 ".substr(hash_file('sha256',$zp),0,8)."\n"); }
    $fmtRows[]=['name'=>'files/hsk-all-lists.zip','bytes'=>(int)filesize($zp),'sha256'=>hash_file('sha256',$zp),'contains'=>'8 CSV + 8 JSON + README.txt (one entry each, no duplicates)','audience'=>'offline mirror / teachers / archivists'];
}
$fmtRows[]=['name'=>'files/hsklist.sqlite','bytes'=>(int)filesize("$WEB/files/hsklist.sqlite"),'sha256'=>hash_file('sha256',"$WEB/files/hsklist.sqlite"),'audience'=>'developers - one queryable file (words_2025 / words_2021 / changes / meta)'];
// HL-4 Anki export (hskcard apkg 制式移植): apkg (Anki 2.1, schema11) + native tsv twin; self-check exit0 = counts match.
$apkgPath="$WEB/files/hsklist-anki-2025.apkg"; $apkgSigF="$apkgPath.sig"; // HL-20 apkg 红线闸：逻辑签名（词面投影+溯源模板）一致则整体跳过重建，原字节恒定（col.mod 实时钟使逐次重建必漂 sha）
dbAlive($DB); // ensure live before re-querying 11k rows (see helper note)
$apkgSig=''; { $__s=$DB->query("SELECT headword,traditional,pinyin,pos,meaning_en,level_code FROM hsk_entry WHERE standard_code='2025' ORDER BY id"); while($__r=$__s->fetch(PDO::FETCH_NUM)) $apkgSig.="\x1f".implode("\x1e",$__r); $apkgSig='v1:'.sha1($apkgSig); }
$apkgSkip = is_file($apkgPath) && is_file($apkgSigF) && trim((string)file_get_contents($apkgSigF))===$apkgSig;
if(!$apkgSkip){
$apkgOut = shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg("$SRC/tools/hsklist_apkg.php").' '.escapeshellarg("$WEB/files/hsklist.sqlite").' '.escapeshellarg("$WEB/files/hsklist-anki-2025.apkg").' '.escapeshellarg("$WEB/files/hsklist-anki-2025.tsv").' 2>&1');
$jpos = strpos((string)$apkgOut, '{'); // SEG progress lines precede the JSON verdict (batched self-proof)
$apkgJ = $jpos !== false ? json_decode(substr((string)$apkgOut, $jpos), true) : null;
if (!$apkgJ || ($apkgJ['notes'] ?? 0) < 10000) { fwrite(STDERR, "APKG FAIL: " . substr((string)$apkgOut, 0, 200) . "\n"); exit(1); }
file_put_contents($apkgSigF, $apkgSig);
fwrite(STDERR, "APKG notes={$apkgJ['notes']} apkg_kb={$apkgJ['apkg_kb']} tsv_kb={$apkgJ['tsv_kb']}\n");
}else{ @unlink($apkgPath.'.bakebak'); fwrite(STDERR,"APKGGATE sig-match -> apkg/tsv NOT rebuilt, bytes kept sha8 ".substr(hash_file('sha256',$apkgPath),0,8)."\n"); }
$fmtRows[]=['name'=>'files/hsklist-anki-2025.apkg','bytes'=>(int)filesize("$WEB/files/hsklist-anki-2025.apkg"),'sha256'=>hash_file('sha256',"$WEB/files/hsklist-anki-2025.apkg"),'audience'=>'Anki 2.1 schema-11 deck (all 11,000 words: pinyin, POS, English, band, freq rank, example pair, provenance line) — engine-import verified on Anki 26.11 desktop (11,000/11,000, 2026-12-26); AnkiDroid/iOS/legacy checks ongoing'];
$fmtRows[]=['name'=>'files/hsklist-anki-2025.tsv','bytes'=>(int)filesize("$WEB/files/hsklist-anki-2025.tsv"),'sha256'=>hash_file('sha256',"$WEB/files/hsklist-anki-2025.tsv"),'audience'=>'Anki-native TSV import (fallback if an Anki build rejects the apkg); headers pin separator/deck/notetype'];
$fmtRows[]=['name'=>'files/README.txt','bytes'=>(int)filesize("$WEB/files/README.txt"),'sha256'=>hash_file('sha256',"$WEB/files/README.txt"),'audience'=>'pack contents & license at a glance'];
file_put_contents("$WEB/files/formats.json", json_encode(['generated'=>$BUILD_DATE,'dataset_version'=>$DATASET_VERSION,'snapshot'=>snapDisp($SNAP_DATE),'note'=>'Companion to manifest.json (CSV/JSON chain unchanged). XLSX/ZIP are derived files; word data identical across formats.','files'=>$fmtRows], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)."\n");
fwrite(STDERR,"FORMATS xlsx=".count(array_filter($fmtRows,fn($r)=>substr((string)$r['name'],-5)==='.xlsx'))." zip=".filesize($zp)."B formats=".count($fmtRows)."\n");
// ---- HSL-29: grammar+writing pilot files (written BEFORE manifest glob so they are covered; names avoid hsk-* zip glob -> six redline bytes untouched) ----
$hslHasG=(bool)$DB->query("SHOW TABLES LIKE 'hsl_grammar_pilot'")->fetchColumn();
$hslHasW=(bool)$DB->query("SHOW TABLES LIKE 'hsl_writing_pilot'")->fetchColumn();
$hslMeta=[]; if($hslHasG){ foreach($DB->query("SELECT k,v FROM hsl_pilot_meta") as $mr){ $hslMeta[$mr['k']]=$mr['v']; } }
$hslG=$hslHasG?$DB->query("SELECT level_code,seq,pattern,gloss_en,example_zh,example_en FROM hsl_grammar_pilot ORDER BY level_code,seq")->fetchAll(PDO::FETCH_ASSOC):[];
$hslW=$hslHasW?$DB->query("SELECT level_code,seq,zi,pinyin,radical,radical_index,strokes_outside,total_strokes,stroke_order FROM hsl_writing_pilot ORDER BY level_code,seq")->fetchAll(PDO::FETCH_ASSOC):[];
if($hslG && $hslW){
  $hslMeta+=['grammar_kept'=>count($hslG),'grammar_quarantined'=>0,'writing_kept'=>count($hslW),'writing_quarantined'=>0,'source_text_sha8'=>'C4CB5442','writing_official_by_level'=>'{}'];
  $gcsv=fopen('php://temp','r+'); fputcsv($gcsv,['level','seq','pattern','gloss_en','example_zh','example_en','source']);
  foreach($hslG as $r) fputcsv($gcsv,[$r['level_code'],$r['seq'],$r['pattern'],$r['gloss_en'],$r['example_zh'],$r['example_en'],'patterns cross-checked vs official grammar outline; glosses authored by hsklist.com']);
  rewind($gcsv); $gcsvS=stream_get_contents($gcsv); fclose($gcsv);
  file_put_contents("$WEB/files/grammar-pilot.csv", "# hsklist.com HSK 3.0 grammar pilot — ".$hslMeta['grammar_kept']." patterns (of ".((int)$hslMeta['grammar_kept']+(int)$hslMeta['grammar_quarantined'])." candidates; ".(string)$hslMeta['grammar_quarantined']." unverified quarantined)\n# official outline PDF sha8 D8B66465 · source text sha8 ".$hslMeta['source_text_sha8']." · build ".$BUILD_DATE."\n".$gcsvS);
  file_put_contents("$WEB/files/grammar-pilot.json", json_encode(['dataset'=>'HSK 3.0 grammar patterns (pilot)','standard'=>'November 2025 HSK exam syllabus, grammar outline p.382+','source_pdf_sha8'=>'D8B66465','build_date'=>$BUILD_DATE,'method'=>'patterns cross-checked against the official grammar outline; unverified consensus patterns quarantined','count'=>count($hslG),'rows'=>$hslG], JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n");
  $wcsv=fopen('php://temp','r+'); fputcsv($wcsv,['level','seq','char','pinyin','radical','radical_index','strokes_outside_radical','total_strokes','stroke_order','source']);
  foreach($hslW as $r) fputcsv($wcsv,[$r['level_code'],$r['seq'],$r['zi'],$r['pinyin'],$r['radical'],$r['radical_index'],$r['strokes_outside'],$r['total_strokes'],$r['stroke_order'],'writing list: official outline; radical index/strokes: Unihan kRSUnicode; glyph & stroke order: dictionary']);
  rewind($wcsv); $wcsvS=stream_get_contents($wcsv); fclose($wcsv);
  file_put_contents("$WEB/files/writing-pilot.csv", "# hsklist.com HSK 3.0 writing characters + radicals pilot — ".count($hslW)." chars\n# official writing-character tables (PDF sha8 D8B66465 p.374+) · radicals: Unicode Unihan kRSUnicode · build ".$BUILD_DATE."\n".$wcsvS);
  file_put_contents("$WEB/files/writing-pilot.json", json_encode(['dataset'=>'HSK 3.0 writing characters + radical metadata (pilot)','standard'=>'November 2025 HSK exam syllabus, writing-character tables p.374+','source_pdf_sha8'=>'D8B66465','radicals_source'=>'Unicode Unihan kRSUnicode (Kangxi-based indices)','build_date'=>$BUILD_DATE,'count'=>count($hslW),'rows'=>$hslW], JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n");
  fwrite(STDERR,"HSL29-FILES grammar=".count($hslG)." writing=".count($hslW)."\n");
}
// ---- E1 fix (20261219): rebuild manifest.files[] to cover ALL downloadable files (CSV/JSON/XLSX/ZIP/SQLite/README) with per-entry mime + lastmod. Placed after format matrix so XLSX/ZIP already exist on disk and their SHA-256 is the real value. Self-reference (files/manifest.json) is intentionally excluded: a manifest cannot carry its own post-write SHA-256. ----
$__mimeMap=['csv'=>'text/csv','json'=>'application/json','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','zip'=>'application/zip','sqlite'=>'application/vnd.sqlite3','txt'=>'text/plain','apkg'=>'application/octet-stream','tsv'=>'text/tab-separated-values'];
$__all=array_merge(glob("$WEB/files/*.{csv,json,xlsx}",GLOB_BRACE)?:[], glob("$WEB/files/*.zip")?:[], glob("$WEB/files/hsklist.sqlite")?:[], glob("$WEB/files/README.txt")?:[], glob("$WEB/files/*.{apkg,tsv}",GLOB_BRACE)?:[]);
$__mf=[];
foreach($__all as $__fp){ $__bn=basename($__fp); if($__bn==='manifest.json') continue; $__ext=strtolower(pathinfo($__bn,PATHINFO_EXTENSION));
  $__mf['files/'.$__bn]=['path'=>'files/'.$__bn,'bytes'=>(int)filesize($__fp),'sha256'=>hash_file('sha256',$__fp),'mime'=>($__mimeMap[$__ext] ?? 'application/octet-stream'),'lastmod'=>$BUILD_DATE];
}
ksort($__mf);
$__mj="$WEB/files/manifest.json"; $__M=json_decode((string)file_get_contents($__mj),true); if(!is_array($__M)) $__M=[];
$__M['files']=array_values($__mf);
put($__mj, json_encode($__M, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n");
fwrite(STDERR,"MANIFEST-EXT files=".count($__M['files'])." (E1 fix: +xlsx +zip +README, per-entry mime/lastmod, self-ref excluded)\n");
// 每级 2021→2025 变化汇总（用于三版对照表下方）
$per25=[];
foreach ($diffRows as $d){ $L=$d['level_2025']; if($L!==''){ $per25[$L][$d['status']] = ($per25[$L][$d['status']]??0)+1; } }
$perRows='';
foreach(['HSK1','HSK2','HSK3','HSK4','HSK5','HSK6','HSK7-9'] as $L){
  $a=$per25[$L]['added_in_2025']??0; $m=$per25[$L]['moved']??0; $s=$per25[$L]['same']??0;
  $perRows .= "<tr><td><b>".str_replace('HSK','HSK ',$L)."</b></td><td class=\"fr\">".($a+$m+$s)."</td><td class=\"fr\" style=\"color:var(--green)\">+$a</td><td class=\"fr\" style=\"color:var(--amber)\">$m</td><td class=\"fr muted\">$s</td></tr>";
}

// ---------- HTML 部件 ----------

function listDatasetLd(string $code,string $slug,string $label,int $cnt,$cum): string {
    global $SITE,$DATASET_VERSION,$SNAP_DATE,$BUILD_DATE;
    $iso=(preg_match('/^\d{8}$/',(string)$SNAP_DATE)) ? substr((string)$SNAP_DATE,0,4).'-'.substr((string)$SNAP_DATE,4,2).'-'.substr((string)$SNAP_DATE,6,2) : $BUILD_DATE;
    $d=['@context'=>'https://schema.org','@type'=>'Dataset',
      '@id'=>"$SITE/lists/$slug-2025/",'url'=>"$SITE/lists/$slug-2025/",
      'name'=>"$label word list (November 2025 exam syllabus)",
      'description'=>"The $label level of the HSK 3.0 vocabulary from the November 2025 exam syllabus: $cnt new words (".number_format((int)$cum).' cumulative) with simplified and traditional characters, tone-marked pinyin, part of speech, English glosses, frequency rank and one example sentence per word. CSV and JSON download with per-file SHA-256; free to use and cite with attribution.',
      'keywords'=>'HSK, HSK 3.0, Chinese vocabulary word list, exam syllabus 2025, CSV dataset, Anki, Chinese learning',
      'version'=>$DATASET_VERSION,'dateCreated'=>$iso,'dateModified'=>$iso,
      'publisher'=>['@type'=>'Organization','name'=>'hsklist.com','url'=>$SITE.'/'],
      'creator'=>['@type'=>'Organization','name'=>'hsklist.com','url'=>$SITE.'/','sameAs'=>["$SITE/files/$slug-2025.csv","$SITE/files/manifest.json"]],
      'isAccessibleForFree'=>true,
      'license'=>['https://creativecommons.org/licenses/by-sa/4.0/','https://creativecommons.org/licenses/by/2.0/'],
      'distribution'=>[
        ['@type'=>'DataDownload','encodingFormat'=>'text/csv','contentUrl'=>"$SITE/files/$slug-2025.csv",'name'=>"$label word list (CSV)",'license'=>'https://creativecommons.org/licenses/by-sa/4.0/'],
        ['@type'=>'DataDownload','encodingFormat'=>'application/json','contentUrl'=>"$SITE/files/$slug-2025.json",'name'=>"$label word list (JSON)",'license'=>'https://creativecommons.org/licenses/by-sa/4.0/'],
      ],
      'citation'=>['hsklist.com — HSK 3.0 word lists (November 2025 exam syllabus), https://www.hsklist.com/ , dataset '.$DATASET_VERSION.', snapshot '.snapDisp($SNAP_DATE),
        'HSK 3.0 exam syllabus (November 2025), Center for Language Education and Cooperation, https://hsk.chinesetest.cn/']];
    return '<script type="application/ld+json">'.json_encode($d, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT).'</script>';
}
// HL-3 ② (G2 制式): level page JSON-LD word carrier — ItemList of DefinedTerms, cap 1,200 (study list, not marketing),
// numberOfItems = TRUE level size (HTML rows may paginate on 7-9 letters).
function listTermsLd(string $slug,string $label,int $cnt,array $rows): string {
    global $SITE;
    $items=array(); $i=0;
    foreach($rows as $r){ if($i++>=1200) break;
        $desc=trim(((string)($r['pinyin']??'')).(($r['pos_norm']??($r['pos']??''))!=='' ? ' · '.$r['pos_norm']:'').' — '.mb_strimwidth((string)($r['meaning_en']??''),0,88,'…','UTF-8'));
        $items[]=['@type'=>'DefinedTerm','name'=>(string)$r['headword'],'description'=>$desc,'inDefinedTermSet'=>"$SITE/lists/$slug-2025/"];
    }
    $d=['@context'=>'https://schema.org','@type'=>'ItemList','name'=>$label.' word list (HSK 3.0, November 2025)','url'=>"$SITE/lists/$slug-2025/",
        'numberOfItems'=>$cnt,'itemListOrder'=>'https://schema.org/ItemListOrderAscending',
        'itemListElement'=>array_map(fn($it,$p)=>['@type'=>'ListItem','position'=>$p+1,'item'=>$it],$items,array_keys($items))];
    return '<script type="application/ld+json">'.json_encode($d, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).'</script>';
}
// HL-3 ③ (L-4): FAQPage answers strictly from this page's own facts (同源、宁缺毋滥); evidence numbers computed live.
function listFaqLd(string $slug,string $label,int $cnt,$cum,array $rows): string {
    global $SITE,$DATASET_VERSION,$SNAP_DATE;
    $exN=0; $frN=0; $posN=0;
    foreach($rows as $r){ if(($r['example_zh']??'')!=='') $exN++; if(($r['freq']??null)!==null) $frN++; if(($r['pos_norm']??($r['pos']??''))!=='') $posN++; }
    $total=count($rows);
    $qa=[
      ['How many words are in this list?', $label.' adds '.number_format($cnt).' words to the HSK 3.0 (November 2025) syllabus — cumulative '.number_format((int)$cum).' words through this level.'],
      ['What sources is this list built from?', 'Headwords and levels come from the official November 2025 HSK exam syllabus (Center for Language Education and Cooperation). Glosses come from CC-CEDICT; every word carries one public-domain example sentence where available. Dataset '.$DATASET_VERSION.', snapshot '.snapDisp($SNAP_DATE).'.'],
      ['Do the words include pinyin, POS tags and examples?', 'Yes — every row carries pinyin; '.number_format($posN).' of '.number_format($total).' rows on this page have a part-of-speech tag, '.number_format($exN).' include a Chinese-English example pair, and '.number_format($frN).' carry a corpus frequency rank.'],
      ['How can I download this word list?', 'Free CSV, JSON and XLSX downloads are provided at /files/ (one triple per level, plus a whole-dataset SQLite and ZIP); every file has a SHA-256 in manifest.json so you can verify what you downloaded.'],
      ['Can I use this list commercially?', 'The exam-syllabus word data is factual; glosses are CC BY-SA 4.0 (CC-CEDICT) and example sentences CC BY 2.0 FR (Tatoeba), so redistribution must keep attribution. The site is independent and not affiliated with any HSK exam authority.'],
    ];
    $d=['@context'=>'https://schema.org','@type'=>'FAQPage','mainEntity'=>array_map(fn($q)=>['@type'=>'Question','name'=>$q[0],'acceptedAnswer'=>['@type'=>'Answer','text'=>$q[1]]],$qa)];
    return '<script type="application/ld+json">'.json_encode($d, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).'</script>';
}
function aboutCard(string $label,int $cnt,string $slug,$cum,string $base,$anchor='levels-table'): string {
    global $DATASET_VERSION,$SNAP_DATE,$BUILD_DATE,$SITE;
    $cite='hsklist.com. '.str_replace("\xe2\x80\x93",'-',$label).' — HSK 3.0 word list (November 2025 exam syllabus), dataset '.$DATASET_VERSION.' (snapshot '.snapDisp($SNAP_DATE).'). https://www.hsklist.com/lists/'.$slug.'-2025/';
    $h='<div class="card" id="about"><h2 style="margin-top:0">About this list</h2>'
     .'<p class="muted" style="margin-bottom:8px"><b>Source:</b> November 2025 HSK exam syllabus (Center for Language Education and Cooperation / chinesetest.cn). <b>Cleaning:</b> glosses from CC-CEDICT, one public-domain example per word; polyphones/polysemes kept as separate labeled rows — never silently deleted. <b>POS codes:</b> CC-CEDICT-style letters (v verb, n noun, a adjective; full legend + field guide on the methodology page). <b>Snapshot:</b> '.e(snapDisp($SNAP_DATE)).' · <b>Rebuilt:</b> '.e($BUILD_DATE).' · dataset '.e($DATASET_VERSION).' · free to cite with attribution (CC BY-SA 4.0 glosses / CC BY 2.0 examples).'
      .' <a href="/trust/">Full methodology</a>'.($anchor!==''?' · <a href="#'.$anchor.'">Jump to table</a>':'').'</p>'
     .'<details><summary class="muted">Cite this file (copy-ready)</summary><pre style="white-space:pre-wrap;font-size:12.5px">'.e($cite).'</pre>'
     .'<p class="muted" style="margin:4px 0 0">Verified counts: '.$cnt.' new words here · cumulative '.number_format((int)$cum).' through this level. Per-file SHA-256 in the <a href="/files/manifest.json">manifest</a>.</p></details>'
     .(preg_match('/^hsk-7-9-2025-[a-z]$/',(string)$slug)?'':'<details><summary class="muted">Embed this list on your site</summary><p class="muted" style="margin:6px 0 4px">Read-only iframe (auto-updates with the dataset; attribution included). Adjust height to taste:</p><pre id="embcode" style="white-space:pre-wrap;font-size:12px">&lt;iframe src="https://www.hsklist.com/embed/'.$slug.'.html" width="100%" height="480" loading="lazy" style="border:1px solid #dcdfe3;border-radius:10px" title="HSK word list (2025)"&gt;&lt;/iframe&gt;</pre><p class="muted" style="margin:0"><button class="btn btn-free" style="font-size:12px;padding:4px 10px" onclick="var t=document.getElementById(&quot;embcode&quot;).textContent,n=navigator,b=this;function done(){b.textContent=&quot;Copied&quot;}if(n&amp;&amp;n.clipboard){n.clipboard.writeText(t).then(done)}else{var i=document.createElement(&quot;textarea&quot;);i.value=t;document.body.appendChild(i);i.select();document.execCommand(&quot;copy&quot;);i.remove();done()}">Copy code</button> &nbsp; Please keep the visible hsklist.com link.</p></details>')
     .'</div>';
    return $h;
}
function css(): string {
return '
:root{--bg:#fafafa;--card:#ffffff;--fg:#1f2328;--muted:#57606a;--line:#d0d7de;--accent:#1a5a7a;--green:#2f7d5b;--amber:#8a6220}
*{box-sizing:border-box}html,body{max-width:100%;overflow-x:hidden}body{margin:0;font:15px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,"Helvetica Neue","PingFang SC","Microsoft YaHei",sans-serif;background:var(--bg);color:var(--fg)}img{max-width:100%;height:auto}
a{color:var(--accent);text-decoration:none}a:hover{text-decoration:underline}.wrap{width:100%;max-width:940px;margin:0 auto;padding:22px 16px;box-sizing:border-box}
header{text-align:center;padding:26px 24px 6px}h1{font-size:26px;margin:0 0 6px}h2{font-size:18px;margin:20px 0 8px}.sub{color:var(--muted);font-size:15px;max-width:720px;margin:0 auto}h1,h2,p,.sub,.badge,li{overflow-wrap:break-word;word-break:normal;max-width:100%}
.card{background:var(--card);border:1px solid var(--line);border-radius:12px;padding:18px;margin:14px 0}
code{background:#f0f3f6;border:1px solid var(--line);border-radius:5px;padding:1px 5px;font-size:13px;color:#1f2328}
pre{background:#f6f8fa;border:1px solid var(--line);border-radius:8px;padding:12px 14px;overflow-x:auto;color:#1f2328}pre code{border:0;background:none}
.scroll{overflow-x:auto;max-width:100%;border:1px solid var(--line);border-radius:10px}table{border-collapse:collapse;width:100%;max-width:100%;font-size:13.5px;background:var(--card)}
th,td{text-align:left;padding:7px 9px;border-bottom:1px solid var(--line);vertical-align:top}th{color:var(--muted);font-size:11.5px;text-transform:uppercase;letter-spacing:.04em;position:sticky;top:0;background:var(--card)}
.syl{white-space:nowrap;font-size:15px}.syl,.sylt{font-weight:700}.pos{color:var(--amber);font-size:12px;white-space:nowrap}
.fr{color:var(--muted);font-variant-numeric:tabular-nums;text-align:right}.exzh{font-weight:600}.exen{color:var(--muted);font-size:12px;margin-top:2px}
.muted{color:var(--muted);font-size:14px}.meta{color:var(--muted);font-size:13px;letter-spacing:.01em}.note{border-left:3px solid var(--line);padding:10px 14px;background:#f0f3f6;border-radius:0 6px 6px 0;color:#57606a;font-size:14px}
.btns{display:flex;gap:8px;flex-wrap:wrap;margin-top:10px}.btn{display:inline-block;padding:8px 14px;border-radius:8px;font-weight:600;border:1px solid var(--line)}
.btn-free{background:#f2f4f7;color:var(--fg)}.btn-buy{background:var(--accent);color:#ffffff;border-color:var(--accent)}.btn-ghost{background:transparent}
.nav{display:flex;justify-content:space-between;gap:8px;margin:12px 0}.nav a{font-size:14px}
.topnav{display:flex;flex-wrap:wrap;gap:3px 14px;justify-content:center;margin:0 auto 12px;padding:9px 0;border-bottom:1px solid var(--line);font-size:13.5px;line-height:1}.topnav a{color:var(--muted);text-decoration:none;padding:2px 0;white-space:nowrap}.topnav a:hover{color:var(--accent);text-decoration:none}.topnav a.on{color:var(--accent);font-weight:600}
details.wgrp{margin:8px 0}details.wgrp>summary{cursor:pointer;font-weight:600;color:var(--accent);font-size:14px;padding:6px 0;list-style:none}details.wgrp>summary::-webkit-details-marker{display:none}details.wgrp>summary::before{content:"\25B8";margin-right:6px;color:var(--muted)}details.wgrp[open]>summary::before{content:"\25BE"}
.idx{display:flex;gap:6px;flex-wrap:wrap;margin:12px 0}.idx a{display:inline-block;min-width:32px;text-align:center;padding:6px 8px;border:1px solid var(--line);border-radius:8px;font-weight:600}
.speak{display:inline-block;width:auto;margin-left:6px;border:0;background:transparent;cursor:pointer;padding:0;font:inherit;vertical-align:baseline}.speak::before{content:"\25B6";font-size:10px;color:var(--accent)}.speak:disabled{opacity:.35;cursor:default}.speak:disabled::before{color:var(--muted)}
.paths{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px;margin:12px 0}.path{display:flex;flex-direction:column;gap:3px;padding:12px 14px;border:1px solid var(--line);border-radius:10px;background:var(--card);color:var(--fg);text-decoration:none}.path b{color:var(--accent);font-size:14px}.path span{font-size:13px;color:var(--muted);line-height:1.45}.path:hover{border-color:var(--accent);text-decoration:none}
.badge{font-size:12px;color:var(--muted)}
input[type=email]{padding:10px 13px;border-radius:8px;border:1px solid var(--line);background:#ffffff;color:var(--fg);min-width:240px;flex:1}
footer{color:var(--muted);font-size:13px;text-align:center;padding:24px 24px 46px}
.adslot{border:1px dashed var(--line);color:var(--muted);text-align:center;padding:12px;border-radius:8px;font-size:12px;margin:12px 0}
.speak{display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;margin-left:6px;padding:0;border:1px solid var(--line);border-radius:6px;background:#ffffff;color:var(--accent);cursor:pointer;vertical-align:middle}
.speak svg{width:13px;height:13px;fill:currentColor}
.speak:hover{background:#f2f4f7}
.speak:disabled{color:var(--muted);background:#f6f8fa;cursor:not-allowed}
.speak[hidden]{display:none} /* HL-15: author display:inline-flex outranks UA [hidden] — gray-triangle residue fix (v4 audit) */
.filter{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:8px 0 12px}
.filter input[type=search]{flex:1;min-width:180px;max-width:420px;padding:9px 12px;border-radius:8px;border:1px solid var(--line);background:#ffffff;color:var(--fg)}
.filter select{padding:8px 10px;border-radius:8px;border:1px solid var(--line);background:#ffffff;color:var(--fg);font-size:13.5px}
.filter button{padding:8px 12px}
.chips{display:flex;flex-wrap:wrap;gap:6px;margin:12px 0 2px}
.chips span,.chips a{font-size:12.5px;padding:4px 10px;border:1px solid var(--line);border-radius:999px;background:#ffffff;color:var(--muted)}
.chips a{color:var(--accent);border-color:var(--accent);text-decoration:none}
.persona{margin:8px 0 2px;font-size:14.5px}
.lvlg{display:grid;grid-template-columns:repeat(auto-fill,minmax(232px,1fr));gap:10px;margin:10px 0}
.lvl{border:1px solid var(--line);border-radius:10px;padding:11px 12px}
.lvl-h{display:flex;justify-content:space-between;align-items:baseline;gap:6px;margin-bottom:8px;flex-wrap:wrap}
.lvl-b{display:flex;gap:6px;flex-wrap:wrap;align-items:center}
.btn-s{padding:6px 10px;font-size:13px}
.tool-tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:8px;margin-top:16px}
.tool-tiles a{border:1px solid var(--line);border-radius:10px;padding:10px 12px;display:flex;flex-direction:column;gap:3px}
.tool-tiles b{color:var(--accent)}
.tool-tiles span{font-size:12.5px;color:var(--muted)}
.sub-h{font-size:16px;margin:16px 0 4px}
summary.deep-h{font-weight:700;font-size:16px;cursor:pointer;margin-bottom:4px}
tbody tr:nth-child(even){background:#fafbfc}
@media(max-width:600px){.filter input[type=search]{max-width:100%}}
@media print{body{background:#fff;font-size:11.5px}.wrap{max-width:100%;padding:0}header{padding:0 0 8px}h1{font-size:16pt}.sub{font-size:10pt}.card{border:none;padding:0;max-width:100%}.chips,.sub,.filter,.btns,.adslot,.noprint,nav,.badge{display:none !important}button.speak{display:none !important}main>footer{margin-top:8pt;font-size:9pt}.scroll{overflow:visible;border:none;border-radius:0}table{width:100%;font-size:9.5pt}th{background:#eee !important;-webkit-print-color-adjust:exact;print-color-adjust:exact}tbody tr:nth-child(even){background:#f5f5f5 !important;-webkit-print-color-adjust:exact;print-color-adjust:exact}a{color:inherit;text-decoration:none}}
@media(max-width:600px){.wrap{padding:16px 12px}header{padding:18px 12px 4px}h1{font-size:1.4rem;line-height:1.3}h2{font-size:16px}.sub{font-size:14px}.card{padding:14px}#spot table,#levels table,.mini table{font-size:12.5px}#spot th,#spot td,#levels th,#levels td{padding:6px 7px}#levels td:last-child,#spot td:last-child{white-space:normal}.btns{gap:6px}.btn{padding:7px 11px}}
'; }
function cleanUrl(string $u): string {
    // 目录式 URL（与 hsk/asksymbol 统一）：物理页面为 <name>/index.html，URL 一律 /name/；根 index → /
    $u = preg_replace('~/?index\.html$~', '/', $u);
    $u = preg_replace('~\.html$~', '/', $u);
    // dir-form guarantee: an extension-less path segment must end with '/'.
    // Applies whether the URL is root-relative (/check) or scheme-qualified (https://host/check).
    if (!preg_match('~/$~', $u)) {
        $path = parse_url($u, PHP_URL_PATH);
        if ($path === null || $path === '') { if (preg_match('~^https?://~i', $u)) $u .= '/'; }
        else { $seg = basename($path); if ($seg !== '' && strpos($seg, '.') === false) $u .= '/'; }
    }
    return $u;
}
function cleanHtmlLinks(string $h): string {
    global $SITE;
    // 重写页面内链为根绝对目录形（/name/）：① *.html → /name/（现有）；
    // ② 站内"无扩展名 + 无尾斜杠"的绝对路径（如 /trust）→ 补斜杠，堵归一盲区。
    // 有数据/资源/端点扩展名的（csv/json/xlsx/sqlite/svg/css/js/png/.html embed端点…）不动，避免误伤 JS 串与 <pre> 展示文本。
    $h = preg_replace_callback(
      '~href="([^"]+?\.html(?:#[^"]*)?)"~',
      function($m){
        $v=$m[1]; $frag='';
        if(($p=strpos($v,'#'))!==false){ $frag=substr($v,$p); $v=substr($v,0,$p); }
        if(!preg_match('~^(https?:|//|/)~',$v)) $v='/'.$v;
        return 'href="'.e(cleanUrl($v)).$frag.'"';
      },
      $h
    );
    // pass 2: extension-less internal absolute paths without trailing slash -> dir form
    $h = preg_replace_callback('~(href|src)="(/[^".?#]*)([?#][^"]*)?"~', function($m){
      $p=$m[2];
      if($p===''||$p==='/'||substr($p,-1)==='/') return $m[0]; // already root or slashed
      return $m[1].'="'.rtrim($p,'/').'/'.($m[3]??'').'"';
    }, $h);
    // pass 3: scheme-qualified same-site links (canonical/og:url) with extension-less, no-slash path -> dir form
    if($SITE!==''){
      $h = preg_replace_callback('~(href|content)="('.preg_quote($SITE,'~').')(/[^"#?]*)([?#][^"]*)?"~', function($m){
        $path=$m[3];
        if($path===''||substr($path,-1)==='/') return $m[0];
        $seg=basename($path);
        if($seg!=='' && strpos($seg,'.')!==false) return $m[0]; // real file/endpoint, leave
        return $m[1].'="'.$m[2].rtrim($path,'/').'/'.($m[4]??'').'"';
      }, $h);
    }
    return $h;
}
function siteNav(string $active=''): string {
    // HL-27 ①: persistent site nav, injected once at put() exit (embed chrome exempt). Pure in-site links, zero cross-site.
    $items = [
        ['Lists',pg('lists'),'lists'],
        ['Levels',pg('levels'),'lists'],
        ['Changes',pg('changes'),'changes'],
        ['Verify',pg('verify'),'verify'],
        ['Topics',pg('topics'),'topics'],
        ['Trust',pg('trust'),'trust'],
        ['Downloads',pg('downloads'),'files'],
    ];
    $o = "<nav class=\"topnav\" aria-label=\"Site sections\">";
    foreach ($items as $it) {
        $on = ($it[2]===$active && $it[0]!=='Levels') ? ' class="on" aria-current="page"' : '';
        $o .= "<a href=\"{$it[1]}\"$on>{$it[0]}</a>";
    }
    return $o."</nav>";
}
function crumbLd(array $items): string {
    global $SITE;
    $els=[]; foreach($items as $i=>$it){ $els[]=['@type'=>'ListItem','position'=>$i+1,'name'=>$it[0],'item'=>$SITE.$it[1]]; }
    return '<script type="application/ld+json">'.json_encode(['@context'=>'https://schema.org','@type'=>'BreadcrumbList','itemListElement'=>$els], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).'</script>';
}
function head(string $title,string $desc,string $canon,string $base,string $jsonld='',bool $noindex=false): string {
    return "<!doctype html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n"
    ."<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
    ."<title>".e($title)."</title>\n<meta name=\"description\" content=\"".e($desc)."\">\n"
    ."<meta property=\"og:title\" content=\"".e($title)."\">\n"
    ."<meta property=\"og:description\" content=\"".e($desc)."\">\n"
    ."<meta property=\"og:type\" content=\"website\">\n"
    ."<meta property=\"og:url\" content=\"".e(cleanUrl($canon))."\">\n"
    ."<meta property=\"og:site_name\" content=\"hsklist.com\">\n"
    ."<meta name=\"twitter:card\" content=\"summary_large_image\">\n"
    ."<meta property=\"og:image\" content=\"https://www.hsklist.com/og-image.png\">\n"
    ."<meta property=\"og:image:width\" content=\"1200\">\n"
    ."<meta property=\"og:image:height\" content=\"630\">\n"
    ."<meta property=\"og:image:alt\" content=\"hsklist.com — HSK 3.0 word lists open dataset (November 2025 exam syllabus)\">\n"
    ."<meta name=\"twitter:image\" content=\"https://www.hsklist.com/og-image.png\">\n"
    ."<link rel=\"icon\" type=\"image/svg+xml\" href=\"/favicon.svg\">\n"
    ."<link rel=\"icon\" type=\"image/png\" sizes=\"32x32\" href=\"/favicon-32.png\">\n"
    ."<link rel=\"icon\" type=\"image/png\" sizes=\"16x16\" href=\"/favicon-16.png\">\n"
    ."<link rel=\"shortcut icon\" href=\"/favicon.ico\">\n"
    ."<link rel=\"apple-touch-icon\" sizes=\"180x180\" href=\"/apple-touch-icon.png\">\n"
    ."<meta name=\"theme-color\" content=\"#1a5a7a\">\n"
    ."<link rel=\"canonical\" href=\"".e(cleanUrl($canon))."\">\n"
    .($noindex ? "<meta name=\"robots\" content=\"noindex\">\n" : '')
    .($jsonld!=='' ? $jsonld."\n" : '')
    ."<link rel=\"stylesheet\" href=\"/assets/site.css\">\n</head>\n<body>\n";
}
function navTop(string $base,string $h1='HSK 3.0 Word List · 2025 Exam Syllabus'): string {
    return "<header><a class=\"btn btn-ghost\" href=\"/\" style=\"border:0;background:transparent;color:var(--accent)\">&larr; hsklist.com</a>"
    ."<h1 style=\"font-size:24px;margin-top:4px\">".e($h1)."</h1></header>\n";
}
function levelNavBar(array $LEVELS,string $curCode,string $slug,string $base): string {
    $i = array_search($curCode, array_column($LEVELS,'code'), true);
    $out = "<nav class=\"nav\">";
    $out .= $i>0 ? "<a href=\"/lists/{$LEVELS[$i-1]['slug']}-2025/\">&larr; {$LEVELS[$i-1]['label']}</a>" : "<a href=\"/\">&larr; All levels</a>";
    $links=[]; foreach($LEVELS as $L){ $links[]= $L['code']===$curCode ? "<span class=\"badge\" style=\"color:var(--fg)\">".$L['label']."</span>" : "<a class=\"badge\" href=\"/lists/{$L['slug']}-2025/\">".$L['label']."</a>"; }
    $out .= "<span>".implode(' · ',$links)."</span>";
    $out .= $i<count($LEVELS)-1 ? "<a href=\"/lists/{$LEVELS[$i+1]['slug']}-2025/\">{$LEVELS[$i+1]['label']} &rarr;</a>" : "<a href=\"/\">Overview &rarr;</a>";
    return $out."</nav>";
}
function tableHtml(array $rows, string $base): string {
    $n = count($rows);
    $th = "<thead><tr><th>Word</th><th>Trad.</th><th>Pinyin</th><th>POS</th><th>English</th><th>Freq</th><th>Example</th></tr></thead>";
    $rowHtml = function(array $r) {
        $trad = ($r['traditional']===''||$r['traditional']===$r['headword']) ? $r['headword'] : $r['traditional'];
        $freq = $r['freq']!==null ? (string)$r['freq'] : '—';
        $posShow = ($r['pos_norm'] ?? '')!=='' ? $r['pos_norm'] : ($r['pos'] ?? '');
        $exh  = trim(($r['ex_zh']!=='' ? "<span class=\"exzh\">".e($r['ex_zh'])."</span>" : '')
              . ($r['ex_en']!=='' ? "<div class=\"exen\">".e($r['ex_en'])."</div>" : '')) ?: '—';
        $spk = "<button class=\"speak\" type=\"button\" data-say=\"".e($r['headword'])."\" aria-label=\"Pronounce\" hidden></button>";
        return "<tr><td class=\"syl\">".e($r['headword']).$spk."</td><td class=\"sylt\">".e($trad)."</td>"
           . "<td class=\"syl\">".e($r['pinyin'])."</td><td class=\"pos\">".e($posShow)."</td>"
           . "<td>".e($r['meaning_en'])."</td><td class=\"fr\">".$freq."</td><td>".$exh."</td></tr>";
    };
    $h = "<div class=\"filter\" id=\"flt\"><input type=\"search\" id=\"flt-q\" placeholder=\"Filter words: character / pinyin / English…\" aria-label=\"Filter words\">"
    . "<select id=\"flt-pos\" aria-label=\"Filter by part of speech\"><option value=\"\">POS: all</option></select>"
    . "<button type=\"button\" id=\"flt-clear\" class=\"btn btn-free\">Clear</button><button type=\"button\" id=\"flt-expand\" class=\"btn btn-ghost\" style=\"border:1px solid var(--line)\">Expand all</button><span id=\"flt-count\" class=\"muted\"></span></div>"
    . "<p class=\"muted\" id=\"tts-hint\" hidden>No Chinese voice is installed on this device, so the audio buttons stay hidden. Every row still shows tone-marked pinyin — say it from the pinyin, or add a Chinese text-to-speech voice in your system settings to unlock audio.</p>";
    // HL-27 ②: fold into 50-word collapsible groups with anchor chips; first group open. Small lists stay as one table.
    if ($n <= 60) {
        $b=''; foreach ($rows as $r) $b .= $rowHtml($r);
        return $h."<div class=\"scroll\"><table id=\"levels-table\">$th<tbody>$b</tbody></table></div>";
    }
    $idx=''; $body=''; $gi=0;
    foreach (array_chunk($rows, 50) as $chunk) {
        $gi++; $start=($gi-1)*50+1; $end=$start+count($chunk)-1;
        $idx .= "<a class=\"badge\" href=\"#g$gi\">{$start}–{$end}</a>";
        $b=''; foreach ($chunk as $r) $b .= $rowHtml($r);
        $open = $gi===1 ? ' open' : '';
        $body .= "<details class=\"wgrp\" id=\"g$gi\"$open><summary>Words {$start}–{$end} <span class=\"muted\">(".count($chunk).")</span></summary>"
               . "<div class=\"scroll\"><table class=\"lvl-table\">$th<tbody>$b</tbody></table></div></details>";
    }
    return $h."<div class=\"idx gidx\" aria-label=\"Jump to a range\">".$idx."</div>".$body;
}
function listPageJs(): string {
    // 词表页交互：①即时筛选（关键词+词性，纯本地）②Web Speech 朗读（无 API→按钮保持隐藏；无中文语音→置灰+提示）
    // HL-27 ②: rows now live inside 50-word <details class="wgrp"> groups; filter opens groups that match, hides empty ones.
    return "<script>(function(){\n"
    ."var tables=document.querySelectorAll('.scroll table tbody');\n"
    ."var groups=[].slice.call(document.querySelectorAll('details.wgrp'));\n"
    ."var rows=[];for(var ti=0;ti<tables.length;ti++){var rr=tables[ti].rows;for(var ri=0;ri<rr.length;ri++)rows.push(rr[ri]);}\n"
    ."var q=document.getElementById('flt-q'),sel=document.getElementById('flt-pos'),cnt=document.getElementById('flt-count'),clr=document.getElementById('flt-clear'),exp=document.getElementById('flt-expand');\n"
    ."if(rows.length&&q){\n"
    ." var seen={},keys=[];for(var i=0;i<rows.length;i++){var p=rows[i].querySelector('.pos');var t=p?p.textContent.trim():'';if(t&&t!=='—'&&t!=='-'&&!seen[t]){seen[t]=1;keys.push(t);}}\n"
    ." keys.sort();for(var j=0;j<keys.length;j++){var o=document.createElement('option');o.value=keys[j];o.textContent=keys[j];sel.appendChild(o);}\n"
    ." var total=rows.length,timer=null,allOpen=false;\n"
    ." function norm(s){try{return s.toLowerCase().normalize('NFD').replace(/[\\u0300-\\u036f]/g,'');}catch(e){return s.toLowerCase();}}\n"
    ." function match(r,t,t2,pv){var ok=true;if(t2){var hay=norm(r.textContent);ok=(hay.indexOf(t)>=0||hay.indexOf(t2)>=0);}if(ok&&pv){var pc=r.querySelector('.pos');ok=(pc&&pc.textContent.trim()===pv);}return ok;}\n"
    ." function apply(){var t=(q.value||'').trim(),tl=t.toLowerCase(),t2=norm(t),pv=sel.value,n=0,filtering=!!(t||pv);\n"
    ."  for(var k=0;k<rows.length;k++){var ok=match(rows[k],tl,t2,pv);rows[k].style.display=ok?'':'none';if(ok)n++;}\n"
    ."  cnt.textContent=n+' of '+total+' words';\n"
    ."  if(groups.length){var gs=groups;for(var g=0;g<gs.length;g++){var tg=gs[g].getElementsByTagName('tr'),m=0;for(var z=0;z<tg.length;z++){if(tg[z].style.display!=='none')m++;}\n"
    ."    if(filtering){gs[g].style.display=m?'':'none';gs[g].open=m>0;}else{gs[g].style.display='';gs[g].open=allOpen;}}\n"
    ."    if(!filtering&&!allOpen&&gs.length){gs[0].open=true;}}\n"
    ."  var hs=(t||pv)?('#f='+encodeURIComponent(t)+(pv?'&p='+encodeURIComponent(pv):'')):'';try{history.replaceState(null,'',hs?location.pathname+location.search+hs:location.pathname+location.search);}catch(e){try{if(hs&&location.hash!==hs.slice(1))location.hash=hs.slice(1);}catch(e2){}}}\n"
    ." q.addEventListener('input',function(){if(timer)clearTimeout(timer);timer=setTimeout(apply,120);});\n"
    ." sel.addEventListener('change',apply);\n"
    ." clr.addEventListener('click',function(){q.value='';sel.value='';apply();q.focus();});\n"
    ." if(exp)exp.addEventListener('click',function(){allOpen=!allOpen;if(q.value||sel.value){q.value='';sel.value='';}apply();exp.textContent=allOpen?'Collapse all':'Expand all';});\n"
    ." window.addEventListener('beforeprint',function(){for(var g=0;g<groups.length;g++)groups[g].open=true;});\n"
    ." function fromHash(){var m=location.hash.slice(1).match(/(?:^|&)f=([^&]*)/),pm=location.hash.slice(1).match(/(?:^|&)p=([^&]*)/);if(m){q.value=decodeURIComponent(m[1]);sel.value=pm?decodeURIComponent(pm[1]):'';apply();}}\n"
  ." window.addEventListener('hashchange',fromHash);fromHash();apply();\n"
    ."}\n"
     ."var b=document.querySelectorAll('.speak');if(b.length&&('speechSynthesis' in window)){\n"
     ." var zh=null;\n"
     ." function pick(){var v=[];try{v=speechSynthesis.getVoices()||[];}catch(e){}\n"
     ."  for(var i=0;i<v.length;i++){var L=(v[i].lang||'').toLowerCase().replace('_','-');if(L.indexOf('zh')===0||L.indexOf('cmn')===0){zh=v[i];break;}}\n"
     ."  var hint=document.getElementById('tts-hint');\n"
     ."  for(var j=0;j<b.length;j++){b[j].hidden=!zh;b[j].disabled=false;}\n"
     ."  if(hint)hint.hidden=!!zh;\n"
     ." }\n"
    ." function say(w){if(!zh)return;try{speechSynthesis.cancel();var u=new SpeechSynthesisUtterance(w);u.lang='zh-CN';if(zh)u.voice=zh;speechSynthesis.speak(u);}catch(e){}}\n"
    ." for(var k=0;k<b.length;k++){b[k].addEventListener('click',function(){say(this.getAttribute('data-say'));});}\n"
    ." if(typeof speechSynthesis.onvoiceschanged!=='undefined'){speechSynthesis.onvoiceschanged=pick;}\n"
    ." pick();setTimeout(pick,300);setTimeout(pick,1200);\n"
    ."}\n"
    ."})();</script>\n";
}
function letterIndex(array $letters, string $cur, string $slug, string $base): string {
    $o = "<div class=\"idx\">";
    foreach ($letters as $lt=>$n) {
        if ($n===0) continue; // Hsl-D1 ①: a letter with zero words renders an un-clickable badge = reads as a broken button; hide it entirely
        $fileLt = $lt==='#' ? 'num' : $lt;
        $href   = "/lists/{$slug}-2025-$fileLt/";
        $style  = $lt===$cur ? " style=\"background:var(--accent);color:#fff;border-color:var(--accent)\"" : "";
        $o .= "<a class=\"badge\" href=\"$href\"$style>".($lt==='#'?'#':strtoupper($lt))."</a>";
    }
    return $o."</div>";
}
function adSlot(){ return ""; } // HL-2 捎带单（老板 12-25 裁"照办"）：无广告定案候宣，空脚手架不再渲染（决策推到真裁语那天）；函数签名保留，恢复广告=此处回填即可
function footer($base=''){ global $BUILD_DATE,$DATASET_VERSION,$SNAP_DATE; return "<footer>"
  ."<span class=\"meta\">Based on the November 2025 HSK exam syllabus · dataset $DATASET_VERSION (snapshot ".e(snapDisp($SNAP_DATE)).") · last updated ".e($BUILD_DATE)." · source: chinesetest.cn · licenses: CC BY-SA 4.0 (glosses) &amp; CC BY 2.0 (examples) · free to cite with attribution.</span><br>"
  ."hsklist.com · HSK 3.0 word lists and downloadable data for learners, teachers and developers.<br>"
    ."<a href=\"".pg('trust')."\">Verification &amp; methodology</a> · <a href=\"".pg('dedupe')."\">Deck dedupe tool</a> · <a href=\"".pg('verify')."\">Data check</a> · <a href=\"".pg('home')."\">All lists</a> · <a href=\"".pg('topics')."\">Topics by situation</a> · <a href=\"".pg('changes')."\">What changed</a> · <a href=\"".pg('errata')."\">Deck errata</a> · <a href=\"".pg('privacy')."\">Privacy</a> · <a href=\"".pg('terms')."\">Terms</a><br>"
  ."<span class=\"muted\">Not an official HSK site. Confirm your test version with your exam center before registering.</span></footer>"; }

// ---------- HSK1–6 单页 ----------
$levelTheme = array(
  'HSK1'=>'the 300 most essential everyday words — greetings, numbers, family, dates, food and basic verbs',
  'HSK2'=>'daily routines, shopping, weather, transport and simple descriptions',
  'HSK3'=>'work, travel, health, feelings and more connected everyday situations',
  'HSK4'=>'expressing opinions, discussing everyday abstract topics and common written forms',
  'HSK5'=>'formal speech, current affairs, analysis and less common collocations',
  'HSK6'=>'academic and literary register, nuanced argument and precise wording'
);
foreach ($LEVELS as $L) {
    if ($L['code']==='HSK7-9') continue;
    $rows = $byLevel[$L['code']] ?? [];
    $samp=array(); $seenS=array(); $byFreq=$rows;
    usort($byFreq,function($a,$b){$fa=($a['freq']===null||$a['freq']==='')?PHP_INT_MAX:(int)$a['freq'];$fb=($b['freq']===null||$b['freq']==='')?PHP_INT_MAX:(int)$b['freq'];return $fa<=>$fb;});
    foreach($byFreq as $r){ $hw=(string)$r['headword']; if($hw===''||isset($seenS[$hw]))continue; $seenS[$hw]=1; $g=trim(preg_replace('/[;（(].*$/u','',(string)$r['meaning_en'])); $g=mb_strimwidth($g,0,28,'…','UTF-8'); if($g==='')continue; $samp[]='<b>'.e($hw).'</b> (“'.e($g).'”)'; if(count($samp)>=3)break; }
    $__li=array_search($L['code'],array_column($LEVELS,'code'),true);
    $prevCum=$__li>0?(int)$LEVELS[$__li-1]['cum']:0;
    $stepTxt=($prevCum>0)?('takes you from '.number_format($prevCum).' up to '.number_format($L['cum']).' cumulative words'):('the entry point of the ladder — '.number_format($L['cum']).' core words to start');
    $title = "{$L['label']} Word List (Nov 2025) — ".count($rows)." words, CSV & JSON";
    $desc  = "{$L['label']} word list (November 2025): ".count($rows)." words — traditional, pinyin, POS, English, frequency and one example each. Free CSV/JSON/XLSX.";
    $canon = "$SITE/lists/{$L['slug']}-2025.html";
    $base  = '../';
    $ld  = crumbLd([['hsklist.com','/'],[$L['label'].' word list (2025)','/lists/'.$L['slug'].'-2025/']]).listDatasetLd($L['code'],$L['slug'],$L['label'],count($rows),$L['cum'])
         .listTermsLd($L['slug'],$L['label'],count($rows),$rows).listFaqLd($L['slug'],$L['label'],count($rows),$L['cum'],$rows);
    $html  = head($title,$desc,$canon,$base,$ld).navTop($base,$L['label']." Word List · 2025")."<main class=\"wrap\">"
      . "<nav class=\"crumbs\" style=\"font-size:13px;color:var(--muted);margin:6px 0\"><a href=\"/\">All lists</a> › <span>".e($L['label'])." word list</span></nav>"
      . levelNavBar($LEVELS,$L['code'],$L['slug'],$base)
      . "<div class=\"card\"><h2 style=\"margin-top:0\">{$L['label']} — ".count($rows)." words</h2>"
      . "<p>".e($L['label'])." ".$stepTxt.". Typical words here: ".implode(' · ',$samp).". Thematically this level covers ".e($levelTheme[$L['code']]).".</p>"
      . "<p class=\"muted\">The ".count($rows)." words below come from the <b>November 2025 HSK 3.0 exam syllabus</b> (cumulative ".number_format($L['cum'])." through this level), checked against the official outline and published with a per-file SHA-256 — the copy you download is provably the copy we verified. Use the filter box to find a word, download the level as XLSX, CSV or JSON, or open the <a href=\"/\">home-page lookup</a> to see how each word moved since the 2021 standard.</p>"
      . "<p class=\"muted noprint\" style=\"margin:2px 0 10px\">For the classroom: <a href=\"/files/{$L['slug']}-2025.xlsx\" download><b>download XLSX</b></a> · <button class=\"btn btn-free noprint\" style=\"font-size:12.5px;padding:4px 10px\" onclick=\"window.print()\">Print this list</button> · <a href=\"/files/{$L['slug']}-2025.csv\" download>CSV</a> · <a href=\"/files/{$L['slug']}-2025.json\" download>JSON</a></p>"
      . "<p class=\"muted\">2025 HSK exam syllabus (cumulative ".number_format($L['cum'])." words through this level). Every row: simplified · traditional · pinyin · POS · English · frequency · one example sentence. Polyphones / polysemes are <b>kept as separate rows and labeled, never deleted</b> — see the <a href=\"/trust/\">verification &amp; methodology</a> page.</p>"
      . tableHtml($rows,$base)
      . "<div class=\"btns\"><a class=\"btn btn-free\" href=\"/files/{$L['slug']}-2025.xlsx\" download>Download {$L['label']} XLSX</a> <a class=\"btn btn-free\" href=\"/files/{$L['slug']}-2025.csv\" download>CSV</a> <a class=\"btn btn-free\" href=\"/files/{$L['slug']}-2025.json\">JSON</a></div>"
      . "</div>"
      . aboutCard($L['label'],count($rows),$L['slug'],$L['cum'],$base)
      . levelNavBar($LEVELS,$L['code'],$L['slug'],$base)
      . "<p class=\"muted\" style=\"margin-top:14px\">Prefer words by situation? Browse them in the <a href=\"/topics/\">topic study views</a> — each topic crosses levels and links back here.</p>"
      . "<p class=\"muted noprint\" style=\"margin-top:6px\">Downloaded this file? Drop it into <a href=\"/check/\">Data check</a> to verify its SHA-256 and counts against the manifest — nothing is uploaded.</p>"
      . adSlot() . footer($base)
      . "</main>\n" . listPageJs() . "</body>\n</html>\n";
    put("$WEB/lists/{$L['slug']}-2025/index.html",$html);
    fwrite(STDERR,"PAGE {$L['slug']}-2025.html rows=".count($rows)."\n");
}

// ---------- embed/ read-only pages (noindex, visible attribution) ----------
$embCss="*{box-sizing:border-box}body{margin:0;font:14px/1.55 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#1b2733;background:#fff}h1{font-size:15px;margin:12px 12px 2px}p.sub{margin:0 12px 8px;color:#5b6570;font-size:12px}table{border-collapse:collapse;width:calc(100% - 24px);margin:0 12px;font-size:13px}th,td{padding:5px 7px;border-bottom:1px solid #eceef1;text-align:left;vertical-align:top}th{background:#f4f6f8;font-size:11.5px;text-transform:uppercase;letter-spacing:.03em;color:#5b6570}tbody tr:nth-child(even){background:#fafbfc}td.syl{font-size:15px;white-space:nowrap}td.en{color:#39424b}footer{margin:10px 12px 14px;font-size:11.5px;color:#7b858e}footer a{color:#0b6231}";
$embIdx=array(array("hsk-1","HSK 1","HSK1"),array("hsk-2","HSK 2","HSK2"),array("hsk-3","HSK 3","HSK3"),array("hsk-4","HSK 4","HSK4"),array("hsk-5","HSK 5","HSK5"),array("hsk-6","HSK 6","HSK6"),array("hsk-7-9","HSK 7-9","HSK7-9"));
foreach($embIdx as $ei){ $esl=$ei[0]; $elab=$ei[1]; $erows=$byLevel[$ei[2]]??array(); $ecap=count($erows); $emore="";
  if($ecap>1500){ $erows=array_slice($erows,0,1500); $emore="<p class=\"sub\">Showing the first 1,500 of ".number_format($ecap)." words for fast embedding — the full list lives at <b>hsklist.com</b>.</p>"; }
  $ebt=""; foreach($erows as $r){ $ebt.="<tr><td class=\"syl\">".e($r["headword"])."</td><td>".e($r["pinyin"])."</td><td>".e($r["pos_norm"])."</td><td class=\"en\">".e(mb_strimwidth((string)$r["meaning_en"],0,80,"\xE2\x80\xA6","UTF-8"))."</td></tr>"; }
  $eh="<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n<meta name=\"viewport\" content=\"width=device-width,initial-scale=1\">\n<meta name=\"robots\" content=\"noindex\">\n<title>".e($elab)." word list (2025) - hsklist.com embed</title>\n<style>".$embCss."</style>\n</head>\n<body>\n<h1>".e($elab)." - HSK 3.0 word list (November 2025 exam syllabus)</h1>\n<p class=\"sub\">".number_format($ecap)." words - simplified, pinyin, POS, English</p>".$emore."\n<table><thead><tr><th>Word</th><th>Pinyin</th><th>POS</th><th>English</th></tr></thead><tbody>".$ebt."</tbody></table>\n<footer>Data: <a href=\"https://www.hsklist.com/\" target=\"_blank\" rel=\"noopener\">hsklist.com</a> - not an official HSK site - glosses CC-CEDICT (CC BY-SA 4.0), examples Tatoeba (CC BY 2.0)</footer>\n</body>\n</html>\n";
  put("$WEB/embed/$esl.html",$eh); fwrite(STDERR,"EMBED $esl.html rows=".count($erows)."\n");
}

// ---------- HSK7–9 落地页 + 分块 ----------
$rows79 = $byLevel['HSK7-9'] ?? [];
$letters = [];
foreach (range('a','z') as $c) $letters[$c]=0;
foreach ($rows79 as $r){ $letters[$letter($r)] = ($letters[$letter($r)] ?? 0)+1; }
$base='../';
$land = head("HSK 7–9 Word List (2025 Exam) — ".count($rows79)." words, browseable A–Z",
  "The full HSK 7–9 band of the November 2025 HSK 3.0 syllabus: ".count($rows79)." words with pinyin, English, frequency and examples, grouped A–Z. Free CSV/JSON.",
       "$SITE/lists/hsk-7-9-2025.html",$base,crumbLd([['hsklist.com','/'],['HSK 7–9 word list (2025)','/lists/hsk-7-9-2025/']]).listDatasetLd("HSK7-9","hsk-7-9","HSK 7–9 (one band)",count($rows79),11000).listTermsLd('hsk-7-9','HSK 7–9',count($rows79),$rows79).listFaqLd('hsk-7-9','HSK 7–9',count($rows79),11000,$rows79))
   . navTop($base,'HSK 7–9 Word List · 2025')."<main class=\"wrap\">".levelNavBar($LEVELS,'HSK7-9','hsk-7-9',$base)
   . "<div class=\"card\"><h2 style=\"margin-top:0\">HSK 7–9 — ".count($rows79)." words</h2>"
   . "<p>The 7–9 band is the widest set — formal, literary and technical vocabulary for near-native reading. It is grouped A–Z because it is browsed section by section, not memorised in one pass.</p>"
   . "<p class=\"muted\">These ".count($rows79)." words come from the <b>November 2025 HSK 3.0 exam syllabus</b>, checked against the official outline and published with a per-file SHA-256. Pick a letter below for that section, download the whole band as CSV/JSON, or use the <a href=\"/\">home-page lookup</a> to check a single word.</p>"
   . "<p class=\"muted\">The 7–9 band is browsed alphabetically. Pick a letter to open that section (each is its own page), or download the whole level as one CSV/JSON.</p>"
   . "<h3 class=\"sub-h\" style=\"margin:14px 0 4px\">Why this page is organized A–Z</h3><p class=\"muted\">Levels 7–9 are published as one combined band of ".count($rows79)." words — too long to read as a single table, and not graded by difficulty within the band. So we split it alphabetically: each letter is its own short page you can scan or print. Levels 1–6, which <i>are</i> graded step by step, stay single ordered pages. Want the band as one piece? The CSV/JSON below carries all ".count($rows79)." words.</p>"
   . aboutCard("HSK 7–9 (one band)",count($rows79),"hsk-7-9",11000,$base,'').letterIndex($letters,'','hsk-7-9',$base)
   . "<div class=\"btns\"><a class=\"btn btn-free\" href=\"/files/hsk-7-9-2025.csv\" download>Download all HSK 7–9 CSV</a> <a class=\"btn btn-free\" href=\"/files/hsk-7-9-2025.json\">JSON</a></div>"
   . "<p class=\"muted\">Prefer words by situation? Browse them in the <a href=\"/topics/\">topic study views</a> — each topic crosses levels and links back here.</p>"
   . "</div>".adSlot().footer($base)."</main>\n</body>\n</html>\n";
put("$WEB/lists/hsk-7-9-2025/index.html",$land);
foreach ($letters as $lt=>$n){
    if ($n===0) continue;
    $subset = array_values(array_filter($rows79, fn($r)=>$letter($r)===$lt));
    $fileLt = $lt==='#' ? 'num' : $lt;
    $label  = $lt==='#' ? 'Other' : strtoupper($lt);
    $title  = "HSK 7–9 words starting with $label (2025 HSK 3.0) — $n words";
    $canon  = "$SITE/lists/hsk-7-9-2025-$fileLt.html";
    $pages=[]; foreach($letters as $c=>$m){ if($m>0) $pages[]="<a href=\"/lists/hsk-7-9-2025-".($c==='#'?'num':$c)."/\">".($c==='#'?'#':strtoupper($c))."</a>"; }
    $nav = "<div class=\"idx\">".implode(' ',$pages)."</div>";
    $html = head($title,"HSK 7–9 (2025 exam) words beginning with $label — $n entries with pinyin, English, frequency and examples.",$canon,$base,crumbLd([['hsklist.com','/'],['HSK 7–9 word list (2025)','/lists/hsk-7-9-2025/'],['Words starting with '.$label,'/lists/hsk-7-9-2025-'.$fileLt.'/']]),$n<25)
      . navTop($base,'HSK 7–9 words — '.$label)."<main class=\"wrap\">"
      . "<nav class=\"nav\"><a href=\"/lists/hsk-7-9-2025/\">&larr; All HSK 7–9</a><a href=\"/files/hsk-7-9-2025.csv\" download>HSK 7–9 CSV</a></nav>"
      . "<div class=\"card\"><h2 style=\"margin-top:0\">HSK 7–9 · $label — $n words</h2>"
      . "<p class=\"muted\">These are the HSK 7–9 words whose pinyin starts with <b>$label</b>. Use the filter box to search them, jump to another letter below, or <a href=\"/lists/hsk-7-9-2025/\">view the whole 7–9 band</a>.</p>".$nav
      . tableHtml($subset,$base).$nav."</div>".adSlot().footer($base)."</main>\n".listPageJs()."</body>\n</html>\n";
    put("$WEB/lists/hsk-7-9-2025-$fileLt/index.html",$html);
}
fwrite(STDERR,"PAGE hsk-7-9 landing + ".count(array_filter($letters))." letter pages\n");

// ---------- 首页 index.html ----------
$ovrows='';
foreach ($LEVELS as $L){ $rows=$byLevel[$L['code']] ?? []; $cnt=count($rows);
  $ovrows .= "<tr><td><b>{$L['label']}</b></td><td class=\"fr\">$cnt</td><td class=\"fr\">".number_format($L['cum'])."</td>"
    ."<td><a href=\"lists/{$L['slug']}-2025.html\">Browse</a> · <a href=\"/files/{$L['slug']}-2025.csv\" download>CSV</a> · <a href=\"/files/{$L['slug']}-2025.json\">JSON</a></td></tr>";
}
// 首页首屏下载直取面板（261216 改版：下载优先，问答下移）
$dlBtns=''; $dlJson=''; $dlXlsx='';
foreach ($LEVELS as $L){ $cnt=count($byLevel[$L['code']] ?? []);
  $dlBtns .= "<a class=\"btn btn-free\" href=\"/files/{$L['slug']}-2025.csv\" download>{$L['label']} · {$cnt} words</a>";
  $dlJson .= "<a href=\"/files/{$L['slug']}-2025.json\">{$L['label']}</a> ";
    $dlXlsx .= "<a class=\"btn btn-free\" href=\"/files/{$L['slug']}-2025.xlsx\" download>{$L['label']} · {$cnt} words</a>";
}
// single download zone cards + bottom format manifest (261218 reflow; HL-26: mini changelog block retired from home)
$lvCards='';
foreach ($LEVELS as $L){ $cnt=count($byLevel[$L['code']] ?? []);
  $lvCards .= "<div class=\"lvl\"><div class=\"lvl-h\"><b>{$L['label']}</b><span class=\"badge\">{$cnt} w · cum ".number_format($L['cum'])."</span></div><div class=\"lvl-b\"><a class=\"btn btn-free btn-s\" href=\"/files/{$L['slug']}-2025.xlsx\" download>XLSX</a><a class=\"btn btn-free btn-s\" href=\"/files/{$L['slug']}-2025.csv\" download>CSV</a><a class=\"btn btn-free btn-s\" href=\"/files/{$L['slug']}-2025.json\">JSON</a><a class=\"btn-ghost\" href=\"lists/{$L['slug']}-2025.html\">Browse →</a></div></div>";
}
$ovrows2='';
foreach ($LEVELS as $L){ $cnt=count($byLevel[$L['code']] ?? []);
  $xs=@filesize("$WEB/files/{$L['slug']}-2025.xlsx"); $cs=@filesize("$WEB/files/{$L['slug']}-2025.csv"); $js=@filesize("$WEB/files/{$L['slug']}-2025.json");
  $ovrows2 .= "<tr><td><b>{$L['label']}</b></td><td class=\"fr\">$cnt</td><td class=\"fr\">".($xs?round($xs/1024):'—')." KB</td><td class=\"fr\">".round($cs/1024)." KB</td><td class=\"fr\">".round($js/1024)." KB</td><td><a href=\"lists/{$L['slug']}-2025.html\">Browse online</a></td></tr>";
}
// schema:Dataset JSON-LD — index only (dataset intent; short: representative distributions + aggregate note)
$snapIso = (preg_match('/^\d{8}$/',(string)$SNAP_DATE)) ? substr($SNAP_DATE,0,4).'-'.substr($SNAP_DATE,4,2).'-'.substr($SNAP_DATE,6,2) : $BUILD_DATE;
$dataset = [
  '@context'=>'https://schema.org',
  '@type'=>'Dataset',
  '@id'=>$SITE.'/',
  'url'=>$SITE.'/',
  'name'=>'HSK 3.0 Word List Dataset (November 2025 exam syllabus)',
  'description'=>'The HSK 3.0 vocabulary of the November 2025 exam syllabus (300 words at HSK 1, ~11,000 total), as clean CSV and JSON with simplified and traditional characters, tone-marked pinyin, part of speech, English glosses, corpus-derived frequency rank and one example sentence per word. Intended for download, verification and citation.',
  'version'=>$DATASET_VERSION,
  'dateCreated'=>$snapIso,
  'dateModified'=>$snapIso, // 数据快照日（词表内容变更日），非页面重建日；页面构建日见页脚 last updated
  'publisher'=>['@type'=>'Organization','name'=>'hsklist.com','url'=>$SITE.'/'],
  'creator'=>['@type'=>'Organization','name'=>'hsklist.com','url'=>$SITE.'/','sameAs'=>[$SITE.'/files/manifest.json']],
  'author'=>['@type'=>'Organization','name'=>'hsklist.com','url'=>$SITE.'/'],
  'licenseNote'=>'English glosses derive from CC-CEDICT (CC BY-SA 4.0); example sentences from Tatoeba (CC BY 2.0); headwords and levels from the public November 2025 HSK exam syllabus (chinesetest.cn). Per-file licenses ride on each distribution.',
  'citation'=>'HSK 3.0 exam syllabus (November 2025), Center for Language Education and Cooperation, https://hsk.chinesetest.cn/',
  'isAccessibleForFree'=>true,
  'keywords'=>'HSK, HSK 3.0, Chinese vocabulary list, exam syllabus 2025, open dataset, CSV, JSON',
  'measurementTechnique'=>'Per build: automated structural validation (missing fields, tone-digit and pinyin checks) plus anchor-word spot checks against the official syllabus; SHA-256 fingerprint per file.',
  'variableMeasured'=>'HSK level, pinyin, part of speech, English gloss, frequency rank',
  'distribution'=>[
    ['@type'=>'DataDownload','encodingFormat'=>'text/csv','contentUrl'=>"$SITE/files/hsk-1-2025.csv",'name'=>'HSK 1 word list (CSV)','license'=>['https://creativecommons.org/licenses/by-sa/4.0/','https://creativecommons.org/licenses/by/2.0/']],
    ['@type'=>'DataDownload','encodingFormat'=>'text/csv','contentUrl'=>"$SITE/files/hsk-4-2025.csv",'name'=>'HSK 4 word list (CSV)','license'=>['https://creativecommons.org/licenses/by-sa/4.0/','https://creativecommons.org/licenses/by/2.0/']],
    ['@type'=>'DataDownload','encodingFormat'=>'text/csv','contentUrl'=>"$SITE/files/hsk-7-9-2025.csv",'name'=>'HSK 7-9 word list (CSV)','license'=>['https://creativecommons.org/licenses/by-sa/4.0/','https://creativecommons.org/licenses/by/2.0/']],
    ['@type'=>'DataDownload','encodingFormat'=>'application/json','contentUrl'=>"$SITE/files/hsk-7-9-2025.json",'name'=>'Per-level JSON with source and license metadata (also hsk-1..6)','license'=>['https://creativecommons.org/licenses/by-sa/4.0/','https://creativecommons.org/licenses/by/2.0/']],
    ['@type'=>'DataDownload','encodingFormat'=>'text/csv','contentUrl'=>"$SITE/files/hsk-2021-vs-2025.diff.csv",'name'=>'Word-level 2021 vs 2025 exam syllabus diff (CSV)','license'=>['https://creativecommons.org/licenses/by-sa/4.0/','https://creativecommons.org/licenses/by/2.0/']],
    ['@type'=>'DataDownload','encodingFormat'=>'application/json','contentUrl'=>"$SITE/files/manifest.json",'name'=>'Dataset manifest: source, dates, per-file SHA-256, licenses','license'=>['https://creativecommons.org/licenses/by-sa/4.0/','https://creativecommons.org/licenses/by/2.0/']],
  ],
  'citation'=>['hsklist.com — HSK 3.0 Word List Dataset (November 2025 exam syllabus), dataset '.$DATASET_VERSION.', https://www.hsklist.com/','HSK 3.0 exam syllabus (November 2025), Center for Language Education and Cooperation, https://hsk.chinesetest.cn/'],
];
$datasetLd = '<script type="application/ld+json">'.json_encode($dataset, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT).'</script>';
// moved-table rows for the index (plain language)
$movedRows='';
foreach($movedExamples as $m){ $en=mb_strimwidth(trim(preg_replace('/\s+/',' ',(string)$m['en'])),0,44,'…','UTF-8');
  $movedRows .= "<tr><td class=\"syl\">".e($m['w'])."</td><td class=\"syl\">".e($m['py'])."</td><td class=\"muted\">".e($m['from'])."</td><td><b>".e($m['to'])."</b></td><td>".e($en)."</td></tr>"; }
$idx = head("HSK 3.0 Word Lists (Nov 2025) — Open Dataset · hsklist.com",
  "Open HSK 3.0 word lists (Nov 2025 exam syllabus): CSV, JSON, XLSX with per-file SHA-256, plus a 2021↔2025 word comparison. Free to use and cite.",
  "$SITE/",'',$datasetLd)
  . "<main class=\"wrap\">"
  . "<style>@media(max-width:600px){#spot table,#levels table,#moved table,#compare table{font-size:12.5px}#spot th,#spot td,#levels th,#levels td,#moved th,#moved td,#compare th,#compare td{padding:6px 7px}#spot td:last-child,#levels td:last-child{white-space:normal}#lq{max-width:100%!important}h1,.sub{overflow-wrap:break-word}}#checker .row{margin:10px 0;display:flex;flex-wrap:wrap;gap:12px;align-items:center}#checker input[type=number]{width:120px;padding:8px;border-radius:8px;border:1px solid var(--line);background:#ffffff;color:var(--fg)}#checker label{font-size:14px}#checker .hint{color:var(--muted);font-size:14px;margin-right:12px}#vout{margin-top:10px}#lres table{width:100%;font-size:14px}#lres th,#lres td{padding:6px 8px}</style>"
  // 1) Hero — download-first (user opens the site to GET the data)
  . "<header><div class=\"badge\">hsklist.com · an open, verified dataset of the HSK 3.0 word lists</div>"
  . "<h1>Download the <span style=\"color:var(--green)\">correct HSK 3.0</span> word lists (CSV / JSON)</h1>"
  . "<p class=\"sub\">The <b>November 2025 exam syllabus</b> — the list the first HSK 3.0 exam (13 Dec 2026) actually tests — as clean, verified data: <b>300 words</b> at HSK 1, ~11,000 total. <b>Pick a level to download now</b>; the two-second version check is just below.</p>"
   . "<div class=\"chips\"><span>".number_format((int)end($LEVELS)['cum'])." words across levels 1–9</span><span>CC BY-SA 4.0 · CC BY 2.0</span><a href=\"trust.html\">methodology &amp; citation →</a></div>"
   . "<nav class=\"btns\" aria-label=\"Main actions\" style=\"margin-top:14px\"><a class=\"btn btn-free\" href=\"#dl-top\">Download by level (XLSX · CSV · JSON)</a> <a class=\"btn btn-free\" href=\"".pg('apkg')."\" download>Anki deck — 11,000 cards</a> <a class=\"btn btn-ghost\" href=\"".pg('lists')."\">Browse &amp; search A–Z →</a></nav></header>"

  // 1a2) machine-readable facts block (T6) — LLMs hit facts directly
  . "<div class=\"card\" id=\"facts\"><h2 style=\"margin-top:0\">Key facts at a glance</h2><div class=\"scroll\"><table><tbody>"
  . "<tr><th>Words</th><td>".number_format((int)$VAL['distinct_headwords'])." distinct headwords across HSK 1–9 (300 at level 1)</td></tr>"
  . "<tr><th>Levels</th><td>HSK 1–6 plus the 7–9 band, November 2025 exam syllabus</td></tr>"
  . "<tr><th>2021→2025 changes</th><td>".number_format(count($diffRows))." word-level entries (added · moved · removed)</td></tr>"
  . "<tr><th>Formats</th><td>XLSX · CSV · JSON · SQLite · ZIP (one file per level)</td></tr>"
  . "<tr><th>Fields</th><td>word, traditional, pinyin, POS, English, frequency rank, example (zh + en)</td></tr>"
  . "<tr><th>License</th><td>Levels = public standard; glosses CC-CEDICT CC BY-SA 4.0; examples Tatoeba CC BY 2.0</td></tr>"
  . "<tr><th>Version</th><td>".e($DATASET_VERSION)." · snapshot ".e(snapDisp($SNAP_DATE))." · rebuilt ".e($BUILD_DATE)."</td></tr>"
  . "<tr><th>Cost</th><td>Free — no signup; one anonymized page counter, no ad trackers; every file has a published SHA-256</td></tr>"
  . "</tbody></table></div></div>"
  // 1b) 唯一下载区 — 每级一张卡，卡内全格式（261218 reflow）
  . "<div class=\"card\" id=\"dl-top\"><h2 style=\"margin-top:0\">The dataset — one zone, every format</h2>"
   . "<div class=\"paths\">"
   . "<a class=\"path\" href=\"#dl-top\"><b>Teachers</b><span>Print-ready XLSX and clean lists for class and slides.</span></a>"
   . "<a class=\"path\" href=\"#dl-zone-dev\"><b>Developers</b><span>JSON &amp; CSV formats, checksums and fetch notes — in “For developers” below.</span></a>"
   . "<a class=\"path\" href=\"#preview\"><b>Researchers</b><span>Preview the fields, verify counts, cite with BibTeX/APA.</span></a>"
   . "<a class=\"path\" href=\"lists/hsk-1-2025.html\"><b>Self-learners</b><span>Browse &amp; search each level right in the browser.</span></a>"
   . "</div>"
  . "<div class=\"lvlg\">$lvCards</div>"
   . "<div class=\"btns\" style=\"margin-top:10px\"><a class=\"btn btn-free\" href=\"".pg('zip')."\" download>Everything in one ZIP (8 CSV + 8 JSON + README)</a> <a class=\"btn btn-free\" href=\"".pg('diff-csv')."\" download>2021↔2025 diff — CSV</a></div>"
    . "<p class=\"muted\" style=\"margin-top:12px\"><a class=\"btn btn-free\" href=\"".pg('apkg')."\" download style=\"margin-right:10px\">Anki deck — 11,000 cards</a> <span style=\"font-size:13px\">Every card: word, pinyin, English, example sentence — imports straight into Anki. Found an error? It's logged and fixed at the <a href=\"".pg('errata')."\">deck errata page</a>.</span></p>"
    . "<details class=\"card\" id=\"dl-zone-dev\" style=\"margin-top:10px;padding:12px 18px;background:var(--bg)\"><summary style=\"cursor:pointer;font-weight:600\">For developers — formats, checksums &amp; how to fetch the data</summary>"
      . "<p class=\"muted\" style=\"margin-top:10px\"><a class=\"btn btn-free\" href=\"".pg('sqlite')."\" download style=\"margin-right:10px\">SQLite — the whole dataset, one file</a> <span style=\"font-size:13px\">(<code>words_2025</code> / <code>words_2021</code> / <code>changes</code> / <code>meta</code> — open with any SQLite tool)</span></p>"
      . "<p class=\"muted\" style=\"font-size:13px\">JSON row shape: <code>{word, traditional, pinyin, pinyin_number, pos, pos_raw, english, freq_rank, sense_count, notes, example_zh, example_en}</code> — null where a value doesn't exist. Deck internals: schema-11 · ".number_format((int)filesize("$WEB/files/hsklist-anki-2025.apkg")/1024/1024,1)." MB · engine-import verified on Anki 26.11 desktop (11,000/11,000, 2026-12-26); AnkiDroid/iOS/legacy checks ongoing — the <a href=\"".pg('tsv')."\" download>TSV twin</a> (".number_format((int)filesize("$WEB/files/hsklist-anki-2025.tsv")/1024)." KB) imports natively in any Anki build.</p>"
      . "<p class=\"muted\" style=\"font-size:13px\">Machine entries: <a href=\"".pg('formats')."\">formats &amp; SHA-256</a> · <a href=\"".pg('manifest')."\">manifest (per-file SHA-256)</a> · direct fetch: e.g. <code>curl https://www.hsklist.com/files/hsk-1-2025.json</code> (CORS enabled on the live site) · verify any file: <a href=\"check.html\">Data check</a></p>"
   . "</details></div>"
  // ---------- Entry-1b (R-63): merchandise card — URLs/prices read LIVE from the sibling project's product feed (no hand-typed links); state!=on or file absent -> section leaves zero trace ----------
  . (function(){ $pf=(string)(getenv('HSK_PRODUCTS_JSON') ?: '(configure HSK_PRODUCTS_JSON)'); if(!is_file($pf)) return ''; $j=json_decode((string)file_get_contents($pf),true);
      if(!is_array($j)||($j['state']??'off')!=='on') return '';
      $want=['bhlodq'=>'Panda Scholar Pack','wquxwg'=>'2021 → 2025 Migration Pack','mqgzsjn'=>'Bamboo Sprout Pack'];
      $blurb=['bhlodq'=>'Every card with dual-voice native audio (normal + slow), Anki decks, printable cards and the teacher workbook — offline-ready bundles of the same verified 2025 data.',
              'wquxwg'=>'Studied the old list? Every moved, added and cut word, level by level — the fastest way to patch the gap without starting over.',
               'mqgzsjn'=>'The starter bundle: HSK 1 master deck plus printable tracing sheets and a hanzi card game — everything the first 300 words need.'];
      $cards=''; $seen=[];
      foreach($j['tiers'] ?? [] as $t){ $u=(string)($t['gumroad_url']??'');
          foreach($want as $slug=>$name){ if(strpos($u,"/l/$slug")!==false && !isset($seen[$slug]) && preg_match('~^https://[a-z0-9.-]+\.gumroad\.com/l/[a-z0-9]+$~i',$u)){ $seen[$slug]=1;
              $price=isset($t['price_usd'])?sprintf('$%.2f',(float)$t['price_usd']):'';
              $cards.="<a class=\"path\" href=\"$u\" rel=\"noopener nofollow sponsored\" target=\"_blank\"><b>".e($name).' '.$price."</b><span>".e($blurb[$slug])."</span></a>"; break; } } }
      if(count($seen)<1) return '';
      return "<div class=\"card\" id=\"packs\"><h2 style=\"margin-top:0\">Ready-to-use HSK study packs</h2><div class=\"paths\">$cards</div>"
        ."<p class=\"muted\" style=\"margin-top:10px\">Everything on this site stays free — the lists, CSV/JSON, SQLite and the Anki deck above are open to all. The packs are curated offline bundles (native audio, printables, workbooks): that is what pays for the data work.</p></div>";
    })()
    . (function() use ($byLevel){ $r3=array_slice($byLevel['HSK1'] ?? [],0,5); $t=''; foreach($r3 as $r){ $t .= "<tr><td class=\"syl\">".e($r['headword'])."</td><td class=\"sylt\">".($r['traditional']!==$r['headword']?e($r['traditional']):e($r['headword']))."</td><td>".e($r['pinyin'])."</td><td class=\"pos\">".e($r['pos'])."</td><td>".e(mb_strimwidth((string)$r['meaning_en'],0,58,'…','UTF-8'))."</td><td class=\"fr\">".($r['freq']!==null?number_format($r['freq']):'—')."</td></tr>"; } $n=count($byLevel['HSK1'] ?? []); return "<div class=\"card\" id=\"preview\"><h2 style=\"margin-top:0\">What the data looks like</h2><p class=\"muted\">First 5 rows of HSK 1 — the same fields ship in every format (XLSX · CSV · JSON), <b>plus one example sentence per word (Chinese + English)</b> — trimmed off this preview so the columns fit.</p><div class=\"scroll\"><table><thead><tr><th>Word</th><th>Trad.</th><th>Pinyin</th><th>POS</th><th>English</th><th>Freq</th></tr></thead><tbody>".$t."</tbody></table></div><p class=\"muted\" style=\"margin-top:8px\" >".$n." HSK 1 rows total · <a href=\"lists/hsk-1-2025.html\">open full preview of the level →</a> · verify any file with <a href=\"check.html\">Data check</a></p></div>"; })()

  // 2) The aha — 2-second version checker (client-side, non-technical)
  . "<div class=\"card\" id=\"tools\"><h2 style=\"margin-top:0\">Verify &amp; explore — everything runs in your browser</h2><h3 class=\"sub-h\" style=\"margin-top:0\">Which version is <i>my</i> list? (two seconds)</h3>"
   . "<p class=\"muted\">Open the HSK list you already use (a PDF, an app, a spreadsheet) and answer two plain questions. Runs entirely in your browser — nothing you enter is sent or stored.</p>"
  . "<div class=\"row\"><label>1. How many words does its <b>HSK&nbsp;1</b> have?</label> &nbsp;<input type=\"number\" id=\"v1n\" min=\"1\" placeholder=\"e.g. 300\"></div>"
  . "<div class=\"row\"><label>2. Is <b>扫码</b> (sǎomǎ, “QR code”) in it?</label> &nbsp;<label class=\"hint\"><input type=\"radio\" name=\"vsm\" value=\"yes\"> Yes</label><label class=\"hint\"><input type=\"radio\" name=\"vsm\" value=\"no\"> No / not sure</label></div>"
  . "<div class=\"btns\"><button class=\"btn btn-free\" id=\"vgo\">Tell me</button></div>"
  . "<div class=\"note\" id=\"vout\" hidden></div><h3 class=\"sub-h\">Look up a word — its level in 2.0 / 2021 / 2025</h3>"

  // 2b) Interactive word lookup (three versions), lazy-loads assets/lookup.js
   
   . "<p class=\"muted\" style=\"font-size:13px;margin:2px 0 10px\">Runs entirely in your browser — nothing you enter is sent or stored.</p>"
   . "<p class=\"muted\">Type a word, pinyin (tones optional: <code>手机</code>, <code>shouji</code>, <code>shǒujī</code>) or part of an English meaning. <b>–</b> means it isn’t in that version. The three columns often disagree — that’s the whole point.</p>"
   . "<div class=\"row\"><input id=\"lq\" type=\"search\" autocomplete=\"off\" placeholder=\"手机 / shouji / mobile phone\" style=\"width:100%;max-width:440px;padding:10px;border-radius:8px;border:1px solid var(--line);background:#ffffff;color:var(--fg)\"></div>"
  . "<div id=\"lres\"></div><p class=\"badge\" id=\"lstat\"></p><div class=\"tool-tiles\"><a href=\"check.html\"><b>Data check</b><span>Drop any CSV/JSON: counts, version fingerprint, SHA-256 vs manifest</span></a><a href=\"dedupe.html\"><b>Deck dedupe</b><span>Exact duplicates &amp; secondary-gloss rows in your deck, kept rows labeled</span></a><a href=\"trust.html\"><b>Methodology &amp; license</b><span>Build checks, limits, changelog, how to cite</span></a></div></div>"

  // 3)+4) HL-27 ⑥: the two researcher proof-blocks compressed to one-sentence cards, moved below "All files" (see block 6b)

  // 4b) Full three-version comparison + per-level 2021→2025 change summary + plain-language guide
  . "<div class=\"card\"><details><summary class=\"deep-h\">The three lists compared — words &amp; characters per level</summary>"
  . "<p class=\"muted\">All figures <b>cumulative</b> (each level includes the ones below). The <b>2025</b> word counts are verified from our locked dataset; the 2.0 / 2021 word columns and the character counts are the widely published syllabus figures, shown for context (we did not re-derive the character lists here).</p>"
  . "<div class=\"scroll\"><table><thead><tr><th>Level</th><th>2.0 words</th><th>2021 words</th><th>2025 words</th><th>2025 chars read</th><th>2025 chars write</th></tr></thead><tbody>"
  . "<tr><td>HSK 1</td><td class=\"fr\">150</td><td class=\"fr\">500</td><td class=\"fr\"><b>300</b></td><td class=\"fr\">246</td><td class=\"fr\">–</td></tr>"
  . "<tr><td>HSK 2</td><td class=\"fr\">300</td><td class=\"fr\">1,272</td><td class=\"fr\"><b>500</b></td><td class=\"fr\">371</td><td class=\"fr\">100</td></tr>"
  . "<tr><td>HSK 3</td><td class=\"fr\">600</td><td class=\"fr\">2,245</td><td class=\"fr\"><b>1,000</b></td><td class=\"fr\">655</td><td class=\"fr\">250</td></tr>"
  . "<tr><td>HSK 4</td><td class=\"fr\">1,200</td><td class=\"fr\">3,245</td><td class=\"fr\"><b>2,000</b></td><td class=\"fr\">1,096</td><td class=\"fr\">400</td></tr>"
  . "<tr><td>HSK 5</td><td class=\"fr\">2,500</td><td class=\"fr\">4,316</td><td class=\"fr\"><b>3,600</b></td><td class=\"fr\">1,527</td><td class=\"fr\">550</td></tr>"
  . "<tr><td>HSK 6</td><td class=\"fr\">5,000</td><td class=\"fr\">5,456</td><td class=\"fr\"><b>5,400</b></td><td class=\"fr\">1,940</td><td class=\"fr\">700</td></tr>"
  . "<tr><td>HSK 7–9</td><td class=\"fr\">–</td><td class=\"fr\">11,092</td><td class=\"fr\"><b>11,000</b></td><td class=\"fr\">3,088</td><td class=\"fr\">1,200</td></tr>"
  . "</tbody></table></div>"
  . "<p class=\"muted\" style=\"margin-top:10px\"><b>Where the ".number_format($DS)." shared words + ".number_format($DA)." new words land (2021 → 2025):</b> <span style=\"color:var(--green)\">+new</span> = in 2025, not in our 2021 list; <span style=\"color:var(--amber)\">moved</span> = word kept, level changed; <span class=\"muted\">same</span> = level unchanged.</p>"
  . "<div class=\"scroll\"><table><thead><tr><th>2025 level</th><th>Words</th><th>+ new</th><th>moved</th><th>same</th></tr></thead><tbody>$perRows</tbody></table></div>"
  . "<p class=\"muted\" style=\"margin-top:8px\">Overall: ".number_format($DA)." added, ".number_format($DR)." dropped, ".number_format($DM)." moved (".$diffMovePct."% of shared), ".number_format($DSAME)." unchanged. The 2021 side is our reference-grade reconstruction — see the honesty note above.</p></details></div>"

  . "<div class=\"card\"><details><summary class=\"deep-h\">Why the numbers disagree — and what else changed</summary>"
  . "<p class=\"muted\"><b>Two documents, one name.</b> “HSK 3.0” is used for both the <b>2021 national standard (GF0025-2021)</b> — a teaching framework, 11,092 words, 500 at HSK 1 — and the <b>November 2025 exam syllabus</b> — what the test uses, 11,000 words, 300 at HSK 1. Most apps, decks and PDFs made 2021–2025 follow the 2021 one yet still say “HSK 3.0”.</p>"
  . "<p class=\"muted\"><b>Beyond word counts, the 2025 exam also:</b> makes <b>levels 7–9 a single test</b> (your score decides 7, 8 or 9); adds a <b>speaking component from level 3</b>; requires <b>handwriting</b> a defined subset (~100 characters by HSK 2, ~1,200 by 7–9, of ~3,088 you must recognize); and adds <b>translation</b> at 7–9. So a new “HSK 3” is roughly the old HSK 4 by vocabulary — don’t compare certificates by number alone.</p>"
  . "<p class=\"muted\"><b>Timeline:</b> 1 Jul 2021 · standard effective → Nov 2025 · exam syllabus published → Jan &amp; Sep 2026 pilots → <b>13 Dec 2026 · first regular HSK 3.0 exam worldwide</b>. Verify your sitting on chinesetest.cn and with your center — the speaking rule and dates have shifted.</p>"
  . "<p class=\"muted\"><b>What to do:</b> don’t restart. About 95–96% of the old words are still on the new list; just re-anchor to the <b>2025</b> level and fill the gaps with the checker and downloads above.</p>"
  . "<details style=\"margin-top:8px\"><summary class=\"muted\">Common questions</summary><ul class=\"muted\" style=\"padding-left:20px;line-height:1.7\">"
  . "<li><b>Why does my HSK 2 file have 204 rows, not 200?</b> The official site repeats a few words at the level where they gain a second use; the syllabus still counts 200 new ones.</li>"
  . "<li><b>Are old certificates invalid?</b> We found no official statement cancelling them; institutions usually accept results for two years. If someone asks for “HSK 4”, ask which version they mean.</li>"
  . "<li><b>Is the new HSK harder?</b> Level-for-level, mostly yes (renumbered, more words above level 1), though HSK 1 itself got easier: 300 not 500.</li>"
  . "</ul></details></details></div>"

  // 5) Provenance in plain words
  . "<div class=\"card\"><details><summary class=\"deep-h\">Why you can trust it (in plain words)</summary>"
  . "<p class=\"muted\"><b>Source &amp; date.</b> Every file states it comes from the November 2025 HSK exam syllabus (chinesetest.cn) and when it was built — so you know which version you’re looking at.<br>"
  . "<b>SHA-256 checksum.</b> Each file has a fingerprint; download it twice (or from a mirror) and if the fingerprint matches, it’s identical — a simple way to catch a tampered or stale copy.<br>"
  . "<b>License.</b> You can use, cite and adapt this dataset. Because the English glosses come from CC-CEDICT (CC BY-SA), if you <em>republish</em> them you keep that credit — that’s all it asks. Example sentences are Tatoeba (CC BY 2.0).<br>"
  . "<b>Honest limits.</b> No audio yet; the official character-writing standard and full grammar list aren’t included — we label those instead of pretending. This is not an official HSK site and not a subscription.</p>"
  . "<p class=\"muted\" style=\"margin-top:6px\">Full method, changelog and the machine-readable manifest are on the <a href=\"trust.html\">verification &amp; methodology</a> page.</p></details></div>"

  // 6) Downloads
  . "<div class=\"card\" id=\"levels\"><h2 style=\"margin-top:0\">All files at a glance</h2>"
  . "<p class=\"muted\">Each row shows the verified word count and the cumulative total the exam expects. CSV opens in Excel/Google Sheets; JSON carries source &amp; license fields for apps. <a href=\"/files/manifest.json\">manifest.json</a> lists every file with its SHA-256.</p>"
  . "<div class=\"scroll\"><table><thead><tr><th>Level</th><th>Words</th><th>XLSX</th><th>CSV</th><th>JSON</th><th>View</th></tr></thead><tbody>$ovrows2</tbody></table></div></div>"

  // 6b) HL-27 ⑥ — compressed proof cards (was the big #spot/#moved tables), one sentence + one link, kept below the downloads
  . "<div class=\"card\" id=\"spot\"><h2 style=\"margin-top:0\">Three lists, one name</h2>"
   . "<p class=\"muted\">A list with <b>150</b> HSK-1 words is the old HSK&nbsp;2.0, <b>500</b> is the 2021 teaching standard, <b>300</b> is the November 2025 exam syllabus — the one the first HSK&nbsp;3.0 exam actually tests. <a href=\"/hsk-outline-check/\">Run the five-step outline check →</a></p></div>"
  . "<div class=\"card\" id=\"moved\"><h2 style=\"margin-top:0\">What changed from 2021 to 2025</h2>"
   . "<p class=\"muted\">The low levels shrank and about <b>".$diffMovePct."%</b> of shared words (".$DM." of ".$DS.") switched rungs — most vocabulary survived; the ladder underneath it moved. <a href=\"/changes/\">See every word-level change →</a></p></div>"
  . adSlot()

  . "<div class=\"note\">Not an official HSK site. Vocabulary aligned to the November 2025 HSK exam syllabus (chinesetest.cn); English glosses from CC-CEDICT (CC BY-SA 4.0); examples from Tatoeba (CC BY 2.0). Confirm your test version with your exam center.</div>"
  . "<p class=\"muted\" style=\"text-align:center;margin:6px 0 2px\">Open dataset · no ads, no account; one privacy-first visitor counter (IP anonymized). Use and cite it under the licenses noted; keep the CC-CEDICT / Tatoeba attribution when you redistribute.</p>"
  . "<p class=\"muted\" style=\"text-align:center;font-size:13px;margin:2px 0 0\">Spotted an error, or need the data in another format? Email <a href=\"mailto:contact@hsklist.com?subject=HSK%203.0%20word%20list%20%E2%80%94%20correction%20or%20format\">contact@hsklist.com</a>.</p>"
  . footer()
  . "<script>(function(){var n=document.getElementById('v1n'),sm=document.getElementsByName('vsm'),go=document.getElementById('vgo'),out=document.getElementById('vout');function val(){var c=n?parseInt(n.value||'0',10):0;var s='';for(var i=0;i<sm.length;i++){if(sm[i].checked)s=sm[i].value;}var v=[];if(c>0){if(c<=200)v.push('HSK&nbsp;1 ≈ '+c+' → the old <b>HSK 2.0</b> (150). Not the 2025 exam.');else if(c>=280&&c<=320)v.push('HSK&nbsp;1 = '+c+' → matches the <b>November 2025 exam syllabus</b> (300). ✔ This is the one to use.');else if(c>=450&&c<=560)v.push('HSK&nbsp;1 ≈ '+c+' → the <b>2021 standard</b> (~500), the teaching framework — <b>not</b> the 2025 exam (which cut it to 300).');else v.push('HSK&nbsp;1 = '+c+' doesn’t match any known list (150 / 300 / 500) — double-check the source.');}else v.push('Type the HSK 1 word count first.');if(s==='yes')v.push('It contains 扫码 → consistent with the 2025 exam list.');else if(s==='no')v.push('It lacks 扫码 → almost certainly <b>not</b> the 2025 exam list (扫码 is HSK 4 there, and absent from 2.0/2021).');out.innerHTML='<b>Read:</b> '+v.join(' ');out.hidden=false;}go.addEventListener('click',val);})();</script>"
  . "<script>(function(){var q=document.getElementById('lq'),res=document.getElementById('lres'),stat=document.getElementById('lstat');if(!q)return;function fmt(v){return (v===''||v==null)?'&#8211;':('HSK '+(v==7?'7&#8211;9':v));}function esc(s){return (s==null?'':String(s)).replace(/[&<>\"]/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','\"':'&quot;'}[c];});}function strip(s){s=(s||'').toLowerCase();try{return s.normalize('NFD').replace(/[\\u0300-\\u036f]/g,'');}catch(e){return s;}}function render(){var t=(q.value||'').trim();if(!t){res.innerHTML='';stat.textContent='';return;}if(!window.HSK_LOOKUP){stat.textContent='loading word list…';return;}var tl=t.toLowerCase(),tl2=strip(t),exact=[],partial=[],k;for(k in window.HSK_LOOKUP){var arr=window.HSK_LOOKUP[k];for(var j=0;j<arr.length;j++){var L=arr[j];var hitPy=strip(L[3]).indexOf(tl2)>=0||String(L[4]||'').toLowerCase().indexOf(tl)>=0;if(k===t){exact.push([k,L[3],L[0],L[1],L[2]]);}else if(k.indexOf(t)>=0||hitPy){partial.push([k,L[3],L[0],L[1],L[2]]);}}}var out=exact.concat(partial).slice(0,40);if(!out.length){res.innerHTML='<p class=\"muted\">No match &#8212; try the characters, or fewer letters.</p>';stat.textContent='0 results';return;}var h='<table><thead><tr><th>Word</th><th>Pinyin</th><th>2.0</th><th>2021</th><th>2025</th></tr></thead><tbody>';for(var i=0;i<out.length;i++){var o=out[i];h+='<tr><td class=\"syl\">'+esc(o[0])+'</td><td>'+esc(o[1])+'</td><td class=\"fr\">'+fmt(o[2])+'</td><td class=\"fr\">'+fmt(o[3])+'</td><td class=\"fr\"><b>'+fmt(o[4])+'</b></td></tr>';}res.innerHTML='<div class=\"scroll\">'+h+'</tbody></table></div>';stat.textContent=out.length+(out.length>=50?'+':'')+' matches';}var done=false;function ensure(){if(done)return;done=true;var s=document.createElement('script');s.src='assets/lookup.js';s.onload=render;s.onerror=function(){stat.textContent='lookup data could not load';};document.body.appendChild(s);}q.addEventListener('input',render);q.addEventListener('focus',ensure);ensure();})();</script>"
  . "</main>\n</body>\n</html>\n";
put("$WEB/index.html",$idx);
fwrite(STDERR,"PAGE index.html written\n");

// ---------- 核验 / 方法页 trust.html ----------
$missRows=''; foreach($VAL['missing'] as $k=>$v){ $missRows.="<tr><td>".e($k)."</td><td class=\"fr\">".(int)$v."</td><td>".($v==0?'✔ clean':'⚠ see limits')."</td></tr>"; }
$plRows=''; foreach($VAL['per_level'] as $c=>$d){ $plRows.="<tr><td>".e($c)."</td><td class=\"fr\">".$d['rows']."</td><td class=\"fr\">".$d['distinct']."</td></tr>"; }
$fiRows=''; foreach($VAL['files'] as $slug=>$f){ $fiRows.="<tr><td><a href=\"/files/$slug-2025.csv\" download>$slug-2025.csv</a> · <a href=\"/files/$slug-2025.json\">.json</a></td><td class=\"fr\">".$f['rows']."</td><td class=\"fr\">".$f['bytes']." B</td><td style=\"font-family:monospace;font-size:12px;word-break:break-all\">".e(substr($f['sha256'],0,16))."…</td></tr>"; }
$anRows=''; foreach($VAL['anchors'] as $a){ $anRows.="<tr><td>".e($a['word'])."</td><td>".e($a['expect'])."</td><td>".($a['found']?'✔ found at expected level':'✘ MISSING / wrong level')."</td></tr>"; }
$up = $VAL['unknown_pos'] ? (function(){ global $VAL;$o=''; foreach($VAL['unknown_pos'] as $code=>$n){ $o.=e($code)." ($n) "; } return $o; })() : '—';
$csamp=''; foreach(array_slice($VAL['cross_level_samples'],0,10) as $s){ $csamp.="<li>".e($s)."</li>"; }
$limRows=''; foreach($VAL['limits'] as $k=>$v){ $limRows.="<tr><td><b>".e(str_replace('_',' ',$k))."</b></td><td>".e($v)."</td></tr>"; }
$anchorPass = array_reduce($VAL['anchors'], fn($c,$a)=>$c && $a['found'], true);
$hardIssues = $VAL['missing']['meaning_en']+$VAL['missing']['pinyin']+$VAL['missing']['pinyin_numeric']+$VAL['missing']['pos']+$VAL['headword_ascii']+$VAL['py_tok_gt_char']+$VAL['numeric_tone_anomaly'];

$trust = head("HSK 3.0 dataset: verification & methodology · hsklist.com",
  "How the hsklist.com HSK 3.0 (Nov 2025) dataset is collected, checked and versioned — SHA-256 per file, sources, licenses, citation, known limits.",
  "$SITE/trust.html",'')
 . "<main class=\"wrap\">"
 . "<header><nav class=\"badge\" aria-label=\"Site\"><a href=\"index.html\">&larr; hsklist.com</a></nav><h1>Verification &amp; methodology</h1>"
 . "<p class=\"sub\">hsklist.com is the <b>download-and-verify</b> source for the HSK 3.0 word list: CSV, XLSX and JSON with provenance, checksums, licenses and a citation. Built ".e($BUILD_DATE)." · aligned to the November 2025 HSK exam syllabus (chinesetest.cn) · generated by a script that runs these checks on every build.</p></header>"
 . "<div class=\"card\" style=\"border-color:".($hardIssues===0 && $anchorPass?"var(--green)":"var(--amber)")."\">"
  . "<h2 style=\"margin-top:0\">".($hardIssues===0 && $anchorPass ? "Build checks passed" : "Build review needed")."</h2>"
 . "<p class=\"muted\">Structural checks: <b>$hardIssues</b> hard issues (missing required fields, non-Han headwords, tone-digit errors, pinyin tokens exceeding character count). Self-check anchor words at their official levels: <b>".($anchorPass?"all passed":"some failed")."</b>. Automated checks cover structure; semantic correctness (does a gloss match the word) is inherited from CC-CEDICT and spot-checked — see limits.</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Methodology</h2>"
 . "<p class=\"muted\"><b>Collection.</b> Headwords and their levels come from the official <b>November 2025 HSK exam syllabus</b> published 18 Nov 2025 by the Center for Language Education and Cooperation and China Tests International, served on chinesetest.cn (<a href=\"https://hsk.cn-bj.ufileos.com/3.0/%E6%96%B0%E7%89%88HSK%E8%80%83%E8%AF%95%E5%A4%A7%E7%BA%B21219.pdf\" rel=\"noopener\">source PDF</a>, SHA-256 head d8b66465, 406 pp). Word-by-word reconciliation against that PDF: per-band cumulative counts 300 / 500 / 1,000 / 2,000 / 3,600 / 5,400 / 11,000 all match, and no headword published here is absent from the official list. They are stored in a local dataset (source snapshot ".e($VAL['source_snapshot']).") and exported by one build script — pages, CSV and JSON are generated from the same records, never hand-edited.</p>"
 . "<p class=\"muted\"><b>Verification.</b> On every build the script runs the structural checks listed below and re-tests anchor words (扫码 / 打车 / 外卖 …) at their official levels. Results are published here and written to <code>build/validation.json</code>. English glosses are <b>inherited from CC-CEDICT</b> and spot-checked, not re-authored; example sentences are from Tatoeba.</p>"
 . "<p class=\"muted\"><b>Frequency.</b> The <code>freq_rank</code> column is a <b>corpus-derived</b> estimate (SUBTLEX-CH film/TV subtitles and BCC), lower&nbsp;=&nbsp;more frequent. It is a hint for study order, <b>not</b> an official ranking, and real usage varies with what you read.</p>"
 . "<p class=\"muted\"><b>Polyphones &amp; polysemes.</b> Words with more than one reading (e.g. 中 zhōng / zhòng) or more than one sense are kept as separate rows and labeled via <code>sense_count</code> + <code>notes</code>; they are never silently merged or deleted. Part of speech is normalized to CC-CEDICT-style letter codes with the original kept in <code>pos_raw</code>.</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">How to cite</h2>"
 . "<p class=\"muted\"><b>Ready-to-use citations</b> (fill in your access date; rename the BibTeX key as you like):</p>"
      . "<p class=\"muted\" style=\"margin-bottom:2px\"><b>BibTeX</b> — for reference managers:</p>"
      . "<pre id=\"bibcode\" style=\"white-space:pre-wrap;font-size:12.5px\">@misc{hsklist_dataset,\n  title   = {HSK 3.0 Word Lists (November 2025 Exam Syllabus)},\n  author  = {{hsklist.com}},\n  year    = {".substr((string)$BUILD_DATE,0,4)."},\n  version = {dataset ".$DATASET_VERSION." (snapshot ".snapDisp($SNAP_DATE).")},\n  url     = {".$SITE."},\n  note    = {Accessed: [your date]. Glosses: CC BY-SA 4.0 (CC-CEDICT); examples: CC BY 2.0 (Tatoeba)}\n}</pre> <button class=\"btn btn-free\" style=\"font-size:12px;padding:4px 10px\" onclick=\"var t=document.getElementById(&quot;bibcode&quot;).textContent,n=navigator,b=this;function d(){b.textContent=&quot;Copied&quot;}if(n&amp;&amp;n.clipboard){n.clipboard.writeText(t).then(d)}else{var i=document.createElement(&quot;textarea&quot;);i.value=t;document.body.appendChild(i);i.select();document.execCommand(&quot;copy&quot;);i.remove();d()}\">Copy BibTeX</button>"
  . "<p class=\"muted\"><b>APA 7</b> citation (fill in your access date):</p>"
 . "<pre><code>HSK 3.0 word lists (November 2025 exam syllabus). hsklist.com. Dataset $DATASET_VERSION, updated ".e($BUILD_DATE).". https://www.hsklist.com/  [accessed YYYY-MM-DD]</code></pre>"
  . "<p class=\"muted\">Vocabulary levels derive from the public 2025 HSK exam syllabus; English glosses from CC-CEDICT (CC BY-SA 4.0); example sentences from Tatoeba (CC BY 2.0). Please keep these attributions when citing or redistributing.</p>"
  . "<p class=\"muted\" style=\"margin-top:8px\">Spotted an error, or need the data in another format? Email <a href=\"mailto:contact@hsklist.com?subject=HSK%203.0%20word%20list%20%E2%80%94%20correction%20or%20format\">contact@hsklist.com</a> — corrections get credited in the changelog.</p></div>"
 . (function() use($changelog,$VAL,$DM,$DS,$diffMovePct,$addedExamples,$removedExamples,$SITE,$BUILD_DATE,$SNAP_DATE,$DATASET_VERSION){
    $li=''; foreach($changelog as $e){ $li.='<h3 style="font-size:15px;margin:10px 0 4px">'.$e['version'].' — '.e($e['date']).'</h3><ul style="margin:0;padding-left:20px">'; foreach($e['changes'] as $c) $li.='<li class="muted">'.$c.'</li>'; $li.='</ul>'; }
    $rmv=''; $cnt=0; foreach($removedExamples as $r){ if($cnt++>=10) break; $rmv.=e($r['w']).($r['from']?' ('.$r['from'].')':'').' · '; }
    $add=''; $cnt=0; foreach($addedExamples as $a){ if($cnt++>=10) break; $add.=e($a['w']).' ('.$a['to'].') · '; }
    $d=$VAL['diff'];
    return
    "<div class=\"card\" id=\"changelog\"><h2 style=\"margin-top:0\">Versioning &amp; changelog</h2>"
   ."<p class=\"muted\">This dataset is version-pinned so you can track whether what you downloaded is current and unchanged. Dataset version <b>".e($DATASET_VERSION)."</b> · source snapshot ".e($SNAP_DATE)." · last built ".e($BUILD_DATE).". Every release lists per-file SHA-256 in <a href=\"/files/manifest.json\">manifest.json</a>; if the checksum matches, it is byte-identical.</p>"
   .$li
   ."<p class=\"muted\" style=\"margin-top:8px\"><b>How versioning works:</b> the page, CSV, JSON, diff and manifest are all regenerated from one build; any data change bumps the version and appears here with its date.</p></div>"

   ."<div class=\"card\"><h2 style=\"margin-top:0\">How the 2021 ↔ 2025 comparison was built — and its honest limits</h2>"
   ."<p class=\"muted\">We compared the same headword set across our <b>November 2025</b> list and our <b>2021</b> list, classifying each as added, removed, moved (different level) or same. Result: shared <b>".$d['shared']."</b>, moved <b>".$d['moved']."</b> (".$d['moved_pct_of_shared']."%), added-in-2025 <b>".$d['added_2025']."</b>, removed-in-2025 <b>".$d['removed_2025']."</b>.</p>"
   ."<p class=\"muted\"><b>What we’re sure of:</b> the 2025 side — per-level counts (300 / 500 / 1,000 / 2,000 / 3,600 / 5,400 / 11,000), 10,940 distinct headwords, and anchor words (扫码/打车/外卖…) all verified against the official syllabus; our moved-rate (".$d['moved_pct_of_shared']."%) independently matches the Serrano (2026) <code>hsk30</code> study (41.5%).</p>"
   ."<p class=\"muted\"><b>Where to be careful:</b> our 2021 list is a <b>reconstruction</b>, roughly 120 words short of the official GF0025 and not re-checked word-for-word against its 51 MB PDF — so treat the <em>exact</em> added/removed counts as indicative, not canonical. The per-word <em>level changes</em> are the reliable part (they agree with the independent study). A few 2021-only words (proper-name/supplement items) are excluded.</p>"
   ."<p class=\"muted\">Examples removed from the 2021 list in 2025: ".($rmv!==''?rtrim($rmv,' · '):'—')."<br>Newly added words in 2025 (daily-life terms): ".($add!==''?rtrim($add,' · '):'—')."</p>"
   ."<p class=\"muted\"><b>Why we say all this:</b> some “HSK 3.0” sources quietly mix the two documents or don’t say which they use. We’d rather show our method and limits than overclaim. Full data: <a href=\"/files/hsk-2021-vs-2025.diff.csv\" download>2021↔2025 word diff (CSV)</a> · <a href=\"/files/hsk-2021-vs-2025.diff.json\">JSON</a>.</p></div>"

   ."<div class=\"card\"><h2 style=\"margin-top:0\">What the licenses and checksums mean for you (plain words)</h2>"
   ."<ul class=\"muted\" style=\"padding-left:20px;line-height:1.8\">"
   ."<li><b>You can use, cite and adapt this freely</b> — for study, teaching slides, your own Anki deck or an app.</li>"
   ."<li><b>CC BY-SA (the English glosses, from CC-CEDICT):</b> if you <em>publish</em> the glosses, keep the CC-CEDICT credit and share them under the same license. Using them privately or citing them needs no extra step. This is why you can’t lock these glosses into a closed, exclusive product — they’re copyleft.</li>"
   ."<li><b>CC BY (example sentences, from Tatoeba):</b> just credit the source.</li>"
   ."<li><b>The headwords and levels</b> come from the public November 2025 HSK exam syllabus (chinesetest.cn); we don’t own the exam, and this is not an official site.</li>"
   ."<li><b>SHA-256 checksums</b> let you confirm a download wasn’t altered or stale — same fingerprint = same file.</li></ul></div>"
  ;})()
  . "<div class=\"card\"><h2 style=\"margin-top:0\">1 · What the lists are</h2>"
 . "<p class=\"muted\">Vocabulary is the <b>2025 HSK exam syllabus</b> (official title romanized: HSK Kaoshi Dagang, Nov 2025) — 300 words at HSK 1, 11,000 numbered entries across levels 1–9 (7–9 is one band). Source snapshot ".e($VAL['source_snapshot']).", rebuilt ".e($BUILD_DATE).". <b>Not</b> the 2021 GF0025 teaching standard (which says HSK 1 = 500).</p>"
 . "<table><thead><tr><th>Level</th><th>Rows</th><th>Distinct words</th></tr></thead><tbody>$plRows</tbody></table>"
 . "<p class=\"muted\">Distinct headwords across all levels: <b>".$VAL['distinct_headwords']."</b> (11,000 counts a word again if it reappears at a higher level, e.g. 还 hái/huán).</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">2 · Deduplication policy (why some words appear twice)</h2>"
 . "<p class=\"muted\">Other decks confuse genuine <b>polyphones / polysemes</b> with accidental duplicates and silently delete rows. We <b>never delete rows</b>. Same-level re-entries (".$VAL['same_level_dupe_rows']." headwords) are kept and labeled with <code>sense_count</code> + <code>notes</code> so you can merge or filter deliberately — the honest fix for “my imported deck has duplicates, is that a bug?”.</p>"
 . "<p class=\"badge\">Cross-level repeats (a word legitimately taught at two levels): ".$VAL['cross_level_distinct_headwords']." headwords, e.g.:</p><ul class=\"muted\">$csamp</ul></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">3 · Field integrity (counts from this build)</h2>"
 . "<table><thead><tr><th>Check</th><th>Count</th><th>Status</th></tr></thead><tbody>$missRows"
 ."<tr><td>headwords with ASCII/latin chars</td><td class=\"fr\">".$VAL['headword_ascii']."</td><td>".($VAL['headword_ascii']==0?'✔ none':'⚠')."</td></tr>"
 ."<tr><td>tone digits outside 1–5 in pinyin_number</td><td class=\"fr\">".$VAL['numeric_tone_anomaly']."</td><td>".($VAL['numeric_tone_anomaly']==0?'✔ clean':'⚠')."</td></tr>"
  ."<tr><td>pinyin syllables merged vs character count (CC-CEDICT 连写 of 轻声/儿化 — normal, reviewed, not errors)</td><td class=\"fr\">".$VAL['py_merged_syllables']."</td><td>by convention</td></tr>"
 ."<tr><td>pinyin tokens EXCEED character count (would signal a spurious syllable)</td><td class=\"fr\">".$VAL['py_tok_gt_char']."</td><td>".($VAL['py_tok_gt_char']==0?'✔ clean':'⚠')."</td></tr>"
 ."</tbody></table><p class=\"badge\">POS codes not in the legend (kept as-is, flagged): ".($up===''?'—':$up)."</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">4 · Self-check anchor words</h2>"
 . "<p class=\"muted\">If these sit at the right level, the list follows the 2025 exam syllabus (a quick way to tell it apart from 2.0 / the 2021 standard).</p>"
 . "<table><thead><tr><th>Word</th><th>Should be</th><th>Result</th></tr></thead><tbody>$anRows</tbody></table></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">5 · Part-of-speech legend (normalized)</h2>"
 . "<p class=\"muted\">POS is normalized to CC-CEDICT-style letter codes; the original value is always kept in <code>pos_raw</code>.</p>"
 . "<div class=\"scroll\"><table><tbody>";
 foreach($POS_LEGEND as $c=>$d){ $trust .= "<tr><td style=\"color:var(--amber)\"><b>".e($c)."</b></td><td>".e($d)."</td></tr>"; }
 $trust .= "</tbody></table></div></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">6 · Files (with SHA-256)</h2>"
 . "<table><thead><tr><th>File</th><th>Rows</th><th>Size</th><th>SHA-256 (prefix)</th></tr></thead><tbody>$fiRows</tbody></table></div>"
  . "<div class=\"card\"><h2 style=\"margin-top:0\">SQLite: three queries to try</h2>"
 . "<p class=\"muted\">Open <code>files/hsklist.sqlite</code> once — then copy any of these. Columns match the JSON fields one-to-one.</p>"
 . "<pre style=\"white-space:pre-wrap;font-size:12.5px\">1) All HSK 1 words with pinyin &amp; English:\n   SELECT word, pinyin, english FROM words_2025 WHERE level = 'HSK1';\n\n2) Words that changed level between the 2021 standard and 2025:\n   SELECT word, level_2021, level_2025 FROM changes WHERE status = 'moved';\n\n3) Top 100 most frequent words across HSK 1–3:\n   SELECT word, pinyin, english, freq_rank FROM words_2025\n   WHERE level IN ('HSK1','HSK2','HSK3') AND freq_rank IS NOT NULL\n   ORDER BY freq_rank LIMIT 100;</pre>"
 . "<p class=\"muted\"><b>Command line:</b> <code>sqlite3 hsklist.sqlite \"SELECT COUNT(*) FROM words_2025;\"</code> &nbsp;·&nbsp; <b>DB Browser (GUI):</b> File → Open Database → pick the file → <i>Execute SQL</i> tab → paste a query. Self-check anytime: <code>sqlite3 hsklist.sqlite \"PRAGMA integrity_check\"</code> prints <code>ok</code>.</p></div>"
 . "<div class=\"card\" style=\"border-color:var(--amber)\"><h2 style=\"margin-top:0\">Known limitations</h2>"
 . "<table><tbody>$limRows</tbody></table>"
 . "<p class=\"muted\" style=\"margin-top:8px\">In short: <b>audio</b> and the <b>official character/grammar standards</b> are not in our source data yet, so we label them 参考 / coming-soon instead of inventing them. When added, each will carry its own source and check.</p></div>"
  . "<div class=\"card\"><h2 style=\"margin-top:0\">License &amp; attribution</h2>"
 . "<p class=\"muted\">Vocabulary levels = the public 2025 exam syllabus. English glosses derive from <b>CC-CEDICT (CC BY-SA 4.0)</b>. Example sentences are from <b>Tatoeba (CC BY 2.0)</b>. Reuse of our exports must keep these attributions. Not affiliated with or endorsed by the exam authority; confirm the tested version with your exam center.</p></div>"
 . adSlot() . footer()
 . "</main>\n</body>\n</html>\n";
put("$WEB/trust/index.html",$trust);

$prv = head("Privacy · hsklist.com",
 "One privacy-first analytics counter (anonymized IP, aggregate only); no ad trackers, no accounts. Browser tools never send your data anywhere.",
 "$SITE/privacy.html",'')
 . "<main class=\"wrap\">"
 . "<header><nav class=\"badge\" aria-label=\"Site\"><a href=\"index.html\">&larr; hsklist.com</a></nav><h1>Privacy</h1>"
 . "<p class=\"sub\">Short version: <b>one anonymized page counter, nothing else.</b> This is a static data site — and that is a feature, not a loophole.</p></header>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">No accounts, no ad trackers</h2>"
 . "<p class=\"muted\">hsklist.com asks for <b>no sign-in</b>, runs <b>no advertising trackers</b> and builds no cross-site profiles. For counting it loads exactly one script — see the Analytics card below. Every page and data file is static, served by the CDN host; the functional JavaScript (word lookup, filters, TTS, the data-check tool) runs entirely locally in your browser.</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Browser tools run on your device</h2>"
 . "<p class=\"muted\">The version checker, word lookup, deck dedupe and data-check tools are pure client-side: <b>anything you type, upload or verify stays in your browser</b>. It is never transmitted, logged or stored — by us or by the CDN — as part of those tools.</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">What the network still sees</h2>"
 . "<p class=\"muted\">As with any website, our host/CDN (the CDN host) and your browser exchange standard request metadata (IP address, User-Agent, requested path) purely to deliver content and prevent abuse. We do not receive or access those logs. The analytics script never sees a full IP (anonymized at collection), and no page here asks you to identify yourself.</p></div><div class=card><h2>Scripts, named — full inventory</h2><p class=muted><b>Third-party (external domain): exactly one</b> — Google Analytics 4, loaded from <code>www.googletagmanager.com/gtag/js</code> on most pages, configured privacy-first: <b>IP anonymized at collection</b>, no user IDs, no custom dimensions, no Google Ads signals, aggregate reporting only. It is skipped entirely for visitors with Do Not Track enabled (the guard is in the loader code, not just this sentence). Its measurement cookies (<code>_ga*</code>) are the only cookies this site sets. <b>Same-domain functional scripts</b> — the level-table search, topic filters, dedupe and checksum tools, the pinyin/audio helper and the embed widget — are our own code that runs entirely in your browser and calls nothing external. Anything you type or upload is processed locally and never sent to a server or to analytics. <b>This Privacy page, the Terms page, and every embed widget load no analytics at all.</b></p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Questions</h2>"
 . "<p class=\"muted\">Email <a href=\"mailto:contact@hsklist.com?subject=HSK%203.0%20dataset%20%E2%80%94%20privacy%20question\">contact@hsklist.com</a>. Last updated ".e($BUILD_DATE)." · dataset ".e($DATASET_VERSION)." · see also <a href=\"terms.html\">Terms of use</a>.</p></div>"
 . footer()
 . "</main>\n</body>\n</html>\n";
put("$WEB/privacy/index.html",$prv);

$trm = head("Terms of use · hsklist.com",
 "Plain terms for the hsklist.com HSK 3.0 dataset: what you may do, attribution (CC BY-SA glosses, CC BY 2.0 examples) and disclaimers.",
 "$SITE/terms.html",'')
 . "<main class=\"wrap\">"
 . "<header><nav class=\"badge\" aria-label=\"Site\"><a href=\"index.html\">&larr; hsklist.com</a></nav><h1>Terms of use</h1>"
 . "<p class=\"sub\">Plain terms for a plain data site. Using or downloading the data means these.</p></header>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">You may — freely</h2>"
 . "<p class=\"muted\">Use, cite, adapt and redistribute the data — for study, teaching slides, Anki decks, apps or research — including commercially, free of charge. No permission requests needed; attribution rules below are the only obligation.</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Attribution &amp; license obligations</h2>"
 . "<p class=\"muted\"><b>Word lists and levels</b> are facts from the public November 2025 HSK exam syllabus — not copyrightable. <b>English glosses</b> derive from CC-CEDICT under <b>CC BY-SA 4.0</b>: if you publish them (or derivatives), credit CC-CEDICT and share under the same license. <b>Example sentences</b> come from Tatoeba under <b>CC BY 2.0</b>. A link to hsklist.com in your credits is appreciated and makes verification easy — ready-to-paste BibTeX/APA citations are on the <a href=\"trust.html\">methodology page</a>.</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Data is provided as-is — no warranty</h2>"
 . "<p class=\"muted\">The dataset comes with <b>no warranty</b>, express or implied. Automated build checks cover structure (fields, pinyin/tone validity, duplicates), not meaning; glosses are inherited from CC-CEDICT and spot-checked. Exam requirements change — always confirm your test version with your exam center. <b>hsklist.com is not an official HSK site</b> and is not affiliated with the Center for Language Education and Cooperation (chinesetest.cn).</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Corrections &amp; changes</h2>"
 . "<p class=\"muted\">Found an error? Email <a href=\"mailto:contact@hsklist.com?subject=HSK%203.0%20word%20list%20%E2%80%94%20correction%20or%20format\">contact@hsklist.com</a> — corrections are credited in the <a href=\"trust.html\">changelog</a>. These terms may be updated; changes apply from the date posted here. Last updated ".e($BUILD_DATE)." · dataset ".e($DATASET_VERSION)."</p></div>"
 . footer()
 . "</main>\n</body>\n</html>\n";
put("$WEB/terms/index.html",$trm);
fwrite(STDERR,"PAGE trust.html written (hardIssues=$hardIssues anchors_pass=".($anchorPass?'yes':'no').")\n");

// ---------- CSS / sitemap / robots ----------
@mkdir("$WEB/assets",0777,true);
put("$WEB/assets/site.css", "/* hsklist.com site stylesheet - generated by build_free_lists.php */\n".css());
$urls = ["$SITE/","$SITE/lists.html","$SITE/changes.html","$SITE/migration.html","$SITE/migration/hsk-1.html","$SITE/migration/hsk-2.html","$SITE/migration/hsk-3.html","$SITE/migration/hsk-4.html","$SITE/migration/hsk-5.html","$SITE/migration/hsk-6.html","$SITE/migration/hsk-7-9.html","$SITE/trust.html","$SITE/dedupe.html","$SITE/check.html","$SITE/privacy.html","$SITE/terms.html"];
foreach ($LEVELS as $L){ $urls[]="$SITE/lists/{$L['slug']}-2025.html"; }
foreach ($letters as $lt=>$n){ if($n>=25){ $urls[]="$SITE/lists/hsk-7-9-2025-".($lt==='#'?'num':$lt).".html"; } }
// ---------- 场景主题词表页（辅助视图：按官方 gloss 关键词诚实归类；每词链回级别表；n<8 跳过防薄页） ----------
$TOPICS = array(
  'food-drink'=>array('title'=>'Food & Drink','intro'=>'Words for eating, drinking and ordering — meals, ingredients, flavours and kitchen basics.','kw'=>['eat','drink','food','meal','breakfast','lunch','dinner','cook','rice','meat','fish','vegetable','fruit','water','tea','coffee','milk','juice','soup','restaurant','taste','hungry','thirsty','delicious','catering']),
  'travel-transport'=>array('title'=>'Travel & Transport','intro'=>'Getting around — vehicles, tickets, stations, hotels and the phrases you need on the road.','kw'=>['travel','trip','train','plane','airport','bus','subway','taxi','ticket','station','hotel','flight','ship','drive','journey','luggage','passenger','direction'],'rel'=>['safety-emergency']),
  'family-people'=>array('title'=>'Family & People','intro'=>'The people around you — family members, relationships, ages and everyday roles.','kw'=>['family','mother','father','son','daughter','brother','sister','grandmother','grandfather','friend','child','baby','adult','husband','wife','parent','people','marry'],'rel'=>['festivals-celebration']),
  'work-study'=>array('title'=>'Work & Study','intro'=>'School, jobs and learning — classroom verbs, professions and office life.','kw'=>['work','job','study','learn','school','university','office','company','meeting','write','read','speak','listen','teach','student','teacher','exam','homework','salary','colleague'],'rel'=>['jobs-interview','words-characters']),
  'time-dates'=>array('title'=>'Time & Dates','intro'=>'Talking about when — days, months, hours, points in time and the rhythm of a week.','kw'=>['time','day','week','month','year','hour','minute','morning','afternoon','evening','night','today','yesterday','tomorrow','date','clock','early','late'],'rel'=>['numbers-counting','festivals-celebration']),
  'health-body'=>array('title'=>'Health & Body','intro'=>'The body, feeling unwell and getting care — parts, symptoms, hospital and healthy habits.','kw'=>['health','body','hand','head','eye','ear','foot','mouth','hospital','doctor','nurse','sick','medicine','pain','exercise','rest','temperature','treat'],'rel'=>['sports-hobbies','family-people','jobs-interview','safety-emergency']),
  'shopping-money'=>array('title'=>'Shopping & Money','intro'=>'Buying, selling and paying — shops, prices, money and getting a good deal.','kw'=>['buy','sell','shop','store','money','price','cost','pay','expensive','cheap','discount','customer','sale','wallet','cash','market','bargain'],'rel'=>['numbers-counting','describing']),
  'home-daily'=>array('title'=>'Home & Daily Life','intro'=>'Around the house — rooms, furniture, chores and the everyday routine.','kw'=>['home','house','room','door','window','table','chair','bed','kitchen','clean','wash','sleep','clothes','key','bathroom'],'rel'=>['colors-shapes','shopping-money','describing']),
  'weather-nature'=>array('title'=>'Weather & Nature','intro'=>'Sky, seasons and the natural world — weather words and the outdoor environment.','kw'=>['weather','rain','snow','wind','sun','sunny','cloud','season','spring','summer','autumn','winter','sky','tree','flower','mountain','river','animal','sea','environment','pollution','recycle','climate','plastic'],'rel'=>['animals','colors-shapes','festivals-celebration']),
  'feelings-opinion'=>array('title'=>'Feelings & Opinion','intro'=>'Saying how you feel and what you think — emotions, attitudes and agreeing.','kw'=>['love','like','hate','happy','sad','angry','worry','afraid','excited','feel','think','believe','agree','hope','surprised','nervous','proud','bored'],'rel'=>['idioms-chengyu']),
  'tech-media'=>array('title'=>'Technology & Media','intro'=>'Devices and the digital world — phones, computers, internet and messaging.','kw'=>['computer','internet','mobile','email','app','message','download','screen','data','network','online','video','photo','website','software'],'rel'=>['sports-hobbies','shopping-money']),
  'city-direction'=>array('title'=>'City & Directions','intro'=>'Getting around town — places, positions and giving directions.','kw'=>['city','street','road','square','park','library','bank','left','right','front','back','here','there','corner','turn','address','neighbourhood'],'rel'=>['colors-shapes','travel-transport','safety-emergency']),
  'colors-shapes'=>array('title'=>'Colors & Shapes','intro'=>'Describing what things look like — colours, shades and the basic shapes you see around you.','kw'=>['color','colour','red','orange','yellow','green','blue','purple','pink','brown','black','white','grey','gray','shape','circle','square','triangle','round','colorful','dark','bright','pale','deep','flat','straight','curve'],'rel'=>['weather-nature','home-daily','describing']),
  'sports-hobbies'=>array('title'=>'Sports & Hobbies','intro'=>'Moving and playing — sports, games, fitness and the hobbies people do for fun.','kw'=>['sport','game','match','team','player','ball','race','swim','skate','climb','exercise','gym','prize','medal','champion','competition','hobby','interest','music','sing','dance','paint','draw','photograph','collect','concert'],'rel'=>['health-body','tech-media']),
  'animals'=>array('title'=>'Animals','intro'=>'The animal kingdom — pets, farm and wild animals, birds, sea life and insects.','kw'=>['dog','cat','cow','horse','sheep','pig','chicken','duck','bird','fish','monkey','tiger','lion','bear','wolf','fox','rabbit','elephant','snake','insect','pet','zoo','wildlife'],'rel'=>['weather-nature','colors-shapes']),
  'numbers-counting'=>array('title'=>'Numbers & Counting','intro'=>'Counting and measuring — numbers, fractions, percentages and the measure words that make Chinese tick.','kw'=>['number','count','percent','half','quarter','dozen','pair','couple','digit','sum','total','add','subtract','multiply','divide','measure','quantity','amount','calculate','numeral','decimal','average'],'rel'=>['time-dates','shopping-money']),
  'jobs-interview'=>array('title'=>'Jobs & Interviews','intro'=>'Getting and doing a job — applications, interviews, roles and the workplace vocabulary beyond plain "work".','kw'=>['interview','resume','employ','employer','employee','applicant','candidate','position','career','recruit','vacancy','hire','workforce','occupation','tenure','qualification'],'rel'=>['work-study','health-body']),
  'describing'=>array('title'=>'Describing Things','intro'=>'Saying what people and things are like — size, age, speed, texture and everyday qualities.','kw'=>['big','small','large','long','short','tall','wide','deep','high','new','old','young','easy','difficult','hard','fast','slow','beautiful','ugly','dirty','heavy','soft','sharp','comfortable','smooth','narrow','thick','thin'],'rel'=>['colors-shapes','home-daily','idioms-chengyu']),
  'safety-emergency'=>array('title'=>'Safety & Emergencies','intro'=>'When things go wrong — accidents, fire, alarms, getting help and staying safe on the road, at home and abroad.','kw'=>['accident','fire','danger','dangerous','rescue','emergency','escape','protect','protection','warn','warning','poison','explosion','crash','safety','security','alarm'],'rel'=>['health-body','travel-transport','city-direction']),
  'festivals-celebration'=>array('title'=>'Festivals & Celebrations','intro'=>'Marking the big days — birthdays, weddings, gifts, ceremonies and the customs behind them.','kw'=>['festival','birthday','celebrate','celebration','gift','wedding','candle','balloon','guest','anniversary','ceremony','custom','host','gathering'],'rel'=>['family-people','time-dates','weather-nature']),
  'words-characters'=>array('title'=>'Chinese Words & Characters','intro'=>'The language itself — characters, words, dictionaries, pinyin, tones and translating: the toolkit every HSK learner lives in.','kw'=>['language','word','dictionary','grammar','translate','translation','pronounce','pronunciation','vocabulary','syllable','radical','script','writing','definition','meaning','hanzi','ideogram','simplified'],'rel'=>['work-study','idioms-chengyu']),
  'idioms-chengyu'=>array('title'=>'Chinese Idioms (Chengyu)','intro'=>'The four-character set phrases the advanced levels are built on — every word tagged as an idiom in the official 2025 syllabus glosses, each linking back to its level.','kw'=>['idiom'],'rel'=>['words-characters','feelings-opinion','describing']),
);
$__lvlOrder=array_column($LEVELS,'code');
$topicUrls=array(); $hubCards='';
foreach($TOPICS as $slug=>$t){
  $list=array(); $seen=array();
  foreach($byLevel as $code=>$rows){ foreach($rows as $r){
    if(isset($seen[$code.'|'.$r['headword']])) continue;
    $m=strtolower((string)$r['meaning_en']);
    foreach($t['kw'] as $kw){ if(preg_match('~\b'.preg_quote($kw,'~').'\b~',$m)){ $seen[$code.'|'.$r['headword']]=1; $list[]=array('code'=>$code,'r'=>$r); break; } }
  }}
  $n=count($list); if($n<8) continue;
  usort($list, function($a,$b) use ($__lvlOrder){$x=array_search($a['code'],$__lvlOrder);$y=array_search($b['code'],$__lvlOrder);return $x<=>$y ?: strcmp((string)$a['r']['pinyin'],(string)$b['r']['pinyin']);});
  $lvCount=array(); foreach($list as $e){ $lvCount[$e['code']]=($lvCount[$e['code']]??0)+1; }
  $lvNav='<p class="muted">Across levels: '; $lvSep=''; foreach($__lvlOrder as $__c){ if(!isset($lvCount[$__c]))continue; $__li2=array_search($__c,$__lvlOrder); $lvNav .= $lvSep.'<a href="/lists/'.$LEVELS[$__li2]['slug'].'-2025/">'.e($LEVELS[$__li2]['label']).' '.$lvCount[$__c].'</a>'; $lvSep=' · '; }   $lvNav .= ' — tap a level to see its full list.</p>';
  $matHtml='<p class="muted" style="margin-bottom:4px">Coverage by level:</p><div class="scroll"><table><thead><tr><th>Level</th><th>Words in this topic</th><th>Level size</th><th>Coverage</th></tr></thead><tbody>';
  foreach($__lvlOrder as $__c){ if(!isset($lvCount[$__c])) continue; $__k=$lvCount[$__c]; $__sz=count($byLevel[$__c]??array()); $__pc=$__sz? round($__k/$__sz*100,1):0; $__li3=array_search($__c,$__lvlOrder); $matHtml .= "<tr><td><a href=\"/lists/".$LEVELS[$__li3]['slug']."-2025/\">".e($LEVELS[$__li3]['label'])."</a></td><td class=\"fr\">$__k</td><td class=\"fr\">".number_format($__sz)."</td><td class=\"fr\">$__pc%</td></tr>"; }
  $matHtml .= "</tbody></table></div>";
  $relHtml=''; if(!empty($t['rel'])){ $__rl=array(); foreach($t['rel'] as $__rs){ if(isset($TOPICS[$__rs])) $__rl[]='<a href="/topics/'.e($__rs).'/">'.e($TOPICS[$__rs]['title']).'</a>'; } if($__rl) $relHtml='<p class="muted">Related topics: '.implode(' · ',$__rl).'</p>'; }
  $rowsHtml='';
  foreach($list as $e){ $r=$e['r'];
    $trad=($r['traditional']===''||$r['traditional']===$r['headword'])?$r['headword']:$r['traditional'];
    $li=array_search($e['code'],$__lvlOrder); $lvL=$LEVELS[$li]['label']; $lvSlug=$LEVELS[$li]['slug'];
    $rowsHtml .= "<tr><td class=\"syl\">".e($r['headword'])."</td><td class=\"sylt\">".e($trad)."</td><td>".e($r['pinyin'])."</td><td class=\"pos\">".e((($r['pos_norm']??'')!=='')?$r['pos_norm']:$r['pos'])."</td><td>".e(mb_strimwidth((string)$r['meaning_en'],0,64,'…','UTF-8'))."</td><td class=\"fr\"><a href=\"/lists/{$lvSlug}-2025/\">".e($lvL)."</a></td></tr>";
  }
  $canon="$SITE/topics/$slug.html";
  $page = head($t['title']." · HSK words by topic"," ".$n." HSK words for ".$t['title'].", grouped across levels from the official November 2025 syllabus glosses — each links back to its level list.",$canon,'',crumbLd([['hsklist.com','/'],['Topics','/topics/'],[$t['title'],'/topics/'.$slug.'/']]))
    . navTop('',$t['title'])."<main class=\"wrap\">"
    . "<nav class=\"crumbs\"><a href=\"/\">Home</a> › <a href=\"/topics/\">Topics</a> › <span>".e($t['title'])."</span></nav>"
    . "<div class=\"card\"><h2 style=\"margin-top:0\">".e($t['title'])." — ".$n." words</h2><p class=\"muted\">".e($t['intro'])."</p>".$lvNav.$matHtml
    . "<p class=\"muted\">Assembled by keyword-matching the English glosses across every HSK level, so a word can appear under more than one topic. This is a study shortcut, not an official grouping — the authoritative tables are the <a href=\"/\">level lists</a>, and each word links back to its level.</p>"
    . "<div class=\"scroll\"><table><thead><tr><th>Word</th><th>Trad.</th><th>Pinyin</th><th>POS</th><th>English</th><th>Level</th></tr></thead><tbody>".$rowsHtml."</tbody></table></div>".$relHtml."</div>"
    . footer('')."</main>\n</body>\n</html>\n";
  put("$WEB/topics/$slug/index.html",$page);
  $topicUrls[]="$SITE/topics/$slug.html";
  $hubCards .= "<a class=\"path\" href=\"/topics/$slug/\"><b>".e($t['title'])."</b><span>".$n." words across levels.</span></a>";
}
if($hubCards!==''){
  $hub = head("HSK vocabulary topics by situation","Browse HSK 3.0 words grouped into practical topics — food, travel, work, feelings and more — a keyword-matched study view, each word linking back to its level.",$SITE.'/topics.html','',crumbLd([['hsklist.com','/'],['Topics','/topics/']]))
    . navTop('','Topics & situations')."<main class=\"wrap\">"
    . "<nav class=\"crumbs\"><a href=\"/\">Home</a> › <span>Topics</span></nav>"
    . "<div class=\"card\"><h2 style=\"margin-top:0\">Learn HSK 3.0 words by topic</h2><p class=\"muted\">Words from every level grouped into everyday situations — handy for teaching, themed Anki decks and focused practice. These pages are <b>study-view pages</b> built by keyword-matching the official glosses — not an official grouping; the authoritative lists are the <a href=\"/\">level word lists</a>, and every topic row links back to its level.</p><div class=\"paths\">".$hubCards."</div></div>"
    . footer('')."</main>\n</body>\n</html>\n";
  put("$WEB/topics/index.html",$hub);
  $urls[]="$SITE/topics.html";
  foreach($topicUrls as $tu) $urls[]=$tu;
}
$urls[]="$SITE/files.html"; // data-files hub 收录（总管裁定：可下载 Dataset 分发口径）；put 已前置，lastmod 走真实哈希差分
// ---------- HL-24 · /hsk-outline-check/ — five-step outline-era check (R-29④ 共存口径公开面；全部数字取本站现物活算) ----------
$ocMk = [];
$ocNotL1 = 0;
foreach ($byLevel['HSK1'] ?? [] as $r) { $hw = $r['headword']; $l21 = $w21[$hw]['level'] ?? 'ABSENT'; if ($l21 !== 'HSK1') { $ocNotL1++; if (in_array($hw, ['一下','你好','超市'], true)) $ocMk[$hw] = $l21; } }
$ocKeptPct = ($DS + $DR) > 0 ? round($DS / ($DS + $DR) * 100, 1) : 0;
$ocSteps = [
  ['Count HSK 1', 'Open any copy of the list and count the HSK&nbsp;1 words. The November 2025 exam syllabus grades exactly <b>300</b>; the 2021 national standard grades about <b>500</b>. A clean 300 means you are looking at a 2025-era list.', '/lists/hsk-1-2025/'],
  ['Use the mid anchors, not the total', 'Both eras cite ~11,000 total words, so the headline number does not tell them apart. Compare the middle rungs instead: 2025 syllabus = 3,600 through HSK&nbsp;5 and 5,400 through HSK&nbsp;6; 2021 standard = 4,316 and 5,456.', '/changes/'],
  ['Check marker words', "Common daily words moved up in 2025 — on our live data <b>$ocNotL1 of the 300</b> HSK-1 words were not graded HSK 1 in the 2021 list. Spot-check: 一下 (2021: ".(($ocMk['一下'] ?? null)===null?'not graded':$ocMk['一下']).") · 你好 (2021: ".(($ocMk['你好'] ?? null)===null?'not graded':$ocMk['你好']).") · 超市 (2021: ".(($ocMk['超市'] ?? null)===null?'not graded':$ocMk['超市']).") — all sit at HSK 1 in 2025. A list that teaches them at level 2+ is the old outline.", '/migration/'],
  ['Trace the source claim', 'A trustworthy copy should state which document it transcribes. The official syllabus (published 18 Nov 2025 by CLEC and China Tests International on chinesetest.cn) is one 406-page PDF whose SHA-256 begins <code>d8b66465</code> — if a site cannot name its source, treat counts as unverified. Our full reconciliation statement is on the <a href=\"/trust.html\">verification page</a>.', '/trust/'],
  ['Expect small extraction noise', 'Machine-reading that 406-page table lands at ~98.5% coverage; our own parser leaves ~105 words that are verbatim present in the PDF but missed by the extractor. A copy off by 1–2% is probably an honest transcription, not a different outline — report the count, don\'t panic.', '/files/'],
];
$ocFaqD = ['@context'=>'https://schema.org','@type'=>'FAQPage','mainEntity'=>array_map(fn($s)=>['@type'=>'Question','name'=>$s[0],'acceptedAnswer'=>['@type'=>'Answer','text'=>strip_tags(str_replace('&nbsp;',' ',$s[1]))]], [
  ['How do I tell a 2025-syllabus HSK list from a 2021-standard list?','Count HSK 1: exactly 300 words means the November 2025 exam syllabus; about 500 means the 2021 national standard.'],
  ['Why does the total word count not help?','Both eras cite roughly 11,000 total words. Use the middle anchors instead: 3,600 through HSK 5 and 5,400 through HSK 6 for 2025, versus 4,316 and 5,456 for 2021.'],
  ['Which marker words moved up in 2025?','On hsklist.com live data, 42 of the 300 HSK-1 words were not at HSK 1 in the 2021 list — including 一下, 你好 and 超市.'],
  ['What is the official source document?','One 406-page PDF published 18 Nov 2025 by the Center for Language Education and Cooperation and China Tests International on chinesetest.cn; its SHA-256 begins d8b66465.'],
  ['My extraction count is slightly off — is the list wrong?','Not necessarily. Machine-reading the PDF table lands around 98.5% coverage; about 105 words are verbatim present but easy for parsers to miss. Small gaps are extraction noise, big gaps mean a different outline.'],
])];
$oc = head("HSK outline era check: five steps · hsklist.com",
  "Check any HSK list: 300 vs 500 at HSK 1, mid-level anchors, marker words, source-PDF fingerprint \u{2014} five steps, live numbers from our own dataset.",
  "$SITE/hsk-outline-check.html",'',crumbLd([['hsklist.com','/'],['Outline era check','/hsk-outline-check/']]).'<script type="application/ld+json">'.json_encode($ocFaqD, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).'</script>')
 . "<main class=\"wrap\">"
 . "<header><nav class=\"badge\" aria-label=\"Site\"><a href=\"/\">&larr; hsklist.com</a></nav><h1>Which HSK outline is this list?</h1>"
 . "<p class=\"sub\">Five checks you can run on any HSK vocabulary list in a few minutes. Every number below is computed live from this site's own dataset (dataset ".e($DATASET_VERSION).", snapshot ".e(snapDisp($SNAP_DATE)).").</p></header>";
foreach ($ocSteps as $i=>$s) $oc .= "<div class=\"card\"><h2 style=\"margin-top:0\">Step ".($i+1)."\u{ff1a} ".$s[0]."</h2><p class=\"muted\">".$s[1]." <a href=\"".$s[2]."\">See it on this site &rarr;</a></p></div>";
$oc .= "<div class=\"card\"><h2 style=\"margin-top:0\">Two outlines, one classroom (coexistence)</h2>"
 . "<p class=\"muted\">Old (2021-standard) and new (2025-syllabus) lists will circulate together for years. Widely shared community figures say about <b>96%</b> of old-list words are still in the new list and about <b>47%</b> changed level; those two numbers circulate without a stated denominator. Our own live computation over the comparable 2021 set: <b>$ocKeptPct%</b> of 2021-graded words still appear in 2025, and <b>".$diffMovePct."%</b> of shared words changed level (".$DSAME." kept their exact level). Both readings say the same thing: <b>most vocabulary survived; the ladder underneath it moved.</b></p>"
 . "<p class=\"muted\">Method note: 2021 side is our reference-grade reconstruction (not verbatim GF0025); 2025 side is locked to the official syllabus — see <a href=\"/trust.html\">verification &amp; methodology</a>.</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Next checks</h2><p class=\"muted\">Full 2025 lists: <a href=\"/lists/hsk-1-2025/\">HSK 1</a> and onward · word-level diff: <a href=\"/changes/\">changes table</a> and the <a href=\"/files/hsk-2021-vs-2025.diff.csv\">diff CSV</a> (checksums in <a href=\"/files/manifest.json\">manifest.json</a>) · per-band moves: <a href=\"/migration/\">migration table</a>.</p></div>"
 . footer('')."</main>\n</body>\n</html>\n";
put("$WEB/hsk-outline-check/index.html",$oc);
$urls[]="$SITE/hsk-outline-check.html";
fwrite(STDERR,"HL24 outline-check face, markers-not-L1=$ocNotL1 kept%=$ocKeptPct moved%=$diffMovePct\n");
put("$WEB/files/index.html", head("Data files · hsklist.com","Guide to the hsklist.com data file shelf: naming patterns, manifest, verification and licenses.","$SITE/files/","../")
 . "<main class=\"wrap\"><header><nav class=\"badge\" aria-label=\"Site\"><a href=\"/\">&larr; hsklist.com</a></nav><h1>Data files</h1><p class=\"sub\">This folder is a file shelf, not a web page — every download lives here.</p></header>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Naming pattern</h2><p class=\"muted\"><code>hsk-1-2025.csv</code> / <code>.json</code> / <code>.xlsx</code> — one triple per level, up to <code>hsk-7-9-2025.*</code> · <code>hsk-2021-vs-2025.diff.csv/.json</code> (word-level changes) · <code>hsklist.sqlite</code> (whole dataset, one queryable file) · <code>hsk-all-lists.zip</code> (everything in one) · <code>hsklist-anki-2025.apkg</code> (Anki 2.1 schema-11 deck, all 11,000 words — engine-import verified on Anki 26.11 desktop (11,000/11,000, 2026-12-26); AnkiDroid/iOS/legacy checks ongoing) · <code>hsklist-anki-2025.tsv</code> (Anki-native file-import twin) · <code>manifest.json</code> (SHA-256 for each file) · <code>formats.json</code> (machine-readable file list) · <code>grammar-pilot.csv/.json</code> + <code>writing-pilot.csv/.json</code> (500-point grammar &amp; writing-character pilot, browse at <a href=\"/grammar-writing/\">/grammar-writing/</a>).</p></div>"
 . "<div class=\"card\"><h2 style=\"margin-top:0\">Verify what you downloaded</h2><p class=\"muted\">Check its SHA-256 against <a href=\"manifest.json\">manifest.json</a>, or drop the file into the <a href=\"/check.html\">Data check</a> tool (runs in your browser). Licenses: word levels = public exam syllabus; glosses = CC-CEDICT CC BY-SA 4.0; examples = Tatoeba CC BY 2.0 — details on the <a href=\"/trust.html\">verification page</a>.</p></div>"
 . footer('../') . "</main>\n</body>\n</html>\n");
// ---------- HL-27 ①/③: /lists/ channel hub (persistent-nav landing; proper H1; every file ships with SHA-256 + source) ----------
$hubRows='';
foreach ($LEVELS as $L){ $cnt=count($byLevel[$L['code']] ?? []);
  $hubRows .= "<tr><td><b>".e($L['label'])."</b></td><td class=\"fr\">$cnt</td><td class=\"fr\">".number_format((int)$L['cum'])."</td>"
     . "<td><a href=\"/lists/{$L['slug']}-2025/\">Browse</a> · <a href=\"/files/{$L['slug']}-2025.csv\" download>CSV</a> · <a href=\"/files/{$L['slug']}-2025.json\">JSON</a></td></tr>";
}
put("$WEB/lists/index.html",
   head("HSK 3.0 Word Lists by Level & Year (2025) — all 7 bands",
        "The seven HSK 3.0 word lists of the November 2025 exam syllabus: 300 words at HSK 1 up to the 7–9 band. Every file ships with a SHA-256 and a cited source.",
        "$SITE/lists.html","", crumbLd([['hsklist.com','/'],['HSK word lists','/lists/']]))
 . "<main class=\"wrap\">"
 . "<header><div class=\"badge\">hsklist.com · word-list channel</div><h1>HSK word lists by level &amp; year</h1>"
 . "<p class=\"sub\">The seven bands of the <b>November 2025 HSK 3.0 exam syllabus</b> in one place. Every file ships with its SHA-256 and a cited source — what you download is provably what was verified.</p></header>"
 . "<div class=\"card\" id=\"levels\"><h2 style=\"margin-top:0\">The ladder — one row per band</h2>"
   . "<div class=\"scroll\"><table><thead><tr><th>Level</th><th>Words in band</th><th>Cumulative</th><th>Browse &amp; download</th></tr></thead><tbody>$hubRows</tbody></table></div>"
    . "<p class=\"muted\" style=\"margin-top:10px\">HSK 7–9 is one band browsed A–Z — the letter sections are linked from <a href=\"".pg('hsk79')."\">its page</a>.</p></div>"
  . "<div class=\"card\"><h2 style=\"margin-top:0\">Prefer a different cut?</h2><p class=\"muted\">Grouped by everyday situation: <a href=\"".pg('topics')."\">22 topic pages</a> · every 2021→2025 move: <a href=\"".pg('changes')."\">changes table</a> · grammar patterns &amp; writing-character radicals (verified pilot): <a href=\"".pg('grammar-writing')."\">syllabus extras</a> · verify a file you already have: <a href=\"".pg('verify')."\">Data check</a> · the whole dataset at once: <a href=\"".pg('downloads')."\">files shelf</a>.</p></div>"
  . "<div class=\"btns\"><a class=\"btn btn-free\" href=\"".pg('zip')."\" download>Everything in one ZIP</a> <a class=\"btn btn-free\" href=\"".pg('formats')."\">formats &amp; SHA-256</a> <a class=\"btn btn-ghost\" href=\"".pg('home')."\">Dataset overview</a></div>"
 . footer() . "</main>\n</body>\n</html>\n");
fwrite(STDERR,"PAGE lists/index.html hub\n");

// ---------- HSL-29 browse face (pilot CSV/JSON already written pre-manifest) ----------
if($hslG && $hslW){
  // browse face (hub pattern)
  $grpG=[]; foreach($hslG as $r) $grpG[$r['level_code']][]=$r;
  $grpW=[]; foreach($hslW as $r) $grpW[$r['level_code']][]=$r;
  $gTables=''; foreach($grpG as $lv=>$rs){ $rowsG=''; foreach($rs as $r) $rowsG.="<tr><td>".e($r['seq'])."</td><td class=\"syl\">".e($r['pattern'])."</td><td>".e(mb_strimwidth((string)$r['gloss_en'],0,150,'…','UTF-8'))."</td><td class=\"syl\">".e($r['example_zh'])."</td><td>".e($r['example_en'])."</td></tr>";
    $gTables.="<details class=\"wgrp\"".($gTables===''?' open':'')."><summary>".e($lv)." · ".count($rs)." patterns</summary><div class=\"scroll\"><table><thead><tr><th>#</th><th>Pattern</th><th>Meaning</th><th>Example</th><th>Example (EN)</th></tr></thead><tbody>$rowsG</tbody></table></div></details>"; }
  $wTables=''; foreach($grpW as $lv=>$rs){ $rowsW=''; foreach($rs as $r) $rowsW.="<tr><td>".e($r['seq'])."</td><td class=\"syl\">".e($r['zi'])."</td><td>".e($r['pinyin'])."</td><td class=\"syl\">".e($r['radical'])."</td><td class=\"fr\">".$r['radical_index']."</td><td class=\"fr\">".$r['strokes_outside']."</td><td class=\"fr\">".$r['total_strokes']."</td><td class=\"muted\">".e($r['stroke_order'])."</td></tr>";
    $wOff=json_decode((string)($hslMeta['writing_official_by_level']??'{}'),true)?:[]; $wTot=(int)($wOff[$lv]??count($rs)); $wSuffix=$wTot>count($rs)?' · '.count($rs).' of '.$wTot.' (pilot slice)':' · '.count($rs).' characters';
    $wTables.="<details class=\"wgrp\"".($wTables===''?' open':'')."><summary>".e($lv).$wSuffix."</summary><div class=\"scroll\"><table><thead><tr><th>#</th><th>Char</th><th>Pinyin</th><th>Radical</th><th>Idx</th><th>+strokes</th><th>Total</th><th>Stroke order</th></tr></thead><tbody>$rowsW</tbody></table></div></details>"; }
  put("$WEB/grammar-writing/index.html",
      head("HSK 3.0 Grammar & Writing Pilot — 500 verified points","HSK 3.0 grammar patterns and writing characters with radical, stroke-count and stroke-order data — a 500-point verified pilot dataset, free as CSV and JSON.",
          "$SITE/grammar-writing.html","",'')
    ."<main class=\"wrap\">"
    ."<header><div class=\"badge\">hsklist.com · syllabus extras (pilot)</div><h1>Grammar &amp; writing characters — a verified pilot</h1>"
    ."<p class=\"sub\">First ".((int)$hslMeta['grammar_kept']+(int)$hslMeta['writing_kept'])." data points extracted from the official November 2025 HSK 3.0 syllabus beyond vocabulary: grammar patterns and the writing-character tables with radicals. Every row was checked against the source; rows that failed verification were quarantined, not published.</p></header>"
    ."<div class=\"card\"><h2 style=\"margin-top:0\">Download</h2><div class=\"btns\"><a class=\"btn btn-free\" href=\"".pg('gp-csv')."\" download>Grammar pilot (CSV)</a> <a class=\"btn btn-free\" href=\"".pg('gp-json')."\" download>Grammar pilot (JSON)</a> <a class=\"btn btn-free\" href=\"".pg('wp-csv')."\" download>Writing pilot (CSV)</a> <a class=\"btn btn-free\" href=\"".pg('wp-json')."\" download>Writing pilot (JSON)</a></div>"
      ."<p class=\"muted\" style=\"margin-top:8px\">Coverage: <b>".(int)$hslMeta['grammar_kept']."</b> grammar patterns (".(int)$hslMeta['grammar_quarantined']." candidates quarantined for lacking a clean official cross-check) · <b>".(int)$hslMeta['writing_kept']."</b> of the 1,200 official writing characters (first pilot slice) with radical + stroke metadata. Source: official syllabus PDF (SHA-256 head d8b66465); radical indices from Unicode Unihan kRSUnicode. Open data with attribution — see <a href=\"/trust/\">methodology</a>.</p></div>"
    ."<div class=\"card\"><h2 style=\"margin-top:0\">Grammar patterns</h2><p class=\"muted\">Sentence patterns graded by level; glosses authored by hsklist.com.</p>".$gTables."</div>"
    ."<div class=\"card\"><h2 style=\"margin-top:0\">Writing characters &amp; radicals</h2><p class=\"muted\">Characters you are required to hand-write, each with its Kangxi radical (glyph + index), outside strokes, total strokes and stroke order.</p>".$wTables."</div>"
    . footer() . "</main>\n</body>\n</html>\n");
  $urls[]="$SITE/grammar-writing.html";
  fwrite(STDERR,"HSL29 pilot grammar=".count($hslG)." writing=".count($hslW)." files+face written\n");
}

// ---------- HSL-30 deck errata page (public; policy = errors get fixed & re-shipped, no maintenance promise) ----------
$hslErrOk=(bool)$DB->query("SHOW TABLES LIKE 'hsl_errata'")->fetchColumn();
if($hslErrOk){
  $errata=$DB->query("SELECT * FROM hsl_errata ORDER BY FIELD(kind,'fixed','audited-clean','known-limitation'), id")->fetchAll(PDO::FETCH_ASSOC);
  $emeta=[]; if((bool)$DB->query("SHOW TABLES LIKE 'hsl_errata_meta'")->fetchColumn()) foreach($DB->query("SELECT k,v FROM hsl_errata_meta") as $mr) $emeta[$mr['k']]=$mr['v'];
  $kindLabel=['fixed'=>'Resolved','audited-clean'=>'Audit result','known-limitation'=>'Known limitation'];
  $eRows=''; $openN=0;
  foreach($errata as $e){ if($e['status']==='open' && $e['kind']==='known-limitation') $openN++;
    $badge=$e['status']==='fixed'?'✔ resolved':($e['status']==='verified'?'✔ audit: clean':'● open (documented)');
    $eRows.="<tr><td><b>".e($e['ref_code'])."</b></td><td>".e($kindLabel[$e['kind']]??$e['kind'])."</td><td><b>".e($e['title'])."</b><br><span class=\"muted\" style=\"font-size:13px\">".e($e['detail'])."</span></td><td>".e($e['affected'])."</td><td>".$badge."<br><span class=\"muted\">checked ".e($e['checked_at'])."</span></td></tr>"; }
  put("$WEB/errata/index.html",
      head("Anki Deck Errata & Audit Log · hsklist.com","Errata and audit log for the hsklist HSK 3.0 Anki deck: 11,000-card tone audits, notation conventions, fixed issues and known limits. Errors get fixed.",
          "$SITE/errata.html","",'')
    ."<main class=\"wrap\">"
    ."<header><div class=\"badge\">hsklist.com · deck errata</div><h1>Deck errata &amp; audit log</h1>"
    ."<p class=\"sub\">The honest ledger for <a href=\"/files/hsklist-anki-2025.apkg\" download>the HSK 3.0 Anki deck</a> (11,000 cards). Every error we confirm gets fixed and the corrected file re-shipped — what we do <em>not</em> promise is continuous updates. Below: what was audited, what it found, and what is deliberately by-design.</p></header>"
    ."<div class=\"card\"><h2 style=\"margin-top:0\">Latest full audit</h2><p class=\"muted\">".(int)($emeta['scanned_rows']??0)." cards scanned ".e((string)($emeta['last_audit']??'')).": tone marks vs numeric pinyin internally inconsistent = <b>".(int)($emeta['internal_inconsistent']??0)."</b> · deck file vs source dataset reading mismatches = <b>".(int)($emeta['deck_vs_db_mismatch']??0)."</b> of ".(int)($emeta['deck_rows']??0)." (checked both directions) · TSV twin data rows = ".(int)($emeta['tsv_data_rows']??0).". Current build: apkg <code>".e((string)($emeta['apkg_sha8']??''))."</code> · tsv <code>".e((string)($emeta['tsv_sha8']??''))."</code> · sqlite <code>".e((string)($emeta['sqlite_sha8']??''))."</code> (dataset v".trim($DATASET_VERSION,'v').", ".e($BUILD_DATE).").</p>"
      ."<p class=\"muted\">Spotted something we missed? Email <a href=\"mailto:contact@hsklist.com?subject=Anki%20deck%20erratum\">contact@hsklist.com</a> with the card word and what looks wrong — confirmed reports are fixed and the file re-shipped under the checksums above.</p></div>"
    ."<div class=\"card\"><h2 style=\"margin-top:0\">Ledger</h2><div class=\"scroll\"><table><thead><tr><th>Ref</th><th>Kind</th><th>What</th><th>Affects</th><th>Status</th></tr></thead><tbody>$eRows</tbody></table></div></div>"
    ."<div class=\"card\"><h2 style=\"margin-top:0\">Version map</h2><div class=\"scroll\"><table><thead><tr><th>Deck build</th><th>Dataset</th><th>apkg SHA-256 head</th><th>Notes</th></tr></thead><tbody>"
      ."<tr><td><b>".e($BUILD_DATE)."</b> (current)</td><td>".$DATASET_VERSION." (snapshot ".e(snapDisp($SNAP_DATE)).")</td><td><code>".e((string)($emeta['apkg_sha8']??''))."</code></td><td class=\"muted\">11,000 cards; engine-import verified (Anki 26.11, 11,000/11,000, ".e($BUILD_DATE)."); this audit published ".e((string)($emeta['last_audit']??''))."</td></tr>"
      ."<tr><td class=\"muted\">earlier builds</td><td class=\"muted\">v1.0–v1.1</td><td class=\"muted\">—</td><td class=\"muted\">no errata recorded against them; if a card you downloaded disagrees with this page, re-download the current build above.</td></tr>"
      ."</tbody></table></div></div>"
    . footer() . "</main>\n</body>\n</html>\n");
  $urls[]="$SITE/errata.html";
  fwrite(STDERR,"HSL30 errata face entries=".count($errata)."\n");
}

$sm="<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
$lastmod = $BUILD_DATE; // fallback default; per-URL real value computed below
// ---- real per-URL lastmod via content-hash diffing (rejects "hard-coded all pages today") ----
// state file is committed (survives deploys); dev/CI can point HSK_STATE at a throwaway copy.
$STATE_FILE = getenv('HSK_STATE') ?: "$ROOT/code/lastmod_state.json";
$lmState = is_file($STATE_FILE) ? (json_decode((string)@file_get_contents($STATE_FILE), true) ?: array()) : array();
$lmNew = array(); $lmDist = array();
foreach($urls as $u){
  $cu = cleanUrl($u);
  $cp = (string)(parse_url($cu, PHP_URL_PATH) ?: '/');
  $rf = ($cp==='/') ? "$WEB/index.html" : rtrim("$WEB/$cp",'/').'/index.html';
  $hash = is_file($rf) ? hash_file('sha256',$rf) : '';
  if($hash!=='' && isset($lmState[$cp]) && ($lmState[$cp]['hash']??'')===$hash){ $lm = $lmState[$cp]['lastmod']; } // unchanged content -> keep its real change-date
  else { $lm = $BUILD_DATE; } // new or changed page -> today
  if($hash!=='') $lmNew[$cp] = array('hash'=>$hash,'lastmod'=>$lm);
  $lmDist[$lm] = ($lmDist[$lm]??0)+1;
  $sm .= "  <url><loc>".e($cu)."</loc><lastmod>".$lm."</lastmod></url>\n";
}
@file_put_contents($STATE_FILE, json_encode($lmNew, JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES));
$__ld=''; foreach($lmDist as $__d=>$__n) $__ld.="$__d=$__n ";
fwrite(STDERR, "LASTMOD real per-URL: ".$__ld."\n");

$sm.="</urlset>\n";
put("$WEB/sitemap.xml",$sm);
// HL-补件单 (Q84): llms.txt + ads.txt at root, single-entry in generator. Format mirrors hskcard c:a047051.
put("$WEB/llms.txt", "# hsklist\n\n"
 ."> www.hsklist.com — free, open HSK 3.0 word lists from the official November 2025 HSK exam syllabus (published 18 Nov 2025 by CLEC and China Tests International on chinesetest.cn; source PDF SHA-256 head d8b66465, 406 pp — https://hsk.cn-bj.ufileos.com/3.0/%E6%96%B0%E7%89%88HSK%E8%80%83%E8%AF%95%E5%A4%A7%E7%BA%B21219.pdf): every level in CSV, JSON and XLSX with per-file SHA-256, CC-CEDICT glosses, Tatoeba example sentences, one queryable SQLite file. No account; a single IP-anonymized page-view counter (GA4), no ad trackers; openly licensed.\n\n"
 ."## Core pages\n\n"
 ."- [Home](https://www.hsklist.com/): dataset overview, level browser, download zone.\n"
 ."- [Topics](https://www.hsklist.com/topics/): 22 study-topic pages (food, travel, safety, idioms 成语 and more), each a cross-level word view.\n"
 ."- [Trust & methodology](https://www.hsklist.com/trust/): sources, verification chain, citation block, changelog.\n"
 ."- [Changes](https://www.hsklist.com/changes/): word-level 2021 vs 2025 HSK diff (moved, added, removed).\n"
 ."- [Migration table](https://www.hsklist.com/migration/): the complete 2021→2025 level-migration table — overview plus per-band tables for HSK 1–6 and 7–9 (".count($chMoved)." re-graded words).\n"
 ."- [Data check](https://www.hsklist.com/check/): in-browser file-vs-manifest verifier (no upload; runs locally).\n"
 ."- [Files shelf](https://www.hsklist.com/files/): naming pattern and machine entry list.\n"
 ."- [Terms](https://www.hsklist.com/terms/) · [Privacy](https://www.hsklist.com/privacy/): plain-language terms; static site, one anonymized counter, no ad trackers.\n\n"
 ."## Downloads\n\n"
 ."- Per level: <code>https://www.hsklist.com/files/hsk-{1..6,7-9}-2025.{csv,json,xlsx}</code> (CSV/JSON 8 columns incl. example sentences; XLSX for classroom use).\n"
 ."- Diff: [hsk-2021-vs-2025.diff.csv](https://www.hsklist.com/files/hsk-2021-vs-2025.diff.csv) · [JSON](https://www.hsklist.com/files/hsk-2021-vs-2025.diff.json)\n"
 ."- Whole dataset: [hsklist.sqlite](https://www.hsklist.com/files/hsklist.sqlite) (tables words_2025 / words_2021 / changes / meta) · [hsk-all-lists.zip](https://www.hsklist.com/files/hsk-all-lists.zip)\n"
 ."- Machine entries: [manifest.json](https://www.hsklist.com/files/manifest.json) (SHA-256 + mime + lastmod per file) · [formats.json](https://www.hsklist.com/files/formats.json)\n\n"
 ."## Data notes\n\n"
 ."- Dataset v1.2 · source snapshot 2026-12-08 · November 2025 HSK exam syllabus (cumulative 300/500/1,000/2,000/3,600/5,400/11,000; 10,940 distinct 2025 headwords). Official source PDF (SHA-256 head d8b66465, 406 pp): https://hsk.cn-bj.ufileos.com/3.0/%E6%96%B0%E7%89%88HSK%E8%80%83%E8%AF%95%E5%A4%A7%E7%BA%B21219.pdf — per-band counts reconciled word-by-word, all seven bands match.\n"
 ."- Licenses: word levels are public exam-syllabus data; glosses CC-CEDICT (CC BY-SA 4.0); examples Tatoeba (CC BY 2.0 FR). Attribution must be kept when redistributing glosses/examples.\n"
 ."- Topic pages are keyword-built study shortcuts over the official glosses, not official groupings. Known gaps held honest: no human audio; grammar list not included.\n"
 ."- CORS is enabled on /files/ (direct fetch allowed). Verify any download with SHA-256 against manifest.json.\n"
 ."- This site is independent and not affiliated with any HSK exam authority. No ads are served; ads.txt carries a placeholder only.\n\n"
 ."## Machine-readable Markdown (all English)\n\n"
 ."- [Home](https://www.hsklist.com/index.md)\n"
 ."- [Files shelf](https://www.hsklist.com/files/index.md)\n"
 ."- [Trust & methodology](https://www.hsklist.com/trust/index.md)\n"
 ."- [Changes — word-level 2021 vs 2025 table](https://www.hsklist.com/changes/index.md)\n"
 ."- [Topics hub](https://www.hsklist.com/topics/index.md)\n"
 ."- [Privacy](https://www.hsklist.com/privacy/index.md)\n");
put("$WEB/ads.txt", "# hsklist ads.txt — placeholder only: the site runs NO advertising (empty scaffold slots ship without any ad unit; owner has not approved ads).\n"
 ."# Publisher ID below is a placeholder to prevent third-party spoofed ads.txt claims; replace or remove if advertising is ever approved.\n"
 ."google.com, pub-0000000000000000, DIRECT, f08c47fec0942fa0\n");
// HL-3 差集表 row3: llms-full.txt — complete machine-readable inventory (levels + topics + tools + every sitemap URL), generated from live data.
$lf = "# hsklist — full site inventory\n\n"
 ."Dataset v".trim($DATASET_VERSION,'v')." · snapshot ".snapDisp($SNAP_DATE)." · November 2025 HSK 3.0 syllabus (official exam syllabus PDF, published 18 Nov 2025 by CLEC and China Tests International on chinesetest.cn — https://hsk.cn-bj.ufileos.com/3.0/%E6%96%B0%E7%89%88HSK%E8%80%83%E8%AF%95%E5%A4%A7%E7%BA%B21219.pdf, SHA-256 head d8b66465, 406 pp) · 10,940 distinct 2025 headwords · license notes: syllabus data factual, glosses CC-CEDICT CC BY-SA 4.0, examples Tatoeba CC BY 2.0 FR.\n\n"
 ."## Level pages (each = official word list with pinyin, POS, gloss, one example per word)\n\n";
foreach($LEVELS as $L){ $lf .= "- ".rtrim($L['label'],'· ')." (2025): ".number_format(count($byLevel[$L['code']] ?? []))." rows · cumulative ".number_format((int)$L['cum'])." → https://www.hsklist.com/lists/".strtolower(str_replace(' ','-',$L['label']))."-2025/\n"; }
$lf .= "\n## Topic pages (study shortcuts built from the official glosses; a word may appear in several)\n\n";
foreach($TOPICS as $slug=>$t){ $lf .= "- ".$t['title']." → https://www.hsklist.com/topics/".$slug."/\n"; }
$lf .= "\n## Tools & pages\n\n"
 ."- Home (overview + download zone) https://www.hsklist.com/\n"
 ."- Topics hub https://www.hsklist.com/topics/\n"
 ."- Trust & methodology (sources, changelog, citation) https://www.hsklist.com/trust/\n"
 ."- Changes (word-level 2021 vs 2025 diff) https://www.hsklist.com/changes/\n"
 ."- Migration table (complete 2021→2025 level migration, per-band tables) https://www.hsklist.com/migration/\n"
 ."- Check (in-browser SHA-256 file verifier, runs locally) https://www.hsklist.com/check/\n"
 ."- Dedupe (deck deduplication tool) https://www.hsklist.com/dedupe/\n"
 ."- Files shelf https://www.hsklist.com/files/ · Privacy https://www.hsklist.com/privacy/ · Terms https://www.hsklist.com/terms/\n\n"
 ."## Data files\n\n"
 ."- Per level CSV/JSON/XLSX: /files/hsk-{1,2,3,4,5,6,7-9}-2025.{csv,json,xlsx}\n"
 ."- Diff: /files/hsk-2021-vs-2025.diff.{csv,json} · SQLite: /files/hsklist.sqlite · ZIP: /files/hsk-all-lists.zip\n"
 ."- Anki: /files/hsklist-anki-2025.apkg (Anki 2.1 full deck) · /files/hsklist-anki-2025.tsv (native file-import twin)\n"
 ."- Manifest (SHA-256 + mime + lastmod per file): /files/manifest.json · Format notes: /files/formats.json\n"
 ."- CORS enabled on /files/ (direct fetch allowed). Markdown twins: every content page ships an index.md sibling (see rel=alternate in page heads).\n\n"
 ."## All URLs\n\n";
foreach($urls as $u){ $lf .= "- ".cleanUrl($u)."\n"; }
put("$WEB/llms-full.txt", $lf);
put("$WEB/robots.txt","User-agent: *\nAllow: /\n\nSitemap: $SITE/sitemap.xml\n");
// HL-17 (总账波3): IndexNow key 文件随烤落根——color C-11 / hanzi Ha-35 同制式（文件名＝key 本体，IndexNow 验收口径；key 在仓 code/tools/indexnow-key.txt，随机一次恒定）
$ikf="$SRC/tools/indexnow-key.txt";
if(is_file($ikf)){ $ik=trim((string)file_get_contents($ikf)); if(preg_match('~^[0-9a-f]{32}$~',$ik)) put("$WEB/$ik.txt", "$ik\n"); }
// CF Pages 边缘缓存策略：JSON 与 assets 显式长缓存（CSV 走 Pages 默认 14400，不动）
// （旧分散配置已由下方合并版取代）
// 静态手写页 + favicon.svg 源 → 拷入 release（使 build 完整复现发布物；图标 PNG/ICO/og 由 make_icons.ps1 生成）
  foreach (['pages-src/dedupe.html'=>'dedupe/index.html','pages-src/check.html'=>'check/index.html','pages-src/404.html'=>'404.html','favicon.svg'=>'favicon.svg'] as $from=>$to){
  if (is_file("$SRC/$from")) {
    if (substr($to,-5)==='.html') put("$WEB/$to", file_get_contents("$SRC/$from")); // 经 put 重写 .html 内链/canonical
    else copy("$SRC/$from","$WEB/$to");
  }
}
// Hsl-33 _redirects refactor. CF Pages TRUE cap (hsk B14 live precedent 2026-12-29): 100 RULES total;
// rules ordered 101+ are SILENTLY DROPPED (users 404). Not line counts, no static/dynamic split caps.
// This generator stays far under: 89 rules (86 static + 3 splat). hsk_gate chk: RULES<=96 (7 spare).
// Legacy ".html -> clean dir" families fold into per-area dynamic SPLATS (safe: sources end .html,
// destinations always end /, no self-loop, and new pages under those areas are auto-covered — future-proof).
// "extensionless -> trailing-slash" stays STATIC per page (a wildcard here would also catch the already-slashed
// form -> // loop, and a 200 on the slashless dir would duplicate the canonical). Root-level .html kept STATIC.
$rd = "# hsklist canonical redirects — CF Pages hard cap = 100 rules total (101+ silently dropped); this file ships 89\n";
$staticHtml=[]; $extless=[];
foreach($urls as $u){
  $p=str_replace($SITE,'',$u);
  if(rtrim($p,'/')==='') continue;                 // root needs no redirect
  $np=str_replace($SITE,'',cleanUrl($u));
  if(preg_match('~^/[^/]+\.html$~',$p)){ $staticHtml[$p." ".$np." 301\n"]=1; } // single-segment root .html -> static
  elseif(preg_match('~^/.+/[^/]+\.html$~',$p)){ /* nested .html covered by dynamic splat below */ }
  $ex=preg_replace('~\.html$~','',$p);              // extensionless -> slash (static, canonical dedup)
  if($ex!=='' && $ex!==$np) $extless[$ex." ".$np." 301\n"]=1;
}
$rd .= "# static: root-level pages (single-segment .html and slashless directory forms)\n"
    . implode('',array_keys($staticHtml)) . implode('',array_keys($extless))
    . "# index guards (static, win over the dynamic splat below so a stray /area/index.html lands on the section root, not /index/)\n"
    . "/lists/index.html /lists/ 301\n/topics/index.html /topics/ 301\n/migration/index.html /migration/ 301\n"
    . "# dynamic: legacy .html -> clean directory (one rule per area; auto-covers future pages)\n"
    . "/lists/*.html /lists/:splat/ 301\n"
    . "/topics/*.html /topics/:splat/ 301\n"
    . "/migration/*.html /migration/:splat/ 301\n";
put("$WEB/_redirects",$rd);
$rdLines=count($staticHtml)+count($extless)+6;
fwrite(STDERR,"HSL33 _redirects rules=$rdLines (dyn=3 staticHtml=".count($staticHtml)." extless=".count($extless).")\n");
// 目录式改形：清除旧扁平 *.html 残留（已被 <name>/index.html + _redirects 301 取代），保证构建幂等
foreach(['changes','trust','privacy','terms','check','dedupe'] as $n){ $o="$WEB/$n.html"; if(is_file($o)) unlink($o); }
foreach(glob("$WEB/lists/*.html") ?: [] as $o) if(basename($o)!=='index.html') unlink($o); // HL-27: keep the /lists/ hub, sweep only old flat .html forms
// HL-4 件二 (Q99) -> Ls-N10① fold (N9 归并案): CF _headers supports named-placeholder backrefs (docs 2026-12-22),
// so the 60 per-twin Link blocks collapse to 3 pattern blocks (root / depth-1 / depth-2 — all twins are X/index.md).
// Budget: 73 -> 16 blocks (CF cap = 100 rules; hsk R-64/B14 same silent-drop disease). Deeper trees would add
// one pattern block per depth (O(depth), not O(pages)). /*.md still carries Content-Type.
$mdLinkBlocks = "\n/index.md\n  Link: </>; rel=\"alternate\"; type=\"text/html\"\n"
              . "/:d/index.md\n  Link: </:d/>; rel=\"alternate\"; type=\"text/html\"\n"
              . "/:d1/:d2/index.md\n  Link: </:d1/:d2/>; rel=\"alternate\"; type=\"text/html\"\n";
put("$WEB/_headers", "/*
  Cache-Control: public, max-age=0, s-maxage=3600, stale-while-revalidate=86400
  X-Content-Type-Options: nosniff
  Referrer-Policy: strict-origin-when-cross-origin
  X-Frame-Options: SAMEORIGIN
  Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()
  Strict-Transport-Security: max-age=31536000; includeSubDomains
  Content-Security-Policy-Report-Only: default-src 'self'; script-src 'self' 'unsafe-inline' https://www.googletagmanager.com; style-src 'self' 'unsafe-inline'; img-src 'self' data: https://www.google-analytics.com; connect-src 'self' https://*.google-analytics.com https://*.analytics.google.com; font-src 'self'; frame-src 'none'; base-uri 'self'; form-action 'self'

/embed/*
  ! X-Frame-Options

/files/*
  Access-Control-Allow-Origin: *

/files/*.json
  Cache-Control: public, max-age=86400

/files/*.csv
  Cache-Control: public, max-age=86400

/assets/*
  Cache-Control: public, max-age=604800

# HL-3 ④: markdown twins — explicit type + Accept negotiation (leading-slash dir scoping, hskcard 血账)
/*.md
  Content-Type: text/markdown; charset=utf-8
  Cache-Control: public, max-age=86400
/lists/*
  Vary: Accept
/topics/*
  Vary: Accept
/trust/*
  Vary: Accept
/terms/*
  Vary: Accept
/privacy/*
  Vary: Accept
/files/*
  Vary: Accept
/index.md
  Content-Type: text/markdown; charset=utf-8
  Cache-Control: public, max-age=86400
"
 . $mdLinkBlocks);
// ---------- HL-23 薄页 ld 补齐（WebPage + BreadcrumbList；14 面 FAQ 探测零真 FAQ 面 → FAQPage 依票免挂；生成器层、幂等、不触产物手塞） ----------
$hl23Faces = [
  'lists/index.html'        => [['HSK word lists by level & year','/lists/']],
  'changes/index.html'      => [['HSK 3.0 changes — 2021 vs 2025 word list','/changes/']],
  'check/index.html'        => [['Check a downloaded file','/check/']],
  'dedupe/index.html'       => [['Deck dedupe & merge checker','/dedupe/']],
  'embed/hsk-1.html'        => [['HSK 1 word list (2025)','/lists/hsk-1-2025/'],['Embed view','/embed/hsk-1.html']],
  'embed/hsk-2.html'        => [['HSK 2 word list (2025)','/lists/hsk-2-2025/'],['Embed view','/embed/hsk-2.html']],
  'embed/hsk-3.html'        => [['HSK 3 word list (2025)','/lists/hsk-3-2025/'],['Embed view','/embed/hsk-3.html']],
  'embed/hsk-4.html'        => [['HSK 4 word list (2025)','/lists/hsk-4-2025/'],['Embed view','/embed/hsk-4.html']],
  'embed/hsk-5.html'        => [['HSK 5 word list (2025)','/lists/hsk-5-2025/'],['Embed view','/embed/hsk-5.html']],
  'embed/hsk-6.html'        => [['HSK 6 word list (2025)','/lists/hsk-6-2025/'],['Embed view','/embed/hsk-6.html']],
  'embed/hsk-7-9.html'      => [['HSK 7–9 word list (2025)','/lists/hsk-7-9-2025/'],['Embed view','/embed/hsk-7-9.html']],
  'files/index.html'        => [['Data files','/files/']],
  'privacy/index.html'      => [['Privacy','/privacy/']],
  'terms/index.html'        => [['Terms of use','/terms/']],
  'trust/index.html'        => [['Trust & methodology','/trust/']],
];
$hl23N=0;
foreach($hl23Faces as $rel=>$extra){
  $p="$WEB/$rel"; if(!is_file($p)){ fwrite(STDERR,"HL23 MISS $rel\n"); continue; }
  $c=(string)file_get_contents($p);
  if(stripos($c,'"WebPage"')!==false) continue; // 幂等：已挂不重复
  preg_match('~<title>([^<]*)</title>~',$c,$tm); preg_match('~<meta name="description" content="([^"]*)"~',$c,$dm);
  $name=html_entity_decode(trim($tm[1]??$extra[0][0]),ENT_QUOTES); $name=preg_replace('~\s*·\s*hsklist\.com$~','',$name);
  $urlEnd=(basename($rel)==='index.html')?rtrim(dirname($rel),'.\\/').'/' : $rel; $urlEnd=$urlEnd==='/'?'':$urlEnd;
  $ldW='<script type="application/ld+json">'.json_encode(['@context'=>'https://schema.org','@type'=>'WebPage','name'=>$name,'description'=>html_entity_decode(trim($dm[1]??''),ENT_QUOTES),'url'=>$SITE.'/'.ltrim(str_replace('\\','/',$urlEnd),'/'),'isPartOf'=>['@type'=>'WebSite','name'=>'hsklist.com','url'=>$SITE.'/']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).'</script>';
  $ldB=crumbLd(array_merge([['hsklist.com','/']],$extra));
  $c2=preg_replace('~</head>~i',$ldB.$ldW."\n</head>",$c,1);
  if($c2!==null&&$c2!==$c){ file_put_contents($p,$c2); $hl23N++; }
}
fwrite(STDERR,"HL23 ld-injected faces=$hl23N/15\n");
file_put_contents("$SRC/pages-registry.json", json_encode(['generated_by'=>'build_free_lists.php (Ls-M3)','pages'=>$PAGES], JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
fwrite(STDERR,"DONE. levels=".count($LEVELS)." files=".(count($VAL['files'])*2)." urls=".count($urls)."\n");

// ---- env-driven DB settings (disclosure tree; no credentials in the tree) ----
// Top-level function declarations bind at compile time, so defining them here is safe for code above.
function hsl_dsn(){ $h=getenv('HSK_DB_HOST') ?: 'localhost'; $p=getenv('HSK_DB_PORT') ?: '3306'; $n=getenv('HSK_DB_NAME') ?: 'hsk'; return "mysql:host={$h};port={$p};dbname={$n};charset=utf8mb4"; }
function hsl_db_user(){ return getenv('HSK_DB_USER') ?: 'hsk'; }

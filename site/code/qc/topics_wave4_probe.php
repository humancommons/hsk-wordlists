<?php
declare(strict_types=1);
// topics4_probe.php — offline evaluator for wave-4 topic candidates (READ-ONLY)
// matcher identical to build_free_lists.php:1149-1153 (word-boundary gloss match, dedupe level|headword)
error_reporting(E_ALL & ~E_DEPRECATED);
date_default_timezone_set('Asia/Shanghai');
$DB = new PDO(hsl_dsn(), hsl_db_user(), getenv('HSK_DB_PASS'));
$DB->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$rows = [];
foreach ($DB->query("SELECT headword,meaning_en,level_code FROM hsk_entry WHERE standard_code='2025'") as $r) {
    $rows[] = $r;
}
echo "ROWS=" . count($rows) . "\n";

$EXIST = [
  'food-drink'=>['eat','drink','food','meal','breakfast','lunch','dinner','cook','rice','meat','fish','vegetable','fruit','water','tea','coffee','milk','juice','soup','restaurant','taste','hungry','thirsty','delicious','catering'],
  'travel-transport'=>['travel','trip','train','plane','airport','bus','subway','taxi','ticket','station','hotel','flight','ship','drive','journey','luggage','passenger','direction'],
  'family-people'=>['family','mother','father','son','daughter','brother','sister','grandmother','grandfather','friend','child','baby','adult','husband','wife','parent','people','marry'],
  'work-study'=>['work','job','study','learn','school','university','office','company','meeting','write','read','speak','listen','teach','student','teacher','exam','homework','salary','colleague'],
  'time-dates'=>['time','day','week','month','year','hour','minute','morning','afternoon','evening','night','today','yesterday','tomorrow','date','clock','early','late'],
  'health-body'=>['health','body','hand','head','eye','ear','foot','mouth','hospital','doctor','nurse','sick','medicine','pain','exercise','rest','temperature','treat'],
  'shopping-money'=>['buy','sell','shop','store','money','price','cost','pay','expensive','cheap','discount','customer','sale','wallet','cash','market','bargain'],
  'home-daily'=>['home','house','room','door','window','table','chair','bed','kitchen','clean','wash','sleep','clothes','key','bathroom'],
  'weather-nature'=>['weather','rain','snow','wind','sun','sunny','cloud','season','spring','summer','autumn','winter','sky','tree','flower','mountain','river','animal','sea'],
  'feelings-opinion'=>['love','like','hate','happy','sad','angry','worry','afraid','excited','feel','think','believe','agree','hope','surprised','nervous','proud','bored'],
  'tech-media'=>['computer','internet','mobile','email','app','message','download','screen','data','network','online','video','photo','website','software'],
  'city-direction'=>['city','street','road','square','park','library','bank','left','right','front','back','here','there','corner','turn','address','neighbourhood'],
  'colors-shapes'=>['color','colour','red','orange','yellow','green','blue','purple','pink','brown','black','white','grey','gray','shape','circle','square','triangle','round','colorful','dark','bright','pale','deep','flat','straight','curve'],
  'sports-hobbies'=>['sport','game','match','team','player','ball','race','swim','skate','climb','exercise','gym','prize','medal','champion','competition','hobby','interest','music','sing','dance','paint','draw','photograph','collect','concert'],
  'animals'=>['dog','cat','cow','horse','sheep','pig','chicken','duck','bird','fish','monkey','tiger','lion','bear','wolf','fox','rabbit','elephant','snake','insect','pet','zoo','wildlife'],
  'numbers-counting'=>['number','count','percent','half','quarter','dozen','pair','couple','digit','sum','total','add','subtract','multiply','divide','measure','quantity','amount','calculate','numeral','decimal','average'],
  'jobs-interview'=>['interview','resume','employ','employer','employee','applicant','candidate','position','career','recruit','vacancy','hire','workforce','occupation','tenure','qualification'],
  'describing'=>['big','small','large','long','short','tall','wide','deep','high','new','old','young','easy','difficult','hard','fast','slow','beautiful','ugly','dirty','heavy','soft','sharp','comfortable','smooth','narrow','thick','thin'],
];

$matchWords = function (array $kw) use ($rows): array {
    $seen = [];
    foreach ($rows as $r) {
        $m = strtolower((string)$r['meaning_en']);
        foreach ($kw as $k) {
            if (preg_match('~\b' . preg_quote($k, '~') . '\b~', $m)) { $seen[$r['level_code'] . '|' . $r['headword']] = 1; break; }
        }
    }
    return $seen;
};

// existing union
$existUnion = [];
$existSets = [];
foreach ($EXIST as $slug => $kw) {
    $s = $matchWords($kw);
    $existSets[$slug] = $s;
    foreach ($s as $k => $v) $existUnion[$k] = 1;
}
echo "EXIST_UNION_WORDS=" . count($existUnion) . "\n\n";

$CAND = [
  'clothing-wardrobe' => ['wear','dress','shirt','shoe','shoes','jacket','coat','hat','sock','trouser','jeans','skirt','suit','boot','glove','pocket','button','zipper','tailor','closet','scarf','uniform','sneaker','sleeve','fabric'],
  'festivals-celebration' => ['festival','birthday','celebrate','gift','present','wedding','party','candle','balloon','guest','host','anniversary','ceremony','custom','occasion','congratulate'],
  'environment-energy' => ['environment','pollution','recycle','energy','waste','plastic','emission','solar','fuel','conservation','ecolog','greenhouse','trash','rubbish','renewable','climate'],
  'law-order' => ['law','government','police','crime','court','judge','prison','rule','legal','citizen','rights','duty','steal','rob','arrest','evidence','guilty','punish','order'],
  'economy-trade' => ['economy','trade','industry','export','import','profit','finance','tax','invest','investment','factory','production','manufacture','commerce','banking','stock','brand','consum','suppl'],
  'language-words' => ['language','word','character','pronounce','pronunciation','meaning','grammar','translate','translation','vocabulary','spell','dialect','accent','expression','phrase','sentence','definition'],
  'tools-materials' => ['tool','machine','wood','metal','glass','paper','iron','stone','cotton','steel','plastic','material','equipment','hammer','knife','scissors','container','vessel','pipe','wire','engine','device','battery'],
  'safety-emergency' => ['accident','fire','danger','dangerous','rescue','emergency','save','escape','protect','protection','warn','warning','poison','explosion','crash','safety','security','alarm'],
  'personality-character' => ['kind','friendly','honest','polite','rude','clever','smart','silly','brave','calm','patient','serious','humorous','confident','modest','stubborn','generous','selfish','careful'],
];

printf("%-24s %6s %8s %8s  %s\n", 'CANDIDATE', 'GROSS', 'NET-NEW', 'PASS>=40', 'TOP-OVERLAP (topic=count)');
foreach ($CAND as $slug => $kw) {
    $s = $matchWords($kw);
    $gross = count($s);
    $net = 0; $ov = [];
    foreach ($s as $k => $v) {
        $inNew = false;
        foreach ($existSets as $es => $set) { if (isset($set[$k])) { $ov[$es] = ($ov[$es] ?? 0) + 1; $inNew = true; } }
        if (!$inNew) $net++;
    }
    arsort($ov); $tops = [];
    foreach (array_slice($ov, 0, 3, true) as $e => $c) $tops[] = "$e=$c";
    printf("%-24s %6d %8d %8s  %s\n", $slug, $gross, $net, $net >= 40 ? 'YES' : 'no', implode(' ', $tops));
    if (getenv('SHOW_SAMPLES') && $net >= 40) {
        $i = 0; $out = [];
        foreach ($rows as $r) { $k = $r['level_code'] . '|' . $r['headword']; if (isset($s[$k]) && !isset($existUnion[$k])) { $out[] = $r['headword'] . '(' . $r['level_code'] . ')'; if (++$i >= 12) break; } }
        echo '  NET-SAMPLE: ' . implode(' ', $out) . "\n";
    }
}
// also the two rejected candidates re-checked for the dedup table
echo "\nDECLARED-REJECTS RE-CHECK\n";
foreach (['weather-season' => ['weather','rain','snow','season','spring','summer','autumn','winter','typhoon'], 'time-numbers' => ['time','hour','minute','number','count','date']] as $slug => $kw) {
    $s = $matchWords($kw); $net = 0;
    foreach ($s as $k => $v) { if (!isset($existUnion[$k])) $net++; }
    printf("%-24s %6d %8d %8s\n", $slug, count($s), $net, $net >= 40 ? 'YES' : 'no');
}

// ---- env-driven DB settings (disclosure tree; no credentials in the tree) ----
// Top-level function declarations bind at compile time, so defining them here is safe for code above.
function hsl_dsn(){ $h=getenv('HSK_DB_HOST') ?: 'localhost'; $p=getenv('HSK_DB_PORT') ?: '3306'; $n=getenv('HSK_DB_NAME') ?: 'hsk'; return "mysql:host={$h};port={$p};dbname={$n};charset=utf8mb4"; }
function hsl_db_user(){ return getenv('HSK_DB_USER') ?: 'hsk'; }

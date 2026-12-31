<?php
// Hsl-29 seed: load verified 500-point pilot into corpus DB (new tables; zero touch on the six redline artifacts).
// Idempotent: CREATE IF NOT EXISTS + full REPLACE. Deterministic (source sha8 anchored).
$db=new PDO(hsl_dsn(), hsl_db_user(),(string)getenv('HSK_DB_PASS'));
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$SRC='(env HSK_OUTLINE_TEXT; archival file not shipped)';
$srcSha=strtoupper(substr(hash_file('sha256',$SRC),0,8));
if($srcSha!=='C4CB5442'){ fwrite(STDERR,"ABORT: source text sha8=$srcSha != C4CB5442 (hard-archival fingerprint drift)\n"); exit(1); }
$lines=explode("\n",file_get_contents($SRC));
function norm($s){ return preg_replace('~[\s　“”"’‘\'（）()、，,．.…—\-–:：。·]~u','',$s); }
$gkey=norm(implode('',array_slice($lines,48070)));

// ---- schema ----
$db->exec("CREATE TABLE IF NOT EXISTS hsl_grammar_pilot (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  level_code VARCHAR(8) NOT NULL, seq INT NOT NULL,
  pattern VARCHAR(190) NOT NULL, gloss_en TEXT, example_zh VARCHAR(300), example_en VARCHAR(300),
  official_match VARCHAR(16) NOT NULL DEFAULT 'yes',
  source_note VARCHAR(255) NOT NULL,
  UNIQUE KEY uq_lv_seq (level_code, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS hsl_writing_pilot (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  level_code VARCHAR(8) NOT NULL, seq INT NOT NULL,
  zi VARCHAR(4) NOT NULL, pinyin VARCHAR(64), radical VARCHAR(8) NOT NULL, radical_index TINYINT UNSIGNED NOT NULL,
  strokes_outside TINYINT UNSIGNED NOT NULL, total_strokes TINYINT UNSIGNED NOT NULL, stroke_order VARCHAR(120),
  source_note VARCHAR(255) NOT NULL,
  UNIQUE KEY uq_lv_seq (level_code, seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS hsl_pilot_meta (k VARCHAR(32) PRIMARY KEY, v VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("TRUNCATE hsl_grammar_pilot"); $db->exec("TRUNCATE hsl_writing_pilot");

// ---- grammar facet: 2025 consensus patterns cross-checked against official grammar outline ----
$gram=$db->query("SELECT * FROM hsk_grammar_point WHERE standard_code='2025' ORDER BY level_code,seq")->fetchAll(PDO::FETCH_ASSOC);
$insG=$db->prepare("INSERT INTO hsl_grammar_pilot (level_code,seq,pattern,gloss_en,example_zh,example_en,official_match,source_note) VALUES (?,?,?,?,?,?, 'yes', ?)");
$gk=0; $gq=0; $gseq=[];
foreach($gram as $r){
    $pat=(string)$r['pattern']; $probe=null;
    if(preg_match('~[“"](.+?)[”"]~u',$pat,$m)) $probe=norm($m[1]);
    if($probe===null||$probe===''){ $probe=mb_substr(norm($pat),0,3,'UTF-8'); }
    if(!($probe!==''&&mb_strpos($gkey,$probe,'0','UTF-8')!==false)){ $gq++; continue; }
    $lv=(string)$r['level_code']; $gseq[$lv]=($gseq[$lv]??0)+1;
    $insG->execute([$lv,$gseq[$lv],$pat,(string)$r['explanation_en'],(string)$r['example_zh'],(string)$r['example_en'],
      'pattern cross-checked vs official grammar outline (PDF sha8 D8B66465 p.382+; text sha8 C4CB5442); gloss authored by hsklist.com']);
    $gk++;
}
// ---- writing facet: official per-band 书写字 tables + Unihan + dict joins ----
$sec=['HSK2'=>45569,'HSK3'=>45782,'HSK4'=>46095,'HSK5'=>46408,'HSK6'=>46721,'HSK7-9'=>47036];
$bounds=[45782,46095,46408,46721,47036,48069];
$prepU=$db->prepare("SELECT krs_unicode,ktotal_strokes FROM unihan_char WHERE zi=?");
$prepH=$db->prepare("SELECT bi_shun,pinyin_tone,strokes,radical FROM hanzi WHERE zi=?");
$insW=$db->prepare("INSERT INTO hsl_writing_pilot (level_code,seq,zi,pinyin,radical,radical_index,strokes_outside,total_strokes,stroke_order,source_note) VALUES (?,?,?,?,?,?,?,?,?,?)");
$wk=0; $wq=0; $capG=min($gk,250); $capW=500-$capG;
$officialW=[]; // per-level official totals (for honest "kept of total" labeling)
foreach($sec as $_l=>$_st){ $_en=48069; foreach($bounds as $_b){ if($_b>$_st){$_en=$_b;break;} } $_c=0; for($i=$_st;$i<$_en;$i++){ if(preg_match('~^\d{1,4}\.$~u',trim($lines[$i]??''))){$ch=trim($lines[$i+1]??''); if(preg_match('~\p{Han}~u',$ch)&&mb_strlen($ch,'UTF-8')===1)$_c++;} } $officialW[$_l]=$_c; }
foreach($sec as $lvl=>$st){
    $en=48069; foreach($bounds as $b){ if($b>$st){$en=$b;break;} }
    for($i=$st;$i<$en && $wk<$capW;$i++){
        if(!preg_match('~^(\d{1,4})\.$~u',trim($lines[$i]??''),$m)) continue;
        $ch=trim($lines[$i+1]??'');
        if(!(preg_match('~\p{Han}~u',$ch)&&mb_strlen($ch,'UTF-8')===1)){ continue; }
        $prepU->execute([$ch]); $u=$prepU->fetch(PDO::FETCH_ASSOC);
        $rs=(string)($u['krs_unicode']??'');
        if($rs===''||strpos($rs,'.')===false){ $wq++; continue; }
        [$ri,$ro]=explode('.',$rs,2); $ri=(int)$ri; $ro=(int)$ro;
        if($ri<1||$ri>214){ $wq++; continue; }
        $prepH->execute([$ch]); $h=$prepH->fetch(PDO::FETCH_ASSOC);
        $rad=(string)($h['radical']??'');
        if($rad===''||mb_strlen($rad,'UTF-8')!==1||!preg_match('~\p{Han}~u',$rad)){ $wq++; continue; }
        $wk++;
        $insW->execute([$lvl,(int)$m[1],$ch,(string)($h['pinyin_tone']??''),$rad,$ri,$ro,
            (int)($u['ktotal_strokes']??($h['strokes']??0)),(string)($h['bi_shun']??''),
            'zi+level: official outline writing-character tables (PDF sha8 D8B66465 p.374+); index/strokes: Unihan kRSUnicode; glyph/stroke-order: local hanzi dictionary']);
    }
}
$me=$db->prepare("INSERT INTO hsl_pilot_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)");
foreach(['grammar_kept'=>$gk,'grammar_quarantined'=>$gq,'writing_kept'=>$wk,'writing_quarantined'=>$wq,
         'writing_official_by_level'=>json_encode($officialW),'source_text_sha8'=>$srcSha,'seeded_at'=>date('Y-m-d H:i')] as $k=>$v) $me->execute([$k,(string)$v]);
echo "SEED grammar kept=$gk quarantined=$gq | writing kept=$wk quarantined=$wq | total=".($gk+$wk)."\n";

// ---- env-driven DB settings (disclosure tree; no credentials in the tree) ----
// Top-level function declarations bind at compile time, so defining them here is safe for code above.
function hsl_dsn(){ $h=getenv('HSK_DB_HOST') ?: 'localhost'; $p=getenv('HSK_DB_PORT') ?: '3306'; $n=getenv('HSK_DB_NAME') ?: 'hsk'; return "mysql:host={$h};port={$p};dbname={$n};charset=utf8mb4"; }
function hsl_db_user(){ return getenv('HSK_DB_USER') ?: 'hsk'; }

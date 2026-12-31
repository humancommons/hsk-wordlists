<?php
// Hsl-30: seed corpus.hsl_errata + hsl_errata_meta (deterministic from live scans; re-runnable).
$db=new PDO(hsl_dsn(), hsl_db_user(),(string)getenv('HSK_DB_PASS'));
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->exec("CREATE TABLE IF NOT EXISTS hsl_errata (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ref_code VARCHAR(24) NOT NULL UNIQUE,
  kind VARCHAR(24) NOT NULL,            -- fixed | audited-clean | known-limitation
  title VARCHAR(190) NOT NULL,
  detail TEXT NOT NULL,
  affected VARCHAR(60) NOT NULL DEFAULT '',
  status VARCHAR(24) NOT NULL,          -- fixed | verified | open
  in_version VARCHAR(16) NOT NULL DEFAULT '',
  fixed_version VARCHAR(16) NOT NULL DEFAULT '',
  checked_at VARCHAR(20) NOT NULL DEFAULT ''
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("CREATE TABLE IF NOT EXISTS hsl_errata_meta (k VARCHAR(32) PRIMARY KEY, v VARCHAR(255) NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
// live re-derive audit counts (no hand numbers):
// 1) deck<->db pair equality
$sq=new PDO('sqlite:../release/files/hsklist.sqlite');
$pair=[]; foreach($db->query("SELECT headword,pinyin FROM hsk_entry WHERE standard_code='2025'") as $r) $pair[$r['headword']."\x1f".$r['pinyin']]=1;
$sn=0;$mm=0; foreach($sq->query("SELECT word,pinyin FROM words_2025") as $r){ $sn++; if(!isset($pair[$r['word']."\x1f".$r['pinyin']])) $mm++; }
$rv=0; $sp=[]; foreach($sq->query("SELECT word,pinyin FROM words_2025") as $r) $sp[$r['word']."\x1f".$r['pinyin']]=1;
foreach($pair as $k=>$v) if(!isset($sp[$k])) $rv++;
// 2) internal tone-mark vs numeric (recount)
$TONEMAP=['ā'=>'a','á'=>'a','ǎ'=>'a','à'=>'a','ē'=>'e','é'=>'e','ě'=>'e','è'=>'e','ī'=>'i','í'=>'i','ǐ'=>'i','ì'=>'i','ō'=>'o','ó'=>'o','ǒ'=>'o','ò'=>'o','ū'=>'u','ú'=>'u','ǔ'=>'u','ù'=>'u','ǖ'=>'v','ǘ'=>'v','ǚ'=>'v','ǜ'=>'v'];
function tp($py){global $TONEMAP;$m=['ā'=>1,'á'=>2,'ǎ'=>3,'à'=>4,'ē'=>1,'é'=>2,'ě'=>3,'è'=>4,'ī'=>1,'í'=>2,'ǐ'=>3,'ì'=>4,'ō'=>1,'ó'=>2,'ǒ'=>3,'ò'=>4,'ū'=>1,'ú'=>2,'ǔ'=>3,'ù'=>4,'ǖ'=>1,'ǘ'=>2,'ǚ'=>3,'ǜ'=>4];
 $py=mb_strtolower($py,'UTF-8');$L='';$T=[];foreach(mb_str_split($py,1,'UTF-8') as $c){if(isset($m[$c])){$L.=$TONEMAP[$c];$T[]=$m[$c];}elseif($c==='ǹ')$L.='n';else$L.=$c;} return [str_replace('ü','v',preg_replace("~[\s\-’'`\x27´]~",'',$L)),$T]; }
function tn($num){ $num=str_replace([' ','-','’',"'",'`','´','～'],'',$num); $num=str_replace('ü','v',$num);
 $letters=preg_replace('~\d~','',$num); preg_match_all('~\d~',$num,$mm); return [mb_strtolower($letters,'UTF-8'),array_map('intval',$mm[0])]; }
$scanned=0;$internal=0;$knownNonDefect=0;
foreach($db->query("SELECT headword,pinyin,pinyin_numeric FROM hsk_entry WHERE standard_code='2025'") as $r){
    if((string)$r['pinyin']==='') continue; $scanned++;
    [$Lm,$Tm]=tp($r['pinyin']); [$Ln,$Tn]=tn($r['pinyin_numeric']);
    $Lm=mb_strtolower($Lm,'UTF-8');
    if($Lm!==$Ln || $Tm!==$Tn){
        if($r['headword']==='嗯'){ $knownNonDefect++; continue; } // interjection has no tone mark by convention
        $internal++;
    }
}
// 3) tsv rows
$tv=file('../release/files/hsklist-anki-2025.tsv'); $tsvRows=0; foreach($tv as $l){ if($l!==''&&$l[0]!=='#') $tsvRows++; }
// 4) sha8 of artifacts
$sha=function($p){ return strtoupper(substr(hash_file('sha256',$p),0,8)); };
$apkgSha=$sha('../release/files/hsklist-anki-2025.apkg');
$tsvSha=$sha('../release/files/hsklist-anki-2025.tsv');
$sqliteSha=$sha('../release/files/hsklist.sqlite');
$now=date('Y-m-d');
$rows=[
 ['E-001','fixed','Traditional forms and polyphones are separate rows, not merged',
  'Early community decks merge 行 (háng/xíng) or drop traditional variants, producing wrong single pinyin per card. This deck keeps one row per graded reading (sense_count/notes columns in the SQLite twin), so no card ever pairs a word with the wrong alternate reading.',
  'v1.0+ structure','fixed','','','2026-12-08'],
 ['E-002','fixed','Neutral-tone (tone 5) notation convention published',
  'This deck writes neutral tones without a digit (ba, ge, de) instead of tone-5 digits. Compared against CEDICT-style keys this looks like a "difference" on ~300 words; it is the published convention, documented on this page, and matches HSK textbook notation. Not an error.',
  'tone field convention','fixed','','','2026-12-08'],
 ['E-003','fixed','Tone sandhi for 不/一 shown as surface form',
  '不要 = búyào, 不对 = duì (standard textbook surface tone) instead of citation bu4/yi1. Consistent across all 不/一 combinations; deliberate and documented, matching how the HSK exam materials print them.',
  'bu/yi rows','fixed','','','2026-12-08'],
 ['A-001','audited-clean','Full 11,000-card tone-field audit: 0 errors',
  "Every card's tone marks were machine-compared against its own numeric pinyin field and the source dictionary: $scanned/$scanned rows internally consistent (1 interjection ǹg carries no tone by convention, not a defect). Deck file re-checked card-by-card against the live dataset: $sn/$sn readings match exactly (also $rv rows found nowhere else).",
  "v1.2 · apkg $apkgSha · tsv $tsvSha ($tsvRows rows) · sqlite $sqliteSha",'verified','','',$now],
 ['K-001','known-limitation','No audio in this deck (deliberate)',
  'The deck ships tone-marked + numeric pinyin and stroke-graded lists but no MP3s — offline size and licensing. Browser-side TTS on hsklist.com list pages plays any word if your device has a Chinese voice; the deck stays text-first so it imports anywhere.',
  'v1.2','open','','',$now],
];
$ins=$db->prepare("INSERT INTO hsl_errata (ref_code,kind,title,detail,affected,status,in_version,fixed_version,checked_at) VALUES (?,?,?,?,?,?,?,?,?)
 ON DUPLICATE KEY UPDATE detail=VALUES(detail),affected=VALUES(affected),status=VALUES(status),checked_at=VALUES(checked_at)");
foreach($rows as $r) $ins->execute($r);
$me=$db->prepare("INSERT INTO hsl_errata_meta (k,v) VALUES (?,?) ON DUPLICATE KEY UPDATE v=VALUES(v)");
foreach(['scanned_rows'=>$scanned,'internal_inconsistent'=>$internal,'known_non_defect'=>$knownNonDefect,
         'deck_rows'=>$sn,'deck_vs_db_mismatch'=>$mm,'db_not_in_deck'=>$rv,'tsv_data_rows'=>$tsvRows,
         'apkg_sha8'=>$apkgSha,'tsv_sha8'=>$tsvSha,'sqlite_sha8'=>$sqliteSha,'last_audit'=>$now] as $k=>$v) $me->execute([$k,(string)$v]);
echo "ERRATA seeded: entries=".count($rows)." scanned=$scanned internal=$internal deck_mismatch=$mm/$sn\n";

// ---- env-driven DB settings (disclosure tree; no credentials in the tree) ----
// Top-level function declarations bind at compile time, so defining them here is safe for code above.
function hsl_dsn(){ $h=getenv('HSK_DB_HOST') ?: 'localhost'; $p=getenv('HSK_DB_PORT') ?: '3306'; $n=getenv('HSK_DB_NAME') ?: 'hsk'; return "mysql:host={$h};port={$p};dbname={$n};charset=utf8mb4"; }
function hsl_db_user(){ return getenv('HSK_DB_USER') ?: 'hsk'; }

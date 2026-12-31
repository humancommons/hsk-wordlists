<?php
// HL-8 verify-with-era-assertions (防回退硬断言:列形逐列全等 + key-shape + col 语义)
// 权威准绳（HL-9 定音，12-26）：Anki 官方 rslib/src/storage/schema11.sql 原文——
//   cards = id,nid,did,ord,mod,usn,type,queue,due,ivl,factor,reps,lapses,left,odue,odid,flags,data（18列，无 due_date，含 flags，odue 先 odid）
//   注意：带 due_date 无 flags 的 18 列形＝Anki 2.0 代（Hc-28 四代嵌合病灶），以其为准＝倒退，勿改。
//   参照：@ig3/srf 文档（逐字引 schema11.sql，2026-11）＋ AnkiDroid wiki Database-Structure-2026 §3.3。
error_reporting(E_ALL & ~E_DEPRECATED);
$APKG = $argv[1] ?? '../release/files/hsklist-anki-2025.apkg';
$SRC = $argv[2] ?? '../release/files/hsklist.sqlite';
$work = 'a local user dira temp working dir';
if (is_dir($work)) { foreach (glob("$work/*") as $x) @unlink($x); } else mkdir($work, 0777, true);
$zip = new ZipArchive();
if ($zip->open($APKG) !== true) { echo "FAIL zip\n"; exit(1); }
$zip->extractTo($work);
$want = [
  'notes' => ['id','guid','mid','mod','usn','tags','flds','sfld','csum','flags','data'],
  'cards' => ['id','nid','did','ord','mod','usn','type','queue','due','ivl','factor','reps','lapses','left','odue','odid','flags','data'],
  'col'   => ['id','crt','mod','scm','ver','dty','usn','ls','conf','models','decks','dconf','tags'],
];
$db = new SQLite3("$work/collection.anki2");
$fails = [];
foreach ($want as $t => $cols) {
    $a = []; $r = $db->query("PRAGMA table_info($t)");
    while ($row = $r->fetchArray(SQLITE3_ASSOC)) $a[] = $row['name'];
    if ($a !== $cols) $fails[] = "COLS[$t]=" . implode(',', $a);
}
$col = $db->query("SELECT * FROM col")->fetchArray(SQLITE3_ASSOC);
if ((int)$col['ver'] !== 11) $fails[] = 'ver=' . $col['ver'];
if ((int)$col['id'] !== 1) $fails[] = 'col.id=' . $col['id'];
$models = json_decode((string)$col['models'], true);
$m = reset($models);
if (!isset($m['flds']) || !isset($m['tmpls'])) $fails[] = 'models-keys!=flds/tmpls';
if (isset($m['fields']) || isset($m['templates'])) $fails[] = 'models 2.1-keys leaked';
$n = $db->querySingle("SELECT COUNT(*) FROM notes");
$c = $db->querySingle("SELECT COUNT(*) FROM cards");
$orph = $db->querySingle("SELECT COUNT(*) FROM cards LEFT JOIN notes ON notes.id=cards.nid WHERE notes.id IS NULL");
$dup = $db->querySingle("SELECT COUNT(*) FROM (SELECT guid FROM notes GROUP BY guid HAVING COUNT(*)>1)");
$badmid = $db->querySingle("SELECT COUNT(*) FROM notes WHERE mid<>" . array_key_first($models));
$srcN = (new SQLite3($SRC))->querySingle("SELECT COUNT(*) FROM words_2025");
if ($n !== $srcN || $c !== $srcN) $fails[] = "counts notes=$n cards=$c src=$srcN";
if ($orph || $dup || $badmid) $fails[] = "orph=$orph dup=$dup badmid=$badmid";
$bf = $db->querySingle("SELECT COUNT(*) FROM notes WHERE LENGTH(flds) - LENGTH(REPLACE(flds, CHAR(31), '')) <> 9");
if ($bf) $fails[] = "flds-sep-count!=9 rows=$bf";
$usn = $db->querySingle("SELECT COUNT(*) FROM notes WHERE usn<>-1");
if ($usn) $fails[] = "usn!=-1 rows=$usn";
// 3-card spot vs source (words chosen to EXIST)
foreach (['爱', '朋友', '时间'] as $w) {
    $q = $db->prepare("SELECT flds FROM notes WHERE sfld=:w LIMIT 1");
    $q->bindValue(':w', $w, SQLITE3_TEXT);
    $row = $q->execute()->fetchArray(SQLITE3_ASSOC);
    $sq2 = new SQLite3($SRC);
    $srcEn = (string)$sq2->querySingle("SELECT english FROM words_2025 WHERE word='" . $w . "' LIMIT 1");
    $srcPy = (string)$sq2->querySingle("SELECT pinyin FROM words_2025 WHERE word='" . $w . "' LIMIT 1");
    if (!$row) { $fails[] = "spot-missing $w"; continue; }
    $f = explode("\x1f", (string)$row['flds']);
    if ($f[2] !== $srcPy || mb_strpos((string)$f[4], mb_substr($srcEn, 0, 20)) !== 0) $fails[] = "spot-mismatch $w";
    else echo "SPOT $w OK (py={$f[2]})\n";
}
$db->close();
if ($fails) { echo "VERIFY-FAIL: " . implode(' | ', $fails) . "\n"; exit(1); }
echo "VERIFY PASS true-schema-11: cols-era assertions all-equal, ver=11 col.id=1, models flds/tmpls, notes=$n cards=$c src=$srcN, orphans=0 dup-guid=0 bad-mid=0 flds10 usn=-1, 3-card spot vs source OK\n";

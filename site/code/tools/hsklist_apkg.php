<?php
/**
 * hsklist → Anki 2.1 apkg — TRUE schema 11 (HL-8 rewrite, 12-26)
 * Target spec = public references (AnkiDroid wiki Database-Structure-2026 §3.1-3.3 DDL;
 * shbernal/anki-apkg-export deck-format.md measured against Anki 26.8.1):
 *  - notes(id,guid,mid,mod,usn,tags,flds,sfld,csum,flags,data)   — 11 cols, NO decks/opromask/fields0/chk/par
 *  - cards(id,nid,did,ord,mod,usn,type,queue,due,ivl,factor,reps,lapses,left,odue,odid,flags,data) — 18 cols, NO due_date
 *  - col(id=1,crt,mod,scm,ver=11,dty=0,usn,ls,conf,models,decks,dconf,tags)
 *  - notes.id/cards.id = epoch MS; *mod = epoch SECONDS; usn=-1; tags padded " t1 t2 "
 *  - csum = int(first 8 hex of sha1(plain sfld)); sfld = sort field text (INTEGER affinity, deliberate)
 *  - models JSON keyed by string-id, schema-11 key shape: flds/tmpls (no req)
 *  - new cards: type=0 queue=0 due=1..N; conf.nextPos=N+1
 * guid: stable content hash (sha1 hex 10) — Anki treats guid as opaque text; re-import dedups.
 * Self-check at end: column-era assertions + counts + orphans. No Anki on box: TSV twin stays the fallback.
 * usage: php hsklist_apkg.php <hsklist.sqlite> <out.apkg> <out.tsv>
 */
declare(strict_types=1);
$DBSRC = $argv[1] ?? '../release/files/hsklist.sqlite';
$OUT   = $argv[2] ?? '../release/files/hsklist-anki-2025.apkg';
$TSV   = $argv[3] ?? '../release/files/hsklist-anki-2025.tsv';
$DECK  = 'hsklist.com · HSK 3.0 2025 word lists (full)';

$nowSecs = time();
$nowMs   = (int)microtime(true) * 1000;
$NTID  = 1785000000001;
$DECKID = 1785000000002;

$sq = new SQLite3($DBSRC);
$sq->busyTimeout(3000);
$res = $sq->query("SELECT word,traditional,pinyin,pos,english,freq_rank,example_zh,example_en,level FROM words_2025 ORDER BY level, rowid");
$cards = [];
while ($r = $res->fetchArray(SQLITE3_ASSOC)) $cards[] = $r;
$sq->close();
if (!$cards) { fwrite(STDERR, "words_2025 empty\n"); exit(1); }
$n = count($cards);
echo "SEG loaded=$n\n";

// ---- notetype (26.11 引擎直导收敛键形：flds 项含 font/size/media/description【无 fs】；顶层含 id；genanki 同构) ----
$fn = function ($name, $ord, $size_) {
    return ['name' => $name, 'ord' => $ord, 'sticky' => false, 'rtl' => false, 'font' => 'Noto Sans SC', 'size' => $size_, 'media' => [], 'description' => ''];
};
$model = [
    'id' => $NTID, 'name' => 'hsklist Word Card', 'type' => 0, 'mod' => $nowSecs, 'usn' => -1,
    'sortf' => 0, 'did' => $DECKID,
    'flds' => [
        $fn('Word', 0, 34), $fn('Traditional', 1, 24),
        $fn('Pinyin', 2, 18), $fn('POS', 3, 12),
        $fn('English', 4, 16), $fn('Band', 5, 12),
        $fn('FreqRank', 6, 12), $fn('ExampleZH', 7, 18),
        $fn('ExampleEN', 8, 14), $fn('Source', 9, 10),
    ],
    'tmpls' => [[
        'name' => 'Word → meaning + example', 'ord' => 0, 'qfmt' => "<div class='zi'>{{Word}}</div><div class='py'>{{Pinyin}}</div><div class='band'>{{Band}}</div>",
        'afmt' => "{{FrontSide}}<hr id='answer'><div class='def'><b>{{English}}</b> <span class='meta'>{{POS}}</span></div>"
               . "<div class='meta'>Traditional: {{Traditional}} · freq rank {{FreqRank}}</div>"
               . "<hr><div class='ex'>{{ExampleZH}}<br><i>{{ExampleEN}}</i></div><div class='src'>{{Source}}</div>",
        'did' => null, 'bqfmt' => '', 'bafmt' => '', 'bfont' => '', 'bsize' => 0,
    ]],
    'css' => ".zi{font-size:44px;text-align:center} .py{color:#1a5a7a;text-align:center} .band{color:#6b7280;text-align:center;font-size:13px}"
           . ".def{margin-top:8px} .ex{margin-top:6px} .src{color:#9ca3af;font-size:11px;margin-top:8px} .meta{color:#6b7280;font-size:12px}",
    'latexPre' => "\\documentclass[12pt]{article}\n\\special{papersize=3in,5in}\n\\usepackage[utf8]{inputenc}\n\\usepackage{amssymb,amsmath}\n\\pagestyle{empty}\n\\setlength{\\parindent}{0in}\n\\begin{document}\n",
    'latexPost' => '\\end{document}', 'latexsvg' => false, 'req' => [[0, 'all', [0]]], 'vers' => [], 'tags' => [],
];

// ---- decks (26.11 收敛键形：genanki 全键面 collapsed/四 today/extendNew/Rev；usn=0) ----
$deckCommon = fn($id, $name, $desc) => [
    'id' => $id, 'name' => $name, 'mod' => $nowSecs, 'usn' => 0, 'collapsed' => false,
    'desc' => $desc, 'dyn' => 0, 'conf' => 1, 'extendNew' => 10, 'extendRev' => 50,
    'lrnToday' => [0, 0], 'revToday' => [0, 0], 'timeToday' => [0, 0], 'newToday' => [0, 0],
];
$decksJ = [
    (string)$DECKID => $deckCommon($DECKID, $DECK, 'www.hsklist.com — HSK 3.0 word lists from the official November 2025 exam syllabus: pinyin, POS, learner English, corpus frequency and one example sentence per word. Glosses CC-CEDICT (CC BY-SA 4.0); examples Tatoeba (CC BY 2.0). Independent site, not affiliated with any exam authority.'),
    '1' => $deckCommon(1, 'Default', ''),
];
// ---- dconf (26.11 serde 必填集：id/mod(秒)/name/usn/autoplay(bool)/maxTaken/timer + maxRevPerDay/maxLearnPrevDay + new/rev/lapse) ----
$dconfJ = ['1' => ['id' => 1, 'name' => 'Default', 'mod' => $nowSecs, 'usn' => -1, 'autoplay' => false, 'maxTaken' => 20, 'timer' => 0,
    'maxRevPerDay' => 10000, 'maxLearnPrevDay' => 20,
    'new' => ['bury' => true, 'perDay' => 20, 'delays' => [1, 10], 'initialFactor' => 2500, 'ints' => [1, 4, 7], 'order' => 1, 'separate' => true],
    'rev' => ['bury' => true, 'ease4' => 1.3, 'fuzz' => 0.05, 'ivlFct' => 1, 'maxIvl' => 36500, 'minSpace' => 1, 'perDay' => 100],
    'lapse' => ['delays' => [10], 'leechAction' => 0, 'leechFails' => 8, 'minInt' => 1, 'mult' => 0]]];
$conf = ['activeDecks' => [$DECKID], 'addToCur' => true, 'collapseTime' => 1200, 'curDeck' => $DECKID,
    'curModel' => (string)$NTID, 'dueCounts' => true, 'estTimes' => true, 'newBury' => true, 'newSpread' => 0,
    'nextPos' => 1, 'sortBackwards' => false, 'sortType' => 'noteFld', 'timeLim' => 0,
    'schedVer' => 1, 'creationOffset' => 0, 'daysSinceCreation' => 0, 'appVersion' => 'hsklist-export-v11'];

// ---- build collection.anki2 ----
$DBTMP = sys_get_temp_dir() . '/hsklist_c11.' . getmypid() . '.anki2';
if (is_file($DBTMP)) unlink($DBTMP);
$db = new SQLite3($DBTMP);
$db->exec("CREATE TABLE col (id integer NOT NULL PRIMARY KEY, crt integer NOT NULL, mod integer NOT NULL, scm integer NOT NULL, ver integer NOT NULL, dty integer NOT NULL, usn integer NOT NULL, ls integer NOT NULL, conf text NOT NULL, models text NOT NULL, decks text NOT NULL, dconf text NOT NULL, tags text NOT NULL);");
$db->exec("CREATE TABLE notes (id integer NOT NULL PRIMARY KEY, guid text NOT NULL, mid integer NOT NULL DEFAULT 0, mod integer NOT NULL DEFAULT 0, usn integer NOT NULL DEFAULT 0, tags text NOT NULL DEFAULT '', flds text NOT NULL DEFAULT '', sfld text NOT NULL DEFAULT '', csum integer NOT NULL DEFAULT 0, flags integer NOT NULL DEFAULT 0, data text NOT NULL DEFAULT '');");
$db->exec("CREATE TABLE cards (id integer NOT NULL PRIMARY KEY, nid integer NOT NULL DEFAULT 0, did integer NOT NULL DEFAULT 0, ord integer NOT NULL DEFAULT 0, mod integer NOT NULL DEFAULT 0, usn integer NOT NULL DEFAULT 0, type integer NOT NULL DEFAULT 0, queue integer NOT NULL DEFAULT 0, due integer NOT NULL DEFAULT 0, ivl integer NOT NULL DEFAULT 0, factor integer NOT NULL DEFAULT 0, reps integer NOT NULL DEFAULT 0, lapses integer NOT NULL DEFAULT 0, left integer NOT NULL DEFAULT 0, odue integer NOT NULL DEFAULT 0, odid integer NOT NULL DEFAULT 0, flags integer NOT NULL DEFAULT 0, data text NOT NULL DEFAULT '');");
$db->exec("CREATE TABLE revlog (id integer NOT NULL PRIMARY KEY, cid integer NOT NULL DEFAULT 0, usn integer NOT NULL DEFAULT 0, ease integer NOT NULL DEFAULT 0, ivl integer NOT NULL DEFAULT 0, lastIvl integer NOT NULL DEFAULT 0, factor integer NOT NULL DEFAULT 0, time integer NOT NULL DEFAULT 0, button integer NOT NULL DEFAULT 0);");
$db->exec("CREATE TABLE graves (usn integer NOT NULL, oid integer NOT NULL, type integer NOT NULL);");
$db->exec("CREATE INDEX ix_notes_usn on notes (usn);CREATE INDEX ix_cards_usn on cards (usn);CREATE INDEX ix_cards_nid on cards (nid);CREATE INDEX ix_cards_sched on cards (did, queue, due);");

$srcLine = 'hsklist.com · HSK 3.0 (Nov 2025 syllabus) · gloss: CC-CEDICT CC BY-SA 4.0 · example: Tatoeba CC BY 2.0 FR';
$FS = "\x1f";
$insNote = $db->prepare("INSERT INTO notes (id,guid,mid,mod,usn,tags,flds,sfld,csum,flags,data) VALUES (:id,:guid,:mid,:mod,-1,:tags,:flds,:sfld,:csum,0,'')");
$insCard = $db->prepare("INSERT INTO cards (id,nid,did,ord,mod,usn,type,queue,due,ivl,factor,reps,lapses,left,odue,odid,flags,data) VALUES (:id,:nid,:did,0,:mod,-1,0,0,:due,0,0,0,0,0,0,0,0,'')");

$tsvFp = fopen($TSV, 'wb');
fwrite($tsvFp, "#separator:Tab\n#html:true\n#notetype column:10\n#deck column:11\n#tags column:12\n");
$db->exec('BEGIN');
for ($i = 0; $i < $n; $i++) {
    $k = $cards[$i];
    $trad = ($k['traditional'] ?? '') !== '' ? $k['traditional'] : $k['word'];
    $freq = ($k['freq_rank'] ?? null) !== null ? (string)$k['freq_rank'] : '—';
    $f = [$k['word'], $trad, (string)$k['pinyin'], (string)($k['pos'] ?? ''), (string)($k['english'] ?? ''), (string)$k['level'], $freq, (string)($k['example_zh'] ?? ''), (string)($k['example_en'] ?? ''), $srcLine];
    $flds = implode($FS, $f);
    $sfld = (string)$k['word'];
    $csum = (int) hexdec(substr(sha1($sfld, false), 0, 8));
    $guid = substr(sha1($DECK . $FS . $flds, false), 0, 10);
    $tags = ' hsklist ' . preg_replace('/\s+/', '', (string)$k['level']) . ' ';
    $nid = $nowMs + $i; $cid = $nowMs + $n + $i;
    $insNote->bindValue(':id', $nid, SQLITE3_INTEGER);
    $insNote->bindValue(':guid', $guid, SQLITE3_TEXT);
    $insNote->bindValue(':mid', $NTID, SQLITE3_INTEGER);
    $insNote->bindValue(':mod', $nowSecs, SQLITE3_INTEGER);
    $insNote->bindValue(':tags', $tags, SQLITE3_TEXT);
    $insNote->bindValue(':flds', $flds, SQLITE3_TEXT);
    $insNote->bindValue(':sfld', $sfld, SQLITE3_TEXT);
    $insNote->bindValue(':csum', $csum, SQLITE3_INTEGER);
    $insNote->execute(); $insNote->reset();
    $insCard->bindValue(':id', $cid, SQLITE3_INTEGER);
    $insCard->bindValue(':nid', $nid, SQLITE3_INTEGER);
    $insCard->bindValue(':did', $DECKID, SQLITE3_INTEGER);
    $insCard->bindValue(':mod', $nowSecs, SQLITE3_INTEGER);
    $insCard->bindValue(':due', $i + 1, SQLITE3_INTEGER);
    $insCard->execute(); $insCard->reset();
    $tsvRow = [str_replace(["\t", "\n"], ' ', (string)$k['word']), str_replace(["\t", "\n"], ' ', $trad), str_replace(["\t", "\n"], ' ', (string)$k['pinyin']), str_replace(["\t", "\n"], ' ', (string)($k['pos'] ?? '')), str_replace(["\t", "\n"], ' ', strip_tags((string)($k['english'] ?? ''))), (string)$k['level'], $freq, strip_tags((string)($k['example_zh'] ?? '')), strip_tags((string)($k['example_en'] ?? '')), 'hsklist Word Card', $DECK, trim($tags)];
    fwrite($tsvFp, implode("\t", $tsvRow) . "\n");
    if ($i > 0 && $i % 2000 === 0) { $db->exec('COMMIT'); $db->exec('BEGIN'); echo "SEG wrote=" . ($i + 1) . "\n"; }
}
$db->exec('COMMIT');
$conf['nextPos'] = $n + 1;

$dayStart = mktime(4, 0, 0, (int)date('n'), (int)date('j'), (int)date('Y'));
$insCol = $db->prepare("INSERT INTO col (id,crt,mod,scm,ver,dty,usn,ls,conf,models,decks,dconf,tags) VALUES (1,:crt,:mod,:scm,11,0,0,0,:conf,:models,:decks,:dconf,'{}')");
$insCol->bindValue(':crt', $dayStart, SQLITE3_INTEGER);
$insCol->bindValue(':mod', $nowMs, SQLITE3_INTEGER);
$insCol->bindValue(':scm', $nowMs, SQLITE3_INTEGER);
$insCol->bindValue(':conf', json_encode($conf), SQLITE3_TEXT);
$insCol->bindValue(':models', json_encode([(string)$NTID => $model], JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
$insCol->bindValue(':decks', json_encode($decksJ, JSON_UNESCAPED_UNICODE), SQLITE3_TEXT);
$insCol->bindValue(':dconf', json_encode($dconfJ), SQLITE3_TEXT);
$insCol->execute();

// ---- self-check (counts + column-era assertions) ----
$ck = function ($t) use ($db) { $a = []; $r = $db->query("PRAGMA table_info($t)"); while ($row = $r->fetchArray(SQLITE3_ASSOC)) $a[] = $row['name']; return $a; };
$ncols = $ck('notes'); $ccols = $ck('cards'); $colcols = $ck('col');
$wantN = ['id', 'guid', 'mid', 'mod', 'usn', 'tags', 'flds', 'sfld', 'csum', 'flags', 'data'];
$wantC = ['id', 'nid', 'did', 'ord', 'mod', 'usn', 'type', 'queue', 'due', 'ivl', 'factor', 'reps', 'lapses', 'left', 'odue', 'odid', 'flags', 'data'];
$wantCol = ['id', 'crt', 'mod', 'scm', 'ver', 'dty', 'usn', 'ls', 'conf', 'models', 'decks', 'dconf', 'tags'];
$errs = [];
if ($ncols !== $wantN) $errs[] = 'notes-cols';
if ($ccols !== $wantC) $errs[] = 'cards-cols';
if ($colcols !== $wantCol) $errs[] = 'col-cols';
$nN = $db->querySingle("SELECT COUNT(*) FROM notes"); $nC = $db->querySingle("SELECT COUNT(*) FROM cards");
$orph = $db->querySingle("SELECT COUNT(*) FROM cards LEFT JOIN notes ON notes.id=cards.nid WHERE notes.id IS NULL");
$badMid = $db->querySingle("SELECT COUNT(*) FROM notes WHERE mid<>$NTID");
$dupGuid = $db->querySingle("SELECT COUNT(*) FROM (SELECT guid FROM notes GROUP BY guid HAVING COUNT(*)>1)");
$ver = $db->querySingle("SELECT ver FROM col"); $colId = $db->querySingle("SELECT id FROM col");
if ($nN !== $n || $nC !== $n) $errs[] = "counts($nN/$nC want $n)";
if ($orph) $errs[] = "orphans=$orph"; if ($badMid) $errs[] = "bad-mid=$badMid";
if ($dupGuid) $errs[] = "dup-guid=$dupGuid";
if ($ver !== 11) $errs[] = 'ver!=11'; if ($colId !== 1) $errs[] = 'col.id!=1';
// HL-10: JSON inner-key assertions (dconf/models/decks) — the layer Hc-28-era column checks never reached
$mJ = json_decode((string)$db->querySingle("SELECT models FROM col"), true) ?? [];
$mF = reset($mJ);
$f0 = $mF['flds'][0] ?? [];
if (($mF['id'] ?? null) === null) $errs[] = 'model.id-missing';
if (isset($f0['fs']) || ($f0['font'] ?? '') === '') $errs[] = 'flds-font-keys';
if (count($f0) < 8) $errs[] = 'flds-keys-short';
$dJ = json_decode((string)$db->querySingle("SELECT dconf FROM col"), true) ?? [];
$d1 = $dJ['1'] ?? [];
foreach (['id', 'mod', 'name', 'usn', 'autoplay', 'maxTaken', 'timer'] as $reqK) if (!array_key_exists($reqK, $d1)) $errs[] = "dconf-missing-$reqK";
$dkJ = json_decode((string)$db->querySingle("SELECT decks FROM col"), true) ?? [];
foreach ($dkJ as $dk) if (!isset($dk['collapsed'], $dk['lrnToday'], $dk['revToday'], $dk['newToday'], $dk['timeToday'])) { $errs[] = 'deck-keys'; break; }
$db->close();
if ($errs) { fwrite(STDERR, "SELF-CHECK FAIL: " . implode(' | ', $errs) . "\n"); @unlink($DBTMP); exit(1); }

if (is_file($OUT)) unlink($OUT);
$zip = new ZipArchive();
if ($zip->open($OUT, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) { fwrite(STDERR, "apkg write fail\n"); exit(1); }
$zip->addFromString('manifest.json', json_encode(['package' => 1, 'synctype' => 0, 'version' => 0, 'flags' => 0, 'newCodeGen' => true]));
$zip->addFile($DBTMP, 'collection.anki2');
$zip->addFromString('media', json_encode(new stdClass()));
$zip->close();
fclose($tsvFp);
@unlink($DBTMP);

echo json_encode([
    'apkg' => $OUT, 'tsv' => $TSV, 'schema' => 'true-11', 'notes' => $nN, 'cards' => $nC,
    'orphans' => $orph, 'dup_guid' => $dupGuid, 'bad_mid' => $badMid, 'col_ver' => $ver,
    'fields_per_note' => 10, 'deck' => $DECK,
    'apkg_kb' => round(filesize($OUT) / 1024, 1), 'tsv_kb' => round(filesize($TSV) / 1024, 1),
    'semantic_refs' => 'AnkiDroid-wiki DB-Structure-2026 v11; anki-apkg-export deck-format (vs Anki 26.8.1)',
    'verified_in_real_anki' => false, 'tsv_fallback' => true,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . "\n";
exit(0);

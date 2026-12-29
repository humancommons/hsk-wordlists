<?php
/**
 * verify_checksums.php — recompute SHA-256 over everything listed in data/SHA256SUMS.txt
 * and report mismatches. Exit 0 = all match, 1 = drift, 2 = usage/manifest problem.
 *
 * MIT licensed. (c) 2026 hsklist.com maintainers — see LICENSE-MIT.txt.
 * Usage: php tools/verify_checksums.php
 */
$root=dirname(__DIR__);
$man=$root.'/data/SHA256SUMS.txt';
if(!is_file($man)){ fwrite(STDERR,"manifest missing: $man\n"); exit(2); }
$bad=0;$seen=0;
foreach(file($man,FILE_IGNORE_NEW_LINES) as $l){
    if(!preg_match('~^([0-9a-f]{64})  (.+)$~',$l,$m)) continue;
    $seen++;
    $p=$root.'/'.str_replace('\\','/',$m[2]);
    if(!is_file($p)){ echo "MISSING  {$m[2]}\n"; $bad++; continue; }
    $h=hash_file('sha256',$p);
    if($h!==$m[1]){ echo "MOVED    {$m[2]}\n"; $bad++; }
}
// also flag files present but absent from the manifest (untracked additions)
$listed=[]; foreach(file($man) as $l){ if(preg_match('~^([0-9a-f]{64})  (.+)$~',trim($l),$m)) $listed[]=$m[2]; }
$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/data',FilesystemIterator::SKIP_DOTS));
foreach($it as $f){ if(!$f->isFile()) continue; $rel=str_replace('\\','/',substr($f->getPathname(),strlen($root)+1));
    if($rel==='data/SHA256SUMS.txt') continue;
    if(!in_array($rel,$listed,true)){ echo "UNLISTED $rel\n"; $bad++; } }
echo $bad===0 ? "OK: $seen entries verified\n" : "FAIL: $bad issue(s)\n";
exit($bad===0?0:1);

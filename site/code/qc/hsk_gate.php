<?php
// hsk_gate.php - one-shot reproducible static gate for hsklist release.
// Usage: php hsk_gate.php [releaseRoot]   (default ../release)
// Exits 1 if any check fails. Covers: manifest sha/bytes/mime/lastmod, dead links/imgs,
// template leak, sitemap<->file (66-404), title/desc length, CJK-in-chrome, icons present, level intros.
$root = $argv[1] ?? '../release';
$site = 'https://www.hsklist.com';
$fail = 0;
function chk(&$fail,$label,$ok,$detail=''){ echo str_pad($ok?'PASS':'FAIL',5)." $label".($detail!==''?" :: $detail":'')."\n"; if(!$ok)$fail++; }

// 1. manifest
$mf=json_decode((string)file_get_contents("$root/files/manifest.json"),true);
$mok=0;$mbad=[];
foreach($mf['files'] as $e){ $p="$root/".$e['path']; $good=file_exists($p) && hash_equals((string)$e['sha256'],hash_file('sha256',$p)) && $e['bytes']===filesize($p) && !empty($e['mime']) && !empty($e['lastmod']); if($good)$mok++; else $mbad[]=$e['path']; }
chk($fail,'manifest-all-match', $mbad===[], count($mf['files'])." entries, ok=$mok, bad=".implode(',',$mbad));

// 2. collect html
$htmls=[]; $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
foreach($it as $f){ if(preg_match('~\.html$~i',$f->getPathname())) $htmls[]=str_replace('\\','/',$f->getPathname()); }

// 3. dead links + imgs (site-relative)
function normT($r,$dir){ if($r===''||$r[0]==='#')return null; if(preg_match('~^(https?:|mailto:|tel:|data:|//)~i',$r))return null; $r=preg_replace('~[?#].*$~','',$r); if($r==='')return null; return preg_replace('~/{2,}~','/',($r[0]==='/')?substr($r,1):(($dir==='')?$r:$dir.'/'.$r)); }
function existsT($root,$a){ if($r2=$a)''; if($a===''||$a==='/')return true; $p="$root/$a"; if(file_exists($p))return true; if(is_file($p.'.html'))return true; if(is_dir($p)&&file_exists($p.'/index.html'))return true; return false; }
$links=[];$imgs=[];
foreach($htmls as $h){ $rel=substr($h,strlen($root)+1);$dir=dirname($rel);if($dir==='.')$dir='';$c=file_get_contents($h);
  if(preg_match_all('~href="([^"]+)"~i',$c,$m))foreach($m[1] as $u){$t=normT($u,$dir);if($t!==null)$links[$t]=1;}
  if(preg_match_all('~src="([^"]+)"~i',$c,$m))foreach($m[1] as $u){$t=normT($u,$dir);if($t!==null)$imgs[$t]=1;} }
$deadL=array_values(array_filter(array_keys($links),fn($t)=>!existsT($root,$t)));
$deadI=array_values(array_filter(array_keys($imgs),fn($t)=>!existsT($root,$t)));
chk($fail,'dead-links=0', $deadL===[], count($links)." uniq, dead=".implode(',',$deadL));
chk($fail,'dead-imgs=0', $deadI===[], count($imgs)." uniq, dead=".implode(',',$deadI));

// 4. template leak
$leak=[];foreach($htmls as $h){ if(preg_match('~\.count\(|\{\$|\$L\[|\$SITE\b|\$BUILD\b|\$ROOT\b~',file_get_contents($h))) $leak[]=substr($h,strlen($root)+1);}
chk($fail,'template-leak=0', $leak===[], implode(',',$leak));

// 5. sitemap <-> file (66-404)
$sm=(string)file_get_contents("$root/sitemap.xml"); preg_match_all('~<loc>(.*?)</loc>~',$sm,$mm);
$miss=[];foreach($mm[1] as $u){ $rel=ltrim(str_replace($site,'',$u),'/'); if($rel==='')$rel='index.html'; elseif(!preg_match('~\.[a-z0-9]+$~i',$rel))$rel=rtrim($rel,'/').'/index.html'; if(!file_exists("$root/$rel"))$miss[]=$u; }
chk($fail,'sitemap-locs-have-files', $miss===[], count($mm[1])." locs, missing=".implode(',',$miss));

// 6. title/desc length + CJK chrome
$t60=0;$d160=0;$cjk=0;$h1cjk=0;
foreach($htmls as $h){ $c=file_get_contents($h);
  if(preg_match('~<title>(.*?)</title>~is',$c,$m)){$t=html_entity_decode($m[1],ENT_QUOTES,'UTF-8');if(mb_strlen($t,'UTF-8')>60)$t60++;if(preg_match('~^[\x{4e00}-\x{9fff}]~u',$t))$cjk++;}
  if(preg_match('~<meta name="description" content="([^"]*)"~i',$c,$m)){if(mb_strlen(html_entity_decode($m[1],ENT_QUOTES,'UTF-8'),'UTF-8')>160)$d160++;}
  if(preg_match('~<h1[^>]*>(.*?)</h1>~is',$c,$m)){if(preg_match('~[\x{4e00}-\x{9fff}]~u',strip_tags(html_entity_decode($m[1],ENT_QUOTES,'UTF-8'))))$h1cjk++;}
}
chk($fail,'title<=60', $t60===0, "over60=$t60");
chk($fail,'desc<=160', $d160===0, "over160=$d160");
chk($fail,'no-CJK-in-title-or-h1', ($cjk+$h1cjk)===0, "titleCJK=$cjk h1CJK=$h1cjk");

// 6b. no .html internal links (all canonical dirs; anything .html would 301-redirect = a pointing-to-redirect violation)
$hrefHtml=[];
foreach($htmls as $h){ if(preg_match_all('~href="[^"]*\.html"~',file_get_contents($h),$m)){ $hrefHtml[]=substr($h,strlen($root)+1).'('.count($m[0]).')'; } }
chk($fail,'no-.html-links (zero pointing-to-redirect)', $hrefHtml===[], implode(',',$hrefHtml));

// 6b2. Ls-N4 (hsk B14 precedent): CF Pages TRUE cap = 100 _redirects RULES total; order 101+ is silently
// dropped (users get 404). Count rules (non-comment, non-blank), NOT lines; gate <=96 for deploy headroom.
$rdRules=0; $rdF=$root.'/_redirects';
if(is_file($rdF)){ foreach(file($rdF,FILE_IGNORE_NEW_LINES) as $rl){ $rl=trim($rl); if($rl===''||$rl[0]==='#') continue; $rdRules++; } }
chk($fail,'redirects-RULES<=96 (CF 100 hard cap, 7 spare)', $rdRules>0 && $rdRules<=96, "rules=$rdRules");

// 6c. dir-form uniformity — verify CORRECTNESS not just absence of .html:
// any site-internal absolute path with NO file extension and NO trailing slash = violation (would 301-redirect).
// Scans href/src/action/poster/placeholder/data-*/onclick attributes AND JS/backtick string paths (老板: 含 placeholder/JS 串).
$DATAEXT='csv|json|xlsx|xls|zip|sqlite|txt|md|png|jpe?g|gif|webp|svg|ico|css|js|mjs|xml|webmanifest|woff2?|map|html|apkg|tsv';
$slashViol=array();
foreach($htmls as $h){ $rel=substr($h,strlen($root)+1); $c=file_get_contents($h); $vals=array();
  if(preg_match_all('~\b(?:href|src|action|poster|placeholder|content|data-[a-z0-9-]+|onclick)="([^"]+)"~i',$c,$am)) foreach($am[1] as $u) $vals[]=$u;
  if(preg_match_all('~[\'"`](/[\w./-]{2,})[\'"`]~',$c,$js)) foreach($js[1] as $u) $vals[]=$u;
  foreach($vals as $u){
    if($u==='') continue;
    // scheme-qualified same-site URLs (canonical/og:url) now IN SCOPE: strip origin then apply same rules.
    // /cdn-cgi/ = the CDN host mechanism endpoints, exempt (老板: 闸要能验对不对，不只验有没有).
    if(preg_match('~^https?://~i',$u)){ if(strpos($u,$site)!==0) continue; $u=substr($u,strlen($site)); if($u==='') $u='/'; }
    if($u[0]!=='/') continue; if(substr($u,0,2)==='//') continue;
    if(strpos($u,'/cdn-cgi/')===0) continue;
    $p=preg_replace('~[?#].*$~','',$u); if($p===''||$p==='/') continue;
    if(preg_match('~\.(?:'.$DATAEXT.')$~i',$p)) continue; // real file/endpoint keeps as-is
    if(substr($p,-1)!=='/') $slashViol[]=$rel.' -> '.$u;
  }
}
chk($fail,'dir-form-links (internal slash-terminated, incl placeholder/JS)', $slashViol===[], count($slashViol).' viol: '.implode(' | ',array_slice($slashViol,0,12)).(count($slashViol)>12?' …+'.(count($slashViol)-12):''));

// 6d. changelog dates honest (L-9): forgery signature = every entry stamped build-day (dict sitemap lesson);
// identical OLD dates are legitimate (v1.1/v1.2 really landed same day per git 0c0e39f).
$clBad=array();
$trel = is_file("$root/trust/index.html") ? file_get_contents("$root/trust/index.html") : '';
if(preg_match_all('~<h3[^>]*>\s*(v[\d.]+)\s*—\s*(\d{4}-\d{2}-\d{2})\s*<~',$trel,$clm)){
  $dates=$clm[2]; $today=date('Y-m-d');
  // forgery signature (dict lesson): EVERY entry stamped with build-day == bulk refresh wiped real dates
  if(count($dates)>=2 && count(array_unique($dates))===1 && $dates[0]===$today) $clBad[]='all-stamped-build-day('.$dates[0].')';
  foreach($clm[0] as $idx=>$raw) if($dates[$idx]>$today) $clBad[]='future:'.$clm[1][$idx].'='.$dates[$idx];
  if(count($clm[1])<2) $clBad[]='too-few-entries('.count($clm[1]).')';
} else { $clBad[]='no-changelog-entries-parsed'; }
chk($fail,'changelog-dates-real', $clBad===[], implode(' | ',$clBad));

// 7. required assets present
$need=['assets/site.css','assets/lookup.js','assets/deck-ref.js','favicon.svg','favicon-32.png','favicon-16.png','favicon.ico','apple-touch-icon.png','og-image.png'];
$amiss=array_values(array_filter($need,fn($a)=>!file_exists("$root/$a")));
chk($fail,'assets-present', $amiss===[], 'missing='.implode(',',$amiss));

// 8. robots content-signal (repo) + canonical prefix
$rb=(string)file_get_contents("$root/robots.txt");
chk($fail,'robots-allow-all+sitemap', (strpos($rb,'Allow: /')!==false && strpos($rb,'Sitemap:')!==false && strpos($rb,'Disallow')===false), 'disallow='.substr_count($rb,'Disallow'));
$canBad=0;foreach($htmls as $h){ if(preg_match('~<link rel="canonical" href="([^"]+)"~i',file_get_contents($h),$m)){ if(strpos($m[1],'https://www.hsklist.com/')!==0)$canBad++; } }
chk($fail,'canonical-prefix-ok', $canBad===0, "bad=$canBad");

// 9. HL-3: markdown twins reconcile (tags==files) + llms family present
$tagN=0; foreach($htmls as $h){ $tagN += preg_match_all('~<link rel="alternate" type="text/markdown"~i', (string)file_get_contents($h), $x); }
$mdFiles = 0; $mit = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)); foreach($mit as $mf){ if(preg_match('~\.md$~i',$mf->getPathname())) $mdFiles++; }
chk($fail,'md-twins-match', ($tagN>0 && $tagN===$mdFiles), "tags=$tagN files=$mdFiles");
$hdrTxt = str_replace("\r\n","\n",(string)file_get_contents("$root/_headers"));
// Ls-N10① fold 制式: 3 模式块 (root + :d + :d1/:d2) 承载全部 twin Link，且树内 md 全为 depth<=2 的 index.md；
// 逐面显式块 = 违规回潮（O(pages) 增长病）。另立 headers-blocks 硬闸 <=96（CF 100 rules，hsk R-64 同型静默丢）。
$linkN = preg_match_all('~^(\S*\.md)\n  Link: <([^>]+)>~m',$hdrTxt,$lm);
$patOk = ($linkN===3 && in_array('/index.md',$lm[1],true) && in_array('/:d/index.md',$lm[1],true) && in_array('/:d1/:d2/index.md',$lm[1],true));
$depthOk=true; $mit2=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
foreach($mit2 as $mf){ if(!$mf->isFile()) continue; $rel=str_replace('\\','/',substr($mf->getPathname(),strlen($root)+1));
    if(preg_match('~\.md$~',$rel) && (basename($rel)!=='index.md' || substr_count($rel,'/')>2)) $depthOk=false; }
chk($fail,'md-link-headers(Ls-N10 fold3)', ($mdFiles>0 && $patOk && $depthOk), "pattern-blocks=$linkN/3 root=".($patOk?'y':'n')." depth-ok=".($depthOk?'y':'n')." md=$mdFiles");
$hblocks=0; foreach(explode("\n",$hdrTxt) as $hl){ $ht=trim($hl); if($ht===''||$ht[0]==='#'||preg_match('~^\s~',$hl)) continue; $hblocks++; }
chk($fail,'headers-blocks<=96 (CF 100 hard cap, hsk R-64)', ($hblocks>0 && $hblocks<=96), "blocks=$hblocks");
chk($fail,'llms-family', (file_exists("$root/llms.txt") && file_exists("$root/llms-full.txt") && file_exists("$root/ads.txt")), 'llms/llms-full/ads present');

// 10. HL-12 wording lock (升格句白名单＋禁词零复活；hskcard Hc-29 断言式 chk 先例形制)
$wl = 'engine-import verified on Anki 26.11 desktop';
$wlFaces = ['index.html' => false, 'files/index.html' => false, 'files/formats.json' => false];
$wlBad = [];
foreach ($wlFaces as $wf => $_) {
    $wc = is_file("$root/$wf") ? (string)file_get_contents("$root/$wf") : '';
    if ($wc === '') { $wlBad[] = "$wf:missing"; continue; }
    if (strpos($wc, $wl) === false) $wlBad[] = "$wf:lock-sentence-missing";
}
$wlBad = [];
foreach ($wlFaces as $wf => $_) {
    $wc = is_file("$root/$wf") ? (string)file_get_contents("$root/$wf") : '';
    if ($wc === '') { $wlBad[] = "$wf:missing"; continue; }
    if (strpos($wc, $wl) === false) $wlBad[] = "$wf:lock-sentence-missing";
}
chk($fail,'ga-wording-lock', $wlBad===[], $wlBad===[] ? 'lock sentence present on 3 faces' : implode(' | ', $wlBad));
$banned = ['one-click', 'import guaranteed', 'structure-verified', 'compatibility checks ongoing'];
$banHits = [];
foreach ($htmls as $h) {
    $bc = (string)file_get_contents($h);
    foreach ($banned as $bq) if (stripos($bc, $bq) !== false) { $banHits[] = substr($h, strlen($root) + 1) . '::' . $bq; break; }
}
chk($fail,'banned-wording', $banHits===[], $banHits===[] ? 'zero hits across all pages' : implode(' | ', array_slice($banHits, 0, 5)));

// 11. Ls-M3 PAGE-LINT (ashwag registry scheme·部分移植落地守卫): absolute internal href literals in the generator
// source must be registry values (code/pages-registry.json) or data-driven families; unregistered one-off
// hand-typed slugs = RED. Includes positive control (a known-bad literal MUST be caught) per matrix audit discipline.
$regF = './pages-registry.json';
$reg = json_decode(is_file($regF) ? (string)file_get_contents($regF) : '', true);
$regVals = is_array($reg['pages'] ?? null) ? array_values($reg['pages']) : [];
$famStatic = ['~^/lists/hsk-[a-z0-9-]+-2025(-[a-z]|-num)?/$','~^/topics/[a-z0-9-]+/$','~^/migration/hsk-[0-9-]+/$',
              '~^/files/[a-z0-9._-]+\.(csv|json|xlsx|zip|apkg|tsv|sqlite|txt)$~','~^/assets/[a-z0-9._-]+[a-z0-9-]$~',
              '~^/(favicon|apple-touch-icon|og-image)(-[a-z0-9]+)?\.(svg|png|ico)$~',
              '~^/(lists|topics|migration|changes|check|trust|dedupe|privacy|terms|errata|grammar-writing|hsk-outline-check|index)\.html$~'];
$famStem   = ['~^/lists(/hsk-[a-z0-9-]*)?$~','~^/topics(/[a-z0-9-]*)?$~','~^/migration(/hsk-[0-9-]*)?$~',
              '~^/files(/[a-z0-9._-]*)?$~','~^/assets/[a-z0-9._-]*$~'];
$pageLit = fn($l) => in_array($l,$regVals,true) || $l==='/' || (function()use($l,$famStatic){foreach($famStatic as $f) if(preg_match($f,$l)) return true; return false;})();
$stemLit = function($pre) use ($regVals,$famStem){ if($pre==='/'||in_array($pre,$regVals,true)) return true; foreach($famStem as $f) if(preg_match($f,$pre)) return true; return false; };
$lintOne = function($srcTxt) use ($regVals,$famStatic,$pageLit,$stemLit){ $bad=[];
    if(preg_match_all('~href=\\\\?["\x27](/[^"\x27\\\\]*)~',$srcTxt,$mm)) foreach($mm[1] as $lit){
        if($lit==='/') continue;
        if(preg_match('~[${]~',$lit)){ $pre=preg_replace('~[${].*$~','',$lit); if(!$stemLit($pre)) $bad[]=$lit; continue; }
        if(!$pageLit($lit) && !$stemLit($lit)) $bad[]=$lit; // concat stems (no quote-terminator) pass via stem families
    } return $bad; };
$genSrc = (string)file_get_contents('./build_free_lists.php');
$lintBad = $lintOne($genSrc);
$lineOf=[]; foreach($lintBad as $b){ $pos=strpos($genSrc,'href=\"'.$b); if($pos===false)$pos=strpos($genSrc,'href="'.$b); $lineOf[]=$b.'@L'.($pos!==false?substr_count(substr($genSrc,0,$pos),"\n")+1:'?'); }
// positive control: known-bad must be caught, known-good must pass
$pcBad = $lintOne('href="/totally-unregistered-slug/" href=\"/lists/hsk-1-2025/\" href="/check/"');
$pcGood= $lintOne('href="'.($regVals[1]??'/lists/').'"'); // a real registry value must NOT flag
if($lintBad===[] && $pcGood!==[]) $lintBad[]='POSITIVE-CONTROL-GOOD-FALSEPOS: '.implode(',',$pcGood);
chk($fail,'page-lint', $lintBad===[] && $pcBad===['/totally-unregistered-slug/'],
    count($lineOf).' unregistered literals'.($lineOf?' ['.implode(', ',array_slice($lineOf,0,6)).']':'').' | pos-control='.($pcBad===['/totally-unregistered-slug/']?'caught':'FAILED'));

echo "\nGATE RESULT: ".($fail===0?"ALL GREEN (".count($htmls)." pages)":"$fail CHECK(S) FAILED")."\n";
exit($fail===0?0:1);

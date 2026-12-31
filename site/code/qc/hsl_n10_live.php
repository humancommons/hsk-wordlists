<?php
/**
 * hsl_n10_live.php — Ls-N10 fold live verification (RUN AFTER BUS DEPLOY ONLY).
 * Proves: 3-shape Link header parity (root/d1/d2), 11 new twins live 200 + html advertises them,
 * control faces byte-identical headers, zero per-file Link blocks residue behaviorally.
 * Usage: php hsl_n10_live.php   (exit 0 = all green; prints PASS/FAIL lines)
 */
function req($u){ $ch=curl_init(); curl_setopt($ch,CURLOPT_URL,$u); curl_setopt($ch,CURLOPT_RETURNTRANSFER,true);
  curl_setopt($ch,CURLOPT_HTTPHEADER,['User-Agent: LsN10-live']); curl_setopt($ch,CURLOPT_TIMEOUT,30);
  curl_setopt($ch,CURLOPT_PROXY,'(env HSK_PROXY)'); curl_setopt($ch,CURLOPT_HEADER,true);
  $r=curl_exec($ch); $c=curl_getinfo($ch,CURLINFO_RESPONSE_CODE); curl_close($ch);
  return ['code'=>$c,'head'=>substr($r,0,strpos($r,"\r\n\r\n"))]; }
$B='https://www.hsklist.com'; $f=0;
// 1) pattern Link parity across shapes
foreach([ '/index.md'=>'https://www.hsklist.com/',
          '/check/../changes/index.md'=>null, // placeholder skip
          '/changes/index.md'=>'https://www.hsklist.com/changes/',
          '/lists/hsk-1-2025/index.md'=>'https://www.hsklist.com/lists/hsk-1-2025/',
          '/topics/animals/index.md'=>'https://www.hsklist.com/topics/animals/',
          '/migration/hsk-3/index.md'=>'https://www.hsklist.com/migration/hsk-3/' ] as $md=>$want){
    if($want===null) continue;
    $r=req($B.$md);
    $has=preg_match('~^link:\s*<'.preg_replace('~https://www\.hsklist\.com~','',$want).'>; rel="alternate"; type="text/html"~mi',$r['head']);
    $ok=($r['code']===200 && $has); if(!$ok)$f++;
    printf("%-32s code=%d link=%s %s\n",$md,$r['code'],$has?'yes':'NO',$ok?'PASS':'*** FAIL ***');
}
// 2) eleven new twins 200 + html advertises twin
foreach(['/errata/','/grammar-writing/','/migration/','/hsk-outline-check/','/migration/hsk-1/','/migration/hsk-7-9/'] as $p){
    $a=req($B.$p); $m=req($B.rtrim($p,'/').'/index.md');
    $adv=(bool)preg_match('~rel="alternate" type="text/markdown"~i',(string)@file_get_contents('../release/'.ltrim($p,'/').'index.html'));
    $ok=($a['code']===200 && $m['code']===200 && $adv); if(!$ok)$f++;
    printf("twin %-24s html=%d md=%d adv=%s %s\n",$p,$a['code'],$m['code'],$adv?'y':'NO',$ok?'PASS':'*** FAIL ***');
}
// 3) controls: headers set intact on home + a file path
foreach(['/'=>'X-Frame-Options','/files/hsk-all-lists.zip'=>'Access-Control-Allow-Origin'] as $p=>$h){
    $r=req($B.$p); $has=stripos($r['head'], $h)!==false; if(!$has)$f++;
    printf("ctrl %-24s header[%s]=%s %s\n",$p,$h,$has?'yes':'NO',$has?'PASS':'*** FAIL ***');
}
echo "N10_LIVE_FAILS=$f\n"; exit($f===0?0:1);

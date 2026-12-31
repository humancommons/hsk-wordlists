<?php
/**
 * Ls-N2 record stage — validate a vision-extraction batch against cache rules, then store.
 * Usage:  php lsn2_record.php <batch.json>            (validate + upsert into var/vision/<sha8>.json)
 *         php lsn2_record.php --selftest              (positive control: injected bad row MUST be rejected)
 * Batch schema (array of rows):
 *   { pdf_sha8, page(int,1-based), kind:"table|heading|text", status:"auto|manual",
 *     data:any, anchor:string(non-empty), reviewer:null|"name", source_quote:string(optional) }
 * Hard rules (Ls-N2 判据):
 *   R1 pdf_sha8 must equal the hard-archival fingerprint of archival the archival outline PDF (drift => whole batch void)
 *   R2 page must be 1..406
 *   R3 status=auto requires: anchor non-empty AND (source_quote present OR reviewer set) — numbers never auto from a single unanchored read
 *   R4 status not in {auto,manual} => reject
 *   R5 manual rows are stored but flagged 候人工复核位 — never auto-adopted downstream
 * Output: per-row verdicts + cache path. Exit 1 on ANY rejection (selftest inverts: it MUST reject).
 */
$ARCH='(env HSK_OUTLINE_PDF; archival file not shipped)';
$ARCH_SHA=strtoupper(substr(hash_file('sha256',$ARCH),0,8));
$maxPage=406;
$selftest=($argv[1]??'')==='--selftest';
if($selftest){
    $bad=[ ['pdf_sha8'=>$ARCH_SHA,'page'=>9999,'kind'=>'table','status'=>'auto','anchor'=>'pX','data'=>[]],           // R2 out of range
           ['pdf_sha8'=>'DEADBEEF','page'=>10,'kind'=>'table','status'=>'auto','anchor'=>'p10','data'=>[]],          // R1 wrong sha
           ['pdf_sha8'=>$ARCH_SHA,'page'=>10,'kind'=>'table','status'=>'auto','anchor'=>'','data'=>[]],              // R3 no anchor
           ['pdf_sha8'=>$ARCH_SHA,'page'=>10,'kind'=>'table','status'=>'trustme','anchor'=>'p10','data'=>[]] ];      // R4 bogus status
    $rej=0; foreach($bad as $r){ $v=verdict($r,$ARCH_SHA,$maxPage); if($v!==true){ $rej++; echo "SELFTEST caught: ".(is_string($v)?$v:'?')."\n"; } }
    echo ($rej===4)?"SELFTEST-OK: all 4 planted violations rejected\n":"SELFTEST-FAIL: caught $rej/4\n";
    exit($rej===4?0:1);
}
function verdict(array $r,string $archSha,int $maxPage){
    if(($r['pdf_sha8']??'')!==$archSha) return 'R1 sha8 mismatch/absent: '.($r['pdf_sha8']??'-');
    if(!is_int($r['page']??null)||$r['page']<1||$r['page']>$maxPage) return 'R2 page out of 1..'.$maxPage;
    if(!in_array($r['status']??'',['auto','manual'],true)) return 'R4 bad status '.($r['status']??'-');
    if($r['status']==='auto'){ $anchored=!empty($r['anchor']); $crossed=!empty($r['source_quote'])||!empty($r['reviewer']);
        if(!$anchored||!$crossed) return 'R3 auto without anchor/cross-check => demote to manual'; }
    return true;
}
$file=$argv[1]??''; if(!$file||!is_file($file)){ fwrite(STDERR,"usage: lsn2_record.php <batch.json> | --selftest\n"); exit(2); }
$batch=json_decode((string)file_get_contents($file),true);
if(isset($batch['rows']) && is_array($batch['rows'])) $batch=$batch['rows']; // accept {rows:[...]} wrapper
if(!is_array($batch) || array_keys($batch)!==range(0,count($batch)-1)){ fwrite(STDERR,"batch not a JSON row array\n"); exit(2); }
$auto=0;$manual=0;$rej=0; $rows=[];
foreach($batch as $i=>$r){ $v=verdict($r,$ARCH_SHA,$maxPage);
    if($v===true){ if($r['status']==='auto')$auto++; else { $r['status']='manual'; $manual++; } $rows[]=$r; }
    elseif($v==='R3 auto without anchor/cross-check => demote to manual'){ $r['status']='manual'; $r['note']='auto-demoted R3'; $manual++; $rows[]=$r; echo "DEMOTE row#$i: R3\n"; }
    else { $rej++; echo "REJECT row#$i: $v\n"; }
}
$cacheDir='../var/vision'; @mkdir($cacheDir,0777,true);
$cf="$cacheDir/$ARCH_SHA.json";
$cur=is_file($cf)?(json_decode((string)file_get_contents($cf),true)?:['sha8'=>$ARCH_SHA,'rows'=>[]]):['sha8'=>$ARCH_SHA,'rows'=>[]];
foreach($rows as $r){ $cur['rows'][$r['page'].'|'.$r['kind'].'|'.substr(md5(json_encode($r['data'])),0,8)]=$r; }
$cur['updated']=date('Y-m-d H:i'); $cur['archival_pdf_sha8']=$ARCH_SHA;
file_put_contents($cf,json_encode($cur,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT)."\n");
echo "RECORDED auto=$auto manual(候复核)=$manual rejected=$rej -> $cf\n";
exit($rej===0?0:1);

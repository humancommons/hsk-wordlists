<?php
/**
 * slice_bands.php — regenerate the per-band CSV/JSON files from data/hsk-2025-all.csv
 * (and refresh data/SHA256SUMS.txt). Deterministic: byte-stable output for identical input.
 *
 * MIT licensed. (c) 2026 hsklist.com maintainers — see LICENSE-MIT.txt.
 * Usage: php tools/slice_bands.php
 */
$root=dirname(__DIR__);
$src=$root.'/data/hsk-2025-all.csv';
if(!is_file($src)){ fwrite(STDERR,"missing $src\n"); exit(2); }
$rows=[];$hdr=null;
if(($fh=fopen($src,'rb'))!==false){
    $bom=fread($fh,3); if($bom!=="\xEF\xBB\xBF") rewind($fh);
    $hdr=fgetcsv($fh);
    while(($r=fgetcsv($fh))!==false) if($r && $r[0]!==null) $rows[]=$r;
    fclose($fh);
}
$bi=array_search('band',$hdr,true); if($bi===false){ fwrite(STDERR,"no band column\n"); exit(2); }
$map=['HSK1'=>'hsk-1','HSK2'=>'hsk-2','HSK3'=>'hsk-3','HSK4'=>'hsk-4','HSK5'=>'hsk-5','HSK6'=>'hsk-6','HSK7-9'=>'hsk-7-9'];
$per=[]; foreach($rows as $r){ $band=$map[trim($r[$bi])]??null; if(!$band){ fwrite(STDERR,"unknown band '{$r[$bi]}'\n"); exit(1);} $per[$band][]=$r; }
@mkdir($root.'/data/csv',0777,true); @mkdir($root.'/data/json',0777,true);
foreach($per as $band=>$list){
    $csv=implode(',',$hdr)."\n";
    foreach($list as $r){ $q=[]; foreach($r as $v) $q[]='"'.str_replace('"','""',(string)$v).'"'; $csv.=implode(',',$q)."\n"; }
    file_put_contents($root."/data/csv/$band-2025.csv","\xEF\xBB\xBF".$csv);
    $objs=[]; foreach($list as $r){ $o=[]; foreach($hdr as $i=>$k) $o[$k]=$r[$i]??''; $objs[]=$o; }
    file_put_contents($root."/data/json/$band-2025.json",json_encode($objs,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");
    echo "$band: ".count($list)."\n";
}
$sums=[];
foreach(glob($root.'/data/csv/*') as $p) $sums['data/csv/'.basename($p)]=hash_file('sha256',$p);
foreach(glob($root.'/data/json/*') as $p) $sums['data/json/'.basename($p)]=hash_file('sha256',$p);
foreach(['hsk-2025-all.csv','hsk-2025-all.json'] as $p) $sums["data/$p"]=hash_file('sha256',$root.'/data/'.$p);
ksort($sums); $m=''; foreach($sums as $k=>$v) $m.="$v  $k\n";
file_put_contents($root.'/data/SHA256SUMS.txt',$m);
echo "manifest refreshed (".count($sums)." entries)\n";

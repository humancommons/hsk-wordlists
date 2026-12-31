<?php
$fs=array('index'=>'../release/index.html','trust'=>'../release/trust.html','list'=>'../release/lists/hsk-1-2025.html');
$g=array_merge(glob('../release/*diff*'),glob('../release/lists/*diff*'),glob('../release/lists/*compare*'),glob('../release/lists/*vs*'));
if($g) $fs['diff']=$g[0];
$out='';
foreach($fs as $k=>$f){
  if(!file_exists($f)){$out.="\n===== $k MISSING =====\n";continue;}
  $h=file_get_contents($f);
  $h=preg_replace('/<script.*?<\/script>/s','',$h);
  $h=preg_replace('/<style.*?<\/style>/s','',$h);
  $h=preg_replace('/<tbody>.*?<\/tbody>/s','[TABLE-DATA-OMITTED]',$h);
  $h=preg_replace('/<nav.*?<\/nav>/s','',$h);
  $t=html_entity_decode(strip_tags($h),ENT_QUOTES,'UTF-8');
  $t=preg_replace('/[ \t]+/u',' ',$t);
  $t=preg_replace('/\n\s*\n+/u',"\n",$t);
  if($k==='list'&&mb_strlen($t,'UTF-8')>5000)$t=mb_substr($t,0,5000,'UTF-8')."\n[list truncated]";
  $out.="\n===== $k (".mb_strlen($t,'UTF-8')." chars) =====\n".$t;
}
file_put_contents('a local user dira temp working dir',$out);
echo 'DUMPED '.strlen($out)." bytes\ndiff-page: ".($fs['diff']?:'NOT FOUND')."\n";

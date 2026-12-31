# 批二：表页抽样全页 tile + 指标
$ErrorActionPreference='Stop'
$edge="the local browser binary"
$d1='(repo root)docs\samples\siteaudit-20261218\b2'
$d2='a working output dir'
foreach($d in $d1,$d2){ if(-not(Test-Path -LiteralPath $d)){ New-Item -ItemType Directory -Path $d -Force | Out-Null } }
function Invoke-Ws($ws,[ref]$id,$method,$params){
  $thisId=$id.Value;$id.Value++
  $msg=@{id=$thisId;method=$method};if($params){$msg.params=$params}
  $bytes=[Text.Encoding]::UTF8.GetBytes(($msg|ConvertTo-Json -Depth 12 -Compress))
  $ct=[ArraySegment[byte]]::new($bytes);$sc=[Threading.CancellationTokenSource]::new(8000)
  try{$ws.SendAsync($ct,[Net.WebSockets.WebSocketMessageType]::Text,$true,$sc.Token).Wait()}catch{return $null}
  $buf=[byte[]]::new(30MB);$seg=[ArraySegment[byte]]::new($buf);$sb=[Text.StringBuilder]::new()
  for($t=0;$t -lt 25;$t++){
    $rc=[Threading.CancellationTokenSource]::new(8000)
    try{$task=$ws.ReceiveAsync($seg,$rc.Token);if(-not $task.Wait(9000)){continue};$res=$task.Result}catch{continue}
    if($res.MessageType.ToString() -ne 'Text'){continue}
    [void]$sb.Append([Text.Encoding]::UTF8.GetString($buf,0,$res.Count))
    if(-not $res.EndOfMessage){continue}
    $txt=$sb.ToString();[void]$sb.Clear()
    try{$obj=ConvertFrom-Json $txt}catch{continue}
    if($obj.id -eq $thisId){return $obj}
  }
  return $null
}
$metrics=@'
(function(){var o={sw:document.documentElement.scrollWidth,iw:window.innerWidth,h:document.documentElement.scrollHeight};
o.rows=document.querySelectorAll(".scroll table tbody tr").length;
o.spk=document.querySelectorAll("button.speak").length;
o.filter=!!document.getElementById("flt-q");
o.breadcrumb=(document.body.innerHTML.indexOf("BreadcrumbList")>=0);
var tbl=document.querySelector(".scroll table");if(tbl){o.tblW=Math.round(tbl.getBoundingClientRect().width);}
return JSON.stringify(o);})()
'@
$pi=0
foreach($j in @(
 @{u='file:///../release/lists/hsk-6-2025.html'; w=1280; mob=$false; tag='hsk6_1280'; exp=1800},
 @{u='file:///../release/lists/hsk-6-2025.html'; w=375;  mob=$true;  tag='hsk6_375';  exp=1800},
 @{u='file:///../release/lists/hsk-7-9-2025-s.html'; w=1280; mob=$false; tag='letterS_1280'; exp=460},
 @{u='file:///../release/lists/hsk-4-2025.html'; w=1280; mob=$false; tag='hsk4_1280'; exp=1000},
 @{u='file:///../release/lists/hsk-7-9-2025-b.html'; w=375; mob=$true; tag='letterB_375'; exp=324},
 @{u='file:///../release/lists/hsk-2-2025.html'; w=1280; mob=$false; tag='hsk2_1280'; exp=200},
 @{u='file:///../release/lists/hsk-7-9-2025-z.html'; w=1280; mob=$false; tag='letterZ_1280'; exp=30},
 @{u='../release/404.html'; w=1280; mob=$false; tag='page404_1280'; exp=-1; alt='file:///../release/404.html'},
 @{u='file:///../release/index.html'; w=1280; mob=$false; tag='index_final_1280'; exp=-2}
)){
  $pi++; $port=9920+$pi; $udd="a temp working dir"
  $proc=Start-Process -FilePath $edge -ArgumentList @('--headless=new','--disable-gpu','--no-first-run','--hide-scrollbars',"--remote-debugging-port=$port","--user-data-dir=$udd",'--window-size=1280,900','about:blank') -PassThru
  try{
    $up=$false;for($i=0;$i -lt 20;$i++){Start-Sleep -Milliseconds 500;try{Invoke-RestMethod "http://127.0.0.1:$port/json/version" -TimeoutSec 3|Out-Null;$up=$true;break}catch{}}
    if(-not $up){throw 'no devtools'}
    $tab=Invoke-RestMethod "http://127.0.0.1:$port/json/new?about:blank" -Method Put -TimeoutSec 10
    $ws=[Net.WebSockets.ClientWebSocket]::new();$cc=[Threading.CancellationTokenSource]::new(10000)
    $ws.ConnectAsync([Uri]$tab.webSocketDebuggerUrl,$cc.Token).Wait();$id=1
    [void](Invoke-Ws $ws ([ref]$id) 'Page.enable' $null)
    [void](Invoke-Ws $ws ([ref]$id) 'Emulation.setDeviceMetricsOverride' @{width=$j.w;height=900;deviceScaleFactor=1;mobile=$j.mob})
    $url= if($j.alt){$j.alt}else{$j.u}
    [void](Invoke-Ws $ws ([ref]$id) 'Page.navigate' @{url=$url})
    Start-Sleep -Milliseconds 2800
    $m=Invoke-Ws $ws ([ref]$id) 'Runtime.evaluate' @{expression=$metrics;returnByValue=$true}
    $mv=$m.result.result.value | ConvertFrom-Json
    $H=[int]$mv.h
    $ys=@(0,[math]::Max(0,[int](($H-1050)/2)),[math]::Max(0,$H-1050))
    $ti=0
    foreach($y in $ys){
      $ch=[math]::Min(1050,$H-$y); if($ch -lt 60){continue}
      $shot=Invoke-Ws $ws ([ref]$id) 'Page.captureScreenshot' @{format='png';captureBeyondViewport=$true;clip=@{x=0;y=$y;width=$j.w;height=$ch;scale=1}}
      if($shot.result.data){ $b=[Convert]::FromBase64String($shot.result.data); [IO.File]::WriteAllBytes("$d1\$($j.tag)`_t$ti`_y$y.png",$b); [IO.File]::WriteAllBytes("$d2\$($j.tag)`_t$ti`_y$y.png",$b) }
      $ti++
    }
    Write-Output ($j.tag+' | h='+$H+' rows='+$mv.rows+' exp='+$j.exp+' spk='+$mv.spk+' filter='+$mv.filter+' bc='+$mv.breadcrumb+' sw='+$mv.sw+'/'+$mv.iw)
    $ws.Dispose()
  }catch{Write-Output ("ERR "+$j.tag+": $_")}finally{
    Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
    Get-CimInstance Win32_Process -Filter "Name='msedge.exe'" | Where-Object { $_.CommandLine -like "*cdpb2_$pi*" } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
  }
}
$fs=Get-ChildItem $d1 -Filter *.png; $hs=@{}; foreach($f in $fs){$hs[(Get-FileHash $f.FullName -Algorithm SHA256).Hash]=1}
Write-Output ('B2 tiles='+$fs.Count+' distinct='+$hs.Count)

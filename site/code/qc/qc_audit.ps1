# 阶段①自审：全页长图采集（captureBeyondViewport）+ 指标自证
$ErrorActionPreference='Stop'
$edge="the local browser binary"
$d1='(repo root)docs\samples\siteaudit-20261218'
$d2='a working output dir'
foreach($d in $d1,$d2){ if(-not(Test-Path -LiteralPath $d)){ New-Item -ItemType Directory -Path $d -Force | Out-Null } }
function Invoke-Ws($ws,[ref]$id,$method,$params){
  $thisId=$id.Value;$id.Value++
  $msg=@{id=$thisId;method=$method};if($params){$msg.params=$params}
  $bytes=[Text.Encoding]::UTF8.GetBytes(($msg|ConvertTo-Json -Depth 12 -Compress))
  $ct=[ArraySegment[byte]]::new($bytes);$sc=[Threading.CancellationTokenSource]::new(8000)
  try{$ws.SendAsync($ct,[Net.WebSockets.WebSocketMessageType]::Text,$true,$sc.Token).Wait()}catch{return $null}
  $buf=[byte[]]::new(40MB);$seg=[ArraySegment[byte]]::new($buf);$sb=[Text.StringBuilder]::new()
  for($t=0;$t -lt 30;$t++){
    $rc=[Threading.CancellationTokenSource]::new(12000)
    try{$task=$ws.ReceiveAsync($seg,$rc.Token);if(-not $task.Wait(11000)){continue};$res=$task.Result}catch{continue}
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
(function(){var o={sw:document.documentElement.scrollWidth,iw:window.innerWidth,h:document.documentElement.scrollHeight};var z=document.getElementById("dl-top");var dl=document.querySelectorAll("a[download]");var out=0;dl.forEach(function(a){if(!z||!z.contains(a))out++;});o.dlTotal=dl.length;o.dlOutside=(z?out:-1);var secs=[];var m=document.querySelector("main");if(m){Array.prototype.forEach.call(m.children,function(el){var r=el.getBoundingClientRect();secs.push((el.id||el.tagName.toLowerCase())+":"+Math.round(r.top+window.scrollY)+"/"+Math.round(r.height));});}o.sections=secs.join(" ");return JSON.stringify(o);})()
'@
$pi=0
foreach($j in @(
 @{u='file:///../release/index.html'; w=1280; mob=$false; tag='index_1280'},
 @{u='file:///../release/index.html'; w=1920; mob=$false; tag='index_1920'},
 @{u='file:///../release/index.html'; w=375;  mob=$true;  tag='index_375'},
 @{u='file:///../release/check.html';  w=1280; mob=$false; tag='check_1280'},
 @{u='file:///../release/check.html';  w=1920; mob=$false; tag='check_1920'},
 @{u='file:///../release/dedupe.html'; w=1280; mob=$false; tag='dedupe_1280'},
 @{u='file:///../release/dedupe.html'; w=1920; mob=$false; tag='dedupe_1920'},
 @{u='file:///../release/trust.html';  w=1280; mob=$false; tag='trust_1280'},
 @{u='file:///../release/trust.html';  w=1920; mob=$false; tag='trust_1920'}
)){
  $pi++; $port=9880+$pi; $udd="a temp working dir"
  $proc=Start-Process -FilePath $edge -ArgumentList @('--headless=new','--disable-gpu','--no-first-run','--hide-scrollbars',"--remote-debugging-port=$port","--user-data-dir=$udd",'--window-size=1280,900','about:blank') -PassThru
  try{
    $up=$false;for($i=0;$i -lt 20;$i++){Start-Sleep -Milliseconds 500;try{Invoke-RestMethod "http://127.0.0.1:$port/json/version" -TimeoutSec 3|Out-Null;$up=$true;break}catch{}}
    if(-not $up){throw 'no devtools'}
    $tab=Invoke-RestMethod "http://127.0.0.1:$port/json/new?about:blank" -Method Put -TimeoutSec 10
    $ws=[Net.WebSockets.ClientWebSocket]::new();$cc=[Threading.CancellationTokenSource]::new(10000)
    $ws.ConnectAsync([Uri]$tab.webSocketDebuggerUrl,$cc.Token).Wait();$id=1
    [void](Invoke-Ws $ws ([ref]$id) 'Page.enable' $null)
    [void](Invoke-Ws $ws ([ref]$id) 'Emulation.setDeviceMetricsOverride' @{width=$j.w;height=900;deviceScaleFactor=1;mobile=$j.mob})
    [void](Invoke-Ws $ws ([ref]$id) 'Page.navigate' @{url=$j.u})
    Start-Sleep -Milliseconds 2600
    $m=Invoke-Ws $ws ([ref]$id) 'Runtime.evaluate' @{expression=$metrics;returnByValue=$true}
    $mv = $m.result.result.value | ConvertFrom-Json
    Write-Output ($j.tag+' | metrics '+$m.result.result.value)
    $H=[int]$mv.h; if($H -lt 900){$H=900}
    $y=0; $ti=0; $th=1050
    while($y -lt $H){
      $ch=[math]::Min($th, $H-$y); if($ch -lt 60){break}
      $shot=Invoke-Ws $ws ([ref]$id) 'Page.captureScreenshot' @{format='png';captureBeyondViewport=$true;clip=@{x=0;y=$y;width=$j.w;height=$ch;scale=1}}
      $data=$shot.result.data
      if($data){ $bytes=[Convert]::FromBase64String($data); [IO.File]::WriteAllBytes("$d1\$($j.tag)`_s$ti`_y$y.png",$bytes); [IO.File]::WriteAllBytes("$d2\$($j.tag)`_s$ti`_y$y.png",$bytes); Write-Output ('  seg '+$ti+' y='+$y+' h='+$ch+' bytes='+$bytes.Length) }
      else { Write-Output ('  seg '+$ti+' y='+$y+' EMPTY-RESPONSE') }
      $y+=$th; $ti++
    }
    $ws.Dispose()
  }catch{Write-Output ("ERR "+$j.tag+": $_")}finally{
    Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
    Get-CimInstance Win32_Process -Filter "Name='msedge.exe'" | Where-Object { $_.CommandLine -like "*cdpaud$pi*" } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
  }
}
Write-Output 'AUDIT-SHOTS DONE'

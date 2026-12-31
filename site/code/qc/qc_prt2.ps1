$ErrorActionPreference='Continue'
$edge="the local browser binary"
function Invoke-Ws($ws,[ref]$id,$method,$params){
  $thisId=$id.Value;$id.Value++
  $msg=@{id=$thisId;method=$method};if($params){$msg.params=$params}
  $bytes=[Text.Encoding]::UTF8.GetBytes(($msg|ConvertTo-Json -Depth 14 -Compress))
  $ct=[ArraySegment[byte]]::new($bytes);$sc=[Threading.CancellationTokenSource]::new(8000)
  try{$ws.SendAsync($ct,[Net.WebSockets.WebSocketMessageType]::Text,$true,$sc.Token).Wait()}catch{return $null}
  $buf=[byte[]]::new(80MB);$seg=[ArraySegment[byte]]::new($buf);$sb=[Text.StringBuilder]::new()
  for($t=0;$t -lt 30;$t++){
    $rc=[Threading.CancellationTokenSource]::new(20000)
    try{$task=$ws.ReceiveAsync($seg,$rc.Token);if(-not $task.Wait(20000)){continue};$res=$task.Result}catch{continue}
    if($res.MessageType.ToString() -ne 'Text'){continue}
    [void]$sb.Append([Text.Encoding]::UTF8.GetString($buf,0,$res.Count))
    if(-not $res.EndOfMessage){continue}
    $txt=$sb.ToString();[void]$sb.Clear()
    try{$obj=ConvertFrom-Json $txt}catch{continue}
    if($obj.id -eq $thisId){return $obj}
  }
  return $null
}
$expr='var t=document.querySelector("main table");var m=document.querySelector(".wrap");var r=t.getBoundingClientRect();var rm=m.getBoundingClientRect();JSON.stringify({vw:innerWidth,tableW:Math.round(r.width),wrapW:Math.round(rm.width),wrapLeft:Math.round(rm.left),wrapRight:Math.round(innerWidth-rm.right),tableLeft:Math.round(r.left),ratio_table_wrap:Math.round(r.width/rm.width*100)/100});'
$port=9966;$udd="a temp working dir"
$proc=Start-Process -FilePath $edge -ArgumentList @('--headless=new','--disable-gpu','--no-first-run','--hide-scrollbars',"--remote-debugging-port=$port","--user-data-dir=$udd",'--window-size=1280,1050','about:blank') -PassThru
try{
  $up=$false;for($i=0;$i -lt 20;$i++){Start-Sleep -Milliseconds 500;try{Invoke-RestMethod "http://127.0.0.1:$port/json/version" -TimeoutSec 3|Out-Null;$up=$true;break}catch{}}
  $tab=Invoke-RestMethod "http://127.0.0.1:$port/json/new?about:blank" -Method Put -TimeoutSec 10
  $ws=[Net.WebSockets.ClientWebSocket]::new();$cc=[Threading.CancellationTokenSource]::new(10000)
  $ws.ConnectAsync([Uri]$tab.webSocketDebuggerUrl,$cc.Token).Wait();$id=1
  [void](Invoke-Ws $ws ([ref]$id) 'Page.enable' $null)
  [void](Invoke-Ws $ws ([ref]$id) 'Emulation.setDeviceMetricsOverride' @{width=1280;height=3600;deviceScaleFactor=1;mobile=$false})
  [void](Invoke-Ws $ws ([ref]$id) 'Emulation.setEmulatedMedia' @{media='print'})
  [void](Invoke-Ws $ws ([ref]$id) 'Page.navigate' @{url='file:///../release/lists/hsk-3-2025.html'})
  Start-Sleep -Milliseconds 2200
  $m=Invoke-Ws $ws ([ref]$id) 'Runtime.evaluate' @{expression=$expr;returnByValue=$true}
  Write-Output ('MEASURE: '+$m.result.result.value)
  $shot=Invoke-Ws $ws ([ref]$id) 'Page.captureScreenshot' @{format='jpeg';quality=85}
  if(-not $shot){Write-Output 'SHOT=NULL'}elseif($shot.error){Write-Output ('SHOT-ERR: '+($shot.error|ConvertTo-Json -Compress))}
  if($shot.result.data){
    $b=[Convert]::FromBase64String($shot.result.data)
    [IO.File]::WriteAllBytes('(repo root)docs\samples\siteaudit-20261218\b2\hsk3_printmedia_fullpage.png',$b)
    [IO.File]::WriteAllBytes('a working output dir',$b)
    Write-Output ('SAVED bytes='+$b.Length)
  }
  $ws.Dispose()
}catch{Write-Output ("ERR: "+$_)}finally{
  Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
  Get-CimInstance Win32_Process -Filter "Name='msedge.exe'" | Where-Object { $_.CommandLine -like '*cdpprt2*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
}

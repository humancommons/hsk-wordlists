$ErrorActionPreference='Stop'
$edge="the local browser binary"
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
$expr='var hs=[].slice.call(document.querySelectorAll("h2"));var h=null;for(var i=0;i<hs.length;i++){if(hs[i].textContent.indexOf("SQLite: three queries")>=0){h=hs[i];break}}if(!h)throw new Error("card not found");var card=h.closest(".card");card.scrollIntoView({block:"start"});window.scrollBy(0,-20);JSON.stringify({found:true});'
$port=9961;$udd="a temp working dir"
$proc=Start-Process -FilePath $edge -ArgumentList @('--headless=new','--disable-gpu','--no-first-run','--hide-scrollbars',"--remote-debugging-port=$port","--user-data-dir=$udd",'--window-size=1280,1050','about:blank') -PassThru
try{
  $up=$false;for($i=0;$i -lt 20;$i++){Start-Sleep -Milliseconds 500;try{Invoke-RestMethod "http://127.0.0.1:$port/json/version" -TimeoutSec 3|Out-Null;$up=$true;break}catch{}}
  if(-not $up){throw 'no devtools'}
  $tab=Invoke-RestMethod "http://127.0.0.1:$port/json/new?about:blank" -Method Put -TimeoutSec 10
  $ws=[Net.WebSockets.ClientWebSocket]::new();$cc=[Threading.CancellationTokenSource]::new(10000)
  $ws.ConnectAsync([Uri]$tab.webSocketDebuggerUrl,$cc.Token).Wait();$id=1
  [void](Invoke-Ws $ws ([ref]$id) 'Page.enable' $null)
  [void](Invoke-Ws $ws ([ref]$id) 'Emulation.setDeviceMetricsOverride' @{width=1280;height=1050;deviceScaleFactor=1;mobile=$false})
  [void](Invoke-Ws $ws ([ref]$id) 'Page.navigate' @{url='file:///../release/trust.html'})
  Start-Sleep -Milliseconds 2500
  $r=Invoke-Ws $ws ([ref]$id) 'Runtime.evaluate' @{expression=$expr;returnByValue=$true}
  Write-Output ('SCROLL: '+$r.result.result.value)
  Start-Sleep -Milliseconds 400
  $shot=Invoke-Ws $ws ([ref]$id) 'Page.captureScreenshot' @{format='png'}
  if($shot.result.data){
    $b=[Convert]::FromBase64String($shot.result.data)
    [IO.File]::WriteAllBytes('(repo root)docs\samples\siteaudit-20261218\b2\trust_sqlcard_1280.png',$b)
    [IO.File]::WriteAllBytes('a working output dir',$b)
    Write-Output 'SHOT-SAVED'
  }
  $ws.Dispose()
}finally{
  Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
  Get-CimInstance Win32_Process -Filter "Name='msedge.exe'" | Where-Object { $_.CommandLine -like '*cdpsql*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
}

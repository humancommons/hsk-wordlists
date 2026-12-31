$ErrorActionPreference='Continue'
$edge="the local browser binary"
$taskFile="a temp working dir"
$outDir="a working output dir"
$dlDir="a temp working dir"
New-Item -ItemType Directory -Path $outDir,$dlDir -Force | Out-Null
function Invoke-Ws($ws,[ref]$id,$method,$params){
  $thisId=$id.Value;$id.Value++
  $msg=@{id=$thisId;method=$method};if($params){$msg.params=$params}
  $bytes=[Text.Encoding]::UTF8.GetBytes(($msg|ConvertTo-Json -Depth 14 -Compress))
  $ct=[ArraySegment[byte]]::new($bytes);$sc=[Threading.CancellationTokenSource]::new(8000)
  try{$ws.SendAsync($ct,[Net.WebSockets.WebSocketMessageType]::Text,$true,$sc.Token).Wait()}catch{return $null}
  $buf=[byte[]]::new(30MB);$seg=[ArraySegment[byte]]::new($buf);$sb=[Text.StringBuilder]::new()
  for($t=0;$t -lt 30;$t++){
    $rc=[Threading.CancellationTokenSource]::new(9000)
    try{$task=$ws.ReceiveAsync($seg,$rc.Token);if(-not $task.Wait(9000)){continue};$res=$task.Result}catch{continue}
    if($res.MessageType.ToString() -ne 'Text'){continue}
    [void]$sb.Append([Text.Encoding]::UTF8.GetString($buf,0,$res.Count))
    if(-not $res.EndOfMessage){continue}
    $txt=$sb.ToString();[void]$sb.Clear()
    try{$obj=ConvertFrom-Json $txt}catch{continue}
    if($obj.id -eq $thisId){return $obj}
    if($obj.method -eq 'Page.downloadWillBegin'){ Write-Output ("DL-BEGIN: "+$obj.params.url.Substring([Math]::Max(0,$obj.params.url.Length-40))) }
  }
  return $null
}
$jobs=Get-Content $taskFile -Raw -Encoding UTF8 | ConvertFrom-Json
$port=9971;$udd="a temp working dir"
$proc=Start-Process -FilePath $edge -ArgumentList @('--headless=new','--disable-gpu','--no-first-run','--hide-scrollbars',"--remote-debugging-port=$port","--user-data-dir=$udd",'--window-size=1280,1050','about:blank') -PassThru
try{
  $up=$false;for($i=0;$i -lt 20;$i++){Start-Sleep -Milliseconds 500;try{Invoke-RestMethod "http://127.0.0.1:$port/json/version" -TimeoutSec 3|Out-Null;$up=$true;break}catch{}}
  if(-not $up){throw 'no devtools'}
  $tab=Invoke-RestMethod "http://127.0.0.1:$port/json/new?about:blank" -Method Put -TimeoutSec 10
  $ws=[Net.WebSockets.ClientWebSocket]::new();$cc=[Threading.CancellationTokenSource]::new(10000)
  $ws.ConnectAsync([Uri]$tab.webSocketDebuggerUrl,$cc.Token).Wait();$id=1
  [void](Invoke-Ws $ws ([ref]$id) 'Page.enable' $null)
  [void](Invoke-Ws $ws ([ref]$id) 'Page.setDownloadBehavior' @{behavior='allow';downloadPath=$dlDir})
  [void](Invoke-Ws $ws ([ref]$id) 'Emulation.setDeviceMetricsOverride' @{width=1280;height=1050;deviceScaleFactor=1;mobile=$false})
  foreach($job in $jobs){
    foreach($st in $job.steps){
      if($st.g){ [void](Invoke-Ws $ws ([ref]$id) 'Page.navigate' @{url=$st.g}); Start-Sleep -Milliseconds 1600 }
      if($st.j){ $r=Invoke-Ws $ws ([ref]$id) 'Runtime.evaluate' @{expression=$st.j;returnByValue=$true}
        if($r.error){ Write-Output ("JS-ERR "+$job.tag+" "+$st.sh+": "+$r.error.message) }
        elseif($r.result.exceptionDetails){ Write-Output ("JS-THROW "+$job.tag+" "+$st.sh) }
        if($st.jret -and $r.result.result.value){ Write-Output ("PROBE "+$job.tag+" "+$st.sh+": "+$r.result.result.value) }
        Start-Sleep -Milliseconds 450 }
      if($st.sh){ $shot=Invoke-Ws $ws ([ref]$id) 'Page.captureScreenshot' @{format='png'}
        if($shot.result.data){ [IO.File]::WriteAllBytes("$outDir\"+$st.sh+".png",[Convert]::FromBase64String($shot.result.data)) }
        else { Write-Output ("SHOT-FAIL "+$st.sh) } }
    }
  }
  $ws.Dispose()
  Write-Output 'ROLEPLAY-DONE'
}finally{
  Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
  Get-CimInstance Win32_Process -Filter "Name='msedge.exe'" | Where-Object { $_.CommandLine -like '*cdprole*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
}

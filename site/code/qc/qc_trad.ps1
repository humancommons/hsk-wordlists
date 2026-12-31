$ErrorActionPreference="Stop"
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
    if($res.MessageType.ToString() -ne "Text"){continue}
    [void]$sb.Append([Text.Encoding]::UTF8.GetString($buf,0,$res.Count))
    if(-not $res.EndOfMessage){continue}
    $txt=$sb.ToString();[void]$sb.Clear()
    try{$obj=ConvertFrom-Json $txt}catch{continue}
    if($obj.id -eq $thisId){return $obj}
  }
  return $null
}
$mai=[char]0x57CB
$expr="var ch=String.fromCharCode(0x57CB);var trs=[].slice.call(document.querySelectorAll('tbody tr'));var tr=null;for(var i=0;i<trs.length;i++){if(trs[i].cells[0].textContent.indexOf(ch)>=0){tr=trs[i];break}}if(!tr)throw new Error('row not found');tr.scrollIntoView({block:'center'});var dash=(function(){var n=0,es=document.querySelectorAll('tbody .sylt');for(var j=0;j<es.length;j++){if(es[j].textContent===String.fromCharCode(0x2014))n++}return n})();JSON.stringify({row:tr.innerText.replace(/\n/g,' | '),syltDashInTable:dash});"
$pi=0
foreach($cfg in @(@{w=1280;mob=$false;tag="tradfix_1280"},@{w=375;mob=$true;tag="tradfix_375"})){
  $pi++; $port=9950+$pi; $udd="a temp working dir"
  $proc=Start-Process -FilePath $edge -ArgumentList @("--headless=new","--disable-gpu","--no-first-run","--hide-scrollbars","--remote-debugging-port=$port","--user-data-dir=$udd","--window-size=$($cfg.w),900","about:blank") -PassThru
  try{
    $up=$false;for($i=0;$i -lt 20;$i++){Start-Sleep -Milliseconds 500;try{Invoke-RestMethod "http://127.0.0.1:$port/json/version" -TimeoutSec 3|Out-Null;$up=$true;break}catch{}}
    if(-not $up){throw "no devtools"}
    $tab=Invoke-RestMethod "http://127.0.0.1:$port/json/new?about:blank" -Method Put -TimeoutSec 10
    $ws=[Net.WebSockets.ClientWebSocket]::new();$cc=[Threading.CancellationTokenSource]::new(10000)
    $ws.ConnectAsync([Uri]$tab.webSocketDebuggerUrl,$cc.Token).Wait();$id=1
    [void](Invoke-Ws $ws ([ref]$id) "Page.enable" $null)
    [void](Invoke-Ws $ws ([ref]$id) "Emulation.setDeviceMetricsOverride" @{width=$cfg.w;height=900;deviceScaleFactor=1;mobile=$cfg.mob})
    [void](Invoke-Ws $ws ([ref]$id) "Page.navigate" @{url="file:///../release/lists/hsk-7-9-2025-m.html"})
    Start-Sleep -Milliseconds 2500
    $r=Invoke-Ws $ws ([ref]$id) "Runtime.evaluate" @{expression=$expr;returnByValue=$true}
    Write-Output ($cfg.tag+" -> "+$r.result.result.value)
    $shot=Invoke-Ws $ws ([ref]$id) "Page.captureScreenshot" @{format="png"}
    if($shot.result.data){
      $b=[Convert]::FromBase64String($shot.result.data)
      [IO.File]::WriteAllBytes("a working output dir$($cfg.tag).png",$b)
      [IO.File]::WriteAllBytes("(repo root)docs\samples\siteaudit-20261218\b2\$($cfg.tag).png",$b)
    }
    $ws.Dispose()
  }finally{
    Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
    Get-CimInstance Win32_Process -Filter "Name='msedge.exe'" | Where-Object { $_.CommandLine -like "*cdptf_$pi*" } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
  }
}
Write-Output "TRADFIX-CAP DONE"

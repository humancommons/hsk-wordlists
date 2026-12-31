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
$expr=@'
(function(){var tr=document.querySelector("tbody tr:nth-child(2)");var odd=document.querySelector("tbody tr:nth-child(1)");
var cs=tr?getComputedStyle(tr).backgroundColor:"no-el";var co=odd?getComputedStyle(odd).backgroundColor:"no-el";
var r=tr?tr.getBoundingClientRect():null;var mw=matchMedia("(max-width:600px)").matches;
var rule="";for(var s=0;s<document.styleSheets.length;s++){try{var rs=document.styleSheets[s].cssRules;for(var i=0;i<rs.length;i++){if(String(rs[i].selectorText||"").indexOf("nth-child(even)")>=0){rule+=rs[i].selectorText+"{"+rs[i].style.cssText+"} ";}}}catch(e){}}
return JSON.stringify({evenBg:cs,oddBg:co,evenRect:r?[Math.round(r.x),Math.round(r.y),Math.round(r.width),Math.round(r.height)]:null,mq600:mw,ruleFound:rule.slice(0,200),vw:innerWidth});})()
'@
$port=9941;$udd="a temp working dir"
$proc=Start-Process -FilePath $edge -ArgumentList @('--headless=new','--disable-gpu','--no-first-run',"--remote-debugging-port=$port","--user-data-dir=$udd",'--window-size=375,812','about:blank') -PassThru
try{
 $up=$false;for($i=0;$i -lt 20;$i++){Start-Sleep -Milliseconds 500;try{Invoke-RestMethod "http://127.0.0.1:$port/json/version" -TimeoutSec 3|Out-Null;$up=$true;break}catch{}}
 if(-not $up){throw 'no devtools'}
 $tab=Invoke-RestMethod "http://127.0.0.1:$port/json/new?about:blank" -Method Put -TimeoutSec 10
 $ws=[Net.WebSockets.ClientWebSocket]::new();$cc=[Threading.CancellationTokenSource]::new(10000)
 $ws.ConnectAsync([Uri]$tab.webSocketDebuggerUrl,$cc.Token).Wait();$id=1
 [void](Invoke-Ws $ws ([ref]$id) 'Page.enable' $null)
 [void](Invoke-Ws $ws ([ref]$id) 'Emulation.setDeviceMetricsOverride' @{width=375;height=812;deviceScaleFactor=2;mobile=$true})
 [void](Invoke-Ws $ws ([ref]$id) 'Page.navigate' @{url='file:///../release/lists/hsk-2-2025.html'})
 Start-Sleep -Milliseconds 2500
 $m=Invoke-Ws $ws ([ref]$id) 'Runtime.evaluate' @{expression=$expr;returnByValue=$true}
 Write-Output ('ZEBRA375: '+$m.result.result.value)
 $ws.Dispose()
}finally{
 Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
 Get-CimInstance Win32_Process -Filter "Name='msedge.exe'" | Where-Object { $_.CommandLine -like '*cdpzebra*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
}

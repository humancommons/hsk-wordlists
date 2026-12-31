# /check 边框层数 DOM 举证
$ErrorActionPreference='Stop'
$edge="the local browser binary"
$U='file:///../release/check.html'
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
$probe=@'
(function(){var out=[];var all=document.querySelectorAll("body *");
for(var i=0;i<all.length;i++){var el=all[i];var cs=getComputedStyle(el);
 var sides=[cs.borderTopStyle,cs.borderRightStyle,cs.borderBottomStyle,cs.borderLeftStyle];
 var dashed=sides.indexOf("dashed")>=0;
 var ol=cs.outlineStyle; var hasOl=(ol && ol!=="none" && parseFloat(cs.outlineWidth)>0);
 var doubleB=(parseFloat(cs.borderTopWidth)>0 && el.tagName==="LABEL");
 if(dashed||hasOl||doubleB){var r=el.getBoundingClientRect();out.push({tag:el.tagName,id:el.id||"",cls:String(el.className).slice(0,24),dashed:dashed,bs:sides.join(","),bw:cs.borderTopWidth+"|"+cs.borderBottomWidth,ol:ol+" "+cs.outlineWidth,rect:[Math.round(r.x),Math.round(r.y+scrollY),Math.round(r.width),Math.round(r.height)]});}}
 var drop=document.getElementById("drop");var chain=[];for(var n=drop;n&&n.tagName!=="BODY";n=n.parentElement){var c=getComputedStyle(n);chain.push(n.tagName+"."+(n.id||String(n.className).split(" ")[0])+":"+c.borderTopStyle+" "+c.borderTopWidth);}
 return JSON.stringify({offenders:out,parentChain:chain,active:document.activeElement?String(document.activeElement.tagName)+"#"+String(document.activeElement.id):"none"});})()
'@
$port=9911;$udd="a temp working dir"
$proc=Start-Process -FilePath $edge -ArgumentList @('--headless=new','--disable-gpu','--no-first-run',"--remote-debugging-port=$port","--user-data-dir=$udd",'--window-size=1280,900','about:blank') -PassThru
try{
 $up=$false;for($i=0;$i -lt 20;$i++){Start-Sleep -Milliseconds 500;try{Invoke-RestMethod "http://127.0.0.1:$port/json/version" -TimeoutSec 3|Out-Null;$up=$true;break}catch{}}
 if(-not $up){throw 'no devtools'}
 $tab=Invoke-RestMethod "http://127.0.0.1:$port/json/new?about:blank" -Method Put -TimeoutSec 10
 $ws=[Net.WebSockets.ClientWebSocket]::new();$cc=[Threading.CancellationTokenSource]::new(10000)
 $ws.ConnectAsync([Uri]$tab.webSocketDebuggerUrl,$cc.Token).Wait();$id=1
 [void](Invoke-Ws $ws ([ref]$id) 'Page.enable' $null)
 [void](Invoke-Ws $ws ([ref]$id) 'Emulation.setDeviceMetricsOverride' @{width=1280;height=900;deviceScaleFactor=1;mobile=$false})
 [void](Invoke-Ws $ws ([ref]$id) 'Page.navigate' @{url=$U})
 Start-Sleep -Milliseconds 2500
 $m=Invoke-Ws $ws ([ref]$id) 'Runtime.evaluate' @{expression=$probe;returnByValue=$true}
 Write-Output ('PROBE: '+$m.result.result.value)
 $ws.Dispose()
}finally{
 Stop-Process -Id $proc.Id -Force -ErrorAction SilentlyContinue
 Get-CimInstance Win32_Process -Filter "Name='msedge.exe'" | Where-Object { $_.CommandLine -like '*cdpprobe*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
}

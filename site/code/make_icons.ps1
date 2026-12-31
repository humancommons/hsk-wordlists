Add-Type -AssemblyName System.Drawing
$out = '(repo root)release'
function MakeMaster([int]$size, [bool]$fullBleed) {
  $bmp = New-Object System.Drawing.Bitmap $size,$size
  $g = [System.Drawing.Graphics]::FromImage($bmp)
  $g.SmoothingMode = [System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
  $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
  $g.PixelOffsetMode = [System.Drawing.Drawing2D.PixelOffsetMode]::HighQuality
  $s = $size / 512.0
  $navy = [System.Drawing.Color]::FromArgb(26,90,122)
  if ($fullBleed) {
    $g.Clear($navy)
  } else {
    $g.Clear([System.Drawing.Color]::Transparent)
    $path = New-Object System.Drawing.Drawing2D.GraphicsPath
    $r = 104 * $s
    $path.AddArc(0,0,$r,$r,180,90); $path.AddArc($size-$r,0,$r,$r,270,90)
    $path.AddArc($size-$r,$size-$r,$r,$r,0,90); $path.AddArc(0,$size-$r,$r,$r,90,90)
    $path.CloseFigure()
    $br = New-Object System.Drawing.SolidBrush $navy
    $g.FillPath($br,$path); $br.Dispose(); $path.Dispose()
  }
  $white = [System.Drawing.Color]::White
  $pen = New-Object System.Drawing.Pen $white, (46*$s)
  $pen.StartCap=[System.Drawing.Drawing2D.LineCap]::Round; $pen.EndCap=[System.Drawing.Drawing2D.LineCap]::Round
  $pen.LineJoin=[System.Drawing.Drawing2D.LineJoin]::Round
  $g.DrawLines($pen, @([System.Drawing.PointF]::new(128*$s,264*$s),[System.Drawing.PointF]::new(196*$s,336*$s),[System.Drawing.PointF]::new(388*$s,150*$s)))
  $pen.Dispose()
  $wb = New-Object System.Drawing.SolidBrush $white
  foreach ($rr in @( @(300,352,110,34,1.0), @(150,352,110,34,0.55) )) {
    $bp = New-Object System.Drawing.Drawing2D.GraphicsPath
    $x=$rr[0]*$s; $y=$rr[1]*$s; $w=$rr[2]*$s; $h=$rr[3]*$s; $rad=$rr[4]*$s
    $bp.AddArc($x,$y,$rad,$rad,180,90); $bp.AddArc($x+$w-$rad,$y,$rad,$rad,270,90)
    $bp.AddArc($x+$w-$rad,$y+$h-$rad,$rad,$rad,0,90); $bp.AddArc($x,$y+$h-$rad,$rad,$rad,90,90)
    $bp.CloseFigure()
    $br2 = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb([int](255*$rr[4]),255,255,255))
    $g.FillPath($br2,$bp); $br2.Dispose(); $bp.Dispose()
  }
  $wb.Dispose()
  $g.Dispose()
  return $bmp
}
# favicon PNGs
foreach ($sz in 16,32) { $b = MakeMaster $sz $false; $b.Save("$out\favicon-$sz.png",[System.Drawing.Imaging.ImageFormat]::Png); $b.Dispose() }
# apple-touch-icon 180 (full bleed)
$b = MakeMaster 180 $true; $b.Save("$out\apple-touch-icon.png",[System.Drawing.Imaging.ImageFormat]::Png); $b.Dispose()

# ---- Build favicon.ico (PNG-in-ICO, 16 + 32) — explicit byte concat ----
$p16 = [System.IO.File]::ReadAllBytes("$out\favicon-16.png")
$p32 = [System.IO.File]::ReadAllBytes("$out\favicon-32.png")
if ($p16.Length -lt 8 -or $p32.Length -lt 8) { throw "PNG read failed: 16=$($p16.Length) 32=$($p32.Length)" }
if ($p16[0] -ne 0x89 -or $p16[1] -ne 0x50) { throw "PNG signature bad" }
$bytes = New-Object 'System.Collections.Generic.List[byte]'
function AB([byte[]]$a){ for($i=0;$i -lt $a.Length;$i++){ $bytes.Add($a[$i]) } }
function U16([int]$v){ AB ([BitConverter]::GetBytes([uint16]$v)) }
function U32([int]$v){ AB ([BitConverter]::GetBytes([uint32]$v)) }
# ICONDIR
U16 0; U16 1; U16 2
$dataStart = 6 + 16*2   # 38
# ICONDIRENTRY x2
AB @([byte]16,[byte]16,[byte]0,[byte]0); U16 1; U16 32; U32 $p16.Length; U32 $dataStart
AB @([byte]32,[byte]32,[byte]0,[byte]0); U16 1; U16 32; U32 $p32.Length; U32 ($dataStart + $p16.Length)
AB $p16; AB $p32
[System.IO.File]::WriteAllBytes("$out\favicon.ico", $bytes.ToArray())

# ---- og-image 1200x630 ----
$og = New-Object System.Drawing.Bitmap 1200,630
$g = [System.Drawing.Graphics]::FromImage($og)
$g.SmoothingMode=[System.Drawing.Drawing2D.SmoothingMode]::AntiAlias
$g.TextRenderingHint=[System.Drawing.Text.TextRenderingHint]::AntiAlias
$g.Clear([System.Drawing.Color]::FromArgb(250,250,250))
# navy panel left
$pp = New-Object System.Drawing.Drawing2D.GraphicsPath
$pr=28; $px=56; $py=56; $pw=360; $ph=518
$pp.AddArc($px,$py,$pr,$pr,180,90); $pp.AddArc($px+$pw-$pr,$py,$pr,$pr,270,90); $pp.AddArc($px+$pw-$pr,$py+$ph-$pr,$pr,$pr,0,90); $pp.AddArc($px,$py+$ph-$pr,$pr,$pr,90,90); $pp.CloseFigure()
$nb=New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(26,90,122)); $g.FillPath($nb,$pp); $nb.Dispose(); $pp.Dispose()
# icon inside panel (scaled)
$ic = MakeMaster 260 $false
$g.DrawImage($ic, ($px+50), ($py+130), 260, 260); $ic.Dispose()
# text
$f1 = New-Object System.Drawing.Font("Arial", 40, [System.Drawing.FontStyle]::Bold)
$f2 = New-Object System.Drawing.Font("Arial", 23, [System.Drawing.FontStyle]::Regular)
$f3 = New-Object System.Drawing.Font("Arial", 19, [System.Drawing.FontStyle]::Bold)
$fd = New-Object System.Drawing.Font("Arial", 21, [System.Drawing.FontStyle]::Bold)
$cDark = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(31,35,40))
$cMut  = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(87,96,106))
$cGrn  = New-Object System.Drawing.SolidBrush ([System.Drawing.Color]::FromArgb(47,125,91))
$tx = 470
$g.DrawString("HSK 3.0 word lists", $f1, $cDark, $tx, 186)
$g.DrawString("November 2025 exam syllabus", $f2, $cMut, $tx, 250)
$g.DrawString("CSV / JSON - source - SHA-256 - free to cite", $f3, $cGrn, $tx, 300)
$g.DrawString("www.hsklist.com", $fd, $cDark, $tx, 500)
$f1.Dispose();$f2.Dispose();$f3.Dispose();$fd.Dispose();$cDark.Dispose();$cMut.Dispose();$cGrn.Dispose()
$g.Dispose()
$og.Save("$out\og-image.png",[System.Drawing.Imaging.ImageFormat]::Png); $og.Dispose()

Write-Output "OK"
foreach($f in 'favicon-16.png','favicon-32.png','favicon.ico','apple-touch-icon.png','og-image.png'){ $i=Get-Item "$out\$f"; Write-Output ("  {0}  {1} bytes" -f $f,$i.Length) }

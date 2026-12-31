$ErrorActionPreference='Continue'
$php='php (from PATH)'
$gen='(repo root)code\build_free_lists.php'
$gate='(repo root)code\qc\hsk_gate.php'
$root='(repo root)release'
Write-Output "== [1/3] lint generator =="
& $php -l $gen
if($LASTEXITCODE -ne 0){ Write-Output 'LINT FAIL -> abort'; exit 1 }
Write-Output "== [2/3] build release (HSK_OUT cleared) =="
if(Test-Path Env:HSK_OUT){ Remove-Item Env:HSK_OUT }
$env:HSK_DB_PASS=[Environment]::GetEnvironmentVariable('HSK_DB_PASS','User')
& $php $gen 2> "$root\..\_bak\build_gate.last.err"
if($LASTEXITCODE -ne 0){ Write-Output 'BUILD FAIL -> abort'; exit 1 }
Write-Output "== [3/5] markdown twins (tagged==generated self-proof) =="
& node '(repo root)code\tools\build_md.js' $root
if($LASTEXITCODE -ne 0){ Write-Output 'MD-TWIN FAIL -> abort'; exit 1 }
Write-Output "== [3.5/6] apkg deep verify (true schema-11 era assertions) =="
& $php '(repo root)code\qc\hsklist_apkg_verify.php' "$root\files\hsklist-anki-2025.apkg" "$root\files\hsklist.sqlite"
if($LASTEXITCODE -ne 0){ Write-Output 'APKG-VERIFY FAIL -> abort'; exit 1 }
Write-Output "== [4/5] static gate =="
& $php $gate $root
Write-Output ("GATE_EXIT="+$LASTEXITCODE)
Write-Output "== [5/5] dir-form deadlink sweep (reconcile) =="
$dl='(repo root)code\qc\hsk_deadlink.php'
& $php $dl $root 'www.hsklist.com' 2>&1 | Select-String -Pattern 'PAGES=|DEAD:'

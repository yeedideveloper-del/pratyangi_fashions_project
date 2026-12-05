# -Quick: browser_layout_test with widths 360 390 1024 1440, signed in only. -DemoUi: run with DEMO_UI=true (the preview screens).
param([string[]]$Only = @(), [switch]$Quick, [switch]$DemoUi, [string]$Db = 'pratyangi_php_test')
# Throwaway MySQL only (127.0.0.1:3399, *_test database). Prints no secret. Steps: make sure MySQL + database + phase 1 tables exist,
# apply sql/003 to pratyangi_php_test, run the DB test scripts and print their exit codes.
. 'E:\Testing fashion store\flow-test\scripts\lib.ps1'
$ErrorActionPreference = 'Stop'
$project = 'E:\Testing fashion store\PHP_dev\storefront-php'
$db = $Db
$freeGb = [math]::Round((Get-PSDrive C).Free / 1GB, 1)
if ($freeGb -lt 20) { throw "STOP: C: has only $freeGb GB free (need 20 GB). Free up space first; nothing was run." }
# work folders and the Chrome profile live on E: (tests\lib\Tmp.php reads PF_TMP_DIR); TEMP/TMP too, so nothing a child process makes lands on C:
if (-not $env:PF_TMP_DIR) { $env:PF_TMP_DIR = 'E:\Testing fashion store\.tmp' }
New-Item -ItemType Directory -Force $env:PF_TMP_DIR | Out-Null
$oldTemp = @($env:TEMP, $env:TMP); $env:TEMP = $env:PF_TMP_DIR; $env:TMP = $env:PF_TMP_DIR
if ($MysqlPort -ne 3399) { throw 'refusing: port must be 3399' }
if ($db -notmatch '_test$') { throw 'refusing: database name must end in _test' }
if (-not (Test-FlowPort $MysqlPort)) { & 'E:\Testing fashion store\flow-test\scripts\setup-mysql.ps1' | Out-Null }
if (-not (Test-FlowPort $MysqlPort)) { throw 'MySQL on 3399 is not running' }
'MySQL 127.0.0.1:3399 listening'
Invoke-FlowMysql "CREATE DATABASE IF NOT EXISTS ``$db`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" | Out-Null
'tables before: ' + ((Invoke-FlowMysql 'SHOW TABLES' -Database $db -Raw) -join ', ')

$env:PF_TEST_DB_HOST = '127.0.0.1'; $env:PF_TEST_DB_PORT = '3399'; $env:PF_TEST_DB_NAME = $db
$env:PF_TEST_DB_USER = 'root'; $env:PF_TEST_DB_PASS = (Get-ErpConfigValue 'pass')
$env:PF_TEST_APPLY_SCHEMA = '1'; $env:PF_TEST_APPLY_OTP = '1'
if ($Quick) { $env:PF_LAYOUT_QUICK = '1' }
if ($DemoUi) { $env:PF_TEST_DEMO_UI = 'true' }
Set-Location $project
# TEST1: one run at a time (two runs share .tmp and sweep each other's work folders). The lock holds "PID`nstart time"; owner gone (or PID reused by a newer process) = stale.
$lock = Join-Path $env:PF_TMP_DIR 'run.lock'
try { $fs = [IO.File]::Open($lock, 'CreateNew', 'Write') } catch [IO.IOException] {
  $owner, $started = @(Get-Content $lock -ErrorAction SilentlyContinue)
  $proc = if ($owner -match '^\d+$') { Get-Process -Id ([int]$owner) -ErrorAction SilentlyContinue }
  if ($proc -and (-not $started -or $proc.StartTime.ToString('o') -eq $started)) { $env:TEMP = $oldTemp[0]; $env:TMP = $oldTemp[1]; throw "REFUSED: another test run is active (PID $owner, $lock). Nothing was run; wait for it to finish." }
  "STALE LOCK REMOVED (PID $owner, started $started, is not running)"
  Remove-Item $lock -Force
  $fs = [IO.File]::Open($lock, 'CreateNew', 'Write')
}
$w = New-Object IO.StreamWriter($fs); $w.Write("$PID`n$((Get-Process -Id $PID).StartTime.ToString('o'))"); $w.Dispose()
$env:PF_RUN_LOCK = $lock # the browser rig sees the run holds the lock
$failed = @()
try {
foreach ($t in $(if ($Only.Count) { $Only } else { @('db_otp_test', 'db_accounts_test', 'db_flow_test', 'db_address_test', 'db_order_test', 'db_event_mail_test') })) {
  "=== $t"
  # hard limit: browser 5 min, other non-db 2 min, db none; on timeout only this test's process tree (its PHP servers, fake SMS, Chrome) is killed
  $limit = if ($t -like 'browser_*') { 300 } elseif ($t -like 'db_*') { 0 } else { 120 }
  $so = Join-Path $env:PF_TMP_DIR "run_$t.out"; $se = Join-Path $env:PF_TMP_DIR "run_$t.err"
  $p = Start-Process $Php -ArgumentList "tests\$t.php" -WorkingDirectory $project -NoNewWindow -PassThru -RedirectStandardOutput $so -RedirectStandardError $se
  $null = $p.Handle # PS 5.1: keeps ExitCode readable
  $sw = [Diagnostics.Stopwatch]::StartNew(); $shown = 0; $timedOut = $false
  # the layout test's progress lines are shown as they come (the rest is filtered after the run)
  $live = { param($all) foreach ($l in @($all)[$shown..([math]::Max($shown, @($all).Count) - 1)]) { if ("$l" -match '^layout test:|^HANG|^TIMEOUT|^RETRY|findings=') { Write-Host ("$l" -replace [regex]::Escape($env:PF_TEST_DB_PASS), '<hidden>') } } }
  while (-not $p.WaitForExit(1000)) {
    $all = @(Get-Content $so -ErrorAction SilentlyContinue)
    if ($all.Count -gt $shown) { & $live $all; $shown = $all.Count }
    if ($limit -and $sw.Elapsed.TotalSeconds -gt $limit) { & taskkill /F /T /PID $p.Id 2>&1 | Out-Null; $timedOut = $true; $p.WaitForExit(10000) | Out-Null; break }
  }
  $out = @(Get-Content $so -ErrorAction SilentlyContinue)
  if ($out.Count -gt $shown) { & $live $out }
  $out += @(Get-Content $se -ErrorAction SilentlyContinue)
  $code = if ($timedOut) { 'TIMEOUT' } else { $p.ExitCode }
  if ($timedOut) { "FAIL $t : TIMEOUT after $limit s (its process tree killed)" }
  # RUNNER1: a test (not a ..\tools script) without its "PASS n / FAIL m" line crashed, whatever its exit code says
  $summary = @($out | Where-Object { $_ -match '^PASS \d+ / FAIL \d+$' })
  if ("$code" -eq '0' -and $t -notlike '..*' -and $summary.Count -eq 0) { $code = 'NO_SUMMARY' }
  if ("$code" -ne '0') { $failed += $t; "FAILED $t : exit=$code" }
  $out | Where-Object { $_ -match '^PASS \d+ / FAIL|FAIL|passed|^  ok|^\s+[A-Za-z\\]+Exception|Exception:|checks passed|^\s+- |Database:|applied|REFUSED|SKIP|^  ok' } | ForEach-Object { $_ -replace $env:PF_TEST_DB_PASS, '<hidden>' }
  "exit=$code"
}
'tables after: ' + ((Invoke-FlowMysql 'SHOW TABLES' -Database $db -Raw) -join ', ')
"failed: $(if ($failed.Count) { $failed -join ', ' } else { 'none' })"
} finally {
  # each PHP script kills its own server/Chrome by PID and deletes its work folder when it ends (Tmp.php); this only restores TEMP and sweeps what a killed script left
  $env:TEMP = $oldTemp[0]; $env:TMP = $oldTemp[1]
  # only the test rig's own leftovers (pf_* work folders, run_* output files): anything else in .tmp (documents the owner put there) is never touched
  Get-ChildItem $env:PF_TMP_DIR -Force -ErrorAction SilentlyContinue | Where-Object { $_.Name -match '^(pf_|run_)' } | Remove-Item -Recurse -Force -ErrorAction SilentlyContinue
  Remove-Item $lock -Force -ErrorAction SilentlyContinue; Remove-Item Env:\PF_RUN_LOCK -ErrorAction SilentlyContinue
}
foreach ($n in 'PF_TEST_DB_USER', 'PF_TEST_DB_PASS', 'PF_TEST_APPLY_SCHEMA', 'PF_TEST_APPLY_OTP', 'PF_LAYOUT_QUICK', 'PF_TEST_DEMO_UI') { Remove-Item "Env:\$n" -ErrorAction SilentlyContinue }
if ($failed.Count) { exit 1 } # RUNNER1: callers (build_deploy, CI) see the failure

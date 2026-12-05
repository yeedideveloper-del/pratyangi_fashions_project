# run from storefront-php:  .\tools\check.ps1
"== ports =="
foreach($p in 3399,8095,8100){ "{0}: {1}" -f $p, $(if(Get-NetTCPConnection -State Listen -LocalPort $p -ErrorAction SilentlyContinue){'UP'}else{'DOWN'}) }
"== syntax =="
$bad = Get-ChildItem app,public,tests,tools -Recurse -Filter *.php | ForEach-Object { $o = php -l $_.FullName 2>&1; if($LASTEXITCODE){$o} }
if($bad){$bad}else{'OK'}
"== tests (no database) =="
$res = Get-ChildItem tests -Filter *_test.php | Where-Object { $_.Name -notmatch '^(db_|http_smoke)' } | ForEach-Object { if ($_.Name -match '^(browser_|sf4_payments)') { '{0}: SKIP needs DB -> run_db' -f $_.Name; return }; $o = @(php $_.FullName 2>&1 | % { "$_" }); $ok = $LASTEXITCODE -eq 0 -and ($o -match '^PASS \d+ / FAIL 0$'); '{0}: {1}' -f $_.Name, $(if($ok){'PASS'}else{"FAILED (exit=$LASTEXITCODE)"}) } # RUNNER1: no summary line = crashed
$res
$nBad = @($res | Where-Object { $_ -match 'FAILED' }).Count + $(if ($bad) { 1 } else { 0 })
"== summary: PASS $(@($res | Where-Object { $_ -match ': PASS$' }).Count) / FAIL $(@($res | Where-Object { $_ -match 'FAILED' }).Count) / SKIP $(@($res | Where-Object { $_ -match 'SKIP' }).Count) tests; syntax $(if($bad){'FAILED'}else{'OK'}) =="
exit $(if ($nBad) { 1 } else { 0 })

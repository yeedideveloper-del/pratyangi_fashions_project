# Builds a numbered staging package:
#   dist\pratyangi-testing_vN.zip         the shop (upload it to /home2/pimfi131/pratyangi-testing/ and extract there)
#   dist\pratyangi-testing_vN_update.sql  only the migrations newer than version N-1 (safe to run once)
#   dist\pratyangi-testing_vN_NOTES.md    new config keys with their staging values, and the upload steps
# Refuses to overwrite any of the three. Version N-1 is read from dist\pratyangi-testing_v(N-1).zip (v1 = dist\pratyangi-testing.zip).
# The zip holds app\ (with the vendored mail library), public\ (the document root, plus public\version.txt made here), sql\, tools\server_check.php,
# the two settings templates, docs\DEPLOY_STAGING.md, and empty storage\logs\ and cache\ folders.
# Never contains: tests\, .claude\, CLAUDE.md, snapshots, logs, caches, config.local.php, any .env, keys, *.ps1. Prints no file content.
# Run from the project folder:  powershell -File tools\build_deploy.ps1 -Version 3 -FromVersion 2 -Summary "what changed"
# -OutDir is for trying the script out without touching dist\ (the previous version is still looked up in dist\).
param(
    [Parameter(Mandatory = $true)][int]$Version,
    [string]$Summary = '(no summary given)',
    [string]$OutDir = '',
    [switch]$Force, # p26: rebuild a version that already exists (its zips, update .sql and NOTES are replaced); the base stays vFromVersion
    [Parameter(Mandatory = $true)][int]$FromVersion # the version staging runs now; the update .sql and NOTES cover every migration newer than it
)
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
if ($Version -lt 2) { throw 'Version must be 2 or more (v1 is dist\pratyangi-testing.zip)' }
if ($OutDir -eq '') { $OutDir = Join-Path $root 'dist' }
New-Item -ItemType Directory -Force -Path $OutDir | Out-Null

$zipPath = Join-Path $OutDir "pratyangi-testing_v$Version.zip"
$sqlPath = Join-Path $OutDir "pratyangi-testing_v${Version}_update.sql"
$notesPath = Join-Path $OutDir "pratyangi-testing_v${Version}_NOTES.md"
# p26: the finished pair + SHA256 + the final-named .sql / NOTES; -Force replaces an earlier build of the same version
$stagingZip = Join-Path $OutDir "pratyangi-staging_v$Version.zip"; $liveZip = Join-Path $OutDir "pratyangi-live_v$Version.zip"; $shaPath = Join-Path $OutDir "v${Version}_SHA256.txt"
$finalSql = Join-Path $OutDir "pratyangi-v${Version}_update.sql"; $finalNotes = Join-Path $OutDir "pratyangi-v${Version}_NOTES.md"
foreach ($p in $zipPath, $sqlPath, $notesPath, $stagingZip, $liveZip, $shaPath, $finalSql, $finalNotes) { if (Test-Path $p) { if ($Force) { Remove-Item -LiteralPath $p -Force } else { throw "refusing to overwrite $p (pick a new -Version, or use -Force)" } } }

$prev = $FromVersion
if ($prev -lt 1 -or $prev -ge $Version) { throw '-FromVersion must be 1 or more and lower than -Version' }
$prevZip = Join-Path $root "dist/pratyangi-staging_v$prev.zip" # p26: the base is the previous staging / live pair (older builds: pratyangi-testing_vN.zip)
if (-not (Test-Path $prevZip)) { $prevZip = Join-Path $root "dist/pratyangi-testing_v$prev.zip" }
if (-not (Test-Path $prevZip) -and $prev -eq 1) { $prevZip = Join-Path $root 'dist/pratyangi-testing.zip' }
if (-not (Test-Path $prevZip)) { throw "the previous version is missing: $prevZip" }

$forbidden = '^public/assets/images/brand/gold-wordmark-(1200|480).png$|^public/assets/images/about/(hero|band|story|matters|journal-[123]).jpg$|^public/assets/hero/(Hero img 1.png|Device img 2.png|Vector 1.png|hero_yeedi_logo.png)$|(^|/)(tests|\.claude|snapshots|\.git|node_modules|dist|storage/logs/[^/]+|cache/[^/]+)(/|$)|(^|/)(CLAUDE\.md|Agents\.md|config\.local\.php|config\.dev\.php|error_log|version\.txt)$|\.(ps1|log|pem|key|env|zip|bak)$|(^|/)\.env'
$files = New-Object System.Collections.Generic.List[string]
foreach ($dir in 'app', 'public', 'sql') {
    Get-ChildItem -Path (Join-Path $root $dir) -Recurse -File -Force | ForEach-Object { $files.Add($_.FullName.Substring($root.Length + 1).Replace('\', '/')) }
}
foreach ($f in 'tools/server_check.php', 'tools/shipments_job.php', 'tools/recover_payments.php', 'tools/backup_db.php', 'tools/check_errors.php','config.example.php', 'config.staging.example.php', 'config.live.example.php') {
    if (-not (Test-Path (Join-Path $root $f))) { throw "missing file: $f" }
    $files.Add($f)
}
$files = $files | Where-Object { $_ -notmatch $forbidden } | Sort-Object

# every PHP file must at least parse (php -l prints nothing on success)
foreach ($f in $files | Where-Object { $_ -like '*.php' }) {
    $out = & php -l (Join-Path $root $f) 2>&1
    if ($LASTEXITCODE -ne 0) { throw "PHP syntax error in $f" }
}

$date = Get-Date -Format 'yyyy-MM-dd HH:mm'
$versionText = "v$Version`n$date`n$Summary`n"
$utf8 = New-Object System.Text.UTF8Encoding($false)
$zip = [System.IO.Compression.ZipFile]::Open($zipPath, 'Create')
try {
    foreach ($f in $files) {
        [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, (Join-Path $root $f), $f, 'Optimal')
    }
    # empty, writable-by-PHP folders: the server needs them to exist (their contents are never shipped)
    foreach ($keep in 'storage/logs/.keep', 'cache/.keep') { [void]$zip.CreateEntry($keep) }
    $entry = $zip.CreateEntry('public/version.txt')
    $writer = New-Object System.IO.StreamWriter($entry.Open(), $utf8)
    $writer.Write($versionText)
    $writer.Dispose()
} finally { $zip.Dispose() }

# check the zip itself: forward slashes, nothing forbidden, the files the server needs
$read = [System.IO.Compression.ZipFile]::OpenRead($zipPath)
try {
    $names = $read.Entries | ForEach-Object { $_.FullName }
} finally { $read.Dispose() }
$bad = $names | Where-Object { $_ -match $forbidden -and $_ -notmatch '^(storage/logs|cache)/\.keep$' -and $_ -ne 'public/version.txt' }
if ($bad) { throw ('forbidden files in the zip: ' + ($bad -join ', ')) }
foreach ($need in 'public/index.php', 'public/.htaccess', 'public/version.txt', 'app/bootstrap.php', 'sql/ALL_IN_ORDER.sql', 'tools/server_check.php', 'config.staging.example.php', 'config.live.example.php') {
    if ($names -notcontains $need) { throw "the zip lacks $need" }
}
# FONT1: every self-hosted font and both OFL licences ship
foreach ($need in @(Get-ChildItem (Join-Path $root 'public/assets/fonts') -File | ForEach-Object { "public/assets/fonts/$($_.Name)" }) + 'public/assets/fonts/OFL-Poppins.txt', 'public/assets/fonts/OFL-PlayfairDisplay.txt') {
    if ($names -notcontains $need) { throw "the zip lacks $need" }
}

# what the previous version already had
$old = [System.IO.Compression.ZipFile]::OpenRead($prevZip)
try {
    $oldSql = @($old.Entries | Where-Object { $_.FullName -match '^sql/\d+[a-z]?_.*\.sql$' } | ForEach-Object { $_.FullName.Substring(4) })
    $cfgEntry = $old.GetEntry('config.staging.example.php')
    $reader = New-Object System.IO.StreamReader($cfgEntry.Open())
    $oldConfig = $reader.ReadToEnd()
    $reader.Dispose()
} finally { $old.Dispose() }
$keyPattern = "(?m)^\s*'([A-Z0-9_]+)'\s*=>\s*(.+?),\s*(//.*)?$"
$oldKeys = @([regex]::Matches($oldConfig, $keyPattern) | ForEach-Object { $_.Groups[1].Value })

# migrations newer than the previous version
$newSql = @($files | Where-Object { $_ -match '^sql/\d+[a-z]?_.*\.sql$' } | ForEach-Object { $_.Substring(4) } | Where-Object { $oldSql -notcontains $_ })
$sql = New-Object System.Text.StringBuilder
[void]$sql.AppendLine("-- Pratyangi staging v$Version update: v$prev to v$Version (migrations newer than v$prev). Import once into the staging database (cPanel > phpMyAdmin > Import).")
[void]$sql.AppendLine("-- Every statement is CREATE TABLE IF NOT EXISTS or a guarded change, so a second run changes nothing.")
if ($newSql.Count -eq 0) {
    [void]$sql.AppendLine("-- v$prev already holds every migration in sql\ (up to $($oldSql | Sort-Object | Select-Object -Last 1)): there is nothing to run.")
    [void]$sql.AppendLine('SELECT 1;')
}
foreach ($n in $newSql) {
    [void]$sql.AppendLine('')
    [void]$sql.AppendLine("-- ===== $n =====")
    [void]$sql.AppendLine((Get-Content -Raw -Encoding UTF8 (Join-Path $root "sql/$n")))
}
[System.IO.File]::WriteAllText($sqlPath, $sql.ToString(), $utf8)

# new config keys (name and the value the staging template uses; secrets there are placeholders)
$cfgNow = Get-Content -Raw -Encoding UTF8 (Join-Path $root 'config.staging.example.php')
$rows = @([regex]::Matches($cfgNow, $keyPattern) | Where-Object { $oldKeys -notcontains $_.Groups[1].Value } | ForEach-Object { "| ``$($_.Groups[1].Value)`` | ``$($_.Groups[2].Value.Trim())`` |" })
$keysText = if ($rows.Count -eq 0) { "No new keys since v$prev." } else { "| Key | Staging value (secrets are placeholders) |`n|---|---|`n" + ($rows -join "`n") }
$sqlText = if ($newSql.Count -eq 0) { "No new migration since v$prev (v$prev already had: $($oldSql -join ', ')). Skip the import." } else { "Import ``pratyangi-testing_v${Version}_update.sql`` once. New files: $($newSql -join ', ')." }
$notes = @"
# Staging v$Version ($date)

$Summary

Files: ``pratyangi-testing_v$Version.zip``, ``pratyangi-testing_v${Version}_update.sql``, this file.
After the upload, ``/server-check?key=...`` shows ``version`` = v$Version.

## 1. Database (before the upload)

Database ``pimfi131_pftesting`` (cPanel > phpMyAdmin > select it > Import).
$sqlText

## 2. New settings in /home2/pimfi131/pratyangi-testing/config.local.php

$keysText

Add them to the existing file; never replace it.

## 3. Upload

1. Optional: set ``MAINTENANCE`` to ``true`` in ``/home2/pimfi131/pratyangi-testing/config.local.php`` (keep ``MAINTENANCE_ALLOW_IP`` as your own IP).
2. cPanel > File Manager > ``/home2/pimfi131/pratyangi-testing/`` > Upload ``pratyangi-testing_v$Version.zip`` > Extract here (overwrite). The zip has no ``config.local.php``, so yours stays.
3. ``MAINTENANCE`` back to ``false``. Delete the zip from the server.
4. Open ``https://test.pratyangi.com/server-check?key=<SERVER_CHECK_KEY>``: version v$Version, every row ok.
5. On that server-check page, check ``ext gd (picture resizing)`` and ``gd webp`` say ok (MultiPHP has no extension switch; if FAIL, ask BigRock support to enable GD for PHP 8.3 - pictures are then sent at full size until it is on).
6. ``storage/`` must be writable by PHP (``storage/img-cache`` holds the resized pictures): File Manager > storage > Permissions 755 (775 if PHP runs as another user).
7. cPanel > Directory Privacy: re-check that the password protection on the site folder is still on after the upload.
8. Check ``https://test.pratyangi.com/robots.txt`` (STAGING = Disallow: /) and ``https://www.test.pratyangi.com`` (301 to the bare host, if that name exists in DNS).

## 4. Razorpay webhook, recovery cron (payments)

1. **After any Directory Privacy re-save, check the block is still there:** File Manager > ``/home2/pimfi131/pratyangi-testing/public/.htaccess`` must still hold the lines between ``# ===== SF4b BEGIN`` and ``# ===== SF4b END`` (cPanel rewrites .htaccess files; if gone, re-upload ``public/.htaccess`` from the zip). Only ``POST /api/v1/payments/razorpay/webhook`` skips the password; every other URL still asks for it. Before going live without Directory Privacy, remove that block (``Require valid-user`` without a password set up gives a 500).
2. Webhook reachable test (from your own PC):
   ``curl -i -X POST https://test.pratyangi.com/api/v1/payments/razorpay/webhook -H "Content-Type: application/json" -H "X-Razorpay-Signature: bad" -d "{}"``
   Expect ``HTTP 400`` (bad signature: the app answered). ``401`` = Directory Privacy still blocks it (block missing). ``503`` = ``RAZORPAY_WEBHOOK_SECRET`` not set. Also ``curl -i https://test.pratyangi.com/`` must still say ``401``.
3. Razorpay Dashboard (Test mode) > Account & Settings > **Payment capture = Automatic** (this server never captures; an authorized-only payment just waits). Webhooks: URL above, events ``payment.captured``, ``order.paid``, ``payment.failed``, the same secret as ``RAZORPAY_WEBHOOK_SECRET``.
4. Find the PHP 8.3 command-line path: cPanel > Terminal (or SSH) > ``ls /opt/cpanel/ea-php83/root/usr/bin/php`` (usual path; also try ``/usr/local/bin/ea-php83``). Check it: ``/opt/cpanel/ea-php83/root/usr/bin/php -v`` must say ``PHP 8.3`` and ``cli``. Do not use plain ``php`` (may be another version) or ``php-cgi``.
5. First run by hand (writes to a log, not /dev/null): ``/opt/cpanel/ea-php83/root/usr/bin/php /home2/pimfi131/pratyangi-testing/tools/recover_payments.php >> /home2/pimfi131/pratyangi-testing/storage/logs/recover.log 2>&1`` then ``tail /home2/pimfi131/pratyangi-testing/storage/logs/recover.log``: counts, no error.
6. cPanel > Cron Jobs > every 5 minutes (``*/5 * * * *``):
   ``/opt/cpanel/ea-php83/root/usr/bin/php /home2/pimfi131/pratyangi-testing/tools/recover_payments.php >> /home2/pimfi131/pratyangi-testing/storage/logs/recover.log 2>&1``
7. A paid order that cannot be sent (late payment, sold out, amount mismatch) shows as ``PAID_NOT_FULFILLED`` and an ``[ALERT]`` email goes to ``SHOP_SUPPORT_EMAIL`` (info@): refund it by hand in the Razorpay Dashboard. Nothing is refunded automatically.
"@
[System.IO.File]::WriteAllText($notesPath, $notes, $utf8)

$kb = [math]::Round((Get-Item $zipPath).Length / 1KB)
"built $zipPath : $($names.Count) files, $kb KB; migrations: $(if ($newSql.Count) { $newSql -join ', ' } else { 'none new' }); new config keys: $($rows.Count)"

# build check: every page and email link/asset exists, and every asset is in this zip and served from it (fails the build otherwise)
$php = (Get-Command php).Source
$unpacked = Join-Path $(if ($env:PF_TMP_DIR) { $env:PF_TMP_DIR } else { 'E:\Testing fashion store\.tmp' }) ('pf_build_' + [guid]::NewGuid().ToString('N'))
[System.IO.Compression.ZipFile]::ExtractToDirectory($zipPath, $unpacked)
$crawl = @(& $php (Join-Path $root 'tests\links_crawl_test.php') $unpacked 2>&1 | % { "$_" })
$checkCode = $LASTEXITCODE
if ($checkCode -eq 0 -and -not ($crawl -match '^PASS \d+ / FAIL 0$')) { $checkCode = 'NO_SUMMARY' } # RUNNER1: a crashed check has no summary line
$crawl | Select-Object -Last 3
Remove-Item -Recurse -Force $unpacked
if ($checkCode -ne 0) { throw 'build check failed: a page links to something missing from the zip or not served (run: php tests\links_crawl_test.php <unpacked folder>)' }

# p26: the deliverables. Staging and live = this build with public/.htaccess of their OWN previous zip (vFromVersion) plus any rule block (a "# pNN ..." comment + <If>...</If>)
# that the repo's public/.htaccess has and the previous file lacks, put in front of the line that follows it in the repo file (or at the end). No manual zip patching.
function Get-ZipText($zipFile, $entryName) {
    $z = [System.IO.Compression.ZipFile]::OpenRead($zipFile)
    try { $r = New-Object System.IO.StreamReader($z.GetEntry($entryName).Open()); try { return $r.ReadToEnd() } finally { $r.Dispose() } } finally { $z.Dispose() }
}
function Merge-Htaccess([string]$prevText, [string]$repoText) {
    $eol = if ($prevText.Contains("`r`n")) { "`r`n" } else { "`n" }
    $prev = New-Object System.Collections.Generic.List[string]; $prev.AddRange([string[]]($prevText -split "\r?\n"))
    $repo = $repoText -split "\r?\n"
    for ($i = 0; $i -lt $repo.Count; $i++) {
        if ($repo[$i].Trim() -notmatch '^# p\d+' -or $i + 1 -ge $repo.Count -or $repo[$i + 1].Trim() -notmatch '^<If ') { continue }
        $end = $i + 1; while ($end -lt $repo.Count -and $repo[$end].Trim() -ne '</If>') { $end++ }
        if ($prevText.Contains($repo[$i].Trim())) { continue }
        $block = $repo[$i..$end]
        $anchor = if ($end + 1 -lt $repo.Count) { $repo[$end + 1].Trim() } else { '' }
        $at = -1; for ($j = 0; $j -lt $prev.Count; $j++) { if ($anchor -ne '' -and $prev[$j].Trim() -eq $anchor) { $at = $j; break } }
        if ($at -lt 0) { $at = $prev.Count; while ($at -gt 0 -and $prev[$at - 1].Trim() -eq '') { $at-- } }
        $prev.InsertRange($at, [string[]]$block)
    }
    # the /.well-known/ exemption (AutoSSL) must be in every build, whatever the previous zip had: first rule after RewriteEngine On
    $wk = 'RewriteRule ^\.well-known/ - [L]'
    if (-not $prev.Exists([Predicate[string]]{ param($l) $l.Trim() -eq $wk })) { $at = $prev.FindIndex([Predicate[string]]{ param($l) $l.Trim() -eq 'RewriteEngine On' }); if ($at -ge 0) { $prev.Insert($at + 1, '    ' + $wk) } }
    return ($prev -join $eol)
}
$repoHt = Get-Content -Raw -Encoding UTF8 (Join-Path $root 'public/.htaccess')
foreach ($pair in @(@('staging', $stagingZip), @('live', $liveZip))) {
    $prevEnvZip = Join-Path $root "dist/pratyangi-$($pair[0])_v$prev.zip"
    if (-not (Test-Path $prevEnvZip)) { throw "the previous $($pair[0]) zip is missing: $prevEnvZip" }
    $ht = Merge-Htaccess (Get-ZipText $prevEnvZip 'public/.htaccess') $repoHt
    Copy-Item -LiteralPath $zipPath -Destination $pair[1]
    $z = [System.IO.Compression.ZipFile]::Open($pair[1], 'Update')
    try {
        $z.GetEntry('public/.htaccess').Delete()
        $w = New-Object System.IO.StreamWriter($z.CreateEntry('public/.htaccess').Open(), (New-Object System.Text.UTF8Encoding($false)))
        try { $w.Write($ht) } finally { $w.Dispose() }
    } finally { $z.Dispose() }
    $zz = [System.IO.Compression.ZipFile]::OpenRead($pair[1])
    try { $vt = Get-ZipText $pair[1] 'public/version.txt'; if (($vt -split "\r?\n")[0] -ne "v$Version" -or $zz.Entries.Count -lt 100 -or @($zz.Entries | Where-Object { $_.FullName.Contains('\') }).Count) { throw "$($pair[1]) failed its check (version.txt first line v$Version, forward slashes)" } } finally { $zz.Dispose() }
}
Remove-Item -LiteralPath $zipPath -Force # the intermediate (the .htaccess of the repo) is not a deliverable
Move-Item -LiteralPath $sqlPath -Destination $finalSql; Move-Item -LiteralPath $notesPath -Destination $finalNotes
Set-Content -LiteralPath $shaPath -Encoding ASCII -Value @($stagingZip, $liveZip | ForEach-Object { (Get-FileHash $_ -Algorithm SHA256).Hash.ToLower() + '  ' + (Split-Path $_ -Leaf) })
"built $stagingZip and $liveZip ; update .sql: $finalSql ; SHA256: $shaPath"
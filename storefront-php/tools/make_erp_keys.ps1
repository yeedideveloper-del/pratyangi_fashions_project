# ERP1: makes the 3 ERP API keys (catalogue, order, status): 48 random letters and digits each, all different, from the OS crypto RNG.
# Writes them to E:\Testing fashion store\inputs\secrets\erp_keys.txt and prints only the file path, never a key.
# Refuses to overwrite an existing file (a key already in use on the server would be lost); delete it by hand to make new ones.
$ErrorActionPreference = 'Stop'
$dir = 'E:\Testing fashion store\inputs\secrets'
$file = Join-Path $dir 'erp_keys.txt'
if (Test-Path $file) { throw "refusing: $file already exists (keys may be in use). Nothing was written." }
New-Item -ItemType Directory -Force $dir | Out-Null
$chars = [char[]]'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789'
$rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
function New-Key {
    $out = New-Object System.Text.StringBuilder
    $b = New-Object byte[] 1
    while ($out.Length -lt 48) {
        $rng.GetBytes($b)
        if ($b[0] -lt 248) { [void]$out.Append($chars[$b[0] % 62]) } # 248 = 4 x 62: no bias
    }
    $out.ToString()
}
$keys = @{}
foreach ($name in 'catalogue', 'order', 'status') {
    do { $k = New-Key } while ($keys.Values -contains $k)
    $keys[$name] = $k
}
$text = @"
# ERP API keys (made $(Get-Date -Format 'yyyy-MM-dd HH:mm')). SECRET: never paste into chat, email or a document.
# ERP config.php 'api' => [ 'catalogue_key' => CATALOGUE, 'order_ingest_key' => ORDER, 'order_status_key' => STATUS ]
# Storefront config.local.php: ERP_CATALOG_KEY = CATALOGUE (staging and live); ERP_ORDER_KEY = ORDER (live only, never staging).
CATALOGUE=$($keys['catalogue'])
ORDER=$($keys['order'])
STATUS=$($keys['status'])
"@
[System.IO.File]::WriteAllText($file, $text, (New-Object System.Text.UTF8Encoding($false)))
"keys written to $file (3 keys, 48 characters each, all different)"

# Run locally in your own PowerShell terminal. Never pass secrets as command arguments.
$ErrorActionPreference = 'Stop'
$envPath = Join-Path (Split-Path $PSScriptRoot -Parent) '.env'
if (-not (Test-Path -LiteralPath $envPath)) { throw 'Existing application configuration is missing.' }
$original = [IO.File]::ReadAllText($envPath)
Write-Host 'First add http://127.0.0.1:8085/api/polar/callback to your Polar client redirect URLs.'
Write-Host 'Enter credentials from Polar Admin here, not in chat. Input is hidden.'
function Read-PrivateValue([string]$label) {
    $secure = Read-Host $label -AsSecureString
    $pointer = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure)
    try { return [Runtime.InteropServices.Marshal]::PtrToStringBSTR($pointer) }
    finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($pointer); $secure.Dispose() }
}
$clientId = Read-PrivateValue 'Client ID'
$clientSecret = Read-PrivateValue 'Client Secret'
if ([string]::IsNullOrWhiteSpace($clientId) -or [string]::IsNullOrWhiteSpace($clientSecret) -or $clientId -match '[:\s]' -or $clientSecret -match '\s' -or $clientId.Length -gt 200 -or $clientSecret.Length -gt 500) { throw 'Invalid credentials; configuration was not changed.' }
$keyMatch = [regex]::Match($original, '(?m)^POLAR_TOKEN_KEY=([^\r\n]+)')
if ($keyMatch.Success) {
    $tokenKey = $keyMatch.Groups[1].Value
    if ([Convert]::FromBase64String($tokenKey).Length -ne 32) { throw 'Existing encryption key invalid; inspect before changing it.' }
} else {
    $bytes = New-Object byte[] 32
    $random = [Security.Cryptography.RandomNumberGenerator]::Create()
    try { $random.GetBytes($bytes) } finally { $random.Dispose() }
    $tokenKey = [Convert]::ToBase64String($bytes)
}
$lines = $original -split '\r?\n' | Where-Object { $_ -notmatch '^POLAR_(ENABLED|CLIENT_ID|CLIENT_SECRET|TOKEN_KEY)=' }
$updated = ($lines -join "`r`n").TrimEnd() + "`r`nPOLAR_ENABLED=true`r`nPOLAR_CLIENT_ID=$clientId`r`nPOLAR_CLIENT_SECRET=$clientSecret`r`nPOLAR_TOKEN_KEY=$tokenKey`r`n"
if ([IO.File]::ReadAllText($envPath) -cne $original) { throw 'Configuration changed during entry; retry without overwriting it.' }
[IO.File]::WriteAllText($envPath, $updated, (New-Object Text.UTF8Encoding($false)))
$clientId = $clientSecret = $tokenKey = $updated = $original = $null
Write-Host 'Polar configuration saved privately. Existing encryption key preserved if present.'
Write-Host 'Open http://127.0.0.1:8085/polar-setup and sign in to the app first.'

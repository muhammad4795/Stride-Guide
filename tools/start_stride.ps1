param([switch]$NoBrowser)
$ErrorActionPreference='Stop'
$root=Split-Path -Parent $PSScriptRoot
$php='C:\xamp\php\php.exe'
$worker=Join-Path $root 'ml\deployment\flags_rf_v1'
$url='http://127.0.0.1:8085/'
function Test-StridePort([int]$Port) {
    return [Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners().Port -contains $Port
}
function Start-StrideComponent($Label,$Port,$Exe,$Arguments,$Folder,$Check) {
    Write-Host "Checking $Label on $Port ..."
    $child=$null
    if (!(Test-StridePort $Port)) {
        $child=Start-Process -FilePath $Exe -ArgumentList $Arguments -WorkingDirectory $Folder -WindowStyle Hidden -PassThru
    }
    $deadline=(Get-Date).AddSeconds(45)
    do {
        if ($child -and $child.HasExited) { throw "$Label exited during startup. Check its installation and port $Port." }
        if ((Test-StridePort $Port) -and (& $Check)) {
            Write-Host "  $Label ready" -ForegroundColor Green
            return
        }
        Start-Sleep -Milliseconds 600
    } while ((Get-Date) -lt $deadline)
    throw "$Label failed verification on port $Port. Check its configuration and any other service using that port."
}
$mutex=New-Object System.Threading.Mutex($false,'Local\StrideGuideStart')
$locked=$false
try {
    try { $locked=$mutex.WaitOne(0) } catch [System.Threading.AbandonedMutexException] { $locked=$true }
    if (!$locked) { Write-Host 'Stride Guide is already starting.'; exit 0 }
    Set-Location -LiteralPath $root
    Write-Host 'Stride Guide | Local startup' -ForegroundColor Cyan
    Start-StrideComponent 'MariaDB' 3308 'C:\xamp\mysql\bin\mysqld.exe' '--defaults-file=C:\xamp\mysql\bin\my.ini --standalone' 'C:\xamp' {
        & $php tools/stride_health.php db
        return $LASTEXITCODE -eq 0
    }
    Start-StrideComponent 'Random Forest' 8765 "$worker\.venv\Scripts\python.exe" '-I -B worker.py' $worker {
        & $php tools/stride_health.php rf
        return $LASTEXITCODE -eq 0
    }
    Start-StrideComponent 'Stride Guide website' 8085 $php 'tools/serve_private.php' $root {
        try {
            $homePage=Invoke-WebRequest $url -UseBasicParsing -TimeoutSec 4 -MaximumRedirection 0
            $api=Invoke-RestMethod "${url}api/auth/csrf" -TimeoutSec 4 -MaximumRedirection 0
            return $homePage.Content.Contains('Stride Guide') -and [bool]$api.data.csrf_token
        } catch {return $false}
    }
    Write-Host "Ready at $url"
    if (!$NoBrowser) { Start-Process -FilePath $url }
} catch {
    Write-Host $_.Exception.Message -ForegroundColor Red
    exit 1
} finally {
    if ($locked) { $mutex.ReleaseMutex() }
    $mutex.Dispose()
}

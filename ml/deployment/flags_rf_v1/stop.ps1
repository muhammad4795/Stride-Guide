# PowerShell 7 fallback when a terminal cannot deliver Ctrl+C.
$ErrorActionPreference = 'Stop'
function Get-WorkerListener {
    $lines = @(netstat.exe -ano -p TCP | Select-String '^\s*TCP\s+127\.0\.0\.1:8765\s+0\.0\.0\.0:0\s+LISTENING\s+(\d+)\s*$')
    if ($lines.Count -ne 1) { throw 'No unique worker listener found.' }
    return [int]$lines[0].Matches[0].Groups[1].Value
}
$worker = Get-Process -Id (Get-WorkerListener)
$expected = (Resolve-Path -LiteralPath "$PSScriptRoot\.venv\Scripts\python.exe").Path
if ($worker.ProcessName -ne 'python' -or $worker.Parent.Path -ne $expected) {
    throw 'Listener is not a child of this candidate environment.'
}
& "$PSScriptRoot\check.cmd"
if ($LASTEXITCODE -ne 0 -or $worker.HasExited -or (Get-WorkerListener) -ne $worker.Id) {
    throw 'Worker identity check failed.'
}
Stop-Process -InputObject $worker
if (-not $worker.WaitForExit(5000)) { throw 'Worker did not exit.' }
Write-Output 'Stopped verified RF worker.'

param(
    [string]$TaskName = 'NetWatch_Laravel_Scheduler',
    [string]$PhpPath = ''
)

$ErrorActionPreference = 'Stop'

$ScriptDir = Split-Path -Parent $MyInvocation.MyCommand.Path
$ProjectDir = Split-Path -Parent $ScriptDir
$VbsPath = Join-Path $ScriptDir 'run-scheduler.vbs'

if (-not (Test-Path $VbsPath)) {
    throw "File runner tidak ditemukan: $VbsPath"
}

function Resolve-PhpExecutable {
    param([string]$PreferredPath)

    if ($PreferredPath -and (Test-Path $PreferredPath)) {
        return (Resolve-Path $PreferredPath).Path
    }

    foreach ($scope in @('User', 'Machine')) {
        $pathEnv = [Environment]::GetEnvironmentVariable('Path', $scope)
        if (-not $pathEnv) { continue }

        foreach ($entry in ($pathEnv -split ';')) {
            $trimmed = $entry.Trim()
            if (-not $trimmed) { continue }

            $candidate = Join-Path $trimmed 'php.exe'
            if (Test-Path $candidate) {
                return (Resolve-Path $candidate).Path
            }
        }
    }

    $cmd = Get-Command php -ErrorAction SilentlyContinue
    if ($cmd -and $cmd.Source -and (Test-Path $cmd.Source)) {
        return $cmd.Source
    }

    throw 'php.exe tidak ditemukan di PATH. Jalankan dengan parameter -PhpPath "D:\laragon\bin\php\...\php.exe".'
}

$ResolvedPhp = Resolve-PhpExecutable -PreferredPath $PhpPath

$Action = New-ScheduledTaskAction `
    -Execute 'wscript.exe' `
    -Argument "//B //NoLogo `"$VbsPath`" `"$ResolvedPhp`"" `
    -WorkingDirectory $ProjectDir

# Trigger 1: Start immediately and repeat every 1 minute indefinitely
$TriggerInterval = New-ScheduledTaskTrigger `
    -Once `
    -At (Get-Date).AddSeconds(5) `
    -RepetitionInterval (New-TimeSpan -Minutes 1)

# Trigger 2: Auto-start silently after Windows login (30s delay so Laragon/MySQL boots first)
$TriggerLogon = New-ScheduledTaskTrigger -AtLogOn -User $env:USERNAME
$TriggerLogon.Delay = 'PT30S'
$TriggerLogon.Repetition = $TriggerInterval.Repetition

$Settings = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -Hidden `
    -MultipleInstances IgnoreNew `
    -ExecutionTimeLimit (New-TimeSpan -Minutes 5)

$Principal = New-ScheduledTaskPrincipal `
    -UserId "$env:USERDOMAIN\$env:USERNAME" `
    -LogonType Interactive `
    -RunLevel Limited

Register-ScheduledTask `
    -TaskName $TaskName `
    -Action $Action `
    -Trigger @($TriggerInterval, $TriggerLogon) `
    -Settings $Settings `
    -Principal $Principal `
    -Description 'Menjalankan Laravel Scheduler & Queue NetWatch setiap 1 menit di background tanpa jendela CMD.' `
    -Force | Out-Null

Start-ScheduledTask -TaskName $TaskName

Write-Host "Task '$TaskName' berhasil dipasang dan dijalankan di background."
Write-Host "Project : $ProjectDir"
Write-Host "PHP CLI : $ResolvedPhp"
Write-Host "Runner  : wscript.exe //B //NoLogo $VbsPath"

# One-time WINDET Windows bootstrap: install virtio-serial driver + QEMU guest agent.
# Run elevated from the WINDET_TOOLS media. Enables host-side automation
# (qm guest exec) for smoke tests and controlled detonation runs.
# No network access, no credentials; writes C:\windet\agent-install.txt.

param([switch]$NonInteractive)

$ErrorActionPreference = 'Stop'
$logPath = 'C:\windet\agent-install.txt'
$lines = New-Object System.Collections.Generic.List[string]

function Log {
    param([string]$Text)
    Write-Host $Text
    $lines.Add($Text)
}

try {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)
    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Run this installer from an elevated (Administrator) console.'
    }
    if ($env:COMPUTERNAME -notmatch '^WINDET-') {
        throw "Refusing: hostname '$env:COMPUTERNAME' is not a WINDET-* lab guest."
    }
    $cs = Get-CimInstance -ClassName Win32_ComputerSystem
    if ($cs.PartOfDomain) {
        throw 'Refusing: host is domain-joined.'
    }

    $source = $PSScriptRoot
    $stage = 'C:\windet\tools\qemu-ga'
    New-Item -ItemType Directory -Path $stage -Force | Out-Null
    Copy-Item -Path (Join-Path $source 'vioser\*') -Destination $stage -Recurse -Force
    Copy-Item -Path (Join-Path $source 'qemu-ga-x86_64.msi') -Destination $stage -Force
    Log "Staged QEMU guest agent files at $stage"

    $inf = Get-ChildItem -Path $stage -Filter 'vioser.inf' -Recurse | Select-Object -First 1
    if (-not $inf) {
        throw 'vioser.inf not found in staged files.'
    }
    Log 'Installing virtio-serial driver...'
    $pnpOut = & pnputil.exe /add-driver "$($inf.FullName)" /install 2>&1 | Out-String
    Log ($pnpOut.Trim())
    Log "pnputil exit: $LASTEXITCODE"

    $msi = Join-Path $stage 'qemu-ga-x86_64.msi'
    Log 'Installing QEMU guest agent MSI...'
    $proc = Start-Process -FilePath 'msiexec.exe' -Wait -PassThru -ArgumentList @('/i', "`"$msi`"", '/qn', '/norestart')
    Log "msiexec exit: $($proc.ExitCode)"

    $services = @(Get-Service -ErrorAction SilentlyContinue | Where-Object { $_.Name -match 'QEMU|qemu-ga' -or $_.DisplayName -match 'QEMU Guest Agent' })
    if ($services.Count -eq 0) {
        Log 'WARN: QEMU guest agent service not found after MSI install'
    } else {
        foreach ($svc in $services) {
            Log "Service: $($svc.Name) status=$($svc.Status)"
            try {
                Set-Service -Name $svc.Name -StartupType Automatic -ErrorAction Stop
                if ($svc.Status -ne 'Running') {
                    Start-Service -Name $svc.Name -ErrorAction Stop
                }
                $svc.Refresh()
                Log "Service $($svc.Name) now $($svc.Status)"
            } catch {
                Log "WARN: could not start $($svc.Name): $($_.Exception.Message)"
            }
        }
    }

    $installed = @(Get-CimInstance -ClassName Win32_PnPEntity -ErrorAction SilentlyContinue | Where-Object { $_.Name -match 'VirtIO Serial|QEMU' } | Select-Object -ExpandProperty Name)
    Log ("Matching devices: " + ($installed -join '; '))
    Log 'DONE: if the host still reports no guest agent, reboot the guest once.'
    $ok = $true
} catch {
    $ok = $false
    Log "FAIL: $($_.Exception.Message)"
} finally {
    try {
        New-Item -ItemType Directory -Path (Split-Path -Parent $logPath) -Force | Out-Null
        $timestamp = (Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')
        $content = @("WINDET agent install $timestamp host=$env:COMPUTERNAME", "ok=$ok") + $lines
        Set-Content -Path $logPath -Value $content -Encoding ASCII
        Write-Host "Log written to $logPath"
    } catch {
        Write-Host "Could not write $logPath : $($_.Exception.Message)"
    }
    if (-not $NonInteractive) {
        Read-Host 'Press Enter to close' | Out-Null
    }
}

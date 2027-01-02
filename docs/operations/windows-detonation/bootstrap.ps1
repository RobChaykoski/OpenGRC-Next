# Detonation chamber Windows baseline bootstrap.
# Runs once from the WINDET_MEDIA ISO during first logon and then shuts down.
# This script is intentionally self-contained and offline; see
# docs/operations/windows-detonation-chamber.md for the operational boundary.

$ErrorActionPreference = 'Stop'
$logDir = 'C:\windet'
$log = Join-Path $logDir 'bootstrap.log'
New-Item -ItemType Directory -Force -Path $logDir | Out-Null

function Write-Log {
    param([string]$Message)
    $line = '{0} {1}' -f (Get-Date -Format o), $Message
    Add-Content -Path $log -Value $line
    Write-Output $line
}

try {
    Write-Log 'Starting detonation baseline bootstrap'

    $media = Get-Volume -FileSystemLabel 'WINDET_MEDIA' | Select-Object -First 1
    if (-not $media) {
        throw 'WINDET_MEDIA volume not found'
    }

    $mediaRoot = '{0}:\' -f $media.DriveLetter
    $toolsSource = Join-Path $mediaRoot 'windet'
    $toolsDestination = Join-Path $logDir 'tools'
    New-Item -ItemType Directory -Force -Path $toolsDestination | Out-Null
    Copy-Item -Path (Join-Path $toolsSource '*') -Destination $toolsDestination -Recurse -Force
    Write-Log 'Copied baseline tools from WINDET_MEDIA'

    Set-Content -Path (Join-Path $logDir 'mode.txt') -Value 'detonation-chamber; isolated; no production egress' -Encoding ASCII

    powercfg.exe /hibernate off | Out-Null
    powercfg.exe /change standby-timeout-ac 0 | Out-Null
    powercfg.exe /change monitor-timeout-ac 0 | Out-Null
    Write-Log 'Power settings applied'

    try {
        Set-MpPreference -DisableRealtimeMonitoring $true `
            -DisableBehaviorMonitoring $true `
            -DisableIOAVProtection $true `
            -DisableScriptScanning $true `
            -MAPSReporting Disabled `
            -SubmitSamplesConsent NeverSend `
            -ErrorAction Stop
        $defenderPolicy = 'HKLM:\SOFTWARE\Policies\Microsoft\Windows Defender'
        $defenderRtp = 'HKLM:\SOFTWARE\Policies\Microsoft\Windows Defender\Real-Time Protection'
        New-Item -Path $defenderPolicy -Force | Out-Null
        New-Item -Path $defenderRtp -Force | Out-Null
        Set-ItemProperty -Path $defenderPolicy -Name 'DisableAntiSpyware' -Type DWord -Value 1 -ErrorAction SilentlyContinue
        Set-ItemProperty -Path $defenderRtp -Name 'DisableRealtimeMonitoring' -Type DWord -Value 1 -ErrorAction SilentlyContinue
        Write-Log 'Microsoft Defender set to detonation baseline mode (isolated chamber only)'
    } catch {
        Write-Log ('Defender tuning warning: {0}' -f $_.Exception.Message)
    }

    foreach ($serviceName in @('wuauserv', 'UsoSvc', 'WaaSMedicSvc')) {
        try {
            Stop-Service -Name $serviceName -Force -ErrorAction SilentlyContinue
            Set-Service -Name $serviceName -StartupType Disabled -ErrorAction SilentlyContinue
        } catch {
            Write-Log ('Could not disable service {0}: {1}' -f $serviceName, $_.Exception.Message)
        }
    }
    Write-Log 'Windows Update services disabled for baseline stability'

    $eventLogs = @(
        @{ Name = 'Security'; MaxSize = 1073741824 },
        @{ Name = 'System'; MaxSize = 536870912 },
        @{ Name = 'Application'; MaxSize = 536870912 }
    )
    foreach ($eventLog in $eventLogs) {
        & wevtutil.exe sl $eventLog.Name /ms:$($eventLog.MaxSize) | Out-Null
    }
    Write-Log 'Event log sizes configured'

    & reg.exe add 'HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System\Audit' /v ProcessCreationIncludeCmdLine_Enabled /t REG_DWORD /d 1 /f | Out-Null
    & auditpol.exe /set /subcategory:'{0CCE922B-69AE-11D9-BED3-505054503030}' /success:enable /failure:disable | Out-Null
    & reg.exe add 'HKLM\SOFTWARE\Policies\Microsoft\Windows\PowerShell\ScriptBlockLogging' /v EnableScriptBlockLogging /t REG_DWORD /d 1 /f | Out-Null
    Write-Log 'Process creation auditing, command line inclusion and PowerShell script block logging enabled'

    $sysmonZip = Join-Path $toolsDestination 'Sysmon.zip'
    $sysmonConfig = Join-Path $toolsDestination 'sysmonconfig-export.xml'
    $sysmonDirectory = Join-Path $toolsDestination 'Sysmon'

    $sysmonService = Get-Service -Name 'Sysmon64' -ErrorAction SilentlyContinue
    if ($sysmonService) {
        Write-Log 'Sysmon service already installed; ensuring operational log size'
        & wevtutil.exe sl 'Microsoft-Windows-Sysmon/Operational' /ms:536870912 | Out-Null
    } elseif ((Test-Path $sysmonZip) -and (Test-Path $sysmonConfig)) {
        Expand-Archive -Path $sysmonZip -DestinationPath $sysmonDirectory -Force
        $sysmonExe = Join-Path $sysmonDirectory 'Sysmon64.exe'
        # Native tools can write progress/warnings to stderr. Windows PowerShell
        # treats merged native stderr as a terminating error when
        # ErrorActionPreference is Stop, so capture it locally instead.
        $previousErrorAction = $ErrorActionPreference
        $ErrorActionPreference = 'Continue'
        $sysmonOutput = & $sysmonExe -accepteula -i $sysmonConfig 2>&1
        $sysmonExit = $LASTEXITCODE
        $ErrorActionPreference = $previousErrorAction
        foreach ($sysmonLine in $sysmonOutput) {
            Write-Log ('sysmon: {0}' -f $sysmonLine)
        }
        if ($sysmonExit -ne 0) {
            throw ('Sysmon install failed with exit code {0}' -f $sysmonExit)
        }
        Start-Sleep -Seconds 2
        & wevtutil.exe sl 'Microsoft-Windows-Sysmon/Operational' /ms:536870912 | Out-Null
        Write-Log 'Sysmon installed with baseline configuration'
    } else {
        Write-Log 'Sysmon archive or configuration missing; continuing without Sysmon'
    }

    try {
        $adapter = Get-NetAdapter -Physical | Select-Object -First 1
        if ($adapter) {
            try {
                Set-NetIPInterface -InterfaceIndex $adapter.ifIndex -Dhcp Disabled -ErrorAction Stop
            } catch {
                Write-Log ('DHCP disable warning: {0}' -f $_.Exception.Message)
            }
            Get-NetIPAddress -InterfaceIndex $adapter.ifIndex -AddressFamily IPv4 -ErrorAction SilentlyContinue |
                Remove-NetIPAddress -Confirm:$false -ErrorAction SilentlyContinue
            New-NetIPAddress -InterfaceIndex $adapter.ifIndex -IPAddress 10.255.255.10 -PrefixLength 24 -ErrorAction Stop | Out-Null
            Set-NetConnectionProfile -InterfaceIndex $adapter.ifIndex -NetworkCategory Private -ErrorAction SilentlyContinue
            Write-Log ('Configured isolated static address 10.255.255.10/24 on {0}' -f $adapter.Name)
        } else {
            Write-Log 'No physical network adapter found for static address'
        }
    } catch {
        Write-Log ('Network configuration warning: {0}' -f $_.Exception.Message)
    }

    $rotateFile = Join-Path $logDir 'rotate-password.txt'
    if (Test-Path $rotateFile) {
        try {
            $newPassword = (Get-Content -Path $rotateFile -Raw).Trim()
            if ($newPassword) {
                $securePassword = ConvertTo-SecureString -String $newPassword -AsPlainText -Force
                Set-LocalUser -Name 'detonation' -Password $securePassword -ErrorAction Stop
                Remove-Item -Path $rotateFile -Force -ErrorAction SilentlyContinue
                Write-Log 'Local administrator password rotated'
            }
        } catch {
            Write-Log ('Password rotation warning: {0}' -f $_.Exception.Message)
        }
    }

    # Provisioning temporarily disables UAC so this elevated bootstrap works
    # from FirstLogonCommands; restore the standard UAC setting for the
    # baseline. The reboot caused by shutdown applies it.
    try {
        & reg.exe add 'HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System' /v EnableLUA /t REG_DWORD /d 1 /f | Out-Null
        Write-Log 'Restored UAC (EnableLUA=1) for the baseline'
    } catch {
        Write-Log ('UAC restore warning: {0}' -f $_.Exception.Message)
    }

    Write-Log 'Wazuh agent installer staged at C:\windet\tools\wazuh-agent-4.14.12-1.msi (not enrolled on isolated baseline)'
    Set-Content -Path (Join-Path $logDir 'baseline-ready.txt') -Value ('Detonation baseline ready ' + (Get-Date -Format o)) -Encoding ASCII
    Write-Log 'Bootstrap complete; scheduling shutdown in 10 seconds'
    & shutdown.exe /s /t 10 /c 'Detonation baseline bootstrap complete'
} catch {
    Write-Log ('ERROR: {0}' -f $_.Exception.Message)
    Write-Log ('ERROR detail: {0}' -f ($_ | Out-String))
    exit 1
}

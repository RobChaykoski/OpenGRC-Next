# WINDET-01 safe network smoke test (no detonation, no credentials).
# Configures the isolated static address 10.255.255.10/24 with DNS
# 10.255.255.20, tests the lab sinks and writes C:\windet\smoke-result.txt.
# Run from an elevated console via run-smoke.cmd on the WINDET_TOOLS media, or
# host-driven with -NonInteractive via the windet-lab orchestrator.

param([switch]$NonInteractive)

$ErrorActionPreference = 'Stop'
$resultPath = 'C:\windet\smoke-result.txt'
$lines = New-Object System.Collections.Generic.List[string]
$overall = 'PASS'

function Record {
    param([string]$Label, [bool]$Ok, [string]$Detail)
    $status = if ($Ok) { 'PASS' } else { 'FAIL' }
    if (-not $Ok) { $script:overall = 'FAIL' }
    $line = '{0}  {1}  {2}' -f $status, $Label, $Detail
    Write-Host $line
    $lines.Add($line)
}

try {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($identity)
    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'Run this smoke test from an elevated (Administrator) console.'
    }
    if ($env:COMPUTERNAME -notmatch '^WINDET-') {
        throw "Refusing: hostname '$env:COMPUTERNAME' is not a WINDET-* lab guest."
    }
    $cs = Get-CimInstance -ClassName Win32_ComputerSystem
    if ($cs.PartOfDomain) {
        throw 'Refusing: host is domain-joined; smoke test is only for the isolated workgroup clone.'
    }

    $adapter = @(Get-NetAdapter -Physical -ErrorAction Stop | Where-Object { $_.Status -eq 'Up' }) | Select-Object -First 1
    if (-not $adapter) {
        throw 'No up physical network adapter found; check the Proxmox console NIC link.'
    }
    Write-Host "Configuring $($adapter.Name) as 10.255.255.10/24 (no gateway)..."
    & netsh.exe interface ipv4 set address name="$($adapter.Name)" static 10.255.255.10 255.255.255.0 | Out-Null
    if ($LASTEXITCODE -ne 0) {
        throw "netsh failed to set the static address (exit $LASTEXITCODE)"
    }
    Set-DnsClientServerAddress -InterfaceIndex $adapter.ifIndex -ServerAddresses @('10.255.255.20')
    Clear-DnsClientCache -ErrorAction SilentlyContinue
    Start-Sleep -Seconds 2

    $labIps = @(Get-NetIPAddress -InterfaceIndex $adapter.ifIndex -AddressFamily IPv4 -ErrorAction SilentlyContinue |
        Where-Object { $_.IPAddress -eq '10.255.255.10' })
    Record 'static-address' ($labIps.Count -gt 0) '10.255.255.10/24 present on the lab adapter'

    $routes = @(Get-NetRoute -AddressFamily IPv4 -DestinationPrefix '0.0.0.0/0' -ErrorAction SilentlyContinue)
    Record 'no-default-route' ($routes.Count -eq 0) ("default routes: " + $routes.Count)

    $port80 = Test-NetConnection -ComputerName 10.255.255.20 -Port 80 -InformationLevel Quiet -WarningAction SilentlyContinue
    Record 'tcp-80' $port80 '10.255.255.20:80 reachable'

    $port443 = Test-NetConnection -ComputerName 10.255.255.20 -Port 443 -InformationLevel Quiet -WarningAction SilentlyContinue
    Record 'tcp-443' $port443 '10.255.255.20:443 reachable'

    $port445 = Test-NetConnection -ComputerName 10.255.255.20 -Port 445 -InformationLevel Quiet -WarningAction SilentlyContinue
    Record 'tcp-445' $port445 '10.255.255.20:445 reachable'

    $httpOk = $false
    $httpDetail = ''
    try {
        $resp = Invoke-WebRequest -Uri 'http://10.255.255.20/landing/?rid=preflight' -UseBasicParsing -TimeoutSec 10
        $httpOk = ($resp.StatusCode -eq 200 -and $resp.Content -match 'windet-lab-sink')
        $httpDetail = "status $($resp.StatusCode)"
    } catch {
        $httpDetail = $_.Exception.Message
    }
    Record 'http-sink' $httpOk $httpDetail

    $dnsExplicitOk = $false
    $dnsSystemOk = $false
    $dnsDetail = ''
    try {
        $explicit = @(Resolve-DnsName -Name 'exfil.windet.test' -Server 10.255.255.20 -Type A -DnsOnly -ErrorAction Stop |
            Where-Object { $_.Type -eq 'A' })
        $dnsExplicitOk = (@($explicit | Where-Object { $_.IPAddress -eq '10.255.255.20' }).Count -gt 0)
        $system = @(Resolve-DnsName -Name 'exfil.windet.test' -Type A -DnsOnly -ErrorAction Stop |
            Where-Object { $_.Type -eq 'A' })
        $dnsSystemOk = (@($system | Where-Object { $_.IPAddress -eq '10.255.255.20' }).Count -gt 0)
        $dnsDetail = 'exfil.windet.test -> 10.255.255.20'
    } catch {
        $dnsDetail = $_.Exception.Message
    }
    Record 'dns-explicit' $dnsExplicitOk $dnsDetail
    Record 'dns-system' $dnsSystemOk $dnsDetail

    Write-Host ''
    Write-Host "Overall: $overall"
} catch {
    $overall = 'FAIL'
    Record 'error' $false $_.Exception.Message
    Write-Host ''
    Write-Host "Overall: $overall"
} finally {
    try {
        New-Item -ItemType Directory -Path (Split-Path -Parent $resultPath) -Force | Out-Null
        $timestamp = (Get-Date).ToUniversalTime().ToString('yyyy-MM-ddTHH:mm:ssZ')
        $content = @("WINDET smoke result $timestamp host=$env:COMPUTERNAME", "overall=$overall") + $lines
        Set-Content -Path $resultPath -Value $content -Encoding ASCII
        Write-Host "Result written to $resultPath"
    } catch {
        Write-Host "Could not write $resultPath : $($_.Exception.Message)"
    }
    if (-not $NonInteractive) {
        Read-Host 'Press Enter to close' | Out-Null
    }
}

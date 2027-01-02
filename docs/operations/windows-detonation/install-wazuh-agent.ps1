# Optional Wazuh agent installation on an isolated detonation/lab VM.
# Run only when the lab gateway/collector path to the Wazuh manager has been
# approved and the VM is on the isolated lab bridge, never on the production LAN.
# Example:
#   .\install-wazuh-agent.ps1 -Manager 172.16.16.5 -AgentName WINDET-01

param(
    [Parameter(Mandatory = $true)]
    [string]$Manager,

    [string]$AgentName = $env:COMPUTERNAME,

    [string]$MsiPath = 'C:\windet\tools\wazuh-agent-4.14.12-1.msi'
)

$ErrorActionPreference = 'Stop'

if (-not (Test-Path $MsiPath)) {
    throw "Wazuh agent MSI not found: $MsiPath"
}

Write-Host "Installing Wazuh agent for manager $Manager as $AgentName"
Start-Process -FilePath 'msiexec.exe' -Wait -ArgumentList @(
    '/i', $MsiPath,
    '/qn',
    "WAZUH_MANAGER=$Manager",
    "WAZUH_AGENT_NAME=$AgentName"
)

$service = Get-Service -Name 'WazuhSvc' -ErrorAction SilentlyContinue
if (-not $service) {
    throw 'Wazuh agent service was not installed'
}

Write-Host 'Wazuh agent service status:'
Get-Service -Name 'WazuhSvc' | Format-Table -AutoSize

# Intranet wrapper around start-dev.ps1. start-stg.bat sets STG_HOST=0.0.0.0
# before calling this; the wrapper's only job is to make sure the Windows
# firewall lets ports 8080 and 8000 in from the network, then hand over.
#
# Adding a firewall rule needs admin once. This machine also restricts
# firewall *reads* to admins (GPO), so a non-elevated script cannot even ask
# whether the rule exists. A marker file in %LOCALAPPDATA% records that the
# elevated pass ran; delete the marker to force the check again.

$RuleName = "Chatbot Hub intranet (8080, 8000)"
$MarkerDir = Join-Path $env:LOCALAPPDATA "ChatbotHubManagement"
$Marker = Join-Path $MarkerDir "stg-firewall.ok"

function Test-IsAdmin {
    $id = [Security.Principal.WindowsIdentity]::GetCurrent()
    return (New-Object Security.Principal.WindowsPrincipal $id).IsInRole(
        [Security.Principal.WindowsBuiltInRole]::Administrator)
}

function Ensure-FirewallRule {
    if (Test-Path $Marker) {
        Write-Host "Firewall: rule '$RuleName' already added." -ForegroundColor Gray
        return
    }

    if (-not (Test-IsAdmin)) {
        # No marker and no admin: ask once via UAC. The elevated copy redoes
        # everything from the top, adds the rule, writes the marker, and
        # keeps running the stack.
        Write-Host "Firewall: first intranet run - admin rights needed once." -ForegroundColor Yellow
        try {
            Start-Process powershell -Verb RunAs -ArgumentList @(
                "-NoProfile", "-ExecutionPolicy", "Bypass", "-File", "`"$PSCommandPath`""
            )
        } catch {
            Write-Host "      UAC was declined. Continuing without the rule; other PCs" -ForegroundColor Yellow
            Write-Host "      cannot reach the services until it is added (run once elevated)." -ForegroundColor Yellow
            return
        }
        exit
    }

    # Elevated: reads work now. Add only if missing, so duplicates never pile up.
    if (-not (Get-NetFirewallRule -DisplayName $RuleName -ErrorAction SilentlyContinue)) {
        New-NetFirewallRule -DisplayName $RuleName -Direction Inbound -Protocol TCP `
            -LocalPort 8080,8000 -Action Allow -Profile Any | Out-Null
        Write-Host "Firewall: rule '$RuleName' added." -ForegroundColor Gray
    } else {
        Write-Host "Firewall: rule '$RuleName' already present." -ForegroundColor Gray
    }
    New-Item -ItemType Directory -Force $MarkerDir | Out-Null
    Set-Content -Path $Marker -Value (Get-Date -Format o) -Encoding ascii
}

Ensure-FirewallRule

& (Join-Path $PSScriptRoot "start-dev.ps1")
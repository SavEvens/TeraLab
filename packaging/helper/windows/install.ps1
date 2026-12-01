# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Per-user installer for the TeraLab Capture Helper. No administrator rights,
# no service, no driver, no elevated startup registration.

param(
    [string]$Binary = "teralab-capture-helper.exe",
    [switch]$Startup
)

$ErrorActionPreference = "Stop"

$identity = [Security.Principal.WindowsIdentity]::GetCurrent()
$principal = New-Object Security.Principal.WindowsPrincipal($identity)
if ($principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    throw "Run this per-user installer as the normal desktop user, not as Administrator."
}

$installDir = Join-Path $env:LOCALAPPDATA "TeraLab\CaptureHelper"
New-Item -ItemType Directory -Force -Path $installDir | Out-Null
$target = Join-Path $installDir "teralab-capture-helper.exe"
Copy-Item -LiteralPath $Binary -Destination $target -Force

$startMenu = Join-Path $env:APPDATA "Microsoft\Windows\Start Menu\Programs"
if (Test-Path $startMenu) {
    $shortcut = Join-Path $startMenu "TeraLab Capture Helper.lnk"
    $shell = New-Object -ComObject WScript.Shell
    $link = $shell.CreateShortcut($shortcut)
    $link.TargetPath = $target
    $link.WorkingDirectory = $installDir
    $link.Save()
}

if ($Startup) {
    $startupDir = Join-Path $env:APPDATA "Microsoft\Windows\Start Menu\Programs\Startup"
    New-Item -ItemType Directory -Force -Path $startupDir | Out-Null
    $startupLink = Join-Path $startupDir "TeraLab Capture Helper.lnk"
    $shell = New-Object -ComObject WScript.Shell
    $link = $shell.CreateShortcut($startupLink)
    $link.TargetPath = $target
    $link.WorkingDirectory = $installDir
    $link.Save()
}

Write-Host "TeraLab Capture Helper installed for the current user in $installDir"
Write-Host "Create a settings JSON with explicit enrolled origins before starting the helper."

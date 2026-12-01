# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 TeraLab contributors
#
# Removes only current-user TeraLab Capture Helper files. No service, driver,
# system directory or other user's data is touched.

$ErrorActionPreference = "Stop"

$installDir = Join-Path $env:LOCALAPPDATA "TeraLab\CaptureHelper"
$startMenu = Join-Path $env:APPDATA "Microsoft\Windows\Start Menu\Programs"
$startupDir = Join-Path $startMenu "Startup"

foreach ($path in @(
    (Join-Path $startupDir "TeraLab Capture Helper.lnk"),
    (Join-Path $startMenu "TeraLab Capture Helper.lnk"),
    (Join-Path $installDir "teralab-capture-helper.exe")
)) {
    if (Test-Path -LiteralPath $path) {
        Remove-Item -LiteralPath $path -Force
    }
}

if ((Test-Path -LiteralPath $installDir) -and -not (Get-ChildItem -LiteralPath $installDir -Force)) {
    Remove-Item -LiteralPath $installDir -Force
}

Write-Host "TeraLab Capture Helper removed for the current user."

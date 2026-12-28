# Writes core/data/mastodon-routes.json, the Mastodon API route catalogue shown in Settings ›
# Connections › Mastodon API › Routes, from a running Mastodon's Rails routes. With -Check it only
# compares: it fails when the committed file is not what the server gives (docs/DESIGN-MASTODON-CONNECTION.md §5).
#
#   pwsh scripts/mastodon-routes.ps1 [-Container axismundi-mastodon-web-1] [-Check]
#
# The catalogue holds one version: run it against the release the client is verified with.
param(
    [string]$Container = "axismundi-mastodon-web-1",
    [switch]$Check
)
$ErrorActionPreference = "Stop"
$root = Split-Path -Parent $PSScriptRoot
$script = Join-Path $PSScriptRoot "mastodon-routes.rb"
$target = Join-Path $root "core/data/mastodon-routes.json"

$lines = Get-Content -Raw $script | docker exec -i $Container bin/rails runner -
if ($LASTEXITCODE -ne 0) { throw "rails runner failed in $Container" }
$generated = (($lines | Where-Object { $_ -ne $null }) -join "`n") + "`n"

if ($Check) {
    if (-not (Test-Path $target)) { Write-Error "$target is missing"; exit 1 }
    $committed = [System.IO.File]::ReadAllText($target)
    if ($committed -ne $generated) { Write-Error "$target is not what $Container gives. Run without -Check to rewrite it."; exit 1 }
    Write-Output "mastodon-routes.json matches $Container"
    exit 0
}
New-Item -ItemType Directory -Force (Split-Path -Parent $target) | Out-Null
[System.IO.File]::WriteAllText($target, $generated, [System.Text.UTF8Encoding]::new($false))
Write-Output "wrote $target"

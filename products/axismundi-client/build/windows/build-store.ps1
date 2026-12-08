[CmdletBinding()]
param(
    # Store: the Partner Center identity; the package is uploaded unsigned and the Store signs it.
    # Test: a separate identity for installing on a test machine, so it never collides with a Store install.
    [ValidateSet('Store', 'Test')]
    [string]$Identity = 'Store',
    [string]$OutputDirectory,
    # Reuse the release gui.exe from the last build instead of running the Tauri build again.
    [switch]$SkipBuild
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
if ([Environment]::OSVersion.Platform -ne [PlatformID]::Win32NT) {
    throw 'This package build requires Windows.'
}

# Partner Center > Axismundi Client (9PGJP91CH0GM) > Product identity.
$identities = @{
    Store = @{
        Name = 'JiwoonKim.AxismundiClient'
        Publisher = 'CN=4083CD27-D624-49D7-B892-D15EB956BB18'
        PublisherDisplayName = 'Jiwoon Kim'
        DisplayName = 'Axismundi Client'
    }
    Test = @{
        Name = 'JiwoonKim.AxismundiClient.Test'
        Publisher = 'CN=Axismundi Client Test'
        PublisherDisplayName = 'Jiwoon Kim'
        DisplayName = 'Axismundi Client (Test)'
    }
}
# Windows 11 only. MinVersion is the first Windows 11 build; MaxVersionTested is the build actually tested on.
$minVersion = '10.0.22000.0'
$maxVersionTested = '10.0.26300.0'

$project = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$gui = Join-Path $project 'gui'
$config = Get-Content -LiteralPath (Join-Path $gui 'src-tauri/tauri.conf.json') -Raw | ConvertFrom-Json
if ($config.version -notmatch '^\d+\.\d+\.\d+$') {
    throw "Store packages need a plain major.minor.patch version, not '$($config.version)'."
}
# The Store requires the fourth part to be 0.
$packageVersion = "$($config.version).0"
if (-not $OutputDirectory) {
    $OutputDirectory = Join-Path $project "artifacts/windows/$($Identity.ToLowerInvariant())"
}

$sdkBin = Get-ChildItem -LiteralPath "${env:ProgramFiles(x86)}\Windows Kits\10\bin" -Directory -ErrorAction SilentlyContinue |
    Where-Object { $_.Name -match '^10\.' -and (Test-Path (Join-Path $_.FullName 'x64/makeappx.exe')) } |
    Sort-Object { [version]$_.Name } | Select-Object -Last 1
if (-not $sdkBin) { throw 'makeappx.exe not found: install the Windows SDK.' }
$makeappx = Join-Path $sdkBin.FullName 'x64/makeappx.exe'

$commit = $null
$dirty = $null
if (Get-Command git -ErrorAction SilentlyContinue) {
    $revision = & git -C $project rev-parse HEAD 2>$null
    if ($LASTEXITCODE -eq 0) {
        $commit = $revision.Trim()
        $dirty = [bool](& git -C $project status --porcelain)
    }
}

Push-Location $gui
try {
    if (-not $SkipBuild) {
        & npm.cmd run tauri -- build --no-bundle --ci
        if ($LASTEXITCODE -ne 0) { throw "Tauri build failed: exit $LASTEXITCODE" }
    }
    $metadata = (& cargo metadata --manifest-path src-tauri/Cargo.toml --format-version 1 --no-deps) | ConvertFrom-Json
    if ($LASTEXITCODE -ne 0) { throw 'Unable to determine Cargo output directory.' }
    $exe = Join-Path $metadata.target_directory 'release/gui.exe'
    if (-not (Test-Path -LiteralPath $exe)) { throw "Release binary missing: $exe" }

    $layout = Join-Path $OutputDirectory 'layout'
    if (Test-Path -LiteralPath $layout) { Remove-Item -LiteralPath $layout -Recurse -Force }
    New-Item -ItemType Directory -Path (Join-Path $layout 'Assets') -Force | Out-Null
    Copy-Item -LiteralPath $exe -Destination (Join-Path $layout 'gui.exe')
    foreach ($logo in @('StoreLogo.png', 'Square150x150Logo.png', 'Square44x44Logo.png')) {
        Copy-Item -LiteralPath (Join-Path $gui "src-tauri/icons/$logo") -Destination (Join-Path $layout "Assets/$logo")
    }

    $values = $identities[$Identity]
    $manifest = Get-Content -LiteralPath (Join-Path $PSScriptRoot 'store/AppxManifest.xml') -Raw
    $tokens = @{
        IDENTITY_NAME = $values.Name
        IDENTITY_PUBLISHER = $values.Publisher
        PUBLISHER_DISPLAY_NAME = $values.PublisherDisplayName
        DISPLAY_NAME = $values.DisplayName
        VERSION = $packageVersion
        MIN_VERSION = $minVersion
        MAX_VERSION_TESTED = $maxVersionTested
    }
    foreach ($key in $tokens.Keys) {
        $manifest = $manifest.Replace("{{$key}}", [Security.SecurityElement]::Escape($tokens[$key]))
    }
    if ($manifest -match '\{\{[A-Z_]+\}\}') { throw "Unfilled manifest token: $($Matches[0])" }
    [IO.File]::WriteAllText((Join-Path $layout 'AppxManifest.xml'), $manifest, [Text.UTF8Encoding]::new($false))

    $package = Join-Path $OutputDirectory "AxismundiClient_$($packageVersion)_x64$(if ($Identity -eq 'Test') { '_test' }).msix"
    if (Test-Path -LiteralPath $package) { Remove-Item -LiteralPath $package -Force }
    & $makeappx pack /o /d $layout /p $package
    if ($LASTEXITCODE -ne 0) { throw "makeappx failed: exit $LASTEXITCODE" }

    $hash = (Get-FileHash -LiteralPath $package -Algorithm SHA256).Hash
    [ordered]@{
        product = $values.DisplayName
        identity = $values.Name
        publisher = $values.Publisher
        version = $packageVersion
        tauriIdentifier = $config.identifier
        minVersion = $minVersion
        sourceCommit = $commit
        sourceModified = $dirty
        builtAtUtc = [DateTime]::UtcNow.ToString('o')
        package = (Split-Path $package -Leaf)
        sha256 = $hash
        signed = $false
    } | ConvertTo-Json | Set-Content -LiteralPath (Join-Path $OutputDirectory 'build-info.json') -Encoding UTF8
    Write-Output "Package: $package"
    Write-Output "SHA256: $hash"
}
finally {
    Pop-Location
}

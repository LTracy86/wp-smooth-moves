# Build release zip for WP Smooth Moves.
# Version is read from the plugin header in wp-smooth-moves.php so we only
# bump it in one place. Usage: powershell -File build-release.ps1

Add-Type -AssemblyName System.IO.Compression

$root    = Split-Path -Parent $MyInvocation.MyCommand.Path
$srcFile = Join-Path $root "wp-smooth-moves.php"

# Pull the Version line out of the plugin header (read only first 30 lines)
$header  = (Get-Content $srcFile -TotalCount 30) -join "`n"
if ($header -match 'Version:\s*([0-9][A-Za-z0-9._\-]*)') {
    $version = $Matches[1]
} else {
    Write-Error "Could not find Version: header in $srcFile"
    exit 1
}

$zipPath = Join-Path $root "releases\wp-smooth-moves-v$version.zip"

New-Item -ItemType Directory -Path (Join-Path $root "releases") -Force | Out-Null
Remove-Item $zipPath -ErrorAction SilentlyContinue

# Files to ship in the release zip. Path on disk -> path inside zip.
# Drop the result into Plugins -> Add New -> Upload Plugin and it activates
# as a normal WordPress plugin.
$files = @(
    @{ Src = "wp-smooth-moves.php"; Dst = "wp-smooth-moves/wp-smooth-moves.php" },
    @{ Src = "uninstall.php";       Dst = "wp-smooth-moves/uninstall.php"       },
    @{ Src = "readme.txt";          Dst = "wp-smooth-moves/readme.txt"          },
    @{ Src = "LICENSE";             Dst = "wp-smooth-moves/LICENSE"             },
    @{ Src = "assets/icon.png";     Dst = "wp-smooth-moves/assets/icon.png"     }
)

$fs      = New-Object System.IO.FileStream($zipPath, [System.IO.FileMode]::Create)
$archive = New-Object System.IO.Compression.ZipArchive($fs, [System.IO.Compression.ZipArchiveMode]::Create)

foreach ($f in $files) {
    $abs = Join-Path $root $f.Src
    if (-not (Test-Path $abs)) {
        Write-Warning "Skipping missing file: $($f.Src)"
        continue
    }
    $entry = $archive.CreateEntry($f.Dst, [System.IO.Compression.CompressionLevel]::Optimal)
    $es    = $entry.Open()
    $bytes = [System.IO.File]::ReadAllBytes($abs)
    $es.Write($bytes, 0, $bytes.Length)
    $es.Close()
}

$archive.Dispose()
$fs.Close()

Write-Host "Built: $zipPath ($([math]::Round((Get-Item $zipPath).Length / 1024)) KB)"

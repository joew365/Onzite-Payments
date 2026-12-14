# Run from the repository with PowerShell 7. Package only reviewed runtime files.
$ErrorActionPreference = 'Stop'
Push-Location (Split-Path -Parent $PSScriptRoot)
try {
    $header = Get-Content -Raw onzite-payments.php
    if ($header -notmatch '(?m)^ \* Version: (\d+\.\d+\.\d+-rc\d+)\s*$') { throw 'Expected an RC version' }
    $version = $Matches[1]
    if ((Get-Content -Raw src/Providers/Redsys/Mode.php) -notmatch 'public const PRODUCTION_ENABLED = false;') {
        throw 'This build is only for sandbox testing'
    }
    $unknown = git ls-files --others --exclude-standard -- src assets
    if ($LASTEXITCODE -or $unknown) { throw 'Review untracked runtime files before packaging' }
    $paths = @(git ls-files -- onzite-payments.php assets src)
    if ($LASTEXITCODE -or 'onzite-payments.php' -notin $paths) { throw 'Missing runtime manifest' }
    $dir = New-Item -ItemType Directory -Force -Path dist
    $name = "onzite-payments-$version.zip"
    $zip = Join-Path $dir.FullName $name
    if (Test-Path -LiteralPath $zip) { throw 'Output exists. Archive it or choose a new RC version.' }
    $temp = Join-Path $dir.FullName ([guid]::NewGuid().ToString() + '.tmp')
    $archive = [IO.Compression.ZipFile]::Open($temp, 'Create')
    try {
        foreach ($path in $paths) {
            if ($path -cnotmatch '^(onzite-payments\.php|src/([A-Za-z]+/)*[A-Za-z]+\.php|assets/(admin\.css|checkout\.css|checkout\.js|document-editor\.js|redsys-mode\.js))$') {
                throw "Unexpected runtime path $path"
            }
            $item = Get-Item -LiteralPath $path
            if ($item.LinkType) { throw "Linked file $path" }
            $entry = $archive.CreateEntry("onzite-payments/$path")
            $entry.LastWriteTime = [DateTimeOffset]::new(2000,1,1,0,0,0,[TimeSpan]::Zero)
            $stream = $entry.Open()
            try {
                $inputFile = $item.OpenRead()
                try { $inputFile.CopyTo($stream) } finally { $inputFile.Dispose() }
            } finally { $stream.Dispose() }
        }
    } finally { $archive.Dispose() }
    Move-Item -LiteralPath $temp -Destination $zip
    $hash = (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash.ToLowerInvariant()
    "$hash  $name" | Set-Content -Encoding ascii -LiteralPath "$zip.sha256"
    Write-Output "$($paths.Count) files | $zip | $hash"
} finally { Pop-Location }

param(
	[Parameter(Mandatory = $true)]
	[string] $ArchivePath,

	[string] $PhpExecutable = ''
)

Add-Type -AssemblyName System.IO.Compression.FileSystem

$archivePath = (Resolve-Path -LiteralPath $ArchivePath).Path
$archive = [System.IO.Compression.ZipFile]::OpenRead($archivePath)

try {
	$entryNames = @($archive.Entries | ForEach-Object { $_.FullName })
	$required = @(
		'citeoryx/citeoryx.php',
		'citeoryx/uninstall.php',
		'citeoryx/readme.txt',
		'citeoryx/LICENSE',
		'citeoryx/assets/build/index.js',
		'citeoryx/assets/build/index.asset.php',
		'citeoryx/assets/build/style-index.css',
		'citeoryx/assets/build/style-index-rtl.css',
		'citeoryx/src/Core/Plugin.php',
		'citeoryx/languages/'
	)

	$missing = @($required | Where-Object { $_ -notin $entryNames })
	if ($missing.Count -gt 0) {
		throw "Missing release entries: $($missing -join ', ')"
	}

	$invalidRoot = @($entryNames | Where-Object { -not $_.StartsWith('citeoryx/') })
	if ($invalidRoot.Count -gt 0) {
		throw "Entries outside citeoryx/: $($invalidRoot -join ', ')"
	}

	$forbidden = @(
		$entryNames | Where-Object {
			$_ -match '^citeoryx/(tests|vendor|node_modules|assets/src|\.github|\.cache|bin|apps|docs|references|dist)/' -or
			$_ -match '^citeoryx/(package|composer|phpunit|phpcs|webpack|playwright)' -or
			$_ -match '\.sync-conflict-'
		}
	)
	if ($forbidden.Count -gt 0) {
		throw "Development entries found: $($forbidden -join ', ')"
	}

	$entryCount = $entryNames.Count
}
finally {
	$archive.Dispose()
}

$tempBase = [System.IO.Path]::GetTempPath()
$tempRoot = [System.IO.Path]::GetFullPath(
	[System.IO.Path]::Combine($tempBase, "citeoryx-release-verify-$([guid]::NewGuid())")
)
$expectedPrefix = [System.IO.Path]::GetFullPath(
	[System.IO.Path]::Combine($tempBase, 'citeoryx-release-verify-')
)
if (-not $tempRoot.StartsWith($expectedPrefix, [System.StringComparison]::OrdinalIgnoreCase)) {
	throw "Unsafe verification directory: $tempRoot"
}

try {
	[System.IO.Compression.ZipFile]::ExtractToDirectory($archivePath, $tempRoot)
	$pluginFile = Join-Path $tempRoot 'citeoryx\citeoryx.php'
	$readmeFile = Join-Path $tempRoot 'citeoryx\readme.txt'
	$pluginSource = Get-Content -LiteralPath $pluginFile -Raw -Encoding UTF8
	$readmeSource = Get-Content -LiteralPath $readmeFile -Raw -Encoding UTF8
	if ($pluginSource -notmatch '(?m)^\s*\*\s*Version:\s*([^\r\n]+)') {
		throw 'Plugin header version is missing.'
	}
	$pluginVersion = $Matches[1].Trim()
	if ($pluginSource -notmatch "define\(\s*'CITEORYX_VERSION',\s*'([^']+)'\s*\)") {
		throw 'CITEORYX_VERSION is missing.'
	}
	$constantVersion = $Matches[1].Trim()
	if ($readmeSource -notmatch '(?mi)^Stable tag:\s*(\S+)') {
		throw 'Readme stable tag is missing.'
	}
	$stableTag = $Matches[1].Trim()
	if ($pluginVersion -ne $constantVersion -or $pluginVersion -ne $stableTag) {
		throw "Release version mismatch: header=$pluginVersion, constant=$constantVersion, stable=$stableTag"
	}

	$phpFiles = @(Get-ChildItem -LiteralPath $tempRoot -Recurse -File -Filter '*.php')
	$phpLintStatus = 'skipped (no php executable)'
	if (-not [string]::IsNullOrWhiteSpace($PhpExecutable)) {
		$failed = @()
		foreach ($file in $phpFiles) {
			& $PhpExecutable -l $file.FullName | Out-Null
			if ($LASTEXITCODE -ne 0) {
				$failed += $file.FullName
			}
		}
		if ($failed.Count -gt 0) {
			throw "PHP syntax failed: $($failed -join ', ')"
		}
		$phpLintStatus = 'passed'
	}

	$hash = Get-FileHash -LiteralPath $archivePath -Algorithm SHA256
	$file = Get-Item -LiteralPath $archivePath
	[pscustomobject]@{
		Archive = $file.FullName
		Bytes = $file.Length
		Entries = $entryCount
		PhpFiles = $phpFiles.Count
		PhpLint = $phpLintStatus
		Version = $pluginVersion
		Sha256 = $hash.Hash.ToLowerInvariant()
	}
}
finally {
	if ([System.IO.Directory]::Exists($tempRoot)) {
		[System.IO.Directory]::Delete($tempRoot, $true)
	}
}

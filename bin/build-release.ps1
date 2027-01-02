param(
	[string] $ArchivePath,
	[switch] $Force
)

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$repo = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$defaultArchive = Join-Path $repo 'dist\citeoryx.zip'
$zipPath = if ([string]::IsNullOrWhiteSpace($ArchivePath)) {
	$defaultArchive
} else {
	[System.IO.Path]::GetFullPath($ArchivePath)
}

if ([System.IO.Path]::GetExtension($zipPath) -ne '.zip') {
	throw "Release archive must be a ZIP file: $zipPath"
}

$parentDir = Split-Path -Parent $zipPath
if (-not [System.IO.Directory]::Exists($parentDir)) {
	New-Item -ItemType Directory -Force -Path $parentDir | Out-Null
}

if ([System.IO.File]::Exists($zipPath)) {
	if ($Force) {
		Remove-Item -LiteralPath $zipPath -Force
	} else {
		throw "Release archive already exists: $zipPath (pass -Force to overwrite)"
	}
}

$archive = [System.IO.Compression.ZipFile]::Open(
	$zipPath,
	[System.IO.Compression.ZipArchiveMode]::Create
)

try {
	$files = @()
	foreach ($path in @('citeoryx.php', 'uninstall.php', 'readme.txt', 'LICENSE')) {
		$files += Get-Item -LiteralPath (Join-Path $repo $path)
	}
	foreach ($path in @('src', 'assets\build', 'languages')) {
		$fullPath = Join-Path $repo $path
		if ([System.IO.Directory]::Exists($fullPath)) {
			$files += Get-ChildItem -LiteralPath $fullPath -Recurse -File |
				Where-Object { $_.Name -notmatch '\.sync-conflict-' }
		}
	}

	foreach ($file in ($files | Sort-Object FullName -Unique)) {
		$relative = $file.FullName.Substring($repo.Length + 1).Replace('\', '/')
		[System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
			$archive,
			$file.FullName,
			"citeoryx/$relative",
			[System.IO.Compression.CompressionLevel]::Optimal
		) | Out-Null
	}

	$archive.CreateEntry('citeoryx/languages/') | Out-Null
}
finally {
	$archive.Dispose()
}

Get-Item -LiteralPath $zipPath

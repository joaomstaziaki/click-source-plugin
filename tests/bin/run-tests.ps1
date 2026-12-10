param(
	[switch] $SkipInstall
)

$ErrorActionPreference = "Stop"
$Root = (Resolve-Path (Join-Path $PSScriptRoot "..\..")).Path
$Cache = Join-Path $Root "tests\.cache"
$Ini = Join-Path $Root "tests\bin\php.ini"
New-Item -ItemType Directory -Force -Path $Cache | Out-Null

# PHP with mysqli/mbstring: set LOCAL_PHP_DIR, or the newest Local WP PHP is used.
$PhpDir = $env:LOCAL_PHP_DIR
if ( -not $PhpDir ) {
	$lightning = Join-Path $env:USERPROFILE "AppData\Roaming\Local\lightning-services"
	$newest = Get-ChildItem -Path $lightning -Directory -Filter "php-*" -ErrorAction SilentlyContinue |
		Sort-Object Name -Descending | Select-Object -First 1
	if ( $newest ) { $PhpDir = Join-Path $newest.FullName "bin\win64" }
}
$Php = if ( $PhpDir ) { Join-Path $PhpDir "php.exe" } else { "" }
$Ext = if ( $PhpDir ) { Join-Path $PhpDir "ext" } else { "" }
if ( -not $Php -or -not ( Test-Path $Php ) ) {
	throw "Local PHP not found. Set LOCAL_PHP_DIR to a PHP folder containing php.exe (with mysqli/mbstring), install Local WP, or use npx wp-env."
}
$env:PATH = "$PhpDir;$env:PATH"
$env:PHPRC = Split-Path $Ini -Parent

$iniText = @"
extension_dir="$($Ext -replace '\\','/')"
extension=php_curl.dll
extension=php_openssl.dll
extension=php_mbstring.dll
extension=php_mysqli.dll
extension=php_pdo_mysql.dll
extension=php_fileinfo.dll
extension=php_zip.dll
date.timezone=UTC
memory_limit=512M
"@
Set-Content -Path $Ini -Value $iniText -Encoding ASCII

function Invoke-LocalPhp {
	param( [Parameter( ValueFromRemainingArguments = $true )] $PhpArgs )
	& $Php -c $Ini @PhpArgs
	if ( $LASTEXITCODE -ne 0 -and $null -ne $LASTEXITCODE ) {
		throw "php failed ($LASTEXITCODE): $PhpArgs"
	}
}

$env:WP_PHP_BINARY = $Php
$env:WP_TESTS_CONFIG_FILE_PATH = Join-Path $Root "tests\wp-tests-config.php"
$env:WP_TESTS_ABSPATH = ( Join-Path $Cache "wordpress" ) + "\"
# To run the WooCommerce-dependent tests, point WC_PLUGIN_FILE at a local
# WooCommerce install before running, e.g. a LocalWP site's
# ...\wp-content\plugins\woocommerce\woocommerce.php

if ( -not $SkipInstall ) {
	$composerPhar = Join-Path $Root "composer.phar"
	if ( -not ( Test-Path $composerPhar ) ) {
		Write-Host "Downloading composer.phar"
		Invoke-WebRequest -Uri "https://getcomposer.org/download/latest-stable/composer.phar" -OutFile $composerPhar
	}
	Write-Host "composer install"
	Invoke-LocalPhp $composerPhar "install" "--no-interaction" "--working-dir=$Root"

	$wpDir = Join-Path $Cache "wordpress"
	if ( -not ( Test-Path ( Join-Path $wpDir "wp-settings.php" ) ) ) {
		$zip = Join-Path $Cache "wordpress-latest.zip"
		Write-Host "Downloading WordPress"
		Invoke-WebRequest -Uri "https://wordpress.org/latest.zip" -OutFile $zip
		$extract = Join-Path $Cache "wp-extract"
		if ( Test-Path $extract ) { Remove-Item -Recurse -Force $extract }
		Expand-Archive -Path $zip -DestinationPath $extract -Force
		$inner = Join-Path $extract "wordpress"
		if ( Test-Path $wpDir ) { Remove-Item -Recurse -Force $wpDir }
		Move-Item $inner $wpDir
	}
}

$portProbe = @'
<?php
$ports = [10010, 10005];
foreach ($ports as $port) {
	$m = @new mysqli("127.0.0.1", "root", "root", "", (int) $port);
	if ($m && !$m->connect_error) {
		$m->query("CREATE DATABASE IF NOT EXISTS click_source_plugin_tests CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
		echo $port;
		exit(0);
	}
}
fwrite(STDERR, "Could not connect to Local MySQL on 10010 or 10005.\n");
exit(1);
'@
$portFile = Join-Path $Cache "probe-port.php"
Set-Content -Path $portFile -Value $portProbe -Encoding ASCII
$port = & $Php -c $Ini $portFile 2>$null | Select-Object -Last 1
if ( $LASTEXITCODE -ne 0 ) {
	throw "MySQL probe failed"
}
$port = ( [string] $port ).Trim()
if ( $port -notmatch '^\d+$' ) {
	throw "MySQL probe returned unexpected output: $port"
}
$env:WP_TESTS_DB_HOST = "127.0.0.1:$port"
$env:WP_TESTS_DB_NAME = "click_source_plugin_tests"
$env:WP_TESTS_DB_USER = "root"
$env:WP_TESTS_DB_PASSWORD = "root"
Write-Host "Using MySQL 127.0.0.1:$port database click_source_plugin_tests"

Write-Host "phpunit"
$phpunit = Join-Path $Root "vendor\phpunit\phpunit\phpunit"
if ( -not ( Test-Path $phpunit ) ) {
	throw "PHPUnit not installed. composer install failed?"
}
& $Php -c $Ini $phpunit "-c" ( Join-Path $Root "phpunit.xml.dist" )
exit $LASTEXITCODE

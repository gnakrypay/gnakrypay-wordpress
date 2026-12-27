<?php
/**
 * Construit dist/gnakrypay-wordpress.zip : plugin + SDK embarqué, espace de noms préfixé
 * (Gnakry\GnakryPay → GnakryPay_WP\Vendor\GnakryPay) pour ne jamais entrer en conflit avec un autre plugin.
 *
 * Usage : php bin/build.php [chemin-du-sdk]   (défaut : ../gnakrypay-php)
 */
$root = dirname( __DIR__ );
$sdk  = $argv[1] ?? $root . '/../gnakrypay-php';
if ( ! is_dir( $sdk . '/src' ) ) { fwrite( STDERR, "SDK introuvable : $sdk\n" ); exit( 1 ); }

$from = 'Gnakry\\GnakryPay';
$to   = 'GnakryPay_WP\\Vendor\\GnakryPay';
$out  = $root . '/dist/gnakrypay-wordpress';
$rm   = static function ( $d ) use ( &$rm ) { if ( ! is_dir( $d ) ) { return; } foreach ( scandir( $d ) as $f ) { if ( '.' === $f || '..' === $f ) { continue; } is_dir( "$d/$f" ) ? $rm( "$d/$f" ) : unlink( "$d/$f" ); } rmdir( $d ); };
$rm( $root . '/dist' );
mkdir( $out . '/vendor/gnakrypay/src', 0777, true );

$copy = static function ( $src, $dst ) use ( &$copy, $from, $to ) {
	@mkdir( $dst, 0777, true );
	foreach ( scandir( $src ) as $f ) {
		if ( '.' === $f || '..' === $f ) { continue; }
		if ( is_dir( "$src/$f" ) ) { $copy( "$src/$f", "$dst/$f" ); continue; }
		$c = file_get_contents( "$src/$f" );
		if ( '.php' === substr( $f, -4 ) ) { $c = str_replace( $from, $to, $c ); }
		file_put_contents( "$dst/$f", $c );
	}
};

$copy( $sdk . '/src', $out . '/vendor/gnakrypay/src' );
foreach ( array( 'includes', 'blocks', 'languages' ) as $d ) { if ( is_dir( "$root/$d" ) ) { $copy( "$root/$d", "$out/$d" ); } }
foreach ( array( 'gnakrypay-wordpress.php', 'readme.txt', 'LICENSE' ) as $f ) { if ( is_file( "$root/$f" ) ) { copy( "$root/$f", "$out/$f" ); } }
file_put_contents( "$out/includes/index.php", "<?php // Silence is golden.\n" );

file_put_contents( $out . '/vendor/autoload.php', <<<'PHP'
<?php
// Chargeur du SDK embarqué (espace de noms préfixé).
spl_autoload_register( static function ( $class ) {
	$prefix = 'GnakryPay_WP\\Vendor\\GnakryPay\\';
	if ( 0 !== strpos( $class, $prefix ) ) { return; }
	$file = __DIR__ . '/gnakrypay/src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
	if ( is_file( $file ) ) { require $file; }
} );
PHP
);

// Le code du plugin référence aussi le SDK : réécrit sur l'espace préfixé (déjà fait par $copy sur includes/).
$zip = new ZipArchive();
$zip->open( $root . '/dist/gnakrypay-wordpress.zip', ZipArchive::CREATE );
$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $out, FilesystemIterator::SKIP_DOTS ) );
foreach ( $it as $file ) {
	$zip->addFile( $file->getPathname(), 'gnakrypay-wordpress/' . str_replace( '\\', '/', substr( $file->getPathname(), strlen( $out ) + 1 ) ) );
}
$zip->close();
echo "OK : dist/gnakrypay-wordpress.zip\n";

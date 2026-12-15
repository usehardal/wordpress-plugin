<?php
/**
 * Standalone test runner. No PHPUnit or WordPress install required.
 *
 * @package Hardal_Analytics
 */

require __DIR__ . '/bootstrap.php';

$root = dirname( __DIR__ );
$iterator = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS )
);

foreach ( $iterator as $file ) {
	if ( ! $file->isFile() || 'php' !== $file->getExtension() ) {
		continue;
	}
	$path = $file->getPathname();
	if ( false !== strpos( $path, DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR ) ) {
		continue;
	}
	if ( false !== strpos( $path, DIRECTORY_SEPARATOR . 'dist' . DIRECTORY_SEPARATOR ) ) {
		continue;
	}
	$relative = ltrim( str_replace( $root, '', $path ), DIRECTORY_SEPARATOR );
	hardal_test(
		'php -l ' . $relative,
		static function () use ( $path ) {
			$output = array();
			$code   = 0;
			exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $path ) . ' 2>&1', $output, $code );
			hardal_assert_same( 0, $code, implode( "\n", $output ) );
		}
	);
}

foreach ( glob( __DIR__ . '/test-*.php' ) as $test_file ) {
	require $test_file;
}

$passed = 0;
$failed = 0;

foreach ( $GLOBALS['hardal_tests'] as $test ) {
	hardal_test_reset();
	try {
		call_user_func( $test['fn'] );
		++$passed;
		echo 'PASS ' . $test['name'] . "\n";
	} catch ( Throwable $e ) {
		++$failed;
		echo 'FAIL ' . $test['name'] . ': ' . $e->getMessage() . "\n";
	}
}

echo "\n{$passed} passed, {$failed} failed\n";
exit( $failed > 0 ? 1 : 0 );

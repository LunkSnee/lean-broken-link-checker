<?php
/**
 * Minimal self-contained test runner compatible with PHP 7.4 through PHP 8.3+.
 */

require_once __DIR__ . '/bootstrap.php';

function assert_true( $cond, $msg = 'Expected condition to be true' ) {
	if ( ! $cond ) {
		throw new RuntimeException( $msg );
	}
}

function assert_false( $cond, $msg = 'Expected condition to be false' ) {
	if ( $cond ) {
		throw new RuntimeException( $msg );
	}
}

function assert_same( $expected, $actual, $msg = '' ) {
	if ( $expected !== $actual ) {
		$prefix = $msg ? $msg . ': ' : '';
		throw new RuntimeException(
			$prefix . 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true )
		);
	}
}

$files = glob( __DIR__ . '/*Test.php' );
sort( $files );

$passed = 0;
$failed = 0;

foreach ( $files as $file ) {
	require_once $file;
	$class = basename( $file, '.php' );
	if ( ! class_exists( $class ) ) {
		echo "FAIL: class {$class} not found in {$file}\n";
		++$failed;
		continue;
	}
	$instance = new $class();
	$methods  = get_class_methods( $instance );
	sort( $methods );
	foreach ( $methods as $method ) {
		if ( 0 !== strpos( $method, 'test_' ) ) {
			continue;
		}
		Lean_BLC_Test_Harness::reset();
		try {
			$instance->$method();
			++$passed;
		} catch ( Throwable $e ) {
			++$failed;
			echo "FAIL: {$class}::{$method} - " . $e->getMessage() . "\n";
		}
	}
}

echo "{$passed} passed, {$failed} failed\n";
exit( $failed > 0 ? 1 : 0 );

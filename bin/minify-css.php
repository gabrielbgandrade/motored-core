<?php
/**
 * Conservative CSS minifier for the release zip (build-time only, never loaded by WordPress).
 *
 * CLI: php bin/minify-css.php <file>...  rewrites each file in place and prints before/after bytes.
 * Exit code is non-zero when the output is empty (input was not) or has unbalanced braces/parentheses.
 *
 * When in doubt it keeps whitespace: only comments, whitespace runs, spaces around { } ; and after a
 * top-level comma, and the last ; before } are touched. Strings and url(...) are copied verbatim.
 *
 * @package Motored\Core
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput, WordPress.PHP.DevelopmentFunctions
// phpcs:disable Universal.Files.SeparateFunctionsFromOO

/**
 * Copies a quoted string starting at $i verbatim.
 *
 * @param string $css CSS source.
 * @param int    $i   Offset of the opening quote; advanced past the closing quote.
 * @param int    $len Source length.
 * @return string The string including quotes.
 */
function motored_css_read_string( string $css, int &$i, int $len ): string {
	$quote = $css[ $i ];
	$out   = $quote;
	++$i;
	while ( $i < $len ) {
		$c    = $css[ $i ];
		$out .= $c;
		++$i;
		if ( '\\' === $c && $i < $len ) {
			$out .= $css[ $i ];
			++$i;
		} elseif ( $c === $quote ) {
			break;
		}
	}
	return $out;
}

/**
 * Reads the argument of url( ... ) from the offset after "(" through the closing ")".
 *
 * @param string $css CSS source.
 * @param int    $i   Offset right after "("; advanced past ")".
 * @param int    $len Source length.
 * @return string Verbatim text including the closing parenthesis.
 */
function motored_css_read_url( string $css, int &$i, int $len ): string {
	$out = '';
	while ( $i < $len ) {
		$c = $css[ $i ];
		if ( '"' === $c || "'" === $c ) {
			$out .= motored_css_read_string( $css, $i, $len );
			continue;
		}
		$out .= $c;
		++$i;
		if ( ')' === $c ) {
			break;
		}
	}
	return $out;
}

/**
 * Minifies a stylesheet.
 *
 * @param string $css CSS source.
 * @return string Minified CSS.
 */
function motored_minify_css( string $css ): string {
	$css   = str_replace( array( "\r\n", "\r" ), "\n", $css );
	$len   = strlen( $css );
	$out   = '';
	$depth = 0;
	$space = false;
	$i     = 0;

	while ( $i < $len ) {
		$c = $css[ $i ];

		// Comments: dropped (they still separate tokens), except /*! license ones.
		if ( '/' === $c && $i + 1 < $len && '*' === $css[ $i + 1 ] ) {
			$end = strpos( $css, '*/', $i + 2 );
			$end = false === $end ? $len : $end + 2;
			if ( $i + 2 < $len && '!' === $css[ $i + 2 ] ) {
				if ( $space && '' !== $out ) {
					$out .= ' ';
				}
				$space = false;
				$out  .= substr( $css, $i, $end - $i );
			} else {
				$space = true;
			}
			$i = $end;
			continue;
		}

		if ( ' ' === $c || "\t" === $c || "\n" === $c || "\f" === $c ) {
			$space = true;
			++$i;
			continue;
		}

		// Decide whether a pending space survives before this token.
		if ( $space ) {
			$prev = '' === $out ? '' : $out[ strlen( $out ) - 1 ];
			$drop = '' === $prev;
			if ( 0 === $depth ) {
				$drop = $drop || in_array( $prev, array( '{', '}', ';', ',' ), true ) || in_array( $c, array( '{', '}', ';' ), true );
			}
			if ( ! $drop ) {
				$out .= ' ';
			}
			$space = false;
		}

		if ( '"' === $c || "'" === $c ) {
			$out .= motored_css_read_string( $css, $i, $len );
			continue;
		}

		if ( '(' === $c ) {
			$is_url = 1 === preg_match( '/(?:^|[^a-zA-Z0-9_-])url$/i', substr( $out, -5 ) );
			++$depth;
			$out .= '(';
			++$i;
			if ( $is_url ) {
				$out .= motored_css_read_url( $css, $i, $len );
				--$depth;
			}
			continue;
		}

		if ( ')' === $c ) {
			$depth = max( 0, $depth - 1 );
		} elseif ( '}' === $c && ';' === substr( $out, -1 ) ) {
			$out = substr( $out, 0, -1 );
		}

		$out .= $c;
		++$i;
	}

	return trim( $out );
}

/**
 * Counts structural characters outside comments, strings and url(...).
 *
 * @param string $css CSS source.
 * @return array{open:int,close:int,popen:int,pclose:int}
 */
function motored_css_balance( string $css ): array {
	$len = strlen( $css );
	$n   = array(
		'open'   => 0,
		'close'  => 0,
		'popen'  => 0,
		'pclose' => 0,
	);
	$out = '';
	$i   = 0;
	while ( $i < $len ) {
		$c = $css[ $i ];
		if ( '/' === $c && $i + 1 < $len && '*' === $css[ $i + 1 ] ) {
			$end = strpos( $css, '*/', $i + 2 );
			$i   = false === $end ? $len : $end + 2;
			continue;
		}
		if ( '"' === $c || "'" === $c ) {
			motored_css_read_string( $css, $i, $len );
			continue;
		}
		++$i;
		$out .= $c;
		if ( '(' === $c ) {
			if ( 1 === preg_match( '/(?:^|[^a-zA-Z0-9_-])url\($/i', substr( $out, -5 ) ) ) {
				motored_css_read_url( $css, $i, $len );
				++$n['popen'];
				++$n['pclose'];
			} else {
				++$n['popen'];
			}
		} elseif ( ')' === $c ) {
			++$n['pclose'];
		} elseif ( '{' === $c ) {
			++$n['open'];
		} elseif ( '}' === $c ) {
			++$n['close'];
		}
	}
	return $n;
}

/**
 * CLI entry point.
 *
 * @param array<int,string> $files Files to rewrite in place.
 * @return int Exit code.
 */
function motored_minify_css_cli( array $files ): int {
	if ( array() === $files ) {
		fwrite( STDERR, "usage: php bin/minify-css.php <file>...\n" );
		return 2;
	}
	$status = 0;
	foreach ( $files as $file ) {
		$src = is_file( $file ) ? file_get_contents( $file ) : false;
		if ( false === $src ) {
			fwrite( STDERR, "error: cannot read $file\n" );
			$status = 1;
			continue;
		}
		$min = motored_minify_css( $src );
		$b   = motored_css_balance( $min );
		$a   = motored_css_balance( $src );
		if ( ( '' === $min && '' !== trim( $src ) ) || $b['open'] !== $b['close'] || $b['popen'] !== $b['pclose'] || $a['open'] !== $b['open'] ) {
			fwrite( STDERR, "error: unsafe minification of $file (left unchanged)\n" );
			$status = 1;
			continue;
		}
		file_put_contents( $file, $min );
		echo basename( $file ) . ': ' . strlen( $src ) . ' -> ' . strlen( $min ) . " bytes\n";
	}
	return $status;
}

if ( 'cli' === PHP_SAPI && isset( $argv[0] ) && realpath( $argv[0] ) === __FILE__ ) {
	exit( motored_minify_css_cli( array_slice( $argv, 1 ) ) );
}

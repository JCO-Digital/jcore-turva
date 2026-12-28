<?php
/**
 * Builds the Permissions-Policy header value from stored directives.
 *
 * @package Jcore\Turva
 */

namespace Jcore\Turva;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Queries the sources table and compiles the Permissions-Policy header string.
 */
class Permissions {

	/**
	 * Converts CSP-style `'self'` to the bare `self` Permissions-Policy expects.
	 *
	 * A single quote anywhere in the value is a syntax error that makes browsers
	 * drop the whole header, not just the directive it appears in.
	 *
	 * @param string $source Source value.
	 */
	public static function normalize_source( string $source ): string {
		$source = trim( $source );

		return 0 === strcasecmp( $source, "'self'" ) ? 'self' : $source;
	}

	/**
	 * Builds and returns the full Permissions-Policy header value, or empty string if no directives exist.
	 */
	public static function build_header(): string {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT directive, source FROM %i WHERE header_type = %s AND enabled = 1 ORDER BY directive, id',
				$wpdb->prefix . 'jcore_security_sources',
				'permissions'
			)
		);

		if ( empty( $rows ) ) {
			return '';
		}

		$directives = array();
		foreach ( $rows as $row ) {
			// Versions up to 1.15.2 stored 'self' with quotes, so normalize on output too.
			$directives[ $row->directive ][] = self::normalize_source( $row->source );
		}

		$parts = array();
		foreach ( $directives as $directive => $sources ) {
			// An empty source denies the feature, so it means nothing next to a real one.
			$sources = array_unique( array_filter( $sources, static fn( $source ) => '' !== $source ) );
			$parts[] = $directive . '=(' . implode( ' ', $sources ) . ')';
		}

		return implode( ', ', $parts );
	}
}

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
	 * Splits a source value into the origins a browser understands and the rest.
	 *
	 * Accepts CSP habits and corrects them: `'self'` becomes `self`, a bare or
	 * single-quoted URL gets the double quotes the header needs, and `'none'`
	 * becomes an empty list. One syntax error makes browsers drop the whole
	 * header, so nothing outside `valid` may be sent.
	 *
	 * @param string $source Source value, possibly several separated by spaces.
	 *
	 * @return array{valid: string[], invalid: string[]}
	 */
	public static function parse_source( string $source ): array {
		$source = trim( $source );
		if ( str_starts_with( $source, '(' ) && str_ends_with( $source, ')' ) ) {
			$source = substr( $source, 1, -1 );
		}

		$valid   = array();
		$invalid = array();
		foreach ( preg_split( '/\s+/', $source, -1, PREG_SPLIT_NO_EMPTY ) as $token ) {
			$value   = trim( $token, "'\"" );
			$keyword = strtolower( $value );

			if ( 'none' === $keyword ) {
				continue;
			}

			if ( in_array( $keyword, array( 'self', '*' ), true ) ) {
				$valid[] = $keyword;
			} elseif ( preg_match( '#^(https?|wss?)://[a-z0-9*\[][a-z0-9\-._~:/?\#\[\]@!$&*+=%]*$#i', $value ) ) {
				$valid[] = '"' . $value . '"';
			} else {
				$invalid[] = $token;
			}
		}

		return array(
			'valid'   => array_values( array_unique( $valid ) ),
			'invalid' => $invalid,
		);
	}

	/**
	 * Returns the feature name in the form the header needs, or an empty string if it is not a valid name.
	 *
	 * @param string $directive Feature name, e.g. `camera`.
	 */
	public static function normalize_directive( string $directive ): string {
		$directive = strtolower( trim( $directive ) );

		return preg_match( '/^[a-z][a-z0-9_-]*$/', $directive ) ? $directive : '';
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
			$directive = self::normalize_directive( $row->directive );
			if ( '' === $directive ) {
				continue;
			}

			// Versions up to 1.15.2 stored values unchecked, so clean them on output too.
			// A directive left with no valid source denies the feature.
			$directives[ $directive ] = array_merge(
				$directives[ $directive ] ?? array(),
				self::parse_source( $row->source )['valid']
			);
		}

		$parts = array();
		foreach ( $directives as $directive => $sources ) {
			$parts[] = $directive . '=(' . implode( ' ', array_unique( $sources ) ) . ')';
		}

		return implode( ', ', $parts );
	}
}

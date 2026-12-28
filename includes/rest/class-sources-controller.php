<?php
/**
 * REST routes for the CSP and Permissions-Policy source rows.
 *
 * @package Jcore\Turva
 */

namespace Jcore\Turva\Rest;

use Jcore\Turva\Compat;
use Jcore\Turva\Csp;
use Jcore\Turva\Database;
use Jcore\Turva\Permissions;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads and writes the rows the two policy headers are built from.
 */
final class Sources_Controller extends Controller {

	/**
	 * Route base.
	 *
	 * @var string
	 */
	protected $rest_base = 'sources';

	/**
	 * Registers the source routes.
	 *
	 * @return void
	 */
	public function register_routes(): void {
		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base,
			array(
				$this->route(
					\WP_REST_Server::READABLE,
					'get_items',
					array(
						'header_type' => array(
							'type'              => 'string',
							'enum'              => array( 'csp', 'permissions' ),
							'sanitize_callback' => 'sanitize_text_field',
						),
					)
				),
				$this->route( \WP_REST_Server::CREATABLE, 'create_item', $this->source_args( true ) ),
				$this->route(
					\WP_REST_Server::DELETABLE,
					'delete_items',
					array(
						'ids' => array(
							'type'     => 'array',
							'required' => true,
							'items'    => array( 'type' => 'integer' ),
						),
					)
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/import',
			$this->route(
				\WP_REST_Server::CREATABLE,
				'import_items',
				array(
					'header_type' => array(
						'type'              => 'string',
						'enum'              => array( 'csp', 'permissions' ),
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'directives'  => array(
						'type'     => 'array',
						'required' => true,
						'items'    => array(
							'type'       => 'object',
							'properties' => array(
								'directive' => array( 'type' => 'string' ),
								'source'    => array( 'type' => 'string' ),
							),
						),
					),
					'action'      => array(
						'type'              => 'string',
						'enum'              => array( 'merge', 'replace' ),
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'dry_run'     => array(
						'type'    => 'boolean',
						'default' => false,
					),
				)
			)
		);

		register_rest_route(
			$this->namespace,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				$this->route( \WP_REST_Server::EDITABLE, 'update_item', $this->source_args( false ) ),
				$this->route( \WP_REST_Server::DELETABLE, 'delete_item' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/jcore2/policies',
			$this->route(
				\WP_REST_Server::READABLE,
				'get_jcore2_policies',
				array(
					'header_type' => array(
						'type'              => 'string',
						'enum'              => array( 'csp', 'permissions' ),
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				)
			)
		);
	}

	/**
	 * GET /sources — every source, optionally filtered by header type.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_items( $request ): \WP_REST_Response {
		global $wpdb;

		$header_type = $request->get_param( 'header_type' );

		if ( $header_type ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i WHERE header_type = %s ORDER BY directive, id',
					Database::table( 'sources' ),
					$header_type
				)
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM %i ORDER BY header_type, directive, id',
					Database::table( 'sources' )
				)
			);
		}

		return rest_ensure_response( array_map( array( $this, 'prepare_source' ), $rows ) );
	}

	/**
	 * POST /sources — adds one source row.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function create_item( $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$header_type = $request->get_param( 'header_type' );
		$directive   = $request->get_param( 'directive' );
		$source      = $this->normalize_source( $header_type, $request->get_param( 'source' ) );
		$enabled     = (int) $request->get_param( 'enabled' );

		if ( is_wp_error( $source ) ) {
			return $source;
		}

		if ( 'permissions' === $header_type ) {
			$directive = Permissions::normalize_directive( $directive );
			if ( '' === $directive ) {
				return new \WP_Error(
					'invalid_directive',
					__( 'Feature names can only contain letters, numbers, hyphens and underscores.', 'jcore-turva' ),
					array( 'status' => 400 )
				);
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$inserted = $wpdb->insert(
			Database::table( 'sources' ),
			array(
				'header_type' => $header_type,
				'directive'   => $directive,
				'source'      => $source,
				'enabled'     => $enabled,
			),
			array( '%s', '%s', '%s', '%d' )
		);

		if ( ! $inserted ) {
			return new \WP_Error( 'db_insert_failed', 'Could not create source.', array( 'status' => 500 ) );
		}

		$row = $this->get_source( (int) $wpdb->insert_id );
		if ( ! $row ) {
			return new \WP_Error( 'db_insert_failed', 'Could not read the created source.', array( 'status' => 500 ) );
		}

		// Allowing an origin unblocks the feature, so drop the empty source that denied it.
		if ( 'permissions' === $header_type && '' !== $source && $enabled ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete(
				Database::table( 'sources' ),
				array(
					'header_type' => $header_type,
					'directive'   => $directive,
					'source'      => '',
				),
				array( '%s', '%s', '%s' )
			);
		}

		Csp::flush_policy_cache();

		return rest_ensure_response( $this->prepare_source( $row ) );
	}

	/**
	 * PUT/PATCH /sources/{id} — updates the value or the enabled flag.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function update_item( $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$id   = (int) $request->get_param( 'id' );
		$data = array_filter(
			array(
				'source'  => $request->get_param( 'source' ),
				'enabled' => $request->has_param( 'enabled' ) ? (int) $request->get_param( 'enabled' ) : null,
			),
			static fn( $value ) => null !== $value
		);

		if ( empty( $data ) ) {
			return new \WP_Error( 'no_data', 'No updatable fields provided.', array( 'status' => 400 ) );
		}

		$row = $this->get_source( $id );
		if ( ! $row ) {
			return new \WP_Error( 'not_found', 'Source not found.', array( 'status' => 404 ) );
		}

		if ( isset( $data['source'] ) ) {
			$data['source'] = $this->normalize_source( $row->header_type, $data['source'] );
			if ( is_wp_error( $data['source'] ) ) {
				return $data['source'];
			}
		}

		$formats = array_map( static fn( $key ) => 'enabled' === $key ? '%d' : '%s', array_keys( $data ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->update( Database::table( 'sources' ), $data, array( 'id' => $id ), $formats, array( '%d' ) );
		Csp::flush_policy_cache();

		$row = $this->get_source( $id );
		if ( ! $row ) {
			return new \WP_Error( 'not_found', 'Source not found.', array( 'status' => 404 ) );
		}

		return rest_ensure_response( $this->prepare_source( $row ) );
	}

	/**
	 * DELETE /sources — removes several rows at once.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_items( $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$ids = array_map( 'intval', (array) $request->get_param( 'ids' ) );
		if ( empty( $ids ) ) {
			return new \WP_Error( 'invalid_ids', 'No IDs provided.', array( 'status' => 400 ) );
		}

		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $placeholders is a generated list of %d.
				"DELETE FROM %i WHERE id IN ($placeholders)",
				array_merge( array( Database::table( 'sources' ) ), $ids )
			)
		);

		if ( false === $deleted ) {
			return new \WP_Error( 'db_delete_failed', 'Could not delete sources.', array( 'status' => 500 ) );
		}

		Csp::flush_policy_cache();

		return rest_ensure_response(
			array(
				'success' => true,
				'deleted' => $deleted,
			)
		);
	}

	/**
	 * DELETE /sources/{id} — removes one row.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function delete_item( $request ): \WP_REST_Response|\WP_Error {
		global $wpdb;

		$id = (int) $request->get_param( 'id' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->delete( Database::table( 'sources' ), array( 'id' => $id ), array( '%d' ) );

		if ( ! $deleted ) {
			return new \WP_Error( 'not_found', 'Source not found.', array( 'status' => 404 ) );
		}

		Csp::flush_policy_cache();

		return rest_ensure_response(
			array(
				'deleted' => true,
				'id'      => $id,
			)
		);
	}

	/**
	 * POST /sources/import — merges or replaces a whole policy at once. With
	 * dry_run it only reports what would be left out, for the import preview.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 *
	 * @return \WP_REST_Response
	 */
	public function import_items( $request ): \WP_REST_Response {
		global $wpdb;

		$header_type = $request->get_param( 'header_type' );
		$directives  = $request->get_param( 'directives' );
		$action      = $request->get_param( 'action' );
		$dry_run     = (bool) $request->get_param( 'dry_run' );
		$table       = Database::table( 'sources' );

		$skipped = array();
		$sources = array();

		foreach ( $directives as $item ) {
			$directive = strtolower( sanitize_text_field( $item['directive'] ) );
			$source    = sanitize_text_field( $item['source'] );

			if ( 'permissions' === $header_type ) {
				if ( '' === Permissions::normalize_directive( $directive ) ) {
					$skipped[ $directive ] = true;
					continue;
				}

				// Leaving out an unusable source must not re-allow the feature, so
				// an empty one is kept when nothing else is left.
				$source = implode( ' ', Permissions::parse_source( $source )['valid'] );
			}

			// Generated policies often carry report-uri, report-to, sandbox and
			// the like, which Turva either adds itself or doesn't manage.
			if ( 'csp' === $header_type && ! in_array( $directive, Csp::DIRECTIVES, true ) ) {
				$skipped[ $directive ] = true;
				continue;
			}

			$sources[ $directive ][] = $source;
		}

		if ( 'permissions' === $header_type ) {
			foreach ( $sources as $directive => $directive_sources ) {
				$allowed               = array_filter( $directive_sources, static fn( $source ) => '' !== $source );
				$sources[ $directive ] = array_unique( empty( $allowed ) ? array( '' ) : $allowed );
			}
		}

		// With multi-domain support on, regional Google variants are added at
		// output time, so importing them all would only clutter the list.
		$redundant = array();
		$settings  = get_option( Database::SETTINGS_OPTION, array() );
		if ( 'csp' === $header_type && ! empty( $settings['google_multi_domain'] ) ) {
			foreach ( Csp::GOOGLE_EXPANDED_DIRECTIVES as $directive ) {
				if ( empty( $sources[ $directive ] ) ) {
					continue;
				}

				$existing = array();
				if ( 'merge' === $action ) {
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery
					$existing = $wpdb->get_col(
						$wpdb->prepare(
							'SELECT source FROM %i WHERE header_type = %s AND directive = %s AND enabled = 1',
							$table,
							$header_type,
							$directive
						)
					);
				}

				$filtered                = Csp::filter_redundant_google_sources( $sources[ $directive ], $existing );
				$sources[ $directive ]   = $filtered['keep'];
				$redundant[ $directive ] = $filtered['redundant'];
			}
		}

		$response = array(
			'success'   => true,
			'skipped'   => array_keys( $skipped ),
			'redundant' => (object) array_filter( $redundant ),
		);

		if ( $dry_run ) {
			return rest_ensure_response( $response );
		}

		if ( 'replace' === $action ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $table, array( 'header_type' => $header_type ), array( '%s' ) );
		}

		foreach ( $sources as $directive => $directive_sources ) {
			foreach ( $directive_sources as $source ) {
				$this->import_source( $table, $header_type, $directive, $source, $action );
			}
		}

		Csp::flush_policy_cache();

		return rest_ensure_response( $response );
	}

	/**
	 * Inserts one imported source row, unless merging and it already exists.
	 *
	 * @param string $table       Sources table name.
	 * @param string $header_type Header type.
	 * @param string $directive   Directive name.
	 * @param string $source      Source value.
	 * @param string $action      'merge' or 'replace'.
	 */
	private function import_source( string $table, string $header_type, string $directive, string $source, string $action ): void {
		global $wpdb;

		if ( 'merge' === $action ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$exists = $wpdb->get_var(
					$wpdb->prepare(
						'SELECT COUNT(*) FROM %i WHERE header_type = %s AND directive = %s AND source = %s',
						$table,
						$header_type,
						$directive,
						$source
					)
				);

			if ( $exists ) {
				return;
			}
		}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->insert(
				$table,
				array(
					'header_type' => $header_type,
					'directive'   => $directive,
					'source'      => $source,
					'enabled'     => 1,
				),
				array( '%s', '%s', '%s', '%d' )
			);
	}

	/**
	 * GET /jcore2/policies — the JCORE 2 theme policy as importable pairs.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_jcore2_policies( $request ): \WP_REST_Response {
		return rest_ensure_response(
			array(
				'available'  => Compat::is_jcore2_detected(),
				'directives' => Compat::get_jcore2_directives( $request->get_param( 'header_type' ) ),
			)
		);
	}

	/**
	 * Normalizes a source value for the header it belongs to, or rejects it.
	 *
	 * @param string $header_type Header type.
	 * @param string $source      Source value. Empty denies the feature.
	 *
	 * @return string|\WP_Error
	 */
	private function normalize_source( string $header_type, string $source ): string|\WP_Error {
		if ( 'permissions' !== $header_type || '' === $source ) {
			return $source;
		}

		$parsed = Permissions::parse_source( $source );

		if ( ! empty( $parsed['invalid'] ) ) {
			return new \WP_Error(
				'invalid_source',
				__( 'Use *, self or a full origin such as "https://example.com".', 'jcore-turva' ),
				array( 'status' => 400 )
			);
		}

		// Saved next to other sources, an empty one would silently do nothing.
		if ( empty( $parsed['valid'] ) ) {
			return new \WP_Error(
				'empty_source',
				__( 'To deny this feature everywhere, use "Block feature" instead.', 'jcore-turva' ),
				array( 'status' => 400 )
			);
		}

		return implode( ' ', $parsed['valid'] );
	}

	/**
	 * Reads one source row.
	 *
	 * @param int $id Row ID.
	 *
	 * @return object|null
	 */
	private function get_source( int $id ): ?object {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Database::table( 'sources' ), $id )
		);
	}

	/**
	 * Casts a raw row so the REST response is properly typed.
	 *
	 * @param object $row Raw database row.
	 *
	 * @return array<string, mixed>
	 */
	private function prepare_source( object $row ): array {
		return array(
			'id'          => (int) $row->id,
			'header_type' => $row->header_type,
			'directive'   => $row->directive,
			'source'      => $row->source,
			'enabled'     => (bool) (int) $row->enabled,
			'created_at'  => $row->created_at,
		);
	}

	/**
	 * Argument schema shared by the create and update routes.
	 *
	 * @param bool $require_all Whether every field is required, as on create.
	 *
	 * @return array<string, mixed>
	 */
	private function source_args( bool $require_all ): array {
		$args = array(
			'header_type' => array(
				'type'              => 'string',
				'enum'              => array( 'csp', 'permissions' ),
				'required'          => $require_all,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'directive'   => array(
				'type'              => 'string',
				'required'          => $require_all,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'source'      => array(
				'type'              => 'string',
				'required'          => $require_all,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'enabled'     => array(
				'type' => 'boolean',
			),
		);

		// Only on create: a default on update would re-enable a disabled source
		// whenever its value is edited.
		if ( $require_all ) {
			$args['enabled']['default'] = true;
		}

		return $args;
	}
}

<?php
/**
 * Search Console REST controller.
 *
 * @package Citeoryx\Rest\Controllers
 */

namespace Citeoryx\Rest\Controllers;

use Citeoryx\Application\Search\SearchIntegrationHealth;
use Citeoryx\Core\Capabilities;
use Citeoryx\Integrations\SearchConsole\GoogleOAuth;
use Citeoryx\Integrations\SearchConsole\GoogleSearchConsole;
use WP_REST_Request;

/**
 * Exposes Google Search Console integration endpoints.
 */
class SearchConsoleController extends BaseController {

	/**
	 * Register routes.
	 *
	 * @param string $namespace REST namespace.
	 * @return void
	 */
	public function register( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/integrations/gsc',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_status' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/integrations/gsc/client',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'save_client' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'client_id'     => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'client_secret' => array(
							'required' => true,
							'type'     => 'string',
						),
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/integrations/gsc/disconnect',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'disconnect' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/integrations/gsc/validate',
			array(
				array(
					'methods'             => 'POST',
					'callback'            => array( $this, 'validate_connection' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/integrations/gsc/metrics',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_metrics' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'start_date' => array(
							'required' => false,
							'type'     => 'string',
						),
						'end_date'   => array(
							'required' => false,
							'type'     => 'string',
						),
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/integrations/gsc/queries',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_queries_for_url' ),
					'permission_callback' => array( $this, 'check_permission' ),
					'args'                => array(
						'url'        => array(
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'esc_url_raw',
						),
						'start_date' => array(
							'required' => false,
							'type'     => 'string',
						),
						'end_date'   => array(
							'required' => false,
							'type'     => 'string',
						),
					),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/integrations/gsc/sites',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_sites' ),
					'permission_callback' => array( $this, 'check_permission' ),
				),
			)
		);
	}

	/**
	 * Permission check.
	 *
	 * @return bool
	 */
	public function check_permission(): bool {
		return $this->check_cap( Capabilities::MANAGE_INTEGRATIONS );
	}

	/**
	 * Get connection status.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_status(): \WP_REST_Response {
		$oauth             = $this->container->get( GoogleOAuth::class );
		$client            = $oauth->get_client();
		$result_key        = GoogleOAuth::connection_result_transient_key();
		$connection_result = get_transient( $result_key );

		if ( $connection_result ) {
			delete_transient( $result_key );
		}

		return $this->success(
			array(
				'connected'         => $oauth->is_connected(),
				'has_credentials'   => ! empty( $client['client_id'] ),
				'auth_url'          => $oauth->get_auth_url(),
				'redirect_uri'      => $oauth->get_redirect_uri(),
				'connection_result' => $connection_result ?: null,
				'health'            => $this->container->get( SearchIntegrationHealth::class )->get( 'google_search_console' ),
			)
		);
	}

	/**
	 * Save OAuth client credentials.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function save_client( WP_REST_Request $request ): \WP_REST_Response {
		$client_id     = sanitize_text_field( (string) $request->get_param( 'client_id' ) );
		$client_secret = trim( (string) $request->get_param( 'client_secret' ) );
		if ( '' === $client_id || '' === $client_secret ) {
			return $this->error( __( 'Google OAuth Client ID and Client Secret are required.', 'citeoryx' ), 400 );
		}

		$oauth = $this->container->get( GoogleOAuth::class );
		if ( ! $oauth->save_client( $client_id, $client_secret ) ) {
			return $this->error( __( 'Unable to store Google OAuth credentials securely.', 'citeoryx' ), 500 );
		}
		$this->container->get( SearchIntegrationHealth::class )->clear( 'google_search_console' );

		return $this->success(
			array(
				'saved'    => true,
				'auth_url' => $oauth->get_auth_url(),
			)
		);
	}

	/**
	 * Disconnect from GSC.
	 *
	 * @return \WP_REST_Response
	 */
	public function disconnect(): \WP_REST_Response {
		$oauth = $this->container->get( GoogleOAuth::class );
		$oauth->disconnect();
		$this->container->get( SearchIntegrationHealth::class )->clear( 'google_search_console' );
		return $this->success( array( 'disconnected' => true ) );
	}

	/**
	 * Validate the current Google Search Console connection.
	 *
	 * @return \WP_REST_Response
	 */
	public function validate_connection(): \WP_REST_Response {
		$gsc    = $this->container->get( GoogleSearchConsole::class );
		$health = $this->container->get( SearchIntegrationHealth::class );
		$result = $gsc->validate_connection();

		if ( $result['valid'] ) {
			$state = $health->record_success( 'google_search_console', $result['message'] );
		} elseif ( 'error' === $result['status'] ) {
			$state = $health->record_failure( 'google_search_console', $result['message'] );
		} else {
			$health->clear( 'google_search_console' );
			$state = $health->get( 'google_search_console' );
		}

		$result['health'] = $state;
		return $this->success( $result );
	}

	/**
	 * Get site-level metrics.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_metrics( WP_REST_Request $request ): \WP_REST_Response {
		$gsc = $this->container->get( GoogleSearchConsole::class );
		if ( ! $gsc->is_connected() ) {
			return $this->error( __( 'Google Search Console is not connected.', 'citeoryx' ), 400 );
		}

		$end   = $this->resolve_date_param( $request, 'end_date', '-3 days' );
		$start = $this->resolve_date_param( $request, 'start_date', '-35 days' );
		if ( null === $start || null === $end || $start > $end ) {
			return $this->error( __( 'Invalid date range. Expected YYYY-MM-DD.', 'citeoryx' ), 400 );
		}

		$rows = $gsc->get_metrics( $start, $end );
		if ( $gsc->get_last_error() ) {
			return $this->error( (string) $gsc->get_last_error(), 502 );
		}

		return $this->success(
			array(
				'start_date' => $start,
				'end_date'   => $end,
				'rows'       => $rows,
			)
		);
	}

	/**
	 * Get search queries for a specific URL.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function get_queries_for_url( WP_REST_Request $request ): \WP_REST_Response {
		$gsc = $this->container->get( GoogleSearchConsole::class );
		if ( ! $gsc->is_connected() ) {
			return $this->error( __( 'Google Search Console is not connected.', 'citeoryx' ), 400 );
		}

		$url   = (string) $request->get_param( 'url' );
		$end   = $this->resolve_date_param( $request, 'end_date', '-3 days' );
		$start = $this->resolve_date_param( $request, 'start_date', '-35 days' );
		if ( null === $start || null === $end || $start > $end ) {
			return $this->error( __( 'Invalid date range. Expected YYYY-MM-DD.', 'citeoryx' ), 400 );
		}

		$queries = $gsc->get_queries_for_url( $url, $start, $end );
		if ( $gsc->get_last_error() ) {
			return $this->error( (string) $gsc->get_last_error(), 502 );
		}

		return $this->success(
			array(
				'url'     => $url,
				'queries' => $queries,
			)
		);
	}

	/**
	 * List verified sites.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_sites(): \WP_REST_Response {
		$gsc = $this->container->get( GoogleSearchConsole::class );
		if ( ! $gsc->is_connected() ) {
			return $this->error( __( 'Google Search Console is not connected.', 'citeoryx' ), 400 );
		}

		$sites = $gsc->list_sites();
		if ( $gsc->get_last_error() ) {
			return $this->error( (string) $gsc->get_last_error(), 502 );
		}

		return $this->success( array( 'sites' => $sites ) );
	}

	/**
	 * Resolve and validate an optional YYYY-MM-DD date parameter.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param string          $name     Parameter name.
	 * @param string          $fallback Relative UTC fallback.
	 * @return string|null
	 */
	private function resolve_date_param( WP_REST_Request $request, string $name, string $fallback ): ?string {
		$value = $request->get_param( $name );
		if ( null === $value || '' === $value ) {
			return gmdate( 'Y-m-d', strtotime( $fallback ) );
		}
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches ) ) {
			return null;
		}
		if ( ! checkdate( (int) $matches[2], (int) $matches[3], (int) $matches[1] ) ) {
			return null;
		}

		return $value;
	}
}

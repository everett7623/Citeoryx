<?php
/**
 * Safe HTTP client.
 *
 * @package Citeoryx\Infrastructure\Http
 */

namespace Citeoryx\Infrastructure\Http;

/**
 * HTTP client with SSRF protection.
 */
class HttpClient {

	/**
	 * Default request args.
	 *
	 * @var array<string, mixed>
	 */
	private array $default_args = array(
		'timeout'             => 30,
		'redirection'         => 3,
		'stream'              => false,
		'limit_response_size' => 5 * MB_IN_BYTES,
	);

	/**
	 * GET request.
	 *
	 * @param string               $url URL.
	 * @param array<string, mixed> $args Args.
	 * @return array{success: bool, body: string, code: int, error: string}
	 */
	public function get( string $url, array $args = array() ): array {
		if ( ! $this->is_safe_url( $url ) ) {
			return array(
				'success' => false,
				'body'    => '',
				'code'    => 0,
				'error'   => __( 'URL is not safe to request.', 'citeoryx' ),
			);
		}

		$args     = array_merge( $this->default_args, $args );
		$response = wp_safe_remote_get( $url, $args );

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'body'    => '',
				'code'    => 0,
				'error'   => $response->get_error_message(),
			);
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		return array(
			'success' => $code >= 200 && $code < 300,
			'body'    => $body,
			'code'    => (int) $code,
			'error'   => '',
		);
	}

	/**
	 * HEAD request.
	 *
	 * @param string               $url URL.
	 * @param array<string, mixed> $args Args.
	 * @return array{success: bool, body: string, code: int, error: string}
	 */
	public function head( string $url, array $args = array() ): array {
		if ( ! $this->is_safe_url( $url ) ) {
			return array(
				'success' => false,
				'body'    => '',
				'code'    => 0,
				'error'   => __( 'URL is not safe to request.', 'citeoryx' ),
			);
		}

		$args     = array_merge( $this->default_args, $args );
		$response = wp_safe_remote_head( $url, $args );

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'body'    => '',
				'code'    => 0,
				'error'   => $response->get_error_message(),
			);
		}

		$code = wp_remote_retrieve_response_code( $response );

		return array(
			'success' => $code >= 200 && $code < 300,
			'body'    => '',
			'code'    => (int) $code,
			'error'   => '',
		);
	}

	/**
	 * Validate an outbound URL against SSRF and private-network targets.
	 *
	 * @param string $url           URL to validate.
	 * @param bool   $require_https Whether only HTTPS URLs are permitted.
	 * @return bool
	 */
	public static function is_safe_outbound_url( string $url, bool $require_https = false ): bool {
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
			return false;
		}

		$allowed_schemes = $require_https ? array( 'https' ) : array( 'http', 'https' );
		$scheme          = strtolower( (string) ( $parsed['scheme'] ?? '' ) );
		if ( ! in_array( $scheme, $allowed_schemes, true ) ) {
			return false;
		}

		if ( $require_https && ( isset( $parsed['user'] ) || isset( $parsed['pass'] ) || isset( $parsed['fragment'] ) ) ) {
			return false;
		}

		if ( function_exists( 'wp_http_validate_url' ) && false === wp_http_validate_url( $url ) ) {
			return false;
		}

		$host = strtolower( trim( (string) $parsed['host'], '[]' ) );
		if (
			'' === $host ||
			'localhost' === $host ||
			str_ends_with( $host, '.localhost' ) ||
			in_array( $host, array( '0.0.0.0', '169.254.169.254', '::1', '::' ), true )
		) {
			return false;
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return self::is_public_ip( $host );
		}

		if ( function_exists( 'dns_get_record' ) ) {
			$records = @dns_get_record( $host, DNS_A | DNS_AAAA ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- DNS lookups may emit warnings on invalid or offline hosts.
			if ( is_array( $records ) ) {
				foreach ( $records as $record ) {
					$ip = $record['ip'] ?? $record['ipv6'] ?? null;
					if ( is_string( $ip ) && '' !== $ip && ! self::is_public_ip( $ip ) ) {
						return false;
					}
				}
			}
		}

		return true;
	}

	/**
	 * Check whether an IP address (IPv4, IPv6, or IPv4-mapped IPv6) is publicly routable.
	 *
	 * @param string $ip IP address.
	 * @return bool
	 */
	private static function is_public_ip( string $ip ): bool {
		if ( false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}

		$packed = @inet_pton( $ip ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Guard against malformed IP literals.
		if ( is_string( $packed ) && 16 === strlen( $packed ) ) {
			// Detect IPv4-mapped IPv6 addresses (::ffff:0:0/96) and validate the embedded IPv4 address.
			if ( "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff" === substr( $packed, 0, 12 ) ) {
				$mapped_v4 = @inet_ntop( substr( $packed, 12, 4 ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( ! is_string( $mapped_v4 ) || false === filter_var( $mapped_v4, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Check if URL is safe.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	private function is_safe_url( string $url ): bool {
		return self::is_safe_outbound_url( $url, false );
	}
}

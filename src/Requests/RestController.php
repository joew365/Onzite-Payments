<?php
namespace Onzite\Payments\Requests;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class RestController {
	private const ROUTE = '/onzite-payments/v1/requests';
	private const BY_KEY = '/requests/by-key/(?P<source_request_id>[^/]+)';

	public static function hooks(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_filter( 'rest_pre_dispatch', array( self::class, 'restrict_identity' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'format_validation_error' ), 10, 3 );
		add_filter( 'wp_authenticate_user', array( self::class, 'restrict_xmlrpc' ) );
		add_action( 'wp_authenticate_application_password_errors', array( self::class, 'restrict_xmlrpc_app_password' ), 10, 2 );
	}

	public static function routes(): void {
		register_rest_route(
			'onzite-payments/v1',
			'/requests',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'register' ),
				'permission_callback' => array( self::class, 'permission' ),
				'args'                => array(
					'expires_at' => array(
						'required'          => true,
						'validate_callback' => static fn( $value ) => null !== RequestTerms::expiry( $value ),
					),
				),
			)
		);
		foreach ( array( 'status' => 'GET', 'revoke' => 'POST' ) as $operation => $method ) {
			register_rest_route(
				'onzite-payments/v1',
				self::BY_KEY . ( 'revoke' === $operation ? '/revoke' : '' ),
				array(
					'methods'             => $method,
					'callback'            => static fn( WP_REST_Request $request ) => self::access( $request, $operation ),
					'permission_callback' => array( self::class, 'permission' ),
				)
			);
		}
	}

	private static function operation( WP_REST_Request $request ): ?string {
		$route = $request->get_route();
		$method = $request->get_method();
		if ( self::ROUTE === $route && 'POST' === $method ) {
			return 'register';
		}
		$by_key = '/onzite-payments/v1' . self::BY_KEY;
		if ( 'GET' === $method && preg_match( '#\A' . $by_key . '\z#', $route ) ) {
			return 'status';
		}
		if ( 'POST' === $method && preg_match( '#\A' . $by_key . '/revoke\z#', $route ) ) {
			return 'revoke';
		}
		return null;
	}

	private static function sources_for_user( int $user_id ): array {
		return array_filter(
			RequestService::config()['sources'] ?? array(),
			static fn( $binding ) => 'rest' === ( $binding['transport'] ?? null ) && $user_id === ( $binding['user_id'] ?? null )
		);
	}

	public static function restrict_identity( $result, $server, WP_REST_Request $request ) {
		if ( self::sources_for_user( get_current_user_id() ) ) {
			// Limit the integration identity even on routes whose own permission would allow it.
			return self::operation( $request ) ? $result : RequestService::forbidden();
		}
		return $result;
	}

	public static function restrict_xmlrpc( $user ) {
		if ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST && $user instanceof \WP_User && self::sources_for_user( $user->ID ) ) {
			return RequestService::forbidden();
		}
		return $user;
	}

	public static function restrict_xmlrpc_app_password( WP_Error $error, \WP_User $user ): void {
		$restriction = self::restrict_xmlrpc( $user );
		if ( is_wp_error( $restriction ) ) {
			$error->merge_from( $restriction );
		}
	}

	public static function permission( WP_REST_Request $request ): bool|WP_Error {
		$user = get_current_user_id();
		if ( ! $user ) {
			return new WP_Error( 'unauthenticated', 'Authentication is required.', array( 'status' => 401 ) );
		}
		$sources = self::sources_for_user( $user );
		$operation = self::operation( $request );
		if ( ! is_ssl() || ! rest_get_authenticated_app_password() || 1 !== count( $sources ) ||
			null === $operation || ! in_array( $operation, reset( $sources )['operations'] ?? array(), true ) ) {
			return RequestService::forbidden();
		}
		return true;
	}

	public static function format_validation_error( $response, $handler, WP_REST_Request $request ) {
		if ( self::operation( $request ) && is_wp_error( $response ) &&
			in_array( $response->get_error_code(), array( 'rest_invalid_json', 'rest_invalid_param', 'rest_missing_callback_param' ), true ) ) {
			// WordPress validates arguments before the permission callback. Preserve the authentication contract.
			$permission = self::permission( $request );
			return is_wp_error( $permission ) ? $permission : RequestTerms::invalid();
		}
		return $response;
	}

	public static function register( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$source = array_key_first( self::sources_for_user( get_current_user_id() ) );
		$terms = $request->get_json_params();
		if ( ! is_array( $terms ) || array_diff( array_keys( $request->get_query_params() ), array( 'rest_route' ) ) ) {
			return RequestTerms::invalid();
		}
		$result = ( new RequestService() )->register( $source, 'rest', $terms );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return new WP_REST_Response( $result['receipt'], $result['created'] ? 201 : 200 );
	}

	private static function access( WP_REST_Request $request, string $operation ): WP_REST_Response|WP_Error {
		$body = $request->get_body();
		if ( array_diff( array_keys( $request->get_query_params() ), array( 'rest_route' ) ) ||
			( 'status' === $operation && '' !== $body ) ||
			( 'revoke' === $operation && ( ! $request->is_json_content_type() || ! preg_match( '/\A[ \t\r\n]*\{[ \t\r\n]*\}[ \t\r\n]*\z/', $body ) ) ) ) {
			return RequestTerms::invalid();
		}
		$source = array_key_first( self::sources_for_user( get_current_user_id() ) );
		$key = $request->get_url_params()['source_request_id'];
		$result = ( new RequestService() )->access( $source, 'rest', $key, $operation );
		return is_wp_error( $result ) ? $result : new WP_REST_Response( $result, 200 );
	}
}

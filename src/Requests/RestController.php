<?php
namespace Onzite\Payments\Requests;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class RestController {
	private const ROUTE = '/onzite-payments/v1/requests';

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
	}

	private static function sources_for_user( int $user_id ): array {
		return array_filter(
			RequestService::config()['sources'] ?? array(),
			static fn( $binding ) => 'rest' === ( $binding['transport'] ?? null ) && $user_id === ( $binding['user_id'] ?? null )
		);
	}

	public static function restrict_identity( $result, $server, WP_REST_Request $request ) {
		if ( self::sources_for_user( get_current_user_id() ) &&
			( self::ROUTE !== $request->get_route() || 'POST' !== $request->get_method() ) ) {
			return RequestService::forbidden();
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

	public static function permission(): bool|WP_Error {
		$user = get_current_user_id();
		if ( ! $user ) {
			return new WP_Error( 'unauthenticated', 'Authentication is required.', array( 'status' => 401 ) );
		}
		$sources = self::sources_for_user( $user );
		if ( ! is_ssl() || ! rest_get_authenticated_app_password() || 1 !== count( $sources ) ||
			! in_array( 'register', reset( $sources )['operations'] ?? array(), true ) ) {
			return RequestService::forbidden();
		}
		return true;
	}

	public static function format_validation_error( $response, $handler, WP_REST_Request $request ) {
		if ( self::ROUTE === $request->get_route() && 'POST' === $request->get_method() && is_wp_error( $response ) &&
			in_array( $response->get_error_code(), array( 'rest_invalid_json', 'rest_invalid_param', 'rest_missing_callback_param' ), true ) ) {
			// WordPress validates arguments before the permission callback. Preserve the authentication contract.
			$permission = self::permission();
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
}

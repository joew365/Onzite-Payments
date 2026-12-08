<?php
/**
 * Register a payment request from an installed plugin.
 *
 * The deployment binds the source to an eligibility check for the specified user.
 *
 * @return array|WP_Error Registration receipt or a stable contract error.
 */
function onzite_payments_v1_register_request( $source, $terms ): array|WP_Error {
	if ( ! is_string( $source ) || ! is_array( $terms ) ) {
		return Onzite\Payments\Requests\RequestTerms::invalid();
	}
	$result = ( new Onzite\Payments\Requests\RequestService() )->register( $source, 'php', $terms );
	return is_wp_error( $result ) ? $result : $result['receipt'];
}

/** Return the public status for a key owned by the configured PHP source. */
function onzite_payments_v1_get_request( $source, $source_request_id ): array|WP_Error {
	return ( new Onzite\Payments\Requests\RequestService() )->access( $source, 'php', $source_request_id, 'status' );
}

/** Close the grant to new checkout starts and return its public status. */
function onzite_payments_v1_revoke_request( $source, $source_request_id ): array|WP_Error {
	return ( new Onzite\Payments\Requests\RequestService() )->access( $source, 'php', $source_request_id, 'revoke' );
}

/** Return a same-site handoff URL for the active grant's current WordPress user. */
function onzite_payments_v1_checkout_url( $source, $source_request_id ): string|WP_Error {
	return ( new Onzite\Payments\Requests\RequestService() )->access( $source, 'php', $source_request_id, 'checkout' );
}

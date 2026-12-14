<?php
namespace Onzite\Payments\Payments;

use Onzite\Payments\Providers\Redsys\Checkout;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;

/** Staff transcribe evidence for the attempt's environment. Only the original attempt supplies receipt and delivery data. */
final class Reconciliation {
	public static function authorized(): bool {
		return current_user_can( 'manage_options' ) && Schema::VERSION === (int) get_option( 'onz_payments_schema_version' );
	}

	public static function nonce_action( string $env, string $id ): string {
		return 'onz_payments_reconcile_' . ( 'production' === $env ? 'production_' : '' ) . $id;
	}

	public static function submit( array $input ): bool {
		global $wpdb;
		$env = $input['environment'] ?? 'sandbox';
		$id = $input['attempt_id'] ?? null;
		$nonce = $input['_wpnonce'] ?? null;
		if ( ! self::authorized() || ! in_array( $env, array( 'sandbox', 'production' ), true ) || ! is_string( $id ) || ! wp_is_uuid( $id, 4 ) ||
			! is_string( $nonce ) || ! wp_verify_nonce( $nonce, self::nonce_action( $env, $id ) ) ) {
			return false;
		}
		try {
			$config = RequestService::config();
			$db = $wpdb->dbh;
			$attempt = Connection::query( $db, $wpdb->prepare(
				"SELECT request_id, attempt_id, reference, amount_cents, currency, provider, environment, merchant, terminal,
					merchant_order, signature_version, final_unpaid_evidence, customer_comment FROM %i
					WHERE attempt_id = %s AND environment = %s AND provider = 'redsys' AND state = 'pending'",
				$wpdb->prefix . 'onz_payments_attempts', $id, $env
			) )->fetch_assoc();
			if ( ! $attempt || ! preg_match( '/\A[0-9]{12}\z/', $attempt['merchant_order'] ?? '' ) ) {
				return false;
			}
			$environment = $config['environments'][ $attempt['environment'] ] ?? array();
			$terminal = $environment['redsys'] ?? array();
			if ( $attempt['merchant'] !== ( $terminal['merchant'] ?? null ) || $attempt['terminal'] !== ( $terminal['terminal'] ?? null ) ) {
				$terminal = $environment['redsys_retained_terminals'][ $attempt['merchant'] . '/' . $attempt['terminal'] ] ?? array();
			}
			if ( $attempt['merchant'] !== ( $terminal['merchant'] ?? null ) || $attempt['terminal'] !== ( $terminal['terminal'] ?? null ) ||
				Checkout::VERSION !== $attempt['signature_version'] || Checkout::VERSION !== ( $terminal['signature_version'] ?? null ) ) {
				return false;
			}
			$details = self::details( $input, $attempt, $terminal );
			if ( ! $details ) {
				return false;
			}
			$signal = array( 'source' => 'redsys_portal', 'outcome' => $details['decision'], 'details' => $details );
			$digest = hash( 'sha256', json_encode( array( $id, $signal ), JSON_THROW_ON_ERROR ) );
			return Verification::record( $db, $attempt, $signal, $digest, $terminal['sale_identity'] ?? '', $config );
		} catch ( \Throwable ) {
			// A storage failure must leave the entire decision retryable without exposing financial data.
			return false;
		}
	}

	/** Store bounded references to restricted evidence, never raw portal notes or screenshots. */
	private static function details( array $input, array $attempt, array $terminal ): ?array {
		$decision = $input['decision'] ?? null;
		$reference = '/\A[A-Za-z0-9][A-Za-z0-9._\/-]{0,99}\z/';
		if ( ! is_string( $input['evidence_reference'] ?? null ) || ! preg_match( $reference, $input['evidence_reference'] ) ) {
			return null;
		}
		$details = array( 'environment' => $attempt['environment'], 'actor' => get_current_user_id(), 'decision' => $decision,
			'merchant_order' => $attempt['merchant_order'], 'evidence_reference' => $input['evidence_reference'] );
		if ( 'inconclusive' === $decision ) {
			return $details;
		}
		$patterns = array(
			'merchantcode' => '/\A[0-9]{9}\z/', 'terminal' => '/\A[0-9]{1,3}\z/', 'amount' => '/\A[0-9]{1,12}\z/',
			'currency' => '/\A978\z/', 'transactiontype' => '/\A0\z/', 'response' => '/\A[0-9]{4}\z/', 'redsys_reference' => $reference,
		);
		foreach ( $patterns as $key => $pattern ) {
			if ( ! is_string( $input[ $key ] ?? null ) || ! preg_match( $pattern, $input[ $key ] ) ) {
				return null;
			}
			$details[ $key ] = $input[ $key ];
		}
		if ( $attempt['merchant_order'] !== ( $input['merchant_order'] ?? null ) || $attempt['merchant'] !== $details['merchantcode'] ||
			(int) $attempt['terminal'] !== (int) $details['terminal'] || 'EUR' !== $attempt['currency'] ||
			(int) $attempt['amount_cents'] !== (int) $details['amount'] ) {
			return null;
		}
		$code = $input['authorisationcode'] ?? '';
		$response = $details['response'];
		if ( 'sale' === $decision ) {
			$identity = $terminal['sale_identity'] ?? '';
			if ( (int) $response > 99 || ! empty( $input['closed'] ) ||
				! in_array( $identity, array( '', 'order_authorisation', 'single_sale_per_order' ), true ) ||
				( '' === $code && 'single_sale_per_order' !== $identity ) ||
				( '' !== $code && ( ! is_string( $code ) || ! preg_match( '/\A[A-Za-z0-9]{6}\z/', $code ) ) ) ) {
				return null;
			}
			$details['authorisationcode'] = '' === $code ? null : $code;
			$details['sale_identity'] = $identity;
			return $details;
		}
		// A card decline alone says nothing about another card try on the same hosted order.
		$proof = $terminal['final_unpaid_evidence'][ $response ] ?? null;
		$pinned = json_decode( $attempt['final_unpaid_evidence'] ?? '', true );
		if ( 'final_unpaid' !== $decision || '1' !== ( $input['closed'] ?? null ) || '' !== $code ||
			(int) $response <= 99 || '0900' === $response || ! is_string( $proof ) ||
			! preg_match( '/\A[A-Za-z0-9._-]{1,100}\z/', $proof ) || $proof !== ( $pinned[ $response ] ?? null ) ) {
			return null;
		}
		$details['closed'] = true;
		$details['terminal_test'] = $proof;
		return $details;
	}
}

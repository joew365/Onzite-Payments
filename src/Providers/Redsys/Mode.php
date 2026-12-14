<?php
namespace Onzite\Payments\Providers\Redsys;

use mysqli;
use Onzite\Payments\Checkout\OrderRecovery;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Connection;
use Onzite\Payments\Storage\Schema;

/** The newest committed audit row is the mode. No cached option can authorize a start. */
final class Mode {
	// Release gate. Keep closed pending the owner's production SharePoint decision and launch review.
	public const PRODUCTION_ENABLED = false;

	public static function current( ?mysqli $db = null ): array {
		global $wpdb;
		$row = Connection::query( $db ?? $wpdb->dbh, $wpdb->prepare(
			'SELECT environment, revision, binding FROM %i ORDER BY id DESC LIMIT 1', $wpdb->prefix . 'onz_payments_redsys_mode'
		) )->fetch_assoc();
		return $row ?? array( 'environment' => 'sandbox', 'revision' => 'initial', 'binding' => '' );
	}

	/** Include the site, protected per-deployment identity and exact signing configuration. Never output the key or its ID. */
	public static function binding( string $env, ?array $terminal ): string {
		$identity = array( home_url( '/' ), site_url( '/' ), get_current_blog_id(), $env );
		foreach ( array( 'deployment_id', 'selection_revision', 'merchant', 'terminal', 'order_prefix',
			'pay_methods', 'payment_timezone', 'signature_version', 'key_id', 'secret' ) as $key ) {
			$identity[] = $terminal[ $key ] ?? null;
		}
		return hash_hmac( 'sha256', serialize( $identity ), wp_salt( 'auth' ) );
	}

	private static function eligible( string $env, ?array $terminal ): bool {
		// Always allow an administrator to stop live routing, even with no sandbox terminal.
		return 'sandbox' === $env || ( 'production' === $env &&
			is_string( $terminal['deployment_id'] ?? null ) && '' !== trim( $terminal['deployment_id'] ) &&
			is_string( $terminal['selection_revision'] ?? null ) && wp_is_uuid( $terminal['selection_revision'], 4 ) );
	}

	/** An approval can still match on a blocked deployment. Only allows() authorizes a start. */
	public static function matches( array $mode, string $env, ?array $terminal ): bool {
		return $terminal && $mode['environment'] === $env && self::eligible( $env, $terminal ) &&
			( 'sandbox' === $env || hash_equals( $mode['binding'], self::binding( $env, $terminal ) ) );
	}

	public static function allows( array $mode, string $env, ?array $terminal ): bool {
		return ( 'sandbox' === $env || self::PRODUCTION_ENABLED ) && self::matches( $mode, $env, $terminal );
	}

	/** Read the saved option under lock, bypassing persistent and request-local options caches. */
	public static function locked_terminal( mysqli $db, string $env ): ?array {
		global $wpdb;
		OrderRecovery::lock( $db );
		$row = Connection::query( $db, $wpdb->prepare(
			'SELECT option_value FROM %i WHERE option_name = %s FOR UPDATE', $wpdb->options, Configuration::OPTIONS[ $env ]
		) )->fetch_row();
		$config = RequestService::deployment_config();
		if ( $row ) {
			$settings = $config['environments'][ $env ] ?? array();
			// Keep the opposite deployment's credentials for the final isolation check under lock.
			$selected = Configuration::selected( $settings, maybe_unserialize( $row[0] ) );
			$config = array( 'environments' => array( $env => $selected ) + ( $config['environments'] ?? array() ) );
		}
		return Checkout::terminal( $config, $env );
	}

	private static function action( string $revision, string $binding ): string {
		return 'onz_payments_mode_' . $revision . '_' . $binding;
	}

	public static function nonce( string $env ): string {
		$terminal = Checkout::terminal( RequestService::config(), $env );
		return self::confirmation( self::current(), $env, $terminal );
	}

	public static function confirmation( array $mode, string $env, ?array $terminal ): string {
		return wp_create_nonce( self::action( $mode['revision'], self::binding( $env, $terminal ) ) );
	}

	public static function apply( array $form ): bool {
		global $wpdb;
		$env = $form['environment'] ?? null;
		$nonce = $form['_wpnonce'] ?? null;
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! current_user_can( 'manage_options' ) ||
			Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ||
			! is_string( $env ) || ! isset( Configuration::OPTIONS[ $env ] ) || ! is_string( $nonce ) ||
			'confirm' !== ( $form['decision'] ?? null ) ||
			( 'production' === $env && '1' !== ( $form['real_money'] ?? null ) ) ) {
			return false;
		}
		$db = $wpdb->dbh;
		$transaction = false;
		try {
			Connection::query( $db, 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED' );
			$transaction = $db->begin_transaction();
			if ( ! $transaction ) {
				return false;
			}
			$terminal = self::locked_terminal( $db, $env );
			$current = self::current( $db );
			$binding = self::binding( $env, $terminal );
			if ( ! wp_verify_nonce( $nonce, self::action( $current['revision'], $binding ) ) ||
				! self::eligible( $env, $terminal ) || ( 'production' === $env && ! self::PRODUCTION_ENABLED ) ) {
				return false;
			}
			Connection::query( $db, $wpdb->prepare(
				'INSERT INTO %i (revision, actor, created_at, previous_mode, environment, merchant, terminal, order_prefix, binding)
				VALUES (%s, %d, UTC_TIMESTAMP(), %s, %s, %s, %s, %s, %s)',
				$wpdb->prefix . 'onz_payments_redsys_mode', wp_generate_uuid4(), get_current_user_id(),
				$current['environment'], $env, $terminal['merchant'] ?? '', $terminal['terminal'] ?? '',
				$terminal['order_prefix'] ?? '', $binding
			) );
			if ( 1 === $db->affected_rows && $db->commit() ) {
				$transaction = false;
				return true;
			}
		} catch ( \Throwable ) {
			// A lost commit acknowledgement requires a reload.
		} finally {
			if ( $transaction ) {
				try {
					$db->rollback();
				} catch ( \Throwable ) {
					// Disconnect rolls back an uncommitted transaction.
				}
			}
		}
		return false;
	}
}

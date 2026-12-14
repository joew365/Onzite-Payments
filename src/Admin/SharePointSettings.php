<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Delivery\PowerAutomate;
use Onzite\Payments\Delivery\SharePointConfig;
use Onzite\Payments\Requests\RequestService;

final class SharePointSettings {
	private const GROUPS = array( 'sandbox' => 'onz_payments_sharepoint', 'production' => 'onz_payments_sharepoint_production' );
	private const STATES = array( 'off' => 'Off', 'paused' => 'Paused', 'enabled' => 'Enabled' );

	public static function register(): void {
		foreach ( SharePointConfig::OPTIONS as $environment => $option ) {
			// Separate groups prevent a save from clearing the other environment's selection.
			register_setting( self::GROUPS[ $environment ], $option, array( 'type' => 'array' ) );
			// options.php calls update_option(). Its sanitizer runs twice on first insert, so check DNS once here.
			add_filter( 'pre_update_option_' . $option, array( self::class, 'validate' ), 10, 3 );
		}
	}

	public static function validate( mixed $input, mixed $previous, string $option ): mixed {
		$environment = array_search( $option, SharePointConfig::OPTIONS, true );
		if ( false === $environment ) {
			return $previous;
		}
		$group = self::GROUPS[ $environment ];
		$nonce = $_POST['_wpnonce'] ?? null;
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && current_user_can( 'manage_options' ) &&
			$group === ( $_POST['option_page'] ?? null ) && $environment === ( $_POST['environment'] ?? null ) &&
			is_string( $nonce ) && wp_verify_nonce( $nonce, $group . '-options' ) &&
			SharePointConfig::valid_selection( $input ) ) {
			$id = $input['destination'];
			if ( 'off' === $input['state'] && '' === $id ) {
				return $input;
			}
			$config = RequestService::deployment_config();
			// A DNS outage must not prevent a pause of the same approved receiver.
			$pause = 'paused' === $input['state'] && self::same_destination( $config, $environment, $id );
			if ( ( 'enabled' !== $input['state'] || PowerAutomate::route_allowed( $environment, $id, $config ) ) &&
				SharePointConfig::approved_target( $config, $id, ! $pause, $environment ) ) {
				return $input;
			}
		}
		add_settings_error( $option, 'invalid_sharepoint',
			ucfirst( $environment ) . ' settings were not saved. Check the invoice source, fields, HTTPS destination and sending permissions. During a DNS outage, pause the current destination or choose Off with No destination.' );
		return $previous;
	}

	private static function same_destination( array $config, string $environment, string $id ): bool {
		global $wpdb;
		$current = SharePointConfig::apply( $config )['environments'][ $environment ]['sharepoint'] ?? null;
		if ( ! is_array( $current ) || ! in_array( $current['state'] ?? null, array_keys( self::STATES ), true ) ||
			$id !== ( $current['destination'] ?? null ) ) {
			return false;
		}
		try {
			return SharePointConfig::selection_is_current( $wpdb->dbh, $current, $environment );
		} catch ( \Throwable ) {
			// A stale or unreadable option cannot qualify for the DNS exception.
			return false;
		}
	}

	public static function render( string $environment = 'sandbox' ): void {
		if ( ! current_user_can( 'manage_options' ) || ! isset( SharePointConfig::OPTIONS[ $environment ] ) ) {
			return;
		}
		$option = SharePointConfig::OPTIONS[ $environment ];
		$config = RequestService::deployment_config();
		$settings = $config['environments'][ $environment ] ?? null;
		echo '<h2>' . esc_html( ucfirst( $environment ) ) . ' SharePoint settings</h2>';
		if ( ! is_array( $settings['sharepoint'] ?? null ) ) {
			if ( 'production' === $environment ) {
				echo '<p>Production sending is locked.</p>';
			}
			echo '<p>Ask the deployment administrator to configure the ' . esc_html( $environment ) . ' SharePoint module before selecting a destination.</p>';
			return;
		}
		$selection = get_option( $option, null );
		$module = SharePointConfig::valid_selection( $selection ) ? $selection : $settings['sharepoint'];
		$targets = $settings['sharepoint_destinations'] ?? null;
		$ids = array();
		$sendable = array();
		foreach ( is_array( $targets ) ? array_keys( $targets ) : array() as $id ) {
			if ( SharePointConfig::approved_target( $config, (string) $id, false, $environment ) ) {
				$ids[] = (string) $id;
				if ( PowerAutomate::route_allowed( $environment, (string) $id, $config ) ) {
					$sendable[] = (string) $id;
				}
			}
		}
		$state = $module['state'] ?? 'off';
		$current = $module['destination'] ?? '';
		$available = in_array( $current, $ids, true );
		if ( 'production' === $environment ) {
			if ( ! $sendable ) {
				echo '<p>Production sending is locked. Paused queues new events for an approved ID. Off skips them.</p>';
			} elseif ( '' !== $current && ! in_array( $current, $sendable, true ) ) {
				echo '<p>Production sending is locked for the selected destination. Check the ID before enabling.</p>';
			} else {
				echo '<p>Production sending is unlocked for eligible destinations. Check the selected ID before enabling.</p>';
			}
		}
		if ( ! $ids || ! in_array( $state, array_keys( self::STATES ), true ) || ( 'off' !== $state && ! $available ) ||
			( null !== $selection && ! SharePointConfig::valid_selection( $selection ) ) ) {
			echo '<p class="notice notice-warning inline">Check the deployment source, fields and allowed destinations. Select an approved ID to pause or enable delivery.</p>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
			<?php settings_fields( self::GROUPS[ $environment ] ); ?>
			<input type="hidden" name="environment" value="<?php echo esc_attr( $environment ); ?>">
			<div class="onz-filters">
				<label for="onz-sharepoint-state">Delivery
					<select id="onz-sharepoint-state" name="<?php echo esc_attr( $option ); ?>[state]">
						<?php foreach ( self::STATES as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $state === $key ); ?>
								<?php disabled( 'enabled' === $key && ! $sendable ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label for="onz-sharepoint-destination">Destination ID
					<select id="onz-sharepoint-destination" name="<?php echo esc_attr( $option ); ?>[destination]">
						<option value="" <?php selected( ! $available ); ?>>No destination (Off only)</option>
						<?php foreach ( $ids as $id ) :
							$label = in_array( $id, $sendable, true ) ? $id : $id . ' (sending locked)';
							?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $id === $current ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button class="button button-primary" type="submit">Save <?php echo esc_html( $environment ); ?> settings</button>
			</div>
			<p class="description">Off skips new events without backfill. Paused queues events without sending.
				You can pause the current approved destination during a DNS outage.
				Enabled also sends pending events for the selected ID. Review the backlog before enabling.
				Existing events keep their original destination.</p>
		</form>
		<?php
	}
}

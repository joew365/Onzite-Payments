<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Delivery\SharePointConfig;
use Onzite\Payments\Requests\RequestService;

final class SharePointSettings {
	private const GROUP = 'onz_payments_sharepoint';
	private const STATES = array( 'off' => 'Off', 'paused' => 'Paused', 'enabled' => 'Enabled' );

	public static function register(): void {
		// Separate option group so saving translations cannot clear the delivery selection.
		register_setting( self::GROUP, SharePointConfig::OPTION, array( 'type' => 'array' ) );
		// options.php calls update_option(). Its sanitizer runs twice on first insert, so check DNS once here.
		add_filter( 'pre_update_option_' . SharePointConfig::OPTION, array( self::class, 'validate' ), 10, 2 );
	}

	public static function validate( mixed $input, mixed $previous ): mixed {
		$nonce = $_POST['_wpnonce'] ?? null;
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && current_user_can( 'manage_options' ) &&
			self::GROUP === ( $_POST['option_page'] ?? null ) && 'sandbox' === ( $_POST['environment'] ?? null ) &&
			is_string( $nonce ) && wp_verify_nonce( $nonce, self::GROUP . '-options' ) &&
			SharePointConfig::valid_selection( $input ) ) {
			if ( ( 'off' === $input['state'] && '' === $input['destination'] ) ||
				SharePointConfig::approved_target( RequestService::deployment_config(), $input['destination'], true ) ) {
				return $input;
			}
		}
		add_settings_error( SharePointConfig::OPTION, 'invalid_sharepoint',
			'Sandbox settings were not saved. Check the invoice source, fields and HTTPS destination. To turn delivery off during an outage, choose No destination.' );
		return $previous;
	}

	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$config = RequestService::deployment_config();
		$sandbox = $config['environments']['sandbox'] ?? null;
		echo '<h2>Sandbox SharePoint settings</h2>';
		if ( ! is_array( $sandbox['sharepoint'] ?? null ) ) {
			echo '<p>Ask the deployment administrator to configure the sandbox SharePoint module before selecting a destination.</p>';
			return;
		}
		$selection = get_option( SharePointConfig::OPTION, null );
		$module = SharePointConfig::valid_selection( $selection ) ? $selection : $sandbox['sharepoint'];
		$targets = $sandbox['sharepoint_destinations'] ?? null;
		$ids = array();
		foreach ( is_array( $targets ) ? array_keys( $targets ) : array() as $id ) {
			if ( SharePointConfig::approved_target( $config, (string) $id ) ) {
				$ids[] = (string) $id;
			}
		}
		$state = $module['state'] ?? 'off';
		$current = $module['destination'] ?? '';
		$available = in_array( $current, $ids, true );
		if ( ! $ids || ! in_array( $state, array_keys( self::STATES ), true ) || ( 'off' !== $state && ! $available ) ||
			( null !== $selection && ! SharePointConfig::valid_selection( $selection ) ) ) {
			echo '<p class="notice notice-warning inline">Check the deployment source, fields and allowed destinations. Select an approved ID to pause or enable delivery.</p>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
			<?php settings_fields( self::GROUP ); ?>
			<input type="hidden" name="environment" value="sandbox">
			<div class="onz-filters">
				<label for="onz-sharepoint-state">Delivery
					<select id="onz-sharepoint-state" name="<?php echo esc_attr( SharePointConfig::OPTION ); ?>[state]">
						<?php foreach ( self::STATES as $key => $label ) : ?>
							<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $state === $key ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label for="onz-sharepoint-destination">Destination ID
					<select id="onz-sharepoint-destination" name="<?php echo esc_attr( SharePointConfig::OPTION ); ?>[destination]">
						<option value="" <?php selected( ! $available ); ?>>No destination (Off only)</option>
						<?php foreach ( $ids as $id ) : ?>
							<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $id === $current ); ?>><?php echo esc_html( $id ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<button class="button button-primary" type="submit">Save sandbox settings</button>
			</div>
			<p class="description">Off skips new events without backfill. Paused queues events without sending.
				Enabled also sends pending events for the selected ID. Review the backlog before enabling.
				Existing events keep their original destination.</p>
		</form>
		<?php
	}
}

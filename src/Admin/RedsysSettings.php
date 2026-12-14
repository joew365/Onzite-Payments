<?php
namespace Onzite\Payments\Admin;

use Onzite\Payments\Checkout\OrderRecovery;
use Onzite\Payments\Providers\Redsys\Configuration;
use Onzite\Payments\Providers\Redsys\Mode;
use Onzite\Payments\Providers\Redsys\Checkout;
use Onzite\Payments\Requests\RequestService;
use Onzite\Payments\Storage\Schema;

require_once dirname( __DIR__ ) . '/Providers/Redsys/Configuration.php';

final class RedsysSettings {
	private const GROUP = 'onz_payments_redsys';

	public static function hooks(): void {
		// Inside #wpbody so WordPress supplies the desktop and mobile toolbar offsets.
		foreach ( array( 'admin_notices', 'network_admin_notices', 'user_admin_notices' ) as $hook ) {
			add_action( $hook, array( self::class, 'warning' ), 1 );
		}
		add_action( 'admin_post_onz_payments_mode', array( self::class, 'activate' ) );
		add_action( 'admin_init', array( self::class, 'register' ) );
	}

	public static function register(): void {
		foreach ( Configuration::OPTIONS as $env => $name ) {
			register_setting( self::group( $env ), $name, array( 'type' => 'array' ) );
			add_filter( 'pre_update_option_' . $name, array( self::class, 'validate' ), 10, 3 );
		}
	}

	private static function group( string $env ): string {
		return 'sandbox' === $env ? self::GROUP : Configuration::PRODUCTION;
	}

	public static function warning(): void {
		if ( ! current_user_can( 'manage_options' ) || Schema::VERSION !== (int) get_option( 'onz_payments_schema_version' ) ) {
			return;
		}
		try {
			$mode = Mode::current();
			if ( 'sandbox' === $mode['environment'] ) {
				echo '<div style="background:#ffc342;color:#221700;padding:8px 12px;text-align:center;font-weight:700">Onzite Payments · SANDBOX · Test payments only</div>';
			} elseif ( str_starts_with( (string) ( get_current_screen()->id ?? '' ), 'settings_page_onzite-payments' ) ||
				str_starts_with( (string) ( get_current_screen()->id ?? '' ), 'tools_page_onzite-payments' ) ) {
				echo '<div class="notice notice-warning inline"><p>Onzite Payments · Production · ' .
					( Mode::allows( $mode, 'production', Checkout::terminal( RequestService::config(), 'production' ) ) ?
						'Real payments enabled' : 'New payments blocked' ) . '</p></div>';
			}
		} catch ( \Throwable ) {
			echo '<div class="notice notice-error inline"><p>Onzite Payments mode unavailable.</p></div>';
		}
	}

	public static function activate(): void {
		if ( ! Mode::apply( wp_unslash( $_POST ) ) ) {
			wp_die( 'Mode change rejected. Reload the Redsys settings to review the current mode.', '', array( 'response' => 403 ) );
		}
		wp_safe_redirect( Settings::url( array( 'tab' => 'redsys', 'environment' => $_POST['environment'] ) ) );
		exit;
	}

	public static function apply( array $config ): array {
		return Configuration::apply( $config );
	}

	public static function validate( mixed $input, mixed $previous, string $option ): mixed {
		$env = array_search( $option, Configuration::OPTIONS, true );
		if ( false === $env ) {
			return $previous;
		}
		$group = self::group( $env );
		$nonce = $_POST['_wpnonce'] ?? null;
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && current_user_can( 'manage_options' ) &&
			Schema::VERSION === (int) get_option( 'onz_payments_schema_version' ) &&
			$group === ( $_POST['option_page'] ?? null ) && $env === ( $_POST['environment'] ?? null ) &&
			is_string( $nonce ) && wp_verify_nonce( $nonce, $group . '-options' ) && is_array( $input ) ) {
			$selection = self::selection( $input, $previous, $env );
			if ( null !== $selection ) {
				return $selection + array( 'revision' => wp_generate_uuid4() );
			}
		}
		add_settings_error( $option, 'invalid_redsys',
			ucfirst( $env ) . ' settings were not saved. Reload and check the approved terminal, prefix, payment methods and timezone confirmation.' );
		return $previous;
	}

	private static function selection( array $input, mixed $previous, string $env ): ?array {
		$settings = RequestService::deployment_config()['environments'][ $env ] ?? null;
		$id = $input['terminal'] ?? null;
		$zone = $input['payment_timezone'] ?? null;
		if ( ! is_array( $settings ) || 4 !== count( $input ) || ! is_string( $id ) || ! is_string( $zone ) ||
			! in_array( $input['pay_methods'] ?? null, array_keys( Configuration::METHODS ), true ) ) {
			return null;
		}
		$choice = Configuration::choices( $settings, $previous )[ $id ] ?? null;
		if ( ! $choice || ! in_array( $input['order_prefix'] ?? null, $choice['prefixes'], true ) ) {
			return null;
		}

		// Keep confirmed mappings across terminal changes. Historical corrections require deployment review.
		$zones = Configuration::timezones( $previous );
		$known = $choice['terminal']['payment_timezone'] ?? '';
		if ( '' !== $known ) {
			if ( ! Configuration::valid_zone( $known ) || $known !== $zone ) {
				return null;
			}
		} elseif ( '' !== $zone ) {
			if ( '1' !== ( $_POST['confirm_timezone'] ?? null ) || ! Configuration::valid_zone( $zone ) ) {
				return null;
			}
			$zones[ $id ] = $zone;
		}
		return array( 'terminal' => $id, 'order_prefix' => $input['order_prefix'], 'pay_methods' => $input['pay_methods'], 'timezones' => $zones );
	}

	public static function render( string $environment ): void {
		if ( ! current_user_can( 'manage_options' ) || ! in_array( $environment, array( 'sandbox', 'production' ), true ) ) {
			return;
		}
		$other = 'sandbox' === $environment ? 'production' : 'sandbox';
		$switch = Settings::url( array( 'tab' => 'redsys', 'environment' => $other ) );
		?>
		<div class="onz-context onz-<?php echo esc_attr( $environment ); ?>">
			<strong><?php echo esc_html( ucfirst( $environment ) ); ?></strong>
			<span>Editing settings only</span>
			<a href="<?php echo esc_url( $switch ); ?>">View <?php echo esc_html( $other ); ?> settings</a>
		</div>
		<h2>Redsys checkout</h2>
		<?php
		$deployment = RequestService::deployment_config();
		if ( Configuration::has_shared_keys( $deployment ) ) {
			echo '<div class="notice notice-error inline"><p><strong>Sandbox and Production share a Redsys signing key.</strong> ' .
				'Payments blocks new checkouts, production activation and notifications that use the shared key. ' .
				'Ask the deployment administrator to check current and retained credentials in both environments. ' .
				'Reconcile pending orders in the Redsys portal for their original environment.</p></div>';
		}
		$state = OrderRecovery::review( $environment );
		if ( ! $state ) {
			echo '<p>Order recovery is unavailable. Check the database upgrade before changing settings.</p>';
			return;
		}
		$current = Checkout::terminal( RequestService::config(), $environment );
		$id = Configuration::identity( $current );
		self::activation( $environment, $current );
		$settings = $deployment['environments'][ $environment ] ?? null;
		$choices = is_array( $settings ) ? Configuration::choices( $settings, get_option( Configuration::OPTIONS[ $environment ], null ) ) : array();
		if ( ! $choices ) {
			echo '<p>Ask the deployment administrator to configure a terminal for this environment, protected credentials and a reserved four-digit prefix.</p>';
			return;
		}
		if ( null === $id || ! isset( $choices[ $id ] ) || '' === $state['prefix'] ) {
			echo '<p class="notice notice-warning inline">New starts are unavailable. Select an approved terminal and prefix.</p>';
		} else {
			echo '<p>Selected merchant / terminal <strong>' . esc_html( $id ) . '</strong> · Prefix <strong>' . esc_html( $state['prefix'] ) . '</strong></p>';
		}
		if ( ! $state['open'] || $state['next'] > OrderRecovery::MAX_SUFFIX ) {
			echo '<p class="notice notice-warning inline">New starts are blocked. Review the order recovery state before reopening checkout.</p>';
		}
		?>
		<p>Saving settings does not change mode. Changes to production require fresh activation. Pending orders keep their original merchant and terminal.
			Changing a recovered range can block new starts. Use
			<a href="<?php echo esc_url( admin_url( 'options-general.php?page=onzite-payments-order-recovery&environment=' . $environment ) ); ?>">Redsys order recovery</a>
			to check the range after a restore.</p>
		<p>Leave the payment timezone blank until the bank confirms it for this terminal, including delayed notifications.
			Corrections to confirmed zones require deployment review. Wallet availability and card fallback need testing on the hosted page with each PayMethods setting.</p>
		<?php
		foreach ( $choices as $key => $choice ) {
			self::form( $environment, $key, $choice, $key === $id ? $current : array() );
		}
	}

	private static function activation( string $env, ?array $terminal ): void {
		$mode = Mode::current();
		$live = 'production' === $env;
		$label = $live ? 'Activate Production' : 'Return to Sandbox';
		$file = dirname( __DIR__, 2 ) . '/onzite-payments.php';
		wp_enqueue_script( 'onz-payments-mode', plugins_url( 'assets/redsys-mode.js', $file ), array(), (string) filemtime( dirname( $file ) . '/assets/redsys-mode.js' ), true );
		?>
		<p><strong>Active checkout mode · <?php echo esc_html( ucfirst( $mode['environment'] ) ); ?></strong></p>
		<p>SharePoint delivery is sandbox-only. Production activation and new production orders are blocked pending a delivery decision.</p>
		<?php
		if ( ! $live && 'sandbox' === $mode['environment'] ) {
			return;
		}
		?>
		<button type="button" class="button" id="onz-mode-open" hidden><?php echo esc_html( $label ); ?></button>
		<dialog id="onz-mode" aria-labelledby="onz-mode-title">
			<h2 id="onz-mode-title"><?php echo esc_html( $label ); ?></h2>
			<p><?php echo esc_html( home_url( '/' ) ); ?> · Merchant / terminal <?php echo esc_html( Configuration::identity( $terminal ) ?? 'unconfigured' ); ?>
				· Prefix <?php echo esc_html( $terminal['order_prefix'] ?? 'unconfigured' ); ?></p>
			<p>Only new checkouts change. Orders already handed to Redsys can still settle.</p>
			<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
				<input type="hidden" name="action" value="onz_payments_mode">
				<input type="hidden" name="environment" value="<?php echo esc_attr( $env ); ?>">
				<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( Mode::confirmation( $mode, $env, $terminal ) ); ?>">
				<?php if ( $live ) : ?>
					<p><label><input type="checkbox" required name="real_money" value="1"> I understand that Production can charge customers real money.</label></p>
					<?php if ( ! Mode::PRODUCTION_ENABLED ) : ?><p>Production is blocked pending the SharePoint decision.</p><?php endif; ?>
				<?php endif; ?>
				<button type="button" class="button" id="onz-mode-cancel" autofocus>Cancel</button>
				<button type="submit" class="button button-primary" name="decision" value="confirm" <?php disabled( $live && ( ! Mode::PRODUCTION_ENABLED || ! $terminal ) ); ?>><?php echo esc_html( $label ); ?></button>
			</form>
		</dialog>
		<?php
	}

	private static function form( string $env, string $id, array $choice, array $current ): void {
		$zone = $choice['terminal']['payment_timezone'] ?? '';
		$method = $current['pay_methods'] ?? $choice['terminal']['pay_methods'] ?? 'omit';
		$name = Configuration::OPTIONS[ $env ];
		$group = self::group( $env );
		?>
		<h3>Merchant / terminal <?php echo esc_html( $id ); ?></h3>
		<?php
		if ( '' !== $zone && ! Configuration::valid_zone( $zone ) ) {
			echo '<p>Ask the deployment administrator to correct the configured payment timezone.</p>';
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
			<?php // Multiple terminal forms share the Settings API group. Avoid duplicate _wpnonce element IDs. ?>
			<input type="hidden" name="option_page" value="<?php echo esc_attr( $group ); ?>">
			<input type="hidden" name="action" value="update">
			<input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( $group . '-options' ) ); ?>">
			<?php wp_referer_field(); ?>
			<input type="hidden" name="environment" value="<?php echo esc_attr( $env ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>[terminal]" value="<?php echo esc_attr( $id ); ?>">
			<div class="onz-filters">
				<label>Reserved order prefix
					<select name="<?php echo esc_attr( $name ); ?>[order_prefix]">
						<?php foreach ( $choice['prefixes'] as $prefix ) : ?>
							<option value="<?php echo esc_attr( $prefix ); ?>" <?php selected( ( $current['order_prefix'] ?? '' ) === $prefix ); ?>><?php echo esc_html( $prefix ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>Payment methods
					<select name="<?php echo esc_attr( $name ); ?>[pay_methods]">
						<?php foreach ( Configuration::METHODS as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $method === $value ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</label>
				<label>Payment timezone (IANA)
					<input type="text" name="<?php echo esc_attr( $name ); ?>[payment_timezone]" value="<?php echo esc_attr( $zone ); ?>"
						placeholder="Unconfirmed" <?php wp_readonly( '' !== $zone ); ?>>
				</label>
			</div>
			<?php if ( '' === $zone ) : ?>
				<label><input type="checkbox" name="confirm_timezone" value="1"> The bank confirmed the entered timezone for this terminal.</label>
			<?php endif; ?>
			<p><button class="button <?php echo $current ? 'button-primary' : ''; ?>" type="submit"><?php echo esc_html( $current ? "Save $env settings" : "Use this $env terminal" ); ?></button></p>
		</form>
		<?php
	}
}

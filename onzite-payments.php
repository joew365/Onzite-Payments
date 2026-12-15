<?php
/**
 * Plugin Name: Onzite Payments
 * Description: Payment request registration and the Onzite checkout page.
 * Version: 1.0.0-rc5
 * Update URI: https://github.com/joew365/Onzite-Payments
 * Requires PHP: 8.5
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/src/Storage/Schema.php';
require_once __DIR__ . '/src/Storage/Connection.php';
require_once __DIR__ . '/src/Requests/RequestTerms.php';
require_once __DIR__ . '/src/Requests/RequestService.php';
require_once __DIR__ . '/src/Requests/RestController.php';
require_once __DIR__ . '/src/Checkout/Access.php';
require_once __DIR__ . '/src/Checkout/ReturnStatus.php';
require_once __DIR__ . '/src/Checkout/Texts.php';
require_once __DIR__ . '/src/Checkout/Formats.php';
require_once __DIR__ . '/src/Providers/Redsys/Checkout.php';
require_once __DIR__ . '/src/Providers/Redsys/Mode.php';
require_once __DIR__ . '/src/Payments/ReceiptStore.php';
require_once __DIR__ . '/src/Payments/LocalActions.php';
require_once __DIR__ . '/src/Delivery/Outbox.php';
require_once __DIR__ . '/src/Delivery/PowerAutomate.php';
require_once __DIR__ . '/src/Delivery/RetryPolicy.php';
require_once __DIR__ . '/src/Delivery/Worker.php';
require_once __DIR__ . '/src/Operations/Health.php';
require_once __DIR__ . '/src/Operations/Monitor.php';
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/src/Operations/Commands.php';
	Onzite\Payments\Operations\Commands::register();
}
require_once __DIR__ . '/src/Admin/HealthPage.php';
require_once __DIR__ . '/src/Payments/Verification.php';
require_once __DIR__ . '/src/Payments/Reconciliation.php';
require_once __DIR__ . '/src/Admin/PaymentCases.php';
add_action( 'plugins_loaded', array( Onzite\Payments\Admin\PaymentCases::class, 'hooks' ), 20 );
require_once __DIR__ . '/src/Providers/Redsys/Notification.php';
require_once __DIR__ . '/src/Checkout/AttemptService.php';
require_once __DIR__ . '/src/Checkout/OrderRecovery.php';
require_once __DIR__ . '/src/Admin/OrderRecoveryPage.php';
Onzite\Payments\Admin\OrderRecoveryPage::hooks();
require_once __DIR__ . '/src/Checkout/Disclosure.php';
require_once __DIR__ . '/src/Checkout/Page.php';
require_once __DIR__ . '/src/Admin/Settings.php';
require_once __DIR__ . '/src/Admin/GeneralSettings.php';
require_once __DIR__ . '/src/Admin/TranslationService.php';
require_once __DIR__ . '/src/Admin/TranslationAbilities.php';
require_once __DIR__ . '/src/Admin/ReportAbilities.php';
require_once __DIR__ . '/src/Notifications/StaffEmail.php';
Onzite\Payments\Notifications\StaffEmail::hooks( __FILE__ );
require_once __DIR__ . '/src/Checkout/Documents.php';
require_once __DIR__ . '/src/Admin/DocumentSettings.php';
require_once __DIR__ . '/src/Admin/RedsysSettings.php';
require_once __DIR__ . '/src/Delivery/SharePointConfig.php';
require_once __DIR__ . '/src/Admin/SharePointSettings.php';
require_once __DIR__ . '/src/Admin/History.php';
require_once __DIR__ . '/src/Admin/HistoryCsv.php';
Onzite\Payments\Admin\HistoryCsv::hooks();
require_once __DIR__ . '/src/Admin/DeliveryRecovery.php';
require_once __DIR__ . '/src/api.php';

register_activation_hook( __FILE__, array( Onzite\Payments\Storage\Schema::class, 'install' ) );
add_action( 'plugins_loaded', array( Onzite\Payments\Storage\Schema::class, 'upgrade' ) );
Onzite\Payments\Requests\RestController::hooks();
add_action( 'rest_api_init', array( Onzite\Payments\Providers\Redsys\Notification::class, 'routes' ) );
Onzite\Payments\Checkout\Page::hooks( __FILE__ );
Onzite\Payments\Admin\Settings::hooks();
Onzite\Payments\Admin\TranslationAbilities::hooks();
Onzite\Payments\Admin\ReportAbilities::hooks();
Onzite\Payments\Admin\RedsysSettings::hooks();
Onzite\Payments\Admin\DeliveryRecovery::hooks();
Onzite\Payments\Payments\LocalActions::hooks( __FILE__ );
Onzite\Payments\Delivery\Worker::hooks( __FILE__ );
Onzite\Payments\Operations\Monitor::hooks( __FILE__ );
Onzite\Payments\Admin\HealthPage::hooks();

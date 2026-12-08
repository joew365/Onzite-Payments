<?php
/**
 * Plugin Name: Onzite Payments
 * Description: Payment request registration and the Onzite checkout page.
 * Version: 0.1.0
 * Requires PHP: 8.5
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/src/Storage/Schema.php';
require_once __DIR__ . '/src/Storage/Connection.php';
require_once __DIR__ . '/src/Requests/RequestTerms.php';
require_once __DIR__ . '/src/Requests/RequestService.php';
require_once __DIR__ . '/src/Requests/RestController.php';
require_once __DIR__ . '/src/Checkout/Access.php';
require_once __DIR__ . '/src/Checkout/Texts.php';
require_once __DIR__ . '/src/Providers/Redsys/Checkout.php';
require_once __DIR__ . '/src/Checkout/AttemptService.php';
require_once __DIR__ . '/src/Checkout/Page.php';
require_once __DIR__ . '/src/Admin/Settings.php';
require_once __DIR__ . '/src/api.php';

register_activation_hook( __FILE__, array( Onzite\Payments\Storage\Schema::class, 'install' ) );
add_action( 'plugins_loaded', array( Onzite\Payments\Storage\Schema::class, 'upgrade' ) );
Onzite\Payments\Requests\RestController::hooks();
Onzite\Payments\Checkout\Page::hooks( __FILE__ );
Onzite\Payments\Admin\Settings::hooks();

<?php
/**
 * Plugin Name: Onzite Payments
 * Description: Payment request registration for Onzite integrations.
 * Version: 0.1.0
 * Requires PHP: 8.5
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/src/Storage/Schema.php';
require_once __DIR__ . '/src/Requests/RequestTerms.php';
require_once __DIR__ . '/src/Requests/RequestService.php';
require_once __DIR__ . '/src/Requests/RestController.php';
require_once __DIR__ . '/src/api.php';

register_activation_hook( __FILE__, array( Onzite\Payments\Storage\Schema::class, 'install' ) );
Onzite\Payments\Requests\RestController::hooks();

<?php
/**
 * Removes the plugin's settings. Order data stays with the orders.
 *
 * @package Adwave
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'adwave_setup_code' );
delete_option( 'adwave_last_result' );

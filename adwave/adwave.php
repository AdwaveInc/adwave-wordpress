<?php
/**
 * Plugin Name:       Adwave for WooCommerce
 * Plugin URI:        https://waverunner.adwave.com/docs/tracking/wordpress
 * Description:       Adds the Adwave tag to your site and reports paid WooCommerce orders and refunds to Adwave.
 * Version:           1.0.1
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * Author:            Adwave
 * Author URI:        https://adwave.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       adwave
 * WC requires at least: 8.2
 *
 * @package Adwave
 */

defined( 'ABSPATH' ) || exit;

const ADWAVE_OPTION = 'adwave_setup_code';
const ADWAVE_STATUS = 'adwave_last_result';
const ADWAVE_JOB    = 'adwave_send_order';
// 5 minutes, doubling to once a day: about 30 days in all.
const ADWAVE_MAX_TRIES = 38;

/**
 * Reads a setup code: base64 JSON with the Adwave address, the tag token and
 * the conversion address token.
 *
 * @param string $code The pasted code.
 * @return array{origin:string,tag:string,hook:string}|null Null when it isn't a setup code.
 */
function adwave_parse_code( $code ) {
	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- The setup code is base64 JSON.
	$data = json_decode( (string) base64_decode( trim( (string) $code ), true ), true );
	if ( ! is_array( $data ) ) {
		return null;
	}
	foreach ( array( 'origin', 'tag', 'hook' ) as $key ) {
		if ( ! isset( $data[ $key ] ) || ! is_string( $data[ $key ] ) ) {
			return null;
		}
	}
	$schemes = 'local' === wp_get_environment_type() ? 'https?' : 'https';
	if ( ! preg_match( '#^' . $schemes . '://[a-z0-9.-]+(:\d+)?$#i', $data['origin'] ) ) {
		return null;
	}
	if ( ! preg_match( '/^[\w-]{8,128}$/', $data['tag'] ) || ! preg_match( '/^[\w-]{8,128}$/', $data['hook'] ) ) {
		return null;
	}
	return array(
		'origin' => $data['origin'],
		'tag'    => $data['tag'],
		'hook'   => $data['hook'],
	);
}

/**
 * The saved connection, or null until a setup code is saved.
 */
function adwave_config() {
	return adwave_parse_code( get_option( ADWAVE_OPTION, '' ) );
}

/* The tag. */

add_action(
	'wp_enqueue_scripts',
	function () {
		$config = adwave_config();
		if ( ! $config ) {
			return;
		}
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- The tag's address has no version.
		wp_enqueue_script( 'adwave-tag', $config['origin'] . '/t/' . $config['tag'], array(), null, array( 'strategy' => 'async' ) );
	}
);

/* WooCommerce orders. */

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__ );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__ );
		}
	}
);

/**
 * One of the tag's cookies, or an empty string.
 *
 * @param string $name Cookie name.
 */
function adwave_cookie( $name ) {
	$value = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
	return strlen( $value ) <= 120 ? $value : '';
}

/**
 * Keeps the visitor's ids on the order while the shopper's cookies are here;
 * the order is reported later, from a background job.
 *
 * @param WC_Order $order The order being placed.
 */
function adwave_keep_visitor( $order ) {
	if ( ! adwave_config() ) {
		return;
	}
	$gpc  = isset( $_SERVER['HTTP_SEC_GPC'] ) && '1' === $_SERVER['HTTP_SEC_GPC'];
	$meta = array(
		'_adwave_visitor'   => adwave_cookie( '_wr_vid' ),
		'_adwave_click'     => adwave_cookie( '_wr_cid' ),
		'_adwave_opted_out' => $gpc || '0' === adwave_cookie( 'wr_consent' ) ? '1' : '',
	);
	foreach ( array_filter( $meta ) as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}
}

add_action( 'woocommerce_checkout_create_order', 'adwave_keep_visitor' );
add_action(
	'woocommerce_store_api_checkout_update_order_meta',
	function ( $order ) {
		adwave_keep_visitor( $order );
		$order->save_meta_data();
	}
);

/**
 * Queues the order's report, unless one is already waiting.
 *
 * @param int $order_id Order id.
 * @param int $delay    Seconds from now.
 */
function adwave_queue_order( $order_id, $delay = 0 ) {
	if ( ! adwave_config() ) {
		return;
	}
	$args    = array( (int) $order_id );
	$waiting = as_get_scheduled_actions(
		array(
			'hook'     => ADWAVE_JOB,
			'args'     => $args,
			'status'   => ActionScheduler_Store::STATUS_PENDING,
			'per_page' => 1,
		),
		'ids'
	);
	if ( ! $waiting ) {
		as_schedule_single_action( time() + $delay, ADWAVE_JOB, $args, 'adwave' );
	}
}

foreach ( array( 'woocommerce_order_status_processing', 'woocommerce_order_status_completed', 'woocommerce_order_refunded' ) as $adwave_hook ) {
	add_action(
		$adwave_hook,
		function ( $order_id ) {
			adwave_queue_order( $order_id );
		}
	);
}

/**
 * Posts one event to the conversion address.
 *
 * @param array $config Saved connection.
 * @param array $event  Event fields; empty ones are left out.
 * @return string "sent", "refused" (sending it again can't help) or "retry".
 */
function adwave_post( $config, $event ) {
	$response = wp_remote_post(
		$config['origin'] . '/api/hooks/conversions/' . $config['hook'],
		array(
			'headers'     => array( 'content-type' => 'application/json' ),
			'body'        => wp_json_encode(
				array_filter(
					$event,
					function ( $value ) {
						return '' !== $value && null !== $value;
					}
				)
			),
			'timeout'     => 15,
			'redirection' => 0,
		)
	);
	$code     = (int) wp_remote_retrieve_response_code( $response );
	update_option(
		ADWAVE_STATUS,
		array(
			'time' => time(),
			'code' => $code,
		),
		false
	);
	if ( $code >= 200 && $code < 300 ) {
		return 'sent';
	}
	return 422 === $code ? 'refused' : 'retry';
}

/**
 * Reports one order: its purchase once, then each refund once. Whatever
 * isn't accepted is tried again later.
 *
 * @param int $order_id Order id.
 */
function adwave_send_order( $order_id ) {
	$config = adwave_config();
	$order  = $config ? wc_get_order( $order_id ) : null;
	if ( ! $order instanceof WC_Order ) {
		return;
	}

	$events = array();
	// Not is_paid(): a shipping plugin may have moved a paid order to its own status.
	if ( ! $order->has_status( array( 'pending', 'on-hold', 'failed', 'cancelled', 'refunded' ) ) ) {
		$paid                          = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
		$events[ 'order-' . $order_id ] = array(
			'name'       => 'purchase',
			'value'      => (float) $order->get_total(),
			'occurredAt' => $paid ? gmdate( 'c', $paid->getTimestamp() ) : '',
			'visitorId'  => $order->get_meta( '_adwave_visitor' ),
			'clickId'    => $order->get_meta( '_adwave_click' ),
			'email'      => $order->get_meta( '_adwave_opted_out' ) ? '' : $order->get_billing_email(),
		);
	}
	// Oldest first.
	foreach ( array_reverse( $order->get_refunds() ) as $refund ) {
		$events[ 'refund-' . $refund->get_id() ] = array(
			'name'       => 'refund',
			'value'      => (float) $refund->get_amount(),
			'occurredAt' => $refund->get_date_created() ? gmdate( 'c', $refund->get_date_created()->getTimestamp() ) : '',
		);
	}

	$store = substr( md5( home_url() ), 0, 12 );
	$done  = array_filter( explode( ',', (string) $order->get_meta( '_adwave_sent' ) ) );
	foreach ( $events as $id => $event ) {
		if ( in_array( $id, $done, true ) ) {
			continue;
		}
		$result = adwave_post(
			$config,
			$event + array(
				'currency'      => $order->get_currency(),
				'orderId'       => (string) $order->get_order_number(),
				'vendor'        => 'woocommerce',
				// Two stores in one Adwave account can share order ids.
				'vendorEventId' => $store . '-' . $id,
			)
		);
		if ( 'retry' === $result ) {
			adwave_retry( $order );
			return;
		}
		if ( 'refused' === $result ) {
			/* translators: %s: "purchase" or "refund". */
			$order->add_order_note( sprintf( __( 'Adwave could not use this %s, so it is not counted.', 'adwave' ), $event['name'] ) );
		}
		$done[] = $id;
		$order->update_meta_data( '_adwave_sent', implode( ',', $done ) );
		$order->delete_meta_data( '_adwave_tries' );
		$order->save_meta_data();
	}
}
add_action( ADWAVE_JOB, 'adwave_send_order' );

/**
 * Tries the order again: after 5 minutes, then twice as long each time, up to
 * a day.
 *
 * @param WC_Order $order The order.
 */
function adwave_retry( $order ) {
	$tries = (int) $order->get_meta( '_adwave_tries' ) + 1;
	$order->update_meta_data( '_adwave_tries', $tries );
	$order->save_meta_data();
	if ( $tries > ADWAVE_MAX_TRIES ) {
		$order->add_order_note( __( 'Adwave could not be reached for 30 days, so this order is not counted.', 'adwave' ) );
		return;
	}
	adwave_queue_order( $order->get_id(), min( DAY_IN_SECONDS, 5 * MINUTE_IN_SECONDS * 2 ** min( $tries - 1, 10 ) ) );
}

/* Settings. */

/**
 * Keeps the old code when the new one isn't a setup code.
 *
 * @param mixed $value The submitted code.
 */
function adwave_sanitize_code( $value ) {
	$value = trim( sanitize_text_field( (string) $value ) );
	if ( '' === $value || adwave_parse_code( $value ) ) {
		delete_option( ADWAVE_STATUS );
		return $value;
	}
	add_settings_error( ADWAVE_OPTION, 'adwave_bad_code', __( 'That is not an Adwave setup code. Copy it again from Tracking in Adwave.', 'adwave' ) );
	return get_option( ADWAVE_OPTION, '' );
}

add_action(
	'admin_init',
	function () {
		register_setting(
			'adwave',
			ADWAVE_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => 'adwave_sanitize_code',
				'default'           => '',
			)
		);
	}
);

add_action(
	'admin_menu',
	function () {
		add_options_page( 'Adwave', 'Adwave', 'manage_options', 'adwave', 'adwave_settings_page' );
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'options-general.php?page=adwave' ) ) . '">' . esc_html__( 'Settings', 'adwave' ) . '</a>' );
		return $links;
	}
);

/**
 * What the settings page says about the connection.
 */
function adwave_status_text() {
	if ( ! adwave_config() ) {
		return __( 'Not connected. In Adwave, open Tracking, choose WordPress, then Set up the plugin, and copy the setup code.', 'adwave' );
	}
	if ( ! class_exists( 'WooCommerce' ) ) {
		return __( 'The Adwave tag is on your site. Orders are reported when WooCommerce is active.', 'adwave' );
	}
	$last = get_option( ADWAVE_STATUS );
	if ( ! is_array( $last ) ) {
		return __( 'The Adwave tag is on your site. No order has been reported yet.', 'adwave' );
	}
	/* translators: %s: how long ago, such as "5 minutes". */
	$ago = sprintf( __( '%s ago', 'adwave' ), human_time_diff( $last['time'] ) );
	if ( $last['code'] >= 200 && $last['code'] < 300 ) {
		/* translators: %s: how long ago. */
		return sprintf( __( 'The Adwave tag is on your site. Last order update accepted %s.', 'adwave' ), $ago );
	}
	if ( 404 === $last['code'] ) {
		return __( 'Adwave does not know this setup code any more. Copy a new one from Tracking in Adwave. Waiting orders are sent after that.', 'adwave' );
	}
	/* translators: 1: how long ago, 2: HTTP status code, 0 when there was no answer. */
	return sprintf( __( 'The last order update, %1$s, was not accepted (code %2$d).', 'adwave' ), $ago, $last['code'] );
}

/**
 * The settings page: one box for the setup code.
 */
function adwave_settings_page() {
	?>
	<div class="wrap">
		<h1>Adwave</h1>
		<p><?php echo esc_html( adwave_status_text() ); ?></p>
		<form method="post" action="options.php">
			<?php settings_fields( 'adwave' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="adwave-code"><?php esc_html_e( 'Setup code', 'adwave' ); ?></label></th>
					<td>
						<input type="password" id="adwave-code" class="large-text code" autocomplete="off"
							name="<?php echo esc_attr( ADWAVE_OPTION ); ?>"
							value="<?php echo esc_attr( get_option( ADWAVE_OPTION, '' ) ); ?>">
						<p class="description"><?php esc_html_e( 'Keep it private: anyone who has it can report sales to your Adwave account.', 'adwave' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button(); ?>
		</form>
	</div>
	<?php
}

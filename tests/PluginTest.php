<?php
/**
 * Runs inside a real WordPress with WooCommerce (see scripts/check.sh). Only
 * the HTTP call to Adwave is replaced.
 *
 * @package Adwave
 */

use PHPUnit\Framework\TestCase;

/**
 * The plugin's behaviour.
 */
class PluginTest extends TestCase {
	/** Events posted to Adwave, in order. */
	private $sent = array();
	/** Status codes Adwave answers with, then 200. */
	private $answers = array();
	private $product;

	protected function setUp(): void {
		update_option( ADWAVE_OPTION, self::code() );
		delete_option( ADWAVE_STATUS );
		as_unschedule_all_actions( ADWAVE_JOB );
		$_COOKIE = array();
		unset( $_SERVER['HTTP_SEC_GPC'] );
		add_filter( 'pre_http_request', array( $this, 'answer' ), 10, 3 );
		$this->product = new WC_Product_Simple();
		$this->product->set_name( 'Mug' );
		$this->product->set_regular_price( '25.50' );
		$this->product->save();
	}

	protected function tearDown(): void {
		remove_filter( 'pre_http_request', array( $this, 'answer' ), 10 );
		if ( WC()->cart ) {
			WC()->cart->empty_cart();
		}
	}

	public function answer( $pre, $args, $url ) {
		if ( 0 !== strpos( $url, 'https://waverunner.adwave.com/' ) ) {
			return $pre;
		}
		$this->assertSame( 'https://waverunner.adwave.com/api/hooks/conversions/hooktoken123', $url );
		$this->sent[] = json_decode( $args['body'], true );
		$code         = $this->answers ? array_shift( $this->answers ) : 200;
		return 0 === $code
			? new WP_Error( 'http_request_failed', 'timed out' )
			: array(
				'headers'  => array(),
				'body'     => '{}',
				'response' => array(
					'code'    => $code,
					'message' => '',
				),
				'cookies'  => array(),
			);
	}

	private static function code( $change = array() ) {
		return base64_encode(
			wp_json_encode(
				$change + array(
					'v'      => 1,
					'origin' => 'https://waverunner.adwave.com',
					'tag'    => 'tagtoken123',
					'hook'   => 'hooktoken123',
				)
			)
		);
	}

	private function order( $status = 'pending' ) {
		$order = wc_create_order();
		$order->add_product( $this->product, 2 );
		$order->set_billing_email( 'buyer@example.com' );
		$order->calculate_totals();
		$order->save();
		if ( 'pending' !== $status ) {
			$order->update_status( $status );
		}
		return $order;
	}

	private function waiting( $order ) {
		return as_get_scheduled_actions(
			array(
				'hook'     => ADWAVE_JOB,
				'args'     => array( $order->get_id() ),
				'status'   => 'pending',
				'per_page' => 10,
			)
		);
	}

	/** Runs the order's waiting job now, through Action Scheduler. */
	private function run_job( $order ) {
		foreach ( array_keys( $this->waiting( $order ) ) as $id ) {
			ActionScheduler::runner()->process_action( $id );
		}
	}

	private function refund( $order, $amount ) {
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => $amount,
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );
		return $refund;
	}

	private function head() {
		$GLOBALS['wp_scripts'] = null;
		ob_start();
		do_action( 'wp_enqueue_scripts' );
		wp_print_head_scripts();
		return ob_get_clean();
	}

	public function test_prints_and_sends_nothing_without_a_code() {
		delete_option( ADWAVE_OPTION );
		$this->assertStringNotContainsString( 'adwave', $this->head() );
		$order = $this->order( 'processing' );
		$this->assertCount( 0, $this->waiting( $order ) );
		adwave_send_order( $order->get_id() );
		$this->assertSame( array(), $this->sent );
	}

	public function test_loads_the_tag_once_a_code_is_saved() {
		$head = $this->head();
		$this->assertSame( 1, substr_count( $head, 'src="https://waverunner.adwave.com/t/tagtoken123"' ) );
		$this->assertMatchesRegularExpression( '/<script[^>]*\sasync/', $head );
	}

	public function test_keeps_the_old_code_when_the_new_one_is_wrong() {
		$bad = array(
			'hello',
			base64_encode( '{"origin":"https://waverunner.adwave.com"}' ),
			self::code( array( 'origin' => 'http://waverunner.adwave.com' ) ),
			self::code( array( 'origin' => 'https://x.com/"><script>' ) ),
			self::code( array( 'tag' => '../../evil' ) ),
		);
		foreach ( $bad as $code ) {
			$this->assertSame( self::code(), adwave_sanitize_code( $code ) );
		}
		$new = self::code( array( 'tag' => 'othertag123' ) );
		$this->assertSame( $new, adwave_sanitize_code( " $new\n" ) );
	}

	public function test_a_paid_order_counts_once() {
		$order = $this->order( 'processing' );
		$this->assertSame( array(), $this->sent, 'nothing is sent while the shopper waits' );
		$this->run_job( $order );
		$order->update_status( 'completed' );
		$this->run_job( $order );

		$this->assertCount( 1, $this->sent );
		$event = $this->sent[0];
		$this->assertSame( 'purchase', $event['name'] );
		$this->assertEquals( 51, $event['value'] );
		$this->assertSame( get_woocommerce_currency(), $event['currency'] );
		$this->assertSame( (string) $order->get_order_number(), $event['orderId'] );
		$this->assertSame( 'buyer@example.com', $event['email'] );
		$this->assertSame( 'woocommerce', $event['vendor'] );
		$this->assertSame( substr( md5( 'http://shop.test' ), 0, 12 ) . '-order-' . $order->get_id(), $event['vendorEventId'] );
		$this->assertEqualsWithDelta( time(), strtotime( $event['occurredAt'] ), 60 );
		$this->assertArrayNotHasKey( 'visitorId', $event, 'empty ids are left out' );
		$this->assertStringContainsString( 'accepted', adwave_status_text() );
	}

	public function test_an_unpaid_order_is_not_reported() {
		foreach ( array( 'pending', 'on-hold', 'failed', 'cancelled' ) as $status ) {
			$order = $this->order( $status );
			$this->run_job( $order );
			adwave_send_order( $order->get_id() );
		}
		$this->assertSame( array(), $this->sent );
	}

	/** A shipping plugin can move a paid order on before the job runs. */
	public function test_a_paid_order_moved_to_a_custom_status_is_still_reported() {
		register_post_status( 'wc-shipped', array( 'label' => 'Shipped' ) );
		add_filter(
			'wc_order_statuses',
			function ( $statuses ) {
				return $statuses + array( 'wc-shipped' => 'Shipped' );
			}
		);
		$order = $this->order( 'processing' );
		$order->update_status( 'shipped' );
		$this->assertSame( 'shipped', wc_get_order( $order->get_id() )->get_status() );
		$this->run_job( $order );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'purchase', $this->sent[0]['name'] );
	}

	public function test_an_order_cancelled_before_the_job_runs_is_not_reported() {
		$order = $this->order( 'processing' );
		$order->update_status( 'cancelled' );
		$this->run_job( $order );
		$this->assertSame( array(), $this->sent );
	}

	public function test_tries_again_until_accepted() {
		$this->answers = array( 500, 0, 404, 429 );
		$order         = $this->order( 'processing' );
		$delays        = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$this->run_job( $order );
			$waiting = $this->waiting( $order );
			$this->assertCount( 1, $waiting );
			$delays[] = (int) round( ( reset( $waiting )->get_schedule()->get_date()->getTimestamp() - time() ) / 60 );
		}
		$this->assertSame( array( 5, 10, 20, 40 ), $delays );
		$this->run_job( $order );
		$this->assertCount( 5, $this->sent );
		$this->assertCount( 0, $this->waiting( $order ) );
		$this->assertCount( 1, array_unique( array_map( 'wp_json_encode', $this->sent ) ), 'every try is the same event' );
	}

	public function test_gives_up_after_the_last_try() {
		$order = $this->order( 'processing' );
		as_unschedule_all_actions( ADWAVE_JOB );
		$order->update_meta_data( '_adwave_tries', ADWAVE_MAX_TRIES );
		$order->save();
		$this->answers = array( 500 );
		adwave_send_order( $order->get_id() );
		$this->assertCount( 0, $this->waiting( $order ) );
	}

	public function test_stops_when_adwave_cannot_use_the_order() {
		$this->answers = array( 422 );
		$order         = $this->order( 'processing' );
		$this->run_job( $order );
		$this->assertCount( 0, $this->waiting( $order ) );
		$notes = wp_list_pluck( wc_get_order_notes( array( 'order_id' => $order->get_id() ) ), 'content' );
		$this->assertContains( 'Adwave could not use this purchase, so it is not counted.', $notes );
		$order->update_status( 'completed' );
		$this->run_job( $order );
		$this->assertCount( 1, $this->sent );
	}

	public function test_each_refund_counts_once_after_the_purchase() {
		$this->answers = array( 500 );
		$order         = $this->order( 'processing' );
		$this->run_job( $order );
		$this->refund( $order, 10 );
		$this->run_job( $order );
		$this->refund( wc_get_order( $order->get_id() ), 41 );
		$this->run_job( $order );
		adwave_send_order( $order->get_id() );

		$this->assertSame( array( 'purchase', 'purchase', 'refund', 'refund' ), array_column( $this->sent, 'name' ) );
		$this->assertEquals( array( 51, 51, 10, 41 ), array_column( $this->sent, 'value' ) );
		$this->assertCount( 3, array_unique( array_column( $this->sent, 'vendorEventId' ) ) );
		$this->assertCount( 1, array_unique( array_column( $this->sent, 'orderId' ) ) );
	}

	public function test_setting_an_order_to_refunded_sends_the_whole_refund() {
		$order = $this->order( 'processing' );
		$this->run_job( $order );
		$order->update_status( 'refunded' );
		$this->run_job( $order );
		$this->assertSame( array( 'purchase', 'refund' ), array_column( $this->sent, 'name' ) );
		$this->assertEquals( 51, $this->sent[1]['value'] );
	}

	/** A real classic checkout. */
	private function classic_checkout() {
		wc_load_cart();
		WC()->cart->add_to_cart( $this->product->get_id() );
		$id = WC()->checkout()->create_order(
			array(
				'billing_email'  => 'buyer@example.com',
				'payment_method' => 'cod',
			)
		);
		$this->assertIsInt( $id );
		return wc_get_order( $id );
	}

	/** A real block checkout, through the Store API. */
	private function block_checkout() {
		add_filter( 'woocommerce_store_api_disable_nonce_check', '__return_true' );
		wc_load_cart();
		WC()->cart->add_to_cart( $this->product->get_id() );
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/checkout' );
		$address = array(
			'first_name' => 'A',
			'last_name'  => 'B',
			'address_1'  => '1 Main St',
			'city'       => 'Austin',
			'state'      => 'TX',
			'postcode'   => '78701',
			'country'    => 'US',
		);
		$request->set_body_params(
			array(
				'billing_address'  => $address + array( 'email' => 'buyer@example.com' ),
				'shipping_address' => $address,
				'payment_method'   => 'cod',
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status(), wp_json_encode( $response->get_data() ) );
		return wc_get_order( $response->get_data()['order_id'] );
	}

	public static function checkouts() {
		return array(
			'classic' => array( 'classic_checkout' ),
			'block'   => array( 'block_checkout' ),
		);
	}

	/**
	 * @dataProvider checkouts
	 */
	public function test_checkout_keeps_the_visitor( $checkout ) {
		$_COOKIE = array(
			'_wr_vid' => 'visitor-1',
			'_wr_cid' => 'click-1',
		);
		$order   = $this->$checkout();
		$_COOKIE = array();
		$order->update_status( 'completed' );
		$this->run_job( $order );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'visitor-1', $this->sent[0]['visitorId'] );
		$this->assertSame( 'click-1', $this->sent[0]['clickId'] );
		$this->assertSame( 'buyer@example.com', $this->sent[0]['email'] );
	}

	/**
	 * @dataProvider checkouts
	 */
	public function test_leaves_the_email_out_when_the_shopper_declined( $checkout ) {
		foreach ( array( 'cookie', 'gpc' ) as $how ) {
			$this->sent = array();
			$_COOKIE    = array( '_wr_vid' => 'visitor-1' );
			if ( 'gpc' === $how ) {
				$_SERVER['HTTP_SEC_GPC'] = '1';
			} else {
				$_COOKIE['wr_consent'] = '0';
			}
			$order   = $this->$checkout();
			$_COOKIE = array();
			unset( $_SERVER['HTTP_SEC_GPC'] );
			$order->update_status( 'completed' );
			$this->run_job( $order );
			$this->assertCount( 1, $this->sent );
			$this->assertArrayNotHasKey( 'email', $this->sent[0] );
			$this->assertSame( 'visitor-1', $this->sent[0]['visitorId'], 'the visitor id lets Adwave apply the stored choice' );
		}
	}

	public function test_works_with_high_performance_order_storage() {
		$this->assertTrue( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() );
		foreach ( array( 'custom_order_tables', 'cart_checkout_blocks' ) as $feature ) {
			$plugins = \Automattic\WooCommerce\Utilities\FeaturesUtil::get_compatible_plugins_for_feature( $feature );
			$this->assertContains( 'adwave/adwave.php', $plugins['compatible'] );
		}
	}
}

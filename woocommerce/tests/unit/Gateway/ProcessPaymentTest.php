<?php
/**
 * Unit test for WC_Gateway_Spart::process_payment.
 *
 * @package Spart\WooCommerce\Tests\Unit\Gateway
 */

declare(strict_types=1);

namespace Spart\WooCommerce\Tests\Unit\Gateway;

use Brain\Monkey;
use Mockery;
use PHPUnit\Framework\TestCase;
use Spart\WooCommerce\Checkout\CheckoutResult;
use Spart\WooCommerce\Checkout\CheckoutSession;
use Spart\WooCommerce\Checkout\FailureCode;
use Spart\WooCommerce\Gateway\WC_Gateway_Spart;
use Spart\WooCommerce\Logging\LogEvents;
use Spart\WooCommerce\Plugin;
use Spart\WooCommerce\Tests\Unit\Fixtures\RecordingSpartLogger;
use Spart\WooCommerce\Tests\Unit\Gateway\Fixtures\DisposerSpy;

/**
 * Locks the gateway adapter contract: WC_Gateway_Spart::process_payment
 * forwards the order to CheckoutSession and translates the result into
 * WooCommerce's `['result' => …, 'redirect' => …]` array.
 */
final class ProcessPaymentTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Monkey\Functions\when( 'plugins_url' )->alias( static fn( $path ) => 'https://shop.example/' . $path );
		Plugin::reset_for_tests();
		Plugin::set_plugin_file_for_tests( '/plugin/spart-woocommerce.php' );
		Monkey\Functions\when( 'home_url' )->justReturn( 'https://shop.example/' );
		Monkey\Functions\when( 'rest_url' )->alias(
			static fn ( $path = '' ) => 'https://shop.example/wp-json/' . ltrim( (string) $path, '/' )
		);
		Monkey\Functions\when( 'wc_get_logger' )->justReturn( new \stdClass() );
		Monkey\Functions\when( 'get_option' )->justReturn( array() );
		Monkey\Functions\when( 'esc_html' )->returnArg();
		Monkey\Functions\when( 'wp_unslash' )->returnArg();
		Monkey\Functions\when( 'sanitize_text_field' )->returnArg();
	}

	protected function tearDown(): void {
		unset( $_POST[ WC_Gateway_Spart::LOCALE_FIELD ] );
		Plugin::reset_for_tests();
		Mockery::close();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_success_returns_redirect_array(): void {
		$order = $this->order( 42 );
		Monkey\Functions\when( 'wc_get_order' )->justReturn( $order );
		Monkey\Functions\when( 'wc_add_notice' )->justReturn( null );

		$session = Mockery::mock( CheckoutSession::class );
		$session->shouldReceive( 'checkout' )
			->with( $order, Mockery::type( 'string' ), null )
			->andReturn( CheckoutResult::success( 'https://pay.spart/abc', 'abc' ) );

		$this->inject_session( $session );

		$gateway = new WC_Gateway_Spart();
		$out     = $gateway->process_payment( 42 );

		$this->assertSame( 'success', $out['result'] );
		$this->assertSame( 'https://pay.spart/abc', $out['redirect'] );
	}

	public function test_forwards_checkout_page_locale_from_post(): void {
		$order = $this->order( 42 );
		Monkey\Functions\when( 'wc_get_order' )->justReturn( $order );
		$_POST[ WC_Gateway_Spart::LOCALE_FIELD ] = 'it_IT';

		$session = Mockery::mock( CheckoutSession::class );
		$session->shouldReceive( 'checkout' )
			->once()
			->with( $order, Mockery::type( 'string' ), 'it_IT' )
			->andReturn( CheckoutResult::success( 'https://pay.spart/abc', 'abc' ) );

		$this->inject_session( $session );

		$out = ( new WC_Gateway_Spart() )->process_payment( 42 );

		$this->assertSame( 'success', $out['result'] );
	}

	public function test_success_logs_pre_gateway_gateway_and_request_timings(): void {
		$order = $this->order( 88 );
		Monkey\Functions\when( 'wc_get_order' )->justReturn( $order );
		Monkey\Functions\when( 'wp_generate_uuid4' )->justReturn( 'corr-gateway-timing' );

		$session = Mockery::mock( CheckoutSession::class );
		$session->shouldReceive( 'checkout' )
			->with( $order, 'corr-gateway-timing', null )
			->andReturn( CheckoutResult::success( 'https://pay.spart/timing', 'timing' ) );
		$this->inject_session( $session );

		$logger = new RecordingSpartLogger();
		Plugin::set_logger_for_tests( $logger );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Test fixture overrides the server timestamp and restores it below.
		$previous_request_time         = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
		$_SERVER['REQUEST_TIME_FLOAT'] = microtime( true ) - 0.25;

		try {
			$result = ( new WC_Gateway_Spart() )->process_payment( 88 );
		} finally {
			if ( null === $previous_request_time ) {
				unset( $_SERVER['REQUEST_TIME_FLOAT'] );
			} else {
				$_SERVER['REQUEST_TIME_FLOAT'] = $previous_request_time;
			}
		}

		$this->assertSame( 'success', $result['result'] );
		$started = $logger->calls_for_event( LogEvents::CHECKOUT_STARTED );
		$success = $logger->calls_for_event( LogEvents::CHECKOUT_SUCCEEDED );
		$this->assertCount( 1, $started );
		$this->assertCount( 1, $success );
		$this->assertGreaterThanOrEqual( 200.0, $started[0]['context']['request_before_gateway_ms'] );
		$this->assertIsFloat( $success[0]['context']['gateway_total_ms'] );
		$this->assertGreaterThanOrEqual( 0.0, $success[0]['context']['gateway_total_ms'] );
		$this->assertGreaterThanOrEqual( 200.0, $success[0]['context']['request_total_ms'] );
	}

	public function test_success_omits_request_timings_when_server_timestamp_is_missing(): void {
		$order = $this->order( 89 );
		Monkey\Functions\when( 'wc_get_order' )->justReturn( $order );
		Monkey\Functions\when( 'wp_generate_uuid4' )->justReturn( 'corr-no-request-time' );

		$session = Mockery::mock( CheckoutSession::class );
		$session->shouldReceive( 'checkout' )
			->andReturn( CheckoutResult::success( 'https://pay.spart/timing', 'timing' ) );
		$this->inject_session( $session );

		$logger = new RecordingSpartLogger();
		Plugin::set_logger_for_tests( $logger );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Test fixture removes the server timestamp and restores it below.
		$previous_request_time = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
		unset( $_SERVER['REQUEST_TIME_FLOAT'] );

		try {
			$result = ( new WC_Gateway_Spart() )->process_payment( 89 );
		} finally {
			if ( null !== $previous_request_time ) {
				$_SERVER['REQUEST_TIME_FLOAT'] = $previous_request_time;
			}
		}

		$this->assertSame( 'success', $result['result'] );
		$started = $logger->calls_for_event( LogEvents::CHECKOUT_STARTED );
		$success = $logger->calls_for_event( LogEvents::CHECKOUT_SUCCEEDED );
		$this->assertArrayNotHasKey( 'request_before_gateway_ms', $started[0]['context'] );
		$this->assertArrayNotHasKey( 'request_total_ms', $success[0]['context'] );
		$this->assertArrayHasKey( 'gateway_total_ms', $success[0]['context'] );
	}

	public function test_failure_returns_fail_result_and_adds_notice(): void {
		$order    = $this->order( 7 );
		$captured = array();
		Monkey\Functions\when( 'wc_get_order' )->justReturn( $order );
		Monkey\Functions\when( 'wp_generate_uuid4' )->justReturn( 'corr-failure-notice' );
		Monkey\Functions\when( 'wc_add_notice' )->alias(
			static function ( $msg, $type = 'success' ) use ( &$captured ): void {
				$captured[] = array(
					'msg'  => $msg,
					'type' => $type,
				);
			}
		);

		$session = Mockery::mock( CheckoutSession::class );
		$session->shouldReceive( 'checkout' )
			->with( $order, Mockery::type( 'string' ), null )
			->andReturn( CheckoutResult::failure( 'We could not start your payment.' ) );

		$this->inject_session( $session );

		$gateway = new WC_Gateway_Spart();
		$out     = $gateway->process_payment( 7 );

		$this->assertSame( 'fail', $out['result'] );
		$this->assertSame( '', $out['redirect'] );
		$this->assertCount( 1, $captured );
		$this->assertSame( 'error', $captured[0]['type'] );
		$this->assertSame( 'We could not start your payment.', $captured[0]['msg'] );
	}

	public function test_unknown_order_returns_failure_array(): void {
		Monkey\Functions\when( 'wc_get_order' )->justReturn( false );
		$captured = array();
		Monkey\Functions\when( 'wc_add_notice' )->alias(
			static function ( $msg, $type = 'success' ) use ( &$captured ): void {
				$captured[] = array(
					'msg'  => $msg,
					'type' => $type,
				);
			}
		);

		$gateway = new WC_Gateway_Spart();
		$out     = $gateway->process_payment( 99999 );

		$this->assertSame( 'fail', $out['result'] );
		$this->assertSame( '', $out['redirect'] );
		$this->assertCount( 1, $captured );
		$this->assertStringContainsString( 'could not load your order', $captured[0]['msg'] );
	}

	public function test_failure_path_invokes_order_disposer(): void {
		$order = $this->order( 13 );
		Monkey\Functions\when( 'wc_get_order' )->justReturn( $order );
		Monkey\Functions\when( 'wc_add_notice' )->justReturn( null );
		Monkey\Functions\when( 'wp_generate_uuid4' )->justReturn( 'corr-uuid-13' );

		$session = Mockery::mock( CheckoutSession::class );
		$session->shouldReceive( 'checkout' )
			->with( $order, 'corr-uuid-13', null )
			->andReturn( CheckoutResult::failure( 'No.', 'log.', FailureCode::TIMEOUT ) );
		$this->inject_session( $session );

		$disposer = new DisposerSpy();
		Plugin::set_order_disposer_for_tests( $disposer );

		$gateway = new WC_Gateway_Spart();
		$out     = $gateway->process_payment( 13 );

		$this->assertSame( 'fail', $out['result'] );
		$this->assertCount( 1, $disposer->calls );
		$this->assertSame( $order, $disposer->calls[0]['order'] );
		$this->assertInstanceOf( CheckoutResult::class, $disposer->calls[0]['result'] );
		$this->assertSame( 'corr-uuid-13', $disposer->calls[0]['correlation_id'] );
	}

	public function test_success_path_does_not_invoke_disposer(): void {
		$order = $this->order( 14 );
		Monkey\Functions\when( 'wc_get_order' )->justReturn( $order );
		Monkey\Functions\when( 'wp_generate_uuid4' )->justReturn( 'corr-uuid-14' );

		$session = Mockery::mock( CheckoutSession::class );
		$session->shouldReceive( 'checkout' )
			->with( $order, 'corr-uuid-14', null )
			->andReturn( CheckoutResult::success( 'https://pay.spart/x', 'x' ) );
		$this->inject_session( $session );

		$disposer = new DisposerSpy();
		Plugin::set_order_disposer_for_tests( $disposer );

		$gateway = new WC_Gateway_Spart();
		$out     = $gateway->process_payment( 14 );

		$this->assertSame( 'success', $out['result'] );
		$this->assertCount( 0, $disposer->calls );
	}

	/**
	 * @dataProvider reused_order_session_keys
	 */
	public function test_session_conflict_lets_the_next_attempt_create_a_new_order( string $session_key ): void {
		$data = $this->session_after_failure( FailureCode::SESSION_CONFLICT, array( $session_key => 21 ) );

		$this->assertNull( $data[ $session_key ] );
	}

	/** @return iterable<string, array{0: string}> */
	public static function reused_order_session_keys(): iterable {
		yield 'classic checkout' => array( 'order_awaiting_payment' );
		yield 'blocks checkout'  => array( 'store_api_draft_order' );
	}

	public function test_session_conflict_leaves_another_order_in_the_session(): void {
		$data = $this->session_after_failure( FailureCode::SESSION_CONFLICT, array( 'order_awaiting_payment' => 22 ) );

		$this->assertSame( array( 'order_awaiting_payment' => 22 ), $data );
	}

	public function test_inconclusive_failure_keeps_the_order_in_the_session_for_the_retry(): void {
		$data = $this->session_after_failure( FailureCode::TIMEOUT, array( 'order_awaiting_payment' => 21 ) );

		$this->assertSame( array( 'order_awaiting_payment' => 21 ), $data );
	}

	/**
	 * @param array<string, mixed> $data WooCommerce session contents before the attempt.
	 * @return array<string, mixed> Contents after order 21 fails with the given code.
	 */
	private function session_after_failure( string $failure_code, array $data ): array {
		$wc_session = new class( $data ) {
			/** @param array<string, mixed> $data */
			public function __construct( public array $data ) {}
			public function get( string $key, mixed $fallback = null ): mixed {
				return $this->data[ $key ] ?? $fallback;
			}
			public function set( string $key, mixed $value ): void {
				$this->data[ $key ] = $value;
			}
		};
		Monkey\Functions\when( 'WC' )->justReturn( (object) array( 'session' => $wc_session ) );
		Monkey\Functions\when( 'wc_get_order' )->justReturn( $this->order( 21 ) );
		Monkey\Functions\when( 'wc_add_notice' )->justReturn( null );
		Monkey\Functions\when( 'wp_generate_uuid4' )->justReturn( 'corr-uuid-21' );

		$session = Mockery::mock( CheckoutSession::class );
		$session->shouldReceive( 'checkout' )->andReturn( CheckoutResult::failure( 'No.', 'log.', $failure_code ) );
		$this->inject_session( $session );
		Plugin::set_order_disposer_for_tests( new DisposerSpy() );

		( new WC_Gateway_Spart() )->process_payment( 21 );

		return $wc_session->data;
	}

	private function order( int $id ): \WC_Order {
		$o = new \WC_Order();
		$o->__test_init(
			array(
				'id'       => $id,
				'currency' => 'USD',
				'total'    => '99.99',
				'email'    => 'jane@example.com',
				'first'    => 'Jane',
				'last'     => 'Doe',
				'items'    => array(
					array(
						'name' => 'Widget',
						'qty'  => 1,
					),
				),
			)
		);
		return $o;
	}

	/**
	 * Reflectively replace Plugin's lazy CheckoutSession singleton.
	 */
	private function inject_session( CheckoutSession $session ): void {
		$reflection = new \ReflectionClass( Plugin::class );
		$prop       = $reflection->getProperty( 'checkout_session' );
		$prop->setValue( null, $session );
	}
}

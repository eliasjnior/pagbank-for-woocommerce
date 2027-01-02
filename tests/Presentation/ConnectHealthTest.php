<?php
/**
 * ConnectHealth tests.
 *
 * @package PagBank_WooCommerce
 */

use PagBank_WooCommerce\Presentation\ConnectHealth;
use PHPUnit\Framework\TestCase;

/**
 * Class ConnectHealthTest.
 */
class ConnectHealthTest extends TestCase {

	private const NOW = 1800000000;
	private const DAY = 86400;

	private const HEALTH_KEY = 'woocommerce_pagbank_connect_health_sandbox';

	/**
	 * Start without options or e-mails.
	 */
	protected function setUp(): void {
		$GLOBALS['pagbank_test_options'] = array();
		$GLOBALS['pagbank_test_mails']   = array();
	}

	/**
	 * Leave the globals as the other tests expect them.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['pagbank_test_options'], $GLOBALS['pagbank_test_mails'] );
	}

	/**
	 * Token phases around the refresh window and expiry.
	 */
	public function test_token_phase(): void {
		$this->assertSame( ConnectHealth::PHASE_VALID, ConnectHealth::token_phase( self::NOW + 31 * self::DAY, self::NOW ) );
		$this->assertSame( ConnectHealth::PHASE_REFRESH_DUE, ConnectHealth::token_phase( self::NOW + 30 * self::DAY, self::NOW ) );
		$this->assertSame( ConnectHealth::PHASE_REFRESH_DUE, ConnectHealth::token_phase( self::NOW + 1, self::NOW ) );
		$this->assertSame( ConnectHealth::PHASE_EXPIRED, ConnectHealth::token_phase( self::NOW, self::NOW ) );
		$this->assertSame( ConnectHealth::PHASE_EXPIRED, ConnectHealth::token_phase( 0, self::NOW ) );
	}

	/**
	 * Error codes come in OAuth and PagBank shapes.
	 */
	public function test_extracts_error_code_from_every_body_shape(): void {
		$this->assertSame( 'invalid_grant', ConnectHealth::extract_error_code( array( 'error' => 'invalid_grant' ) ) );
		$this->assertSame(
			'invalid_grant',
			ConnectHealth::extract_error_code( array( 'error_messages' => array( array( 'code' => '41004', 'description' => 'invalid_grant' ) ) ) )
		);
		$this->assertSame( '40002', ConnectHealth::extract_error_code( array( 'error_messages' => array( array( 'code' => '40002', 'description' => 'invalid_parameter' ) ) ) ) );
		$this->assertSame( '41012', ConnectHealth::extract_error_code( array( 'code' => 41012 ) ) );
		$this->assertSame( '', ConnectHealth::extract_error_code( null ) );
		$this->assertSame( '', ConnectHealth::extract_error_code( array( 'message' => 'oops' ) ) );
	}

	/**
	 * Network errors, timeouts, rate limits and 5xx can heal; a rejected refresh token cannot.
	 *
	 * @dataProvider refresh_error_provider
	 *
	 * @param string   $wp_error_code  WP_Error code.
	 * @param int|null $http_status    HTTP status.
	 * @param string   $api_error_code Error code from the body.
	 * @param string   $expected       Expected classification.
	 */
	public function test_classifies_refresh_errors( string $wp_error_code, ?int $http_status, string $api_error_code, string $expected ): void {
		$this->assertSame( $expected, ConnectHealth::classify_refresh_error( $wp_error_code, $http_status, $api_error_code ) );
	}

	/**
	 * Refresh error cases.
	 */
	public static function refresh_error_provider(): array {
		return array(
			'network error'          => array( 'http_request_failed', null, '', ConnectHealth::STATUS_TRANSIENT ),
			'server error'           => array( 'pagbank_request_error', 500, '', ConnectHealth::STATUS_TRANSIENT ),
			'bad gateway'            => array( 'pagbank_request_error', 502, '', ConnectHealth::STATUS_TRANSIENT ),
			'rate limited'           => array( 'pagbank_request_error', 429, '', ConnectHealth::STATUS_TRANSIENT ),
			'request timeout'        => array( 'pagbank_request_error', 408, '', ConnectHealth::STATUS_TRANSIENT ),
			'invalid response body'  => array( 'pagbank_oauth_invalid_response', null, '', ConnectHealth::STATUS_TRANSIENT ),
			'unauthorized'           => array( 'pagbank_request_error', 401, '', ConnectHealth::STATUS_DEFINITIVE ),
			'invalid grant'          => array( 'pagbank_request_error', 400, 'invalid_grant', ConnectHealth::STATUS_DEFINITIVE ),
			'other client error'     => array( 'pagbank_request_error', 400, '40002', ConnectHealth::STATUS_DEFINITIVE ),
			'token no longer active' => array( 'pagbank_request_error', 500, '41012', ConnectHealth::STATUS_DEFINITIVE ),
			'application removed'    => array( 'pagbank_oauth_invalid_application_id', null, '', ConnectHealth::STATUS_DEFINITIVE ),
		);
	}

	/**
	 * Retries back off longer after a definitive failure.
	 */
	public function test_backs_off_after_a_failure(): void {
		$this->assertTrue( ConnectHealth::can_attempt_refresh( null, self::NOW ) );

		$transient = array(
			'status'         => ConnectHealth::STATUS_TRANSIENT,
			'last_failed_at' => self::NOW - 60,
		);
		$this->assertFalse( ConnectHealth::can_attempt_refresh( $transient, self::NOW ) );
		$this->assertTrue( ConnectHealth::can_attempt_refresh( $transient, self::NOW + 15 * 60 ) );

		$definitive = array(
			'status'         => ConnectHealth::STATUS_DEFINITIVE,
			'last_failed_at' => self::NOW - 3600,
		);
		$this->assertFalse( ConnectHealth::can_attempt_refresh( $definitive, self::NOW ) );
		$this->assertTrue( ConnectHealth::can_attempt_refresh( $definitive, self::NOW - 3600 + self::DAY ) );
	}

	/**
	 * Later failures keep the start of the incident and who was told.
	 */
	public function test_merges_failures_into_one_incident(): void {
		$first = ConnectHealth::merge_failure( null, ConnectHealth::STATUS_TRANSIENT, 'timeout', 'http_request_failed', self::NOW + self::DAY, self::NOW );

		$this->assertSame( self::NOW, $first['first_failed_at'] );
		$this->assertSame( 1, $first['attempts'] );
		$this->assertSame( '', $first['notified'] );

		$first['notified'] = ConnectHealth::STATUS_TRANSIENT;
		$second            = ConnectHealth::merge_failure( $first, ConnectHealth::STATUS_DEFINITIVE, 'HTTP 400', 'invalid_grant', self::NOW + self::DAY, self::NOW + 900 );

		$this->assertSame( self::NOW, $second['first_failed_at'] );
		$this->assertSame( self::NOW + 900, $second['last_failed_at'] );
		$this->assertSame( 2, $second['attempts'] );
		$this->assertSame( ConnectHealth::STATUS_DEFINITIVE, $second['status'] );
		$this->assertSame( 'invalid_grant', $second['code'] );
		$this->assertSame( ConnectHealth::STATUS_TRANSIENT, $second['notified'] );
	}

	/**
	 * A transient failure alerts once it lasts a day; an expired token always needs action.
	 */
	public function test_alert_level(): void {
		$this->assertNull( ConnectHealth::alert_level( null, self::NOW ) );

		$transient = ConnectHealth::merge_failure( null, ConnectHealth::STATUS_TRANSIENT, 'timeout', 'x', self::NOW + 10 * self::DAY, self::NOW );
		$this->assertNull( ConnectHealth::alert_level( $transient, self::NOW + 3600 ) );
		$this->assertSame( ConnectHealth::STATUS_TRANSIENT, ConnectHealth::alert_level( $transient, self::NOW + self::DAY ) );

		$expired = ConnectHealth::merge_failure( null, ConnectHealth::STATUS_TRANSIENT, 'timeout', 'x', self::NOW - 1, self::NOW );
		$this->assertSame( ConnectHealth::STATUS_DEFINITIVE, ConnectHealth::alert_level( $expired, self::NOW ) );

		$expiring = ConnectHealth::merge_failure( null, ConnectHealth::STATUS_TRANSIENT, 'timeout', 'x', self::NOW + 3600, self::NOW );
		$expiring['notified'] = ConnectHealth::STATUS_TRANSIENT;
		$this->assertTrue( ConnectHealth::should_notify( $expiring, ConnectHealth::alert_level( $expiring, self::NOW + 3600 ) ) );

		$definitive = ConnectHealth::merge_failure( null, ConnectHealth::STATUS_DEFINITIVE, 'HTTP 401', 'x', self::NOW + 10 * self::DAY, self::NOW );
		$this->assertSame( ConnectHealth::STATUS_DEFINITIVE, ConnectHealth::alert_level( $definitive, self::NOW ) );
	}

	/**
	 * One email per incident, plus one when it escalates to definitive.
	 */
	public function test_notifies_once_per_incident_level(): void {
		$this->assertFalse( ConnectHealth::should_notify( array( 'notified' => '' ), null ) );
		$this->assertTrue( ConnectHealth::should_notify( array( 'notified' => '' ), ConnectHealth::STATUS_TRANSIENT ) );
		$this->assertFalse( ConnectHealth::should_notify( array( 'notified' => ConnectHealth::STATUS_TRANSIENT ), ConnectHealth::STATUS_TRANSIENT ) );
		$this->assertTrue( ConnectHealth::should_notify( array( 'notified' => ConnectHealth::STATUS_TRANSIENT ), ConnectHealth::STATUS_DEFINITIVE ) );
		$this->assertFalse( ConnectHealth::should_notify( array( 'notified' => ConnectHealth::STATUS_DEFINITIVE ), ConnectHealth::STATUS_DEFINITIVE ) );
		$this->assertFalse( ConnectHealth::should_notify( array( 'notified' => ConnectHealth::STATUS_DEFINITIVE ), ConnectHealth::STATUS_TRANSIENT ) );
	}

	/**
	 * A merchant told that the renewal was refused hears once more when the connection expires.
	 */
	public function test_emails_again_once_the_connection_expires(): void {
		$this->set_gateways( array( 'pagbank_pix' => array( 'enabled' => 'yes', 'environment' => 'sandbox' ) ) );
		$this->fail_refresh();
		$this->fail_refresh();

		$GLOBALS['pagbank_test_options'][ self::HEALTH_KEY ]['first_failed_at'] -= 20 * self::DAY;

		$this->fail_refresh( 'sandbox', -1 );
		$this->fail_refresh( 'sandbox', -1 );

		$this->assertCount( 2, $GLOBALS['pagbank_test_mails'] );
		$this->assertStringContainsString( 'Action required', $GLOBALS['pagbank_test_mails'][0]['subject'] );
		$this->assertStringContainsString( 'has expired', $GLOBALS['pagbank_test_mails'][1]['subject'] );
		$this->assertSame( 'expired', $GLOBALS['pagbank_test_options'][ self::HEALTH_KEY ]['notified'] );
	}

	/**
	 * Earlier versions recorded both emails as definitive: only a failure from before the expiry leaves one to send.
	 */
	public function test_expiry_email_after_an_update_from_an_earlier_version(): void {
		$failure = array( 'notified' => ConnectHealth::STATUS_DEFINITIVE, 'expires_at' => self::NOW );

		$this->assertTrue( ConnectHealth::should_notify( $failure + array( 'first_failed_at' => self::NOW - self::DAY ), 'expired' ) );
		$this->assertFalse( ConnectHealth::should_notify( $failure + array( 'first_failed_at' => self::NOW + self::DAY ), 'expired' ) );
	}

	/**
	 * The email separates the explanation from the details, and names the page to reconnect in a link.
	 */
	public function test_email_layout(): void {
		$this->set_gateways( array( 'pagbank_pix' => array( 'enabled' => 'yes', 'environment' => 'sandbox' ) ) );
		$this->fail_refresh();

		$message = $GLOBALS['pagbank_test_mails'][0]['message'];

		$this->assertStringContainsString( "avoid the interruption.\n\nEnvironment: Sandbox (testing)\nTechnical error: HTTP 400\n\n<a href=", $message );
		$this->assertStringContainsString( '>Reconnect to PagBank</a>', $message );
	}

	/**
	 * A sandbox connection nobody charges with fails in silence, but its state is kept for the Connect screen.
	 *
	 * @dataProvider unused_sandbox_provider
	 *
	 * @param array $gateways Settings per gateway id.
	 */
	public function test_stays_quiet_about_an_environment_no_gateway_uses( array $gateways ): void {
		$this->set_gateways( $gateways );
		$this->fail_refresh();

		$this->assertSame( array(), $GLOBALS['pagbank_test_mails'] );
		$this->assertSame( '', $this->render_notice() );
		$this->assertSame( '', $GLOBALS['pagbank_test_options'][ self::HEALTH_KEY ]['notified'] );
		$this->assertSame( ConnectHealth::STATUS_DEFINITIVE, ConnectHealth::get_status( 'sandbox' )['alert'] );
	}

	/**
	 * Gateways that leave the sandbox unused.
	 */
	public static function unused_sandbox_provider(): array {
		return array(
			'nothing configured' => array( array() ),
			'disabled gateway'   => array( array( 'pagbank_pix' => array( 'enabled' => 'no', 'environment' => 'sandbox' ) ) ),
			'only production'    => array(
				array(
					'pagbank_credit_card' => array( 'enabled' => 'yes', 'environment' => 'production' ),
					'pagbank_pix'         => array( 'enabled' => 'no', 'environment' => 'sandbox' ),
				),
			),
		);
	}

	/**
	 * One enabled gateway is enough, and a gateway saved without an environment charges in the sandbox.
	 */
	public function test_alerts_about_an_environment_in_use(): void {
		foreach ( array( array( 'environment' => 'sandbox' ), array() ) as $settings ) {
			$this->setUp();
			$this->set_gateways(
				array(
					'pagbank_credit_card' => array( 'enabled' => 'yes', 'environment' => 'production' ),
					'pagbank_checkout'    => array_merge( array( 'enabled' => 'yes' ), $settings ),
				)
			);
			$this->fail_refresh();

			$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
			$this->assertStringContainsString( 'Reconnect to PagBank', $this->render_notice() );
		}
	}

	/**
	 * A disabled production gateway still renews subscriptions and refunds old orders.
	 */
	public function test_alerts_about_production_even_when_its_gateway_is_disabled(): void {
		$this->set_gateways( array( 'pagbank_credit_card' => array( 'enabled' => 'no', 'environment' => 'production' ) ) );
		$this->fail_refresh( 'production' );

		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
		$this->assertStringContainsString( 'Reconnect to PagBank', $this->render_notice() );
	}

	/**
	 * A production connection stays quiet while no gateway is configured for it.
	 */
	public function test_stays_quiet_about_production_when_no_gateway_is_configured_for_it(): void {
		foreach ( array( array(), array( 'pagbank_pix' => array( 'enabled' => 'yes', 'environment' => 'sandbox' ) ) ) as $gateways ) {
			$this->setUp();
			$this->set_gateways( $gateways );
			$this->fail_refresh( 'production' );

			$this->assertSame( array(), $GLOBALS['pagbank_test_mails'] );
			$this->assertSame( '', $this->render_notice() );
		}
	}

	/**
	 * The notice shows as soon as the environment is used again, and the next failure sends the e-mail.
	 */
	public function test_alerts_once_the_environment_comes_back_into_use(): void {
		$this->fail_refresh();
		$this->set_gateways( array( 'pagbank_pix' => array( 'enabled' => 'yes', 'environment' => 'sandbox' ) ) );

		$this->assertStringContainsString( 'Reconnect to PagBank', $this->render_notice() );

		$this->fail_refresh();
		$this->fail_refresh();

		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
	}

	/**
	 * Save the settings of the gateways.
	 *
	 * @param array $gateways Settings per gateway id.
	 */
	private function set_gateways( array $gateways ): void {
		foreach ( $gateways as $gateway_id => $settings ) {
			$GLOBALS['pagbank_test_options'][ 'woocommerce_' . $gateway_id . '_settings' ] = $settings;
		}
	}

	/**
	 * Record a definitive failure to refresh the token.
	 *
	 * @param string $environment The environment.
	 * @param int    $days        Days until the token expires.
	 */
	private function fail_refresh( string $environment = 'sandbox', int $days = 10 ): void {
		ConnectHealth::record_refresh_failure(
			$environment,
			new WP_Error( 'pagbank_request_error', 'HTTP 400', array( 'status' => 400, 'error' => 'invalid_grant' ) ),
			time() + $days * self::DAY
		);
	}

	/**
	 * The admin notices, as printed.
	 */
	private function render_notice(): string {
		ob_start();
		( new ConnectHealth() )->render_admin_notice();

		return (string) ob_get_clean();
	}
}

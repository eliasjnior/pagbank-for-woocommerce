<?php
/**
 * Connect tests.
 *
 * @package PagBank_WooCommerce
 */

use PagBank_WooCommerce\Presentation\Connect;
use PagBank_WooCommerce\Presentation\ConnectHealth;
use PHPUnit\Framework\TestCase;

/**
 * Class ConnectTest.
 */
class ConnectTest extends TestCase {

	private const DATA_KEY   = 'woocommerce_pagbank_connect_data_sandbox';
	private const HEALTH_KEY = 'woocommerce_pagbank_connect_health_sandbox';

	/**
	 * Start with no locks, requests or cache deletions.
	 */
	protected function setUp(): void {
		$GLOBALS['wpdb']                        = new PagBank_Test_Connect_Wpdb();
		$GLOBALS['pagbank_test_mails']          = array();
		$GLOBALS['pagbank_test_http_requests']  = array();
		$GLOBALS['pagbank_test_http_responses'] = array();
		$GLOBALS['pagbank_test_cache_deletes']  = array();
	}

	/**
	 * Leave the globals as the other tests expect them.
	 */
	protected function tearDown(): void {
		unset(
			$GLOBALS['wpdb'],
			$GLOBALS['pagbank_test_mails'],
			$GLOBALS['pagbank_test_mail_result'],
			$GLOBALS['pagbank_test_options'],
			$GLOBALS['pagbank_test_http_requests'],
			$GLOBALS['pagbank_test_http_responses'],
			$GLOBALS['pagbank_test_cache_deletes']
		);
	}

	/**
	 * Read the connect data stored with the given expiration date.
	 *
	 * @param string     $expiration_date Stored expiration date.
	 * @param array      $extra           Other stored fields.
	 * @param array|null $failure         Recorded refresh failure.
	 */
	private function get_data( string $expiration_date, array $extra = array(), ?array $failure = null ): ?array {
		$GLOBALS['pagbank_test_options'] = array(
			'woocommerce_pagbank_connect_data_sandbox'   => array_merge( array( 'expiration_date' => $expiration_date ), $extra ),
			'woocommerce_pagbank_connect_health_sandbox' => $failure,
		);

		$connect  = ( new ReflectionClass( Connect::class ) )->newInstanceWithoutConstructor();
		$property = new ReflectionProperty( Connect::class, 'environment' );
		$property->setValue( $connect, 'sandbox' );

		return $connect->get_data();
	}

	/**
	 * Tokens stored by earlier releases carry microseconds and a Z suffix.
	 */
	public function test_keeps_a_token_that_is_far_from_expiring(): void {
		$expiration_date = gmdate( 'Y-m-d\TH:i:s.000000\Z', time() + 60 * 86400 );

		$this->assertSame( array( 'expiration_date' => $expiration_date ), $this->get_data( $expiration_date ) );
	}

	/**
	 * An expired token is discarded.
	 */
	public function test_discards_an_expired_token(): void {
		$this->assertNull( $this->get_data( gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ) ) );
	}

	/**
	 * While the backoff holds, a token due for refresh keeps working without calling PagBank.
	 */
	public function test_keeps_a_token_due_for_refresh_while_backing_off(): void {
		$expiration_date = gmdate( 'Y-m-d\TH:i:s\Z', time() + 10 * 86400 );
		$extra           = array( 'refresh_token' => 'refresh' );

		$this->assertSame(
			array_merge( array( 'expiration_date' => $expiration_date ), $extra ),
			$this->get_data( $expiration_date, $extra, $this->recent_failure() )
		);
	}

	/**
	 * An expired token whose refresh is backing off leaves the gateways unavailable.
	 */
	public function test_discards_an_expired_token_while_backing_off(): void {
		$this->assertNull(
			$this->get_data( gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ), array( 'refresh_token' => 'refresh' ), $this->recent_failure() )
		);
	}

	/**
	 * The daily attempts leave up to a day between the expiry and the next failure, so any request sends the email, once.
	 */
	public function test_an_expiry_while_backing_off_is_emailed_once(): void {
		$this->read_expired( $this->recent_failure() + array( 'notified' => 'definitive', 'first_failed_at' => time() - 20 * 86400 ) );

		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
		$this->assertStringContainsString( 'has expired', $GLOBALS['pagbank_test_mails'][0]['subject'] );
		$this->assertSame( 'expired', $GLOBALS['pagbank_test_options'][ self::HEALTH_KEY ]['notified'] );
		$this->assertContains( array( self::HEALTH_KEY, 'options' ), $GLOBALS['pagbank_test_cache_deletes'] );
		$this->assertSame( array(), $GLOBALS['wpdb']->held_locks );

		$this->read_expired( $GLOBALS['pagbank_test_options'][ self::HEALTH_KEY ] );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );
	}

	/**
	 * A broken mail server must not be asked again by every request; the next daily attempt retries.
	 */
	public function test_a_failed_expiry_email_waits_for_the_next_refresh(): void {
		$GLOBALS['pagbank_test_mail_result'] = false;

		$this->read_expired( $this->recent_failure() );
		$this->read_expired( $GLOBALS['pagbank_test_options'][ self::HEALTH_KEY ] );
		$this->assertCount( 1, $GLOBALS['pagbank_test_mails'] );

		unset( $GLOBALS['pagbank_test_mail_result'] );

		ConnectHealth::record_refresh_failure( 'sandbox', new WP_Error( 'pagbank_request_error', 'x', array( 'status' => 400, 'error' => 'invalid_grant' ) ), time() - 60 );
		$this->assertCount( 2, $GLOBALS['pagbank_test_mails'] );
		$this->assertSame( 'expired', $GLOBALS['pagbank_test_options'][ self::HEALTH_KEY ]['notified'] );
	}

	/**
	 * Nothing is sent while another request has the lock, nor for a transient failure about to be retried.
	 */
	public function test_expiry_email_waits_for_the_lock_and_for_transient_retries(): void {
		$this->read_expired( array( 'status' => 'transient' ) + $this->recent_failure() );

		$GLOBALS['wpdb']->lock_answer = '0';
		$this->read_expired( $this->recent_failure() );

		$this->assertSame( array(), $GLOBALS['pagbank_test_mails'] );
	}

	/**
	 * Read an expired connection of an enabled gateway.
	 *
	 * @param array $failure Recorded refresh failure.
	 */
	private function read_expired( array $failure ): void {
		$GLOBALS['pagbank_test_options'] = array(
			'woocommerce_pagbank_pix_settings' => array( 'enabled' => 'yes', 'environment' => 'sandbox' ),
			self::DATA_KEY                     => array( 'expiration_date' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 60 ), 'refresh_token' => 'refresh' ),
			self::HEALTH_KEY                   => $failure,
		);

		$this->assertNull( $this->connect()->get_data() );
	}

	/**
	 * An unreadable expiration date counts as expired.
	 */
	public function test_parses_expiration_dates(): void {
		$this->assertSame( 1800000000, Connect::parse_expiration_date( '2027-01-15T08:00:00.000000Z' ) );
		$this->assertSame( 0, Connect::parse_expiration_date( 'not a date' ) );
	}

	/**
	 * While another request refreshes, this one keeps the current token and leaves the lock alone.
	 */
	public function test_does_not_refresh_while_another_request_holds_the_lock(): void {
		$data                         = $this->token_data( 'old' );
		$GLOBALS['wpdb']->lock_answer = '0';

		$this->assertSame( $data, $this->read( $data, $data ) );
		$this->assertSame( array(), $GLOBALS['pagbank_test_http_requests'] );
	}

	/**
	 * The database wins over a cached copy that predates another request's refresh.
	 */
	public function test_uses_the_token_another_request_already_rotated(): void {
		$rotated = $this->token_data( 'new', 300 );

		$this->assertSame( $rotated, $this->read( $this->token_data( 'old' ), $rotated ) );
		$this->assertSame( array(), $GLOBALS['pagbank_test_http_requests'] );
		$this->assertContains( array( self::DATA_KEY, 'options' ), $GLOBALS['pagbank_test_cache_deletes'] );
		$this->assertContains( array( 'alloptions', 'options' ), $GLOBALS['pagbank_test_cache_deletes'] );
		$this->assertSame( array(), $GLOBALS['wpdb']->held_locks );
	}

	/**
	 * A connection removed meanwhile is not refreshed back to life.
	 */
	public function test_does_not_refresh_when_the_stored_row_is_gone(): void {
		$this->read( $this->token_data( 'old' ), null );

		$this->assertSame( array(), $GLOBALS['pagbank_test_http_requests'] );
		$this->assertSame( array(), $GLOBALS['wpdb']->held_locks );
	}

	/**
	 * A refresh saves the new tokens and releases the lock.
	 */
	public function test_releases_the_lock_after_refreshing(): void {
		$data                                   = $this->token_data( 'old' );
		$GLOBALS['pagbank_test_http_responses'] = $this->refresh_responses();

		$refreshed = $this->read( $data, $data );

		$this->assertSame( 'refresh-new', $refreshed['refresh_token'] );
		$this->assertSame( $refreshed, $GLOBALS['pagbank_test_options'][ self::DATA_KEY ] );
		$this->assertCount( 1, $GLOBALS['wpdb']->lock_names );
		$this->assertSame( array(), $GLOBALS['wpdb']->held_locks );
	}

	/**
	 * A failed refresh is recorded and releases the lock too.
	 */
	public function test_releases_the_lock_after_a_failure(): void {
		$data                                   = $this->token_data( 'old' );
		$GLOBALS['pagbank_test_http_responses'] = array( array( 500, '' ) );

		$this->assertSame( $data, $this->read( $data, $data ) );
		$this->assertSame( 'transient', $GLOBALS['pagbank_test_options'][ self::HEALTH_KEY ]['status'] );
		$this->assertCount( 1, $GLOBALS['wpdb']->lock_names );
		$this->assertSame( array(), $GLOBALS['wpdb']->held_locks );
	}

	/**
	 * A database without GET_LOCK must not let the token expire.
	 */
	public function test_refreshes_when_the_lock_errors(): void {
		$data                                   = $this->token_data( 'old' );
		$GLOBALS['wpdb']->lock_answer           = null;
		$GLOBALS['pagbank_test_http_responses'] = $this->refresh_responses();

		$this->assertSame( 'refresh-new', $this->read( $data, $data )['refresh_token'] );
	}

	/**
	 * MySQL grants a lock again to the connection that holds it, so a nested read must not reach it.
	 */
	public function test_does_not_refresh_again_from_within_a_refresh(): void {
		$data   = $this->token_data( 'old' );
		$nested = null;

		$GLOBALS['wpdb']->on_option_read = function () use ( &$nested ) {
			$GLOBALS['wpdb']->on_option_read = null;

			$nested = $this->connect()->get_data();
		};

		$GLOBALS['pagbank_test_http_responses'] = $this->refresh_responses();

		$this->assertSame( 'refresh-new', $this->read( $data, $data )['refresh_token'] );
		$this->assertSame( $data, $nested );
		$this->assertCount( 1, $GLOBALS['wpdb']->lock_names );
	}

	/**
	 * Sites and environments do not share a lock, and MySQL refuses names over 64 characters.
	 */
	public function test_scopes_the_lock_name(): void {
		$data = $this->token_data( 'old' );

		foreach ( array( 'wp_', str_repeat( 'long_', 20 ) ) as $prefix ) {
			foreach ( array( 'sandbox', 'production' ) as $environment ) {
				$GLOBALS['wpdb']->prefix         = $prefix;
				$GLOBALS['wpdb']->lock_answer    = '0';
				$GLOBALS['pagbank_test_options'] = array( 'woocommerce_pagbank_connect_data_' . $environment => $data );

				$this->connect( $environment )->get_data();
			}
		}

		$names = $GLOBALS['wpdb']->lock_names;

		$this->assertCount( 4, array_unique( $names ) );
		$this->assertLessThanOrEqual( 64, max( array_map( 'strlen', $names ) ) );
	}

	/**
	 * Read the connect data with the given cached and stored copies.
	 *
	 * @param array      $cached What get_option() answers.
	 * @param array|null $stored What the database has.
	 */
	private function read( array $cached, ?array $stored ): ?array {
		$GLOBALS['pagbank_test_options'] = array( self::DATA_KEY => $cached );
		$GLOBALS['wpdb']->rows           = array( self::DATA_KEY => $stored );

		return $this->connect()->get_data();
	}

	/**
	 * A complete connection, due for refresh by default.
	 *
	 * @param string $suffix Tells the tokens of one refresh from another's.
	 * @param int    $days   Days until it expires.
	 */
	private function token_data( string $suffix, int $days = 10 ): array {
		return array(
			'application_id'  => Connect::get_default_sandbox_application_id(),
			'environment'     => 'sandbox',
			'access_token'    => 'access-' . $suffix,
			'expiration_date' => gmdate( 'Y-m-d\TH:i:s\Z', time() + $days * 86400 ),
			'refresh_token'   => 'refresh-' . $suffix,
			'scope'           => 'payments.read',
			'account_id'      => 'ACCO_1',
			'public_key'      => 'key',
		);
	}

	/**
	 * PagBank's answers to a successful refresh: the tokens, then the public key.
	 */
	private function refresh_responses(): array {
		return array(
			array(
				200,
				wp_json_encode(
					array(
						'access_token'  => 'access-new',
						'refresh_token' => 'refresh-new',
						'expires_in'    => 31536000,
						'scope'         => 'payments.read',
						'account_id'    => 'ACCO_1',
					)
				),
			),
			array( 200, '{"public_key":"key"}' ),
		);
	}

	/**
	 * The connection of an environment.
	 *
	 * @param string $environment The environment.
	 */
	private function connect( string $environment = 'sandbox' ): Connect {
		return new Connect( $environment );
	}

	/**
	 * A definitive failure recorded a minute ago.
	 */
	private function recent_failure(): array {
		return array(
			'status'         => 'definitive',
			'last_failed_at' => time() - 60,
		);
	}
}

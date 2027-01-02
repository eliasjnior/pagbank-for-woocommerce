<?php
/**
 * GatewayAccess tests.
 *
 * @package PagBank_WooCommerce\Tests\Presentation
 */

namespace PagBank_WooCommerce\Tests\Presentation;

use PagBank_WooCommerce\Presentation\GatewayAccess;
use PHPUnit\Framework\TestCase;

/**
 * Class GatewayAccessTest.
 */
class GatewayAccessTest extends TestCase {

	private const NOW = 1800000000;
	private const DAY = 86400;

	private function link( array $overrides = array() ): array {
		return array_merge(
			array(
				'id'          => 'a1',
				'token'       => str_repeat( 'a', 32 ),
				'title'       => 'Beta',
				'description' => '',
				'gateways'    => array( 'pagbank_google_pay', 'pagbank_pix' ),
				'created_at'  => self::NOW,
				'expires_at'  => self::NOW + self::DAY,
			),
			$overrides
		);
	}

	/**
	 * @dataProvider access_cases
	 */
	public function test_is_allowed( string $access, bool $is_admin, array $tokens, array $links, bool $expected ): void {
		$this->assertSame( $expected, GatewayAccess::is_allowed( 'pagbank_google_pay', $access, $is_admin, $tokens, $links, self::NOW ) );
	}

	public function access_cases(): array {
		$token = str_repeat( 'a', 32 );
		$link  = $this->link();

		return array(
			'everyone'                    => array( 'everyone', false, array(), array(), true ),
			'never saved'                 => array( '', false, array(), array(), true ),
			'admins: admin'               => array( 'admins', true, array(), array(), true ),
			'admins: customer'            => array( 'admins', false, array(), array(), false ),
			'admins: a link is no pass'   => array( 'admins', false, array( $token ), array( $link ), false ),
			'link: admin'                 => array( 'link', true, array(), array(), true ),
			'link: customer without it'   => array( 'link', false, array(), array( $link ), false ),
			'link: customer with it'      => array( 'link', false, array( 'other', $token ), array( $link ), true ),
			'link: unknown token'         => array( 'link', false, array( 'other' ), array( $link ), false ),
			'link: deleted'               => array( 'link', false, array( $token ), array(), false ),
			'link: expired'               => array( 'link', false, array( $token ), array( $this->link( array( 'expires_at' => self::NOW ) ) ), false ),
			'link: no expiration'         => array( 'link', false, array( $token ), array( $this->link( array( 'expires_at' => null ) ) ), true ),
			'link: for another method'    => array( 'link', false, array( $token ), array( $this->link( array( 'gateways' => array( 'pagbank_pix' ) ) ) ), false ),
		);
	}

	public function test_parses_only_well_formed_tokens_from_the_cookie(): void {
		$token = str_repeat( 'a', 32 );

		$this->assertSame( array( $token ), GatewayAccess::parse_cookie( $token . '.x.' . $token . '.<script>' ) );
		$this->assertSame( array(), GatewayAccess::parse_cookie( '' ) );
		$this->assertSame( array(), GatewayAccess::parse_cookie( array( $token ) ) );
	}

	public function test_cookie_lasts_as_long_as_its_longest_link(): void {
		$short = $this->link();
		$long  = $this->link( array( 'expires_at' => self::NOW + 7 * self::DAY ) );

		$this->assertSame( self::NOW + 7 * self::DAY, GatewayAccess::get_cookie_expiration( array( $short, $long ), self::NOW ) );
		$this->assertSame( self::NOW + 365 * self::DAY, GatewayAccess::get_cookie_expiration( array( $short, $this->link( array( 'expires_at' => null ) ) ), self::NOW ) );
	}

	public function test_expiration_from_days(): void {
		$this->assertNull( GatewayAccess::get_expiration( 0, self::NOW ) );
		$this->assertSame( self::NOW + 7 * self::DAY, GatewayAccess::get_expiration( 7, self::NOW ) );
	}
}

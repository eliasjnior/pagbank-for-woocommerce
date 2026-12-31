<?php
/**
 * Test of whether the webhooks of PagBank can reach the store.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WP_Error;

/**
 * Class WebhookTest.
 *
 * The store sends itself a request like the ones of PagBank, which firewalls such as ModSecurity refuse. A refusal is
 * conclusive. An answer is not entirely: a firewall may treat the address of PagBank differently.
 */
class WebhookTest {

	/**
	 * Transient with the token of the test under way.
	 */
	private const TRANSIENT = 'pagbank_webhook_test';

	/**
	 * Key of the answer that proves the request reached the plugin.
	 */
	private const ANSWER_KEY = 'pagbank_webhook_test';

	/**
	 * Send the test and explain the answer.
	 *
	 * @return array{result: string, http_status: int, url: string, tested_at: string, user_agent: string, server: string, detail: string}
	 */
	public static function run(): array {
		$url   = WebhookHandler::get_webhook_url();
		$token = bin2hex( random_bytes( 16 ) );

		set_transient( self::TRANSIENT, $token, 5 * MINUTE_IN_SECONDS );

		$response = wp_remote_post( $url, self::get_request( $token, $url ) );

		delete_transient( self::TRANSIENT );

		$is_error = is_wp_error( $response );
		$headers  = array();

		foreach ( array( 'server', 'cf-ray', 'cf-mitigated', 'location' ) as $header ) {
			$value              = $is_error ? '' : wp_remote_retrieve_header( $response, $header );
			$headers[ $header ] = is_array( $value ) ? (string) reset( $value ) : (string) $value;
		}

		$status = $is_error ? 0 : (int) wp_remote_retrieve_response_code( $response );
		$body   = $is_error ? '' : wp_remote_retrieve_body( $response );

		return array(
			'result'      => self::classify( $is_error ? $response : null, $status, $headers, $body, $token ),
			'http_status' => $status,
			'url'         => $url,
			'tested_at'   => gmdate( 'Y-m-d H:i:s' ) . ' UTC',
			'user_agent'  => 'Go-http-client/2.0',
			'server'      => $headers['server'],
			'detail'      => $is_error ? $response->get_error_message() : self::get_excerpt( $headers['location'], $body ),
		);
	}

	/**
	 * Whether a webhook is the test under way, and the answer to it.
	 *
	 * @param mixed $payload Decoded webhook payload.
	 * @return array<string, string>|null
	 */
	public static function get_answer( $payload ): ?array {
		$reference = is_array( $payload ) ? ( $payload['reference_id'] ?? '' ) : '';

		// No order has the id 0. In the body, as a proxy may drop the headers it does not know.
		if ( ! is_string( $reference ) || ! str_starts_with( $reference, '0:' ) ) {
			return null;
		}

		$token = get_transient( self::TRANSIENT );

		if ( ! is_string( $token ) || ! hash_equals( $token, substr( $reference, 2 ) ) ) {
			return null;
		}

		return array( self::ANSWER_KEY => self::sign( $token ) );
	}

	/**
	 * Proof that the plugin read the token, instead of something that repeats the request.
	 *
	 * @param string $token Token of the test.
	 */
	private static function sign( string $token ): string {
		return hash( 'sha256', $token );
	}

	/**
	 * Tell what happened to the test.
	 *
	 * @param WP_Error|null         $error   Why there was no answer, if so.
	 * @param int                   $status  HTTP status.
	 * @param array<string, string> $headers Headers of the answer.
	 * @param string                $body    Body of the answer.
	 * @param string                $token   Token of the test.
	 */
	public static function classify( ?WP_Error $error, int $status, array $headers, string $body, string $token ): string {
		if ( null !== $error ) {
			// Not the 35: a firewall that drops the connection causes it too.
			return 1 === preg_match( '/cURL error (51|58|60|77|83)\b/', $error->get_error_message() ) ? 'certificate' : 'unreachable';
		}

		$answer = json_decode( $body, true );

		if ( is_array( $answer ) && hash_equals( self::sign( $token ), (string) ( $answer[ self::ANSWER_KEY ] ?? '' ) ) ) {
			return 'ok';
		}

		$is_refusal = in_array( $status, array( 400, 403, 405, 406, 409, 415, 418, 429, 444, 501, 503 ), true );

		// Cloudflare is in front of many stores whose own server refuses the request: then its headers say nothing.
		if ( '' !== ( $headers['cf-mitigated'] ?? '' ) || ( $is_refusal && '' !== ( $headers['cf-ray'] ?? '' ) && false !== stripos( $body, 'cloudflare' ) ) ) {
			return 'cloudflare';
		}

		if ( $status >= 300 && $status < 400 ) {
			return 'redirect';
		}

		if ( 401 === $status ) {
			return 'password';
		}

		if ( 404 === $status || 410 === $status ) {
			return 'not_found';
		}

		if ( $is_refusal && 503 !== $status ) {
			return 'blocked';
		}

		return $status >= 500 ? 'server_error' : 'unexpected';
	}

	/**
	 * Start of the answer as plain text, for the merchant to recognize or forward.
	 *
	 * @param string $location Address of a redirect.
	 * @param string $body     Body of the answer.
	 */
	private static function get_excerpt( string $location, string $body ): string {
		if ( '' !== $location ) {
			return $location;
		}

		$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $body ) ) );

		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, 300 ) : substr( $text, 0, 300 );
	}

	/**
	 * A paid Pix as PagBank sends it, with made-up data. Firewalls react to its URLs and to the JSON inside the JSON.
	 *
	 * @param string $token Token of the test.
	 * @param string $url   Webhook URL.
	 */
	private static function get_request( string $token, string $url ): array {
		$pagbank_order_id = 'ORDE_00000000-0000-4000-8000-000000000000';
		$charge_id        = 'CHAR_00000000-0000-4000-8000-000000000000';
		$now              = gmdate( 'Y-m-d\TH:i:s.000\Z' );
		$amount           = array(
			'value'    => 1000,
			'currency' => 'BRL',
		);

		$body = array(
			'id'                => $pagbank_order_id,
			'reference_id'      => '0:' . $token,
			'created_at'        => $now,
			'customer'          => array(
				'name'   => 'Cliente de Teste',
				'email'  => 'cliente@example.com',
				'tax_id' => '12345678909',
				'phones' => array(
					array(
						'type'    => 'MOBILE',
						'country' => '55',
						'area'    => '11',
						'number'  => '999999999',
					),
				),
			),
			'items'             => array(
				array(
					'reference_id' => wp_json_encode( array( 'id' => 1 ) ),
					'name'         => 'Produto de teste',
					'quantity'     => 1,
					'unit_amount'  => 1000,
				),
			),
			'shipping'          => array(
				'address' => array(
					'street'      => 'Avenida Paulista',
					'number'      => '1000',
					'complement'  => 'Sala 1',
					'locality'    => 'Bela Vista',
					'city'        => 'São Paulo',
					'region_code' => 'SP',
					'country'     => 'BRA',
					'postal_code' => '01310100',
				),
			),
			'charges'           => array(
				array(
					'id'               => $charge_id,
					'reference_id'     => '0:' . $token,
					'status'           => 'PAID',
					'created_at'       => $now,
					'paid_at'          => $now,
					'amount'           => $amount + array(
						'summary' => array(
							'total'    => 1000,
							'paid'     => 1000,
							'refunded' => 0,
						),
					),
					'payment_response' => array(
						'code'    => '20000',
						'message' => 'SUCESSO',
					),
					'payment_method'   => array(
						'type' => 'PIX',
						'pix'  => array(
							'notification_id' => 'NTF_00000000-0000-4000-8000-000000000000',
							'end_to_end_id'   => 'E00000000202601010000000000000000',
						),
					),
					'links'            => array(
						array(
							'rel'   => 'SELF',
							'href'  => 'https://api.pagseguro.com/charges/' . $charge_id,
							'media' => 'application/json',
							'type'  => 'GET',
						),
						array(
							'rel'   => 'CHARGE.CANCEL',
							'href'  => 'https://api.pagseguro.com/charges/' . $charge_id . '/cancel',
							'media' => 'application/json',
							'type'  => 'POST',
						),
					),
				),
			),
			'qr_codes'          => array(
				array(
					'id'     => 'QRCO_00000000-0000-4000-8000-000000000000',
					'amount' => array( 'value' => 1000 ),
					'text'   => '00020101021226830014br.gov.bcb.pix2561api.pagseguro.com/pix/v2/00000000-0000-4000-8000-000000000000'
						. '27600016BR.COM.PAGSEGURO5204000053039865802BR5905LOJA 6009SAO PAULO62070503***63040000',
					'links'  => array(
						array(
							'rel'   => 'QRCODE.PNG',
							'href'  => 'https://api.pagseguro.com/qrcode/QRCO_00000000-0000-4000-8000-000000000000/png',
							'media' => 'image/png',
							'type'  => 'GET',
						),
					),
				),
			),
			'notification_urls' => array( $url ),
			'links'             => array(
				array(
					'rel'   => 'SELF',
					'href'  => 'https://api.pagseguro.com/orders/' . $pagbank_order_id,
					'media' => 'application/json',
					'type'  => 'GET',
				),
			),
		);

		return array(
			'timeout'     => 20,
			// PagBank does not follow them either: the POST would turn into a GET.
			'redirection' => 0,
			'user-agent'  => 'Go-http-client/2.0',
			'headers'     => array(
				'Content-Type'         => 'application/json',
				'Accept'               => '*/*',
				'x-authenticity-token' => hash( 'sha256', wp_generate_password( 32 ) ),
				'x-product-id'         => $pagbank_order_id,
				'x-product-origin'     => 'ORDER',
			),
			'body'        => wp_json_encode( $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ),
		);
	}
}

<?php
/**
 * Explain PagBank declined charges to the customer and the store admin.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Order;

/**
 * Class DeclineReasons.
 *
 * Maps `charge.payment_response` to messages, following
 * https://developer.pagbank.com.br/reference/motivos-de-compra-negada.
 */
class DeclineReasons {

	/**
	 * Order meta holding the charge whose decline note was already added.
	 */
	const NOTE_META_KEY = '_pagbank_decline_note_charge_id';

	/**
	 * Codes PagBank marks as retryable ("Retentável: SIM").
	 */
	const RETRYABLE_CODES = array(
		'10000',
		'10002',
		'20001',
		'20003',
		'20019',
		'20102',
		'20103',
		'20104',
		'20105',
		'20119',
		'20158',
		'20159',
		'20301',
		'20999',
	);

	/**
	 * Codes that share the explanation of another one.
	 */
	const ALIASES = array(
		'20018' => '20001',
		'20102' => '20101',
		'20104' => '20103',
		'20105' => '20103',
		'20111' => '20110',
		'20112' => '20110',
		'20115' => '20110',
		'20116' => '20007',
		'20158' => '20119',
	);

	/**
	 * Reason codes that turn a 20017 into a merchant problem (invalid merchant or terminal capability).
	 */
	const MERCHANT_REASON_CODES_20017 = array( '3', '57', '58', '109', '116' );

	/**
	 * Reason codes that mean the card was reported lost or stolen on a 20017.
	 */
	const LOST_OR_STOLEN_REASON_CODES_20017 = array( '41', '43', '200' );

	/**
	 * Describe a declined charge.
	 *
	 * @param array $charge Decoded PagBank charge.
	 * @return array{code: string, message: string, reason_code: string, merchant_advice_code: string, retryable: bool,
	 *               requires_merchant_action: bool, customer_message: string, admin_explanation: string}
	 */
	public static function describe( array $charge ): array {
		$response = is_array( $charge['payment_response'] ?? null ) ? $charge['payment_response'] : array();
		$raw_data = is_array( $response['raw_data'] ?? null ) ? $response['raw_data'] : array();

		$code        = self::to_string( $response['code'] ?? '' );
		$reason_code = self::to_string( $raw_data['reason_code'] ?? '' );
		$reasons     = self::reasons();
		$reason      = $reasons[ self::reason_key( $code, $reason_code ) ] ?? $reasons['default'];

		return array(
			'code'                     => $code,
			'message'                  => self::to_string( $response['message'] ?? '' ),
			'reason_code'              => $reason_code,
			'merchant_advice_code'     => self::to_string( $raw_data['merchant_advice_code'] ?? '' ),
			'retryable'                => in_array( $code, self::RETRYABLE_CODES, true ),
			'requires_merchant_action' => $reason[2],
			'customer_message'         => $reason[0],
			'admin_explanation'        => $reason[1],
		);
	}

	/**
	 * Key of the explanation for a code in reasons().
	 *
	 * @param string $code        payment_response.code.
	 * @param string $reason_code payment_response.raw_data.reason_code.
	 */
	private static function reason_key( string $code, string $reason_code ): string {
		if ( '20017' === $code ) {
			// Brands send reason codes with and without leading zeros ("03" and "3").
			$reason_code = ltrim( $reason_code, '0' );

			if ( in_array( $reason_code, self::MERCHANT_REASON_CODES_20017, true ) ) {
				return '20017-merchant';
			}

			if ( in_array( $reason_code, self::LOST_OR_STOLEN_REASON_CODES_20017, true ) ) {
				return '20017-lost';
			}
		}

		return self::ALIASES[ $code ] ?? $code;
	}

	/**
	 * Customer message, admin explanation and whether the store must act, per decline code.
	 *
	 * @return array<int|string, array{0: string, 1: string, 2: bool}>
	 */
	private static function reasons(): array {
		// phpcs:disable Generic.Files.LineLength -- Translation strings cannot be split.
		$generic     = __( 'The payment was not authorized. Try again with another card or choose another payment method.', 'pagbank-for-woocommerce' );
		$retry_later = __( 'The payment could not be authorized right now. Try again in a few minutes or use another card.', 'pagbank-for-woocommerce' );
		$unavailable = __( 'The payment could not be completed with this method right now. Choose another payment method.', 'pagbank-for-woocommerce' );
		$issuer      = __( 'The card issuer did not authorize the payment. Contact your card\'s customer service or use another card.', 'pagbank-for-woocommerce' );
		$support     = ' ' . __( 'The problem is in the store\'s PagBank account, not in the customer\'s card. Contact PagBank support with the code and the charge in this note.', 'pagbank-for-woocommerce' );

		return array(
			'10000'          => array( $generic, __( 'Declined by PagBank\'s antifraud. Do not disclose this reason to the customer; ask them to use another card or another payment method. If you know the customer and believe the purchase is legitimate, contact PagBank support.', 'pagbank-for-woocommerce' ), false ),
			'10001'          => array( __( 'This card exceeded the number of allowed attempts. Use another card or choose another payment method.', 'pagbank-for-woocommerce' ), __( 'The card exceeded the limit of authorization attempts. Do not charge this card again; ask the customer for another card or another payment method.', 'pagbank-for-woocommerce' ), false ),
			'10002'          => array( $retry_later, __( 'The issuer declined without a specific reason. The customer can try again later or use another card.', 'pagbank-for-woocommerce' ), false ),
			'10003'          => array( $unavailable, __( 'The transaction is malformed for the requested processing.', 'pagbank-for-woocommerce' ) . $support, true ),
			'10004'          => array( $unavailable, __( 'The transaction is not allowed by the store\'s configured profile.', 'pagbank-for-woocommerce' ) . $support, true ),
			'20001'          => array( $issuer, __( 'The issuing bank blocked the purchase (for example, suspected fraud, a temporary block or a card restriction). Only the issuer can release it: ask the customer to contact their card\'s customer service or use another card.', 'pagbank-for-woocommerce' ), false ),
			'20003'          => array( __( 'The payment was not authorized. Check the card\'s available balance or limit, or use another card.', 'pagbank-for-woocommerce' ), __( 'Insufficient balance or limit. Ask the customer to use another card, choose fewer installments or choose another payment method.', 'pagbank-for-woocommerce' ), false ),
			'20007'          => array( __( 'Check the card details (number, expiry date and security code) and try again, or use another card.', 'pagbank-for-woocommerce' ), __( 'Invalid card details (number, expiry date or security code) or expired card. Ask the customer to check the details or use another card.', 'pagbank-for-woocommerce' ), false ),
			'20008'          => array( __( 'The selected installments were not accepted for this card. Choose another number of installments or use another card.', 'pagbank-for-woocommerce' ), __( 'The issuer did not accept the number or the amount of the installments. Do not repeat the same charge; the customer can try fewer installments or another card.', 'pagbank-for-woocommerce' ), false ),
			'20012'          => array( __( 'The purchase amount was not accepted for this card. Use another card or choose another payment method.', 'pagbank-for-woocommerce' ), __( 'The issuer did not accept the transaction amount. Do not repeat the same charge; ask the customer to use another card or another payment method.', 'pagbank-for-woocommerce' ), false ),
			'20017'          => array( $generic, __( 'The issuer or the card brand does not allow this transaction. Do not charge this card again; ask for another card or another payment method. If the same code shows up for several customers, contact PagBank support.', 'pagbank-for-woocommerce' ), false ),
			'20017-merchant' => array( $unavailable, __( 'The card brand refused the store (invalid merchant or a transaction not allowed for the store\'s registration).', 'pagbank-for-woocommerce' ) . $support, true ),
			'20017-lost'     => array( $generic, __( 'The card is reported lost or stolen. Do not charge it again and do not tell the customer this reason; ask for another payment method.', 'pagbank-for-woocommerce' ), false ),
			'20019'          => array( $retry_later, __( 'Communication failure with the card issuer or the card brand. It is temporary: the customer can try again in a few minutes.', 'pagbank-for-woocommerce' ), false ),
			'20039'          => array( $generic, __( 'The card does not allow this type of transaction (for example, a closed account or an issuer restriction). Do not charge this card again; ask for another card or another payment method.', 'pagbank-for-woocommerce' ), false ),
			'20101'          => array( __( 'The card password was not accepted. Try again with the correct password or use another card.', 'pagbank-for-woocommerce' ), __( 'The card password is invalid, expired or not yet updated at the issuer. The customer should try the correct password or contact their card\'s customer service.', 'pagbank-for-woocommerce' ), false ),
			'20103'          => array( $issuer, __( 'The card reached an issuer limit (password attempts, amount or number of operations). Ask the customer to contact their card\'s customer service or use another card.', 'pagbank-for-woocommerce' ), false ),
			'20110'          => array( $unavailable, __( 'PagBank returned a code that should not occur in online purchases (transfer account, withdrawal or pre-authorization).', 'pagbank-for-woocommerce' ) . $support, true ),
			'20113'          => array( __( 'This card does not accept debit payments. Try again using the credit card option.', 'pagbank-for-woocommerce' ), __( 'The card does not have the debit function enabled. Ask the customer to pay by credit card.', 'pagbank-for-woocommerce' ), false ),
			'20114'          => array( __( 'This card does not accept credit payments. Try again using the debit card option, if available, or use another card.', 'pagbank-for-woocommerce' ), __( 'The card does not have the credit function enabled. Ask the customer to pay by debit card or with another card.', 'pagbank-for-woocommerce' ), false ),
			'20117'          => array( __( 'This card could not be processed. Use another card or choose another payment method.', 'pagbank-for-woocommerce' ), __( 'Error in the card or in the message sent to the issuer (for example, an invalid cryptogram). Do not repeat the same charge; ask for another card. If it happens with several customers, contact PagBank support.', 'pagbank-for-woocommerce' ), false ),
			'20118'          => array( __( 'Recurring charges were suspended for this card. Use another card.', 'pagbank-for-woocommerce' ), __( 'The cardholder asked the issuer to suspend recurring charges on this card. Do not charge it again; ask the customer to add another card.', 'pagbank-for-woocommerce' ), false ),
			'20119'          => array( $retry_later, __( 'The issuer asked for the transaction to be retried later. The customer can try again in a few minutes.', 'pagbank-for-woocommerce' ), false ),
			'20159'          => array( $generic, __( 'The issuer requires authentication (3DS) to approve this purchase. The customer can pay with another card or by debit card; consider enabling 3DS authentication for credit cards.', 'pagbank-for-woocommerce' ), false ),
			'20301'          => array( __( 'This card has not been unlocked yet. Unlock it with the issuing bank and try again.', 'pagbank-for-woocommerce' ), __( 'New card not unlocked yet. The customer should unlock it in the bank\'s app or customer service and try again.', 'pagbank-for-woocommerce' ), false ),
			'20999'          => array( $unavailable, __( 'The acquirer asked the merchant to get in touch.', 'pagbank-for-woocommerce' ) . $support, true ),
			'default'        => array( $generic, __( 'Decline code not documented in PagBank\'s table. Look up the charge in the PagBank dashboard and, if the code repeats, contact support.', 'pagbank-for-woocommerce' ), false ),
		);
		// phpcs:enable Generic.Files.LineLength
	}

	/**
	 * Message safe to show the customer at checkout.
	 *
	 * @param array $charge Decoded PagBank charge.
	 */
	public static function get_customer_message( array $charge ): string {
		return self::describe( $charge )['customer_message'];
	}

	/**
	 * Whether PagBank allows retrying the same card.
	 *
	 * @param array $charge Decoded PagBank charge.
	 */
	public static function is_retryable( array $charge ): bool {
		return self::describe( $charge )['retryable'];
	}

	/**
	 * Whether only the store, with PagBank support, can solve the decline.
	 *
	 * @param array $charge Decoded PagBank charge.
	 */
	public static function requires_merchant_action( array $charge ): bool {
		return self::describe( $charge )['requires_merchant_action'];
	}

	/**
	 * Private order note with everything PagBank returned and what to do about it.
	 *
	 * @param array $charge Decoded PagBank charge.
	 */
	public static function get_admin_note( array $charge ): string {
		$reason = self::describe( $charge );
		$lines  = array( '<b>' . __( 'Payment declined by PagBank.', 'pagbank-for-woocommerce' ) . '</b>' );

		$charge_id = self::to_string( $charge['id'] ?? '' );

		if ( '' !== $charge_id ) {
			$lines[] = sprintf(
				/* translators: %s: charge ID. */
				__( '<b>Charge:</b> %s', 'pagbank-for-woocommerce' ),
				esc_html( $charge_id )
			);
		}

		$lines[] = sprintf(
			/* translators: 1: decline code, 2: decline message returned by PagBank. */
			__( '<b>Code:</b> %1$s (%2$s)', 'pagbank-for-woocommerce' ),
			esc_html( '' !== $reason['code'] ? $reason['code'] : '-' ),
			esc_html( '' !== $reason['message'] ? $reason['message'] : '-' )
		);

		if ( '' !== $reason['reason_code'] ) {
			$lines[] = sprintf(
				/* translators: %s: issuer reason code. */
				__( '<b>Issuer code (reason_code):</b> %s', 'pagbank-for-woocommerce' ),
				esc_html( $reason['reason_code'] )
			);
		}

		if ( '' !== $reason['merchant_advice_code'] ) {
			$lines[] = sprintf(
				/* translators: %s: merchant advice code. */
				__( '<b>Merchant advice code:</b> %s', 'pagbank-for-woocommerce' ),
				esc_html( $reason['merchant_advice_code'] )
			);
		}

		$lines[] = $reason['retryable']
			? __( '<b>Retryable according to PagBank:</b> yes.', 'pagbank-for-woocommerce' )
			: __( '<b>Retryable according to PagBank:</b> no.', 'pagbank-for-woocommerce' );

		if ( $reason['requires_merchant_action'] ) {
			$lines[] = __( '<b>Store action required:</b> yes.', 'pagbank-for-woocommerce' );
		}

		$lines[] = sprintf(
			/* translators: %s: explanation of the decline and what to tell the customer. */
			__( '<b>What to do:</b> %s', 'pagbank-for-woocommerce' ),
			esc_html( $reason['admin_explanation'] )
		);

		return implode( '<br>', $lines );
	}

	/**
	 * Add the decline note once per charge, whether the checkout or the webhook sees the decline first.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $charge Decoded PagBank charge.
	 *
	 * @return bool Whether the note was added now.
	 */
	public static function add_order_note( WC_Order $order, array $charge ): bool {
		$charge_id = self::to_string( $charge['id'] ?? '' );

		if ( '' !== $charge_id && $order->get_meta( self::NOTE_META_KEY ) === $charge_id ) {
			return false;
		}

		$order->add_order_note( self::get_admin_note( $charge ) );

		if ( '' !== $charge_id ) {
			$order->update_meta_data( self::NOTE_META_KEY, $charge_id );
			$order->save_meta_data();
		}

		return true;
	}

	/**
	 * Read a scalar from the API as a string.
	 *
	 * @param mixed $value Value.
	 */
	private static function to_string( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}

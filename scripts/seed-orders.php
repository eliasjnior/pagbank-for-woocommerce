<?php
/**
 * Creates one sample order per payment outcome, so the admin screens can be checked without paying.
 *
 * Run by scripts/initial-setup.sh with `wp eval-file`. Each scenario is created once: delete an
 * order for good to have the next run create it again. PagBank does not know these charges, so
 * online refunds fail.
 */

use PagBank_WooCommerce\Presentation\ApiHelpers;
use PagBank_WooCommerce\Presentation\ThreeDSAuthentication;

if ( 'development' !== wp_get_environment_type() ) {
	fwrite( STDERR, "Sample orders are only created on a development site.\n" );
	exit( 1 );
}

if ( ! defined( 'WP_CLI' ) || ! class_exists( ThreeDSAuthentication::class ) || ! function_exists( 'wc_create_order' ) ) {
	fwrite( STDERR, "Run it with `wp eval-file`, with WooCommerce and PagBank for WooCommerce active.\n" );
	exit( 1 );
}

// The status changes below would otherwise fill Mailpit.
add_filter( 'pre_wp_mail', '__return_false' );

$scenario_meta = '_pagbank_sample_order';
$image         = wc_placeholder_img_src();
$tomorrow      = gmdate( 'Y-m-d\TH:i:sP', time() + DAY_IN_SECONDS );
$yesterday     = gmdate( 'Y-m-d\TH:i:sP', time() - DAY_IN_SECONDS );
$card          = array(
	'_pagbank_credit_card_brand'        => 'visa',
	'_pagbank_credit_card_installments' => 1,
);
$pix           = array(
	'_pagbank_pix_expiration_date' => $tomorrow,
	'_pagbank_pix_text'            => '00020101021226SAMPLE5204000053039865802BR6009SAO PAULO6304ABCD',
	'_pagbank_pix_qr_code'         => $image,
);
$boleto        = array(
	'_pagbank_boleto_expiration_date' => ApiHelpers::get_boleto_due_date( 3, time() ),
	'_pagbank_boleto_barcode'         => '03399853012970000024227020901016278150000015000',
	'_pagbank_boleto_link_pdf'        => $image,
	'_pagbank_boleto_link_png'        => $image,
);
$threeds       = fn( string $status, array $meta = array() ): array => array( ThreeDSAuthentication::STATUS_META => $status ) + $meta + $card;
$required      = array( ThreeDSAuthentication::REQUIRED_META => 'yes' );

// The label is the customer's name, so the order list explains itself.
$scenarios = array(
	'checkout-pending'        => array( 'Checkout PagBank awaiting payment', 'pagbank_checkout', 'pending', array( '_pagbank_checkout_expiration_date' => $tomorrow ) ),
	'pay-with-pagbank-hold'   => array(
		'Pay with PagBank awaiting payment',
		'pagbank_pay_with_pagbank',
		'on-hold',
		array(
			'_pagbank_pay_with_pagbank_is_mobile' => 'no',
			'_pagbank_qrcode_text'                => $pix['_pagbank_pix_text'],
			'_pagbank_qrcode_expiration_date'     => $tomorrow,
			'_pagbank_qrcode_image'               => $image,
		),
	),
	'debit-paid'              => array( 'Debit card paid', 'pagbank_debit_card', 'processing', array( '_pagbank_debit_card_brand' => 'visa' ) ),
	'boleto-expired'          => array( 'Boleto expired', 'pagbank_boleto', 'cancelled', array( '_pagbank_boleto_expiration_date' => ApiHelpers::get_boleto_due_date( -1, time() ) ) + $boleto ),
	'boleto-paid'             => array( 'Boleto paid', 'pagbank_boleto', 'completed', $boleto ),
	'boleto-hold'             => array( 'Boleto awaiting payment', 'pagbank_boleto', 'on-hold', $boleto ),
	'pix-expired'             => array( 'Pix expired', 'pagbank_pix', 'cancelled', array( '_pagbank_pix_expiration_date' => $yesterday ) + $pix ),
	'pix-paid'                => array( 'Pix paid', 'pagbank_pix', 'processing', $pix ),
	'pix-hold'                => array( 'Pix awaiting payment', 'pagbank_pix', 'on-hold', $pix ),
	'card-partial-refund'     => array( 'Card partially refunded', 'pagbank_credit_card', 'processing', $card ),
	'card-refunded'           => array( 'Card refunded', 'pagbank_credit_card', 'refunded', $card ),
	'card-declined'           => array( 'Card declined', 'pagbank_credit_card', 'failed', $card ),
	'card-in-review'          => array( 'Card in review', 'pagbank_credit_card', 'on-hold', $card ),
	'card-installments'       => array( 'Card paid in 3 installments', 'pagbank_credit_card', 'processing', array( '_pagbank_credit_card_installments' => 3 ) + $card ),
	'card-paid'               => array( 'Card paid without 3DS', 'pagbank_credit_card', 'processing', $card ),
	'threeds-then-pix'        => array( '3DS refused then paid with Pix', 'pagbank_pix', 'processing', array( ThreeDSAuthentication::STATUS_META => ThreeDSAuthentication::NOT_AUTHENTICATED ) + $pix ),
	'threeds-refunded'        => array( '3DS not authenticated and refunded', 'pagbank_credit_card', 'refunded', $threeds( ThreeDSAuthentication::NOT_AUTHENTICATED ) ),
	'threeds-cancel-failed'   => array( '3DS refused but charge not cancelled', 'pagbank_credit_card', 'on-hold', $threeds( ThreeDSAuthentication::NOT_AUTHENTICATED, $required ) ),
	'threeds-refused'         => array(
		'3DS refused and charge cancelled',
		'pagbank_credit_card',
		'failed',
		$threeds( ThreeDSAuthentication::NOT_AUTHENTICATED, $required + array( ThreeDSAuthentication::REJECTED_CHARGE_META => 'CHAR_SAMPLE-THREEDS-REFUSED' ) ),
	),
	'threeds-shipped'         => array( '3DS not authenticated and completed', 'pagbank_credit_card', 'completed', $threeds( ThreeDSAuthentication::NOT_AUTHENTICATED ) ),
	'threeds-unknown'         => array( '3DS not confirmed', 'pagbank_credit_card', 'processing', $threeds( ThreeDSAuthentication::UNKNOWN ) ),
	'threeds-unsupported'     => array( '3DS not supported by the card', 'pagbank_credit_card', 'processing', $threeds( ThreeDSAuthentication::AUTH_NOT_SUPPORTED ) ),
	'threeds-unauthenticated' => array( '3DS not authenticated', 'pagbank_credit_card', 'processing', $threeds( ThreeDSAuthentication::NOT_AUTHENTICATED ) ),
	'threeds-authenticated'   => array( '3DS authenticated', 'pagbank_credit_card', 'processing', $threeds( ThreeDSAuthentication::AUTHENTICATED, $required ) ),
);

$existing = array();

foreach ( wc_get_orders( array( 'limit' => -1, 'type' => 'shop_order', 'status' => array_merge( array_keys( wc_get_order_statuses() ), array( 'trash' ) ) ) ) as $order ) {
	$existing[] = $order->get_meta( $scenario_meta );
}

$products = wc_get_products( array( 'type' => 'simple', 'status' => 'publish', 'limit' => 5, 'orderby' => 'ID', 'order' => 'ASC' ) );
$gateways = WC()->payment_gateways()->payment_gateways();
$created  = 0;

if ( ! $products ) {
	WP_CLI::error( 'The store has no simple product to put in the sample orders.' );
}

foreach ( $scenarios as $scenario => list( $label, $gateway_id, $status, $meta ) ) {
	if ( in_array( $scenario, $existing, true ) ) {
		continue;
	}

	$address = array(
		'first_name' => $label,
		'email'      => 'customer@example.com',
		'phone'      => '11999999999',
		'address_1'  => 'Avenida Paulista',
		'city'       => 'São Paulo',
		'state'      => 'SP',
		'postcode'   => '01310-100',
		'country'    => 'BR',
	);
	$charge  = 'SAMPLE-' . strtoupper( $scenario );

	$order = wc_create_order();
	$order->add_product( $products[ $created % count( $products ) ] );
	$order->set_address( $address, 'billing' );
	$order->set_address( $address, 'shipping' );
	$order->set_payment_method( $gateways[ $gateway_id ] ?? $gateway_id );
	$order->calculate_totals();

	$meta += array(
		$scenario_meta           => $scenario,
		'_billing_persontype'    => '1',
		'_billing_cpf'           => '529.982.247-25',
		'_billing_number'        => '1000',
		'_billing_neighborhood'  => 'Bela Vista',
		'_shipping_number'       => '1000',
		'_shipping_neighborhood' => 'Bela Vista',
		'_pagbank_order_id'      => "ORDE_$charge",
		'_pagbank_charge_id'     => "CHAR_$charge",
		'_pagbank_charge_amount' => (int) round( $order->get_total() * 100 ),
		'_pagbank_environment'   => 'sandbox',
	);

	foreach ( $meta as $key => $value ) {
		$order->update_meta_data( $key, $value );
	}

	if ( in_array( $status, array( 'processing', 'completed', 'refunded' ), true ) ) {
		$order->set_transaction_id( "CHAR_$charge" );
		$order->set_date_paid( time() );
	}

	$order->save();

	$threeds_status = $meta[ ThreeDSAuthentication::STATUS_META ] ?? null;

	if ( null !== $threeds_status ) {
		$order->add_order_note( '3DS: ' . ThreeDSAuthentication::describe( $threeds_status ) );
	}

	$order->update_status( $status, "Sample order: $label." );

	if ( 'card-partial-refund' === $scenario ) {
		$refund = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => wc_format_decimal( $order->get_total() / 2, 2 ),
				'reason'   => 'Sample partial refund',
			)
		);

		if ( is_wp_error( $refund ) ) {
			WP_CLI::error( $refund );
		}
	}

	++$created;
}

WP_CLI::success( sprintf( '%d sample orders created, %d already there.', $created, count( $scenarios ) - $created ) );

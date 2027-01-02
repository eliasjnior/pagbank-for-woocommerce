<?php
/**
 * Status that the orders get when PagBank confirms the payment.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use WC_Order;

/**
 * Class PaidOrderStatus.
 */
class PaidOrderStatus {

	/**
	 * Option with the status, without the "wc-" prefix.
	 */
	public const OPTION = 'woocommerce_pagbank_paid_order_status';

	/**
	 * Status that WooCommerce gives to a paid order with something to fulfil.
	 */
	public const DEFAULT_STATUS = 'processing';

	/**
	 * Statuses of an order that is not paid, or not anymore.
	 */
	private const UNPAID_STATUSES = array( 'pending', 'on-hold', 'failed', 'cancelled', 'refunded', 'checkout-draft' );

	/**
	 * Instance.
	 */
	private static ?PaidOrderStatus $instance = null;

	/**
	 * Get instance.
	 */
	public static function get_instance(): PaidOrderStatus {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialize hooks.
	 */
	public function __construct() {
		// After WooCommerce Subscriptions, which completes the orders with nothing to fulfil.
		add_filter( 'woocommerce_payment_complete_order_status', array( $this, 'filter_status' ), 20, 3 );
		add_filter( 'woocommerce_order_is_paid_statuses', array( $this, 'add_paid_status' ) );
		add_filter( 'woocommerce_subscriptions_paid_order_statuses', array( $this, 'add_subscriptions_paid_status' ) );
	}

	/**
	 * Statuses that the store can choose, with the default one first.
	 *
	 * @return array<string, string> Names by status.
	 */
	public static function get_choices(): array {
		$choices = array();

		foreach ( wc_get_order_statuses() as $status => $name ) {
			$choices[ preg_replace( '/^wc-/', '', (string) $status ) ] = (string) $name;
		}

		$choices = array_diff_key( $choices, array_flip( self::UNPAID_STATUSES ) );

		return array( self::DEFAULT_STATUS => $choices[ self::DEFAULT_STATUS ] ?? self::DEFAULT_STATUS ) + $choices;
	}

	/**
	 * Status chosen by the store, or the default one when the plugin that created it is gone.
	 */
	public static function get(): string {
		$status = (string) get_option( self::OPTION, self::DEFAULT_STATUS );

		return self::DEFAULT_STATUS === $status || isset( self::get_choices()[ $status ] ) ? $status : self::DEFAULT_STATUS;
	}

	/**
	 * Save the status.
	 *
	 * @param string $status Status, without the "wc-" prefix.
	 */
	public static function save( string $status ): void {
		update_option( self::OPTION, isset( self::get_choices()[ $status ] ) ? $status : self::DEFAULT_STATUS );
	}

	/**
	 * Use the chosen status in the orders paid with PagBank.
	 *
	 * @param mixed $status   Status that the order gets.
	 * @param mixed $order_id Order ID.
	 * @param mixed $order    Order.
	 * @return mixed
	 */
	public function filter_status( $status = '', $order_id = 0, $order = null ) {
		// An order with nothing to fulfil is completed by WooCommerce, whatever the store chose for the others.
		if (
			self::DEFAULT_STATUS !== $status
			|| ! $order instanceof WC_Order
			|| ! in_array( $order->get_payment_method(), PaymentGateways::get_gateway_ids(), true )
			// WooCommerce also asks this to date the payment of an order that someone moved to "processing" by hand.
			|| $order->has_status( self::DEFAULT_STATUS )
		) {
			return $status;
		}

		return self::get();
	}

	/**
	 * Make WooCommerce take an order with the chosen status as paid.
	 *
	 * @param mixed $statuses Statuses of a paid order.
	 * @return mixed
	 */
	public function add_paid_status( $statuses = array() ) {
		return is_array( $statuses ) ? array_values( array_unique( array_merge( $statuses, array( self::get() ) ) ) ) : $statuses;
	}

	/**
	 * Make WooCommerce Subscriptions count the orders with the chosen status as payments.
	 *
	 * @param mixed $statuses Statuses of a paid order, with and without the "wc-" prefix.
	 * @return mixed
	 */
	public function add_subscriptions_paid_status( $statuses = array() ) {
		return is_array( $statuses ) ? array_values( array_unique( array_merge( $statuses, array( self::get(), 'wc-' . self::get() ) ) ) ) : $statuses;
	}
}

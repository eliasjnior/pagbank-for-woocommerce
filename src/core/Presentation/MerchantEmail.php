<?php
/**
 * E-mails to the merchant about payments and the PagBank connection.
 *
 * @package PagBank_WooCommerce\Presentation
 */

namespace PagBank_WooCommerce\Presentation;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Throwable;
use WC_Email;
use WC_Order;

/**
 * Class MerchantEmail.
 *
 * Sent through the WooCommerce mailer to whoever receives its "New order" e-mail, even when that one is disabled.
 */
class MerchantEmail {

	/**
	 * Run a callback in the language of the store.
	 *
	 * The Blocks checkout answers in the language of the customer's profile (`_locale=user`).
	 *
	 * @param callable $callback Callback that translates strings.
	 *
	 * @return mixed What the callback returned.
	 */
	public static function in_store_locale( callable $callback ) {
		// Unlike wc_restore_locale(), leaves alone a switch made by someone else.
		$is_switched = switch_to_locale( get_locale() );

		try {
			return $callback();
		} finally {
			if ( $is_switched ) {
				restore_previous_locale();
			}
		}
	}

	/**
	 * Send an e-mail. It never throws, because it also runs in webhooks, in cron and in the checkout.
	 *
	 * @param callable      $get_content Returns the title and the paragraphs, unescaped, already in the language of the store.
	 *                                   A paragraph is a string or a link, as `array( label, url )`.
	 * @param WC_Order|null $order       Order the e-mail is about, for the stores that choose the recipient by order.
	 */
	public static function send( callable $get_content, ?WC_Order $order = null ): bool {
		return (bool) self::in_store_locale(
			static function () use ( $get_content, $order ): bool {
				list( $title, $paragraphs ) = $get_content();

				$subject   = sprintf( '[%s] %s', wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ), $title );
				$ob_levels = ob_get_level();

				try {
					return self::send_with_woocommerce( $title, $subject, $paragraphs, $order );
				} catch ( Throwable $e ) {
					// Templates and filters of other plugins run in there.
					while ( ob_get_level() > $ob_levels ) {
						ob_end_clean();
					}

					wc_get_logger()->error( 'An e-mail to the store failed in the WooCommerce mailer and was sent as plain text: ' . $e->getMessage(), array( 'source' => 'pagbank_emails' ) );

					return wp_mail( (string) get_option( 'admin_email' ), $subject, self::get_plain_text( $paragraphs ) );
				}
			}
		);
	}

	/**
	 * Send an e-mail with the template, the sender and the format WooCommerce uses.
	 *
	 * @param string        $title      Title shown in the header.
	 * @param string        $subject    Subject.
	 * @param array         $paragraphs Paragraphs.
	 * @param WC_Order|null $order      Order the e-mail is about.
	 */
	private static function send_with_woocommerce( string $title, string $subject, array $paragraphs, ?WC_Order $order ): bool {
		$mailer    = WC()->mailer();
		$new_order = $mailer->get_emails()['WC_Email_New_Order'] ?? null;
		$to        = '';
		$copies    = '';
		$is_plain  = false;

		if ( $new_order instanceof WC_Email ) {
			// The original may still hold another order, from an e-mail WooCommerce sent in this request.
			$new_order         = clone $new_order;
			$new_order->object = $order;

			$to       = $new_order->get_recipient();
			$copies   = self::get_copy_headers( $new_order );
			$is_plain = 'plain' === $new_order->get_email_type();
		}

		$email             = new WC_Email();
		$email->email_type = $is_plain ? 'plain' : 'html';

		return $email->send(
			'' !== $to ? $to : (string) get_option( 'admin_email' ),
			$subject,
			$is_plain ? self::get_plain_text( $paragraphs ) : $mailer->wrap_message( $title, self::get_html( $paragraphs ) ),
			'Content-Type: ' . $email->get_content_type() . "\r\n" . $copies,
			array()
		);
	}

	/**
	 * Cc and Bcc headers of a WooCommerce e-mail, which only has them with the improved e-mails turned on.
	 *
	 * @param WC_Email $email WooCommerce e-mail.
	 */
	private static function get_copy_headers( WC_Email $email ): string {
		if ( ! FeaturesUtil::feature_is_enabled( 'email_improvements' ) ) {
			return '';
		}

		$headers = '';

		foreach ( array(
			'Cc'  => $email->get_cc_recipient(),
			'Bcc' => $email->get_bcc_recipient(),
		) as $name => $addresses ) {
			if ( '' !== $addresses ) {
				$headers .= $name . ': ' . sanitize_text_field( $addresses ) . "\r\n";
			}
		}

		return $headers;
	}

	/**
	 * Escaped paragraphs, separated by blank lines for the wpautop() of WC_Emails::wrap_message().
	 *
	 * @param array $paragraphs Paragraphs.
	 */
	private static function get_html( array $paragraphs ): string {
		return implode(
			"\n\n",
			array_map(
				static fn( $paragraph ): string => is_array( $paragraph )
					? sprintf( '<a href="%1$s">%2$s</a>', esc_url( $paragraph[1] ), esc_html( $paragraph[0] ) )
					: esc_html( $paragraph ),
				$paragraphs
			)
		);
	}

	/**
	 * Paragraphs as plain text, with the address of each link after its label.
	 *
	 * @param array $paragraphs Paragraphs.
	 */
	private static function get_plain_text( array $paragraphs ): string {
		return implode( "\n\n", array_map( static fn( $paragraph ): string => is_array( $paragraph ) ? implode( ': ', $paragraph ) : $paragraph, $paragraphs ) );
	}

	/**
	 * Link to the order screen.
	 *
	 * @param WC_Order $order The order.
	 *
	 * @return array{0: string, 1: string}
	 */
	public static function get_order_link( WC_Order $order ): array {
		/* translators: %s: order number. */
		return array( sprintf( __( 'View order #%s', 'pagbank-for-woocommerce' ), $order->get_order_number() ), $order->get_edit_order_url() );
	}
}

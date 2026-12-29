<?php
/**
 * The WooCommerce mailer and the locale switcher, as the e-mails to the merchant use them.
 *
 * `pagbank_test_new_order_email` sets the recipient, cc, bcc and email_type of the "New order" e-mail.
 *
 * @package PagBank_WooCommerce
 */

namespace Automattic\WooCommerce\Utilities {
	if ( ! class_exists( FeaturesUtil::class ) ) {
		class FeaturesUtil {

			public static function feature_is_enabled( $feature_id ) {
				return in_array( $feature_id, $GLOBALS['pagbank_test_features'] ?? array(), true );
			}
		}
	}
}

namespace {
	if ( ! class_exists( 'WC_Email' ) ) {
		class WC_Email {

			public $id         = '';
			public $object     = null;
			public $email_type = 'html';
			public $recipient  = '';
			public $cc         = '';
			public $bcc        = '';

			public function get_recipient() {
				$recipient = apply_filters( 'woocommerce_email_recipient_' . $this->id, $this->recipient, $this->object, $this );

				return implode( ', ', array_filter( array_map( 'trim', explode( ',', $recipient ) ), 'is_email' ) );
			}

			public function get_cc_recipient() {
				return $this->cc;
			}

			public function get_bcc_recipient() {
				return $this->bcc;
			}

			public function get_email_type() {
				return $this->email_type;
			}

			public function get_content_type() {
				return 'plain' === $this->email_type ? 'text/plain' : 'text/html';
			}

			public function send( $to, $subject, $message, $headers, $attachments ) {
				return wp_mail( $to, $subject, $message, $headers );
			}
		}
	}

	if ( ! class_exists( 'PagBank_Test_Mailer' ) ) {
		class PagBank_Test_Mailer {

			public function get_emails() {
				$email            = new WC_Email();
				$email->id        = 'new_order';
				$email->object    = new WC_Order( 999 );
				$email->recipient = get_option( 'admin_email', '' );

				foreach ( $GLOBALS['pagbank_test_new_order_email'] ?? array() as $property => $value ) {
					$email->$property = $value;
				}

				return array( 'WC_Email_New_Order' => $email );
			}

			public function wrap_message( $heading, $message ) {
				if ( isset( $GLOBALS['pagbank_test_template_error'] ) ) {
					ob_start();

					throw $GLOBALS['pagbank_test_template_error'];
				}

				return '<h1>' . esc_html( $heading ) . '</h1>' . $message;
			}
		}
	}

	if ( ! function_exists( 'switch_to_locale' ) ) {
		function get_locale() {
			return 'pt_BR';
		}

		function switch_to_locale( $locale ) {
			if ( ( $GLOBALS['pagbank_test_locale'] ?? 'pt_BR' ) === $locale ) {
				return false;
			}

			$GLOBALS['pagbank_test_previous_locale'] = $GLOBALS['pagbank_test_locale'];
			$GLOBALS['pagbank_test_locale']          = $locale;

			return true;
		}

		function restore_previous_locale() {
			$GLOBALS['pagbank_test_locale'] = $GLOBALS['pagbank_test_previous_locale'];
		}
	}
}

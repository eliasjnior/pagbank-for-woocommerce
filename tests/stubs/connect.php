<?php
/**
 * Option writes and a $wpdb with advisory locks, as the Connect token refresh uses them.
 *
 * @package PagBank_WooCommerce
 */

if ( ! function_exists( 'update_option' ) ) {
	function update_option( $option, $value, $autoload = null ) {
		$GLOBALS['pagbank_test_options'][ $option ] = $value;

		return true;
	}
}

if ( ! function_exists( 'wp_date' ) ) {
	function wp_date( $format, $timestamp = null ) {
		return gmdate( '' === $format ? 'Y-m-d' : $format, $timestamp ?? time() );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES );
	}
}

if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $option ) {
		unset( $GLOBALS['pagbank_test_options'][ $option ] );

		return true;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		$GLOBALS['pagbank_test_cache_deletes'][] = array( $key, $group );

		return true;
	}
}

if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $data ) {
		$value = is_string( $data ) ? @unserialize( $data ) : false; // phpcs:ignore

		return false === $value ? $data : $value;
	}
}

if ( ! defined( 'DB_NAME' ) ) {
	define( 'DB_NAME', 'wordpress' );
}

if ( ! class_exists( 'PagBank_Test_Connect_Wpdb' ) ) {
	/**
	 * In-memory $wpdb: the option rows as the database has them, and the locks of this connection.
	 */
	class PagBank_Test_Connect_Wpdb {

		public $prefix  = 'wp_';
		public $options = 'wp_options';

		/**
		 * Option rows; get_option() keeps answering from `pagbank_test_options`, the cached copy.
		 */
		public $rows = array();

		/**
		 * What GET_LOCK answers: '1' taken, '0' held by another connection, null on error.
		 */
		public $lock_answer = '1';

		public $held_locks = array();
		public $lock_names = array();

		/**
		 * Called before an option row is read.
		 */
		public $on_option_read = null;

		public function prepare( $query, ...$args ) {
			return array( $query, $args );
		}

		public function get_var( $prepared ) {
			list( $query, $args ) = $prepared;

			if ( str_contains( $query, 'GET_LOCK' ) ) {
				$this->lock_names[] = $args[0];

				if ( '1' === $this->lock_answer ) {
					$this->held_locks[] = $args[0];
				}

				return $this->lock_answer;
			}

			if ( $this->on_option_read ) {
				call_user_func( $this->on_option_read );
			}

			return isset( $this->rows[ $args[0] ] ) ? serialize( $this->rows[ $args[0] ] ) : null; // phpcs:ignore
		}

		public function query( $prepared ) {
			list( $query, $args ) = $prepared;

			if ( str_contains( $query, 'RELEASE_LOCK' ) ) {
				$this->held_locks = array_values( array_diff( $this->held_locks, array( $args[0] ) ) );
			}

			return 1;
		}
	}
}

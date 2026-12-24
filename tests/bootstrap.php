<?php
/**
 * PHPUnit bootstrap.
 *
 * @package WPXA
 */

declare(strict_types=1);

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Plugin constants used by the runtime autoloader and assets.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'WPXA_VERSION' ) ) {
	define( 'WPXA_VERSION', '1.0.0' );
}
if ( ! defined( 'WPXA_FILE' ) ) {
	define( 'WPXA_FILE', dirname( __DIR__ ) . '/wp-x-articles.php' );
}
if ( ! defined( 'WPXA_DIR' ) ) {
	define( 'WPXA_DIR', dirname( __DIR__ ) . '/' );
}
if ( ! defined( 'WPXA_URL' ) ) {
	define( 'WPXA_URL', 'http://example.test/wp-content/plugins/wp-x-articles/' );
}
if ( ! defined( 'WPXA_BASENAME' ) ) {
	define( 'WPXA_BASENAME', 'wp-x-articles/wp-x-articles.php' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

// Prefer the plugin's WordPress-style autoloader so production paths stay covered.
require_once WPXA_DIR . 'includes/class-wpxa-autoloader.php';
WPXA\Autoloader::register();

/**
 * Minimal stubs used when Brain Monkey does not provide them.
 */
if ( ! class_exists( 'WP_Error', false ) ) {
	/**
	 * Lightweight WP_Error stand-in for unit tests.
	 */
	class WP_Error {
		/** @var string */
		private $code;
		/** @var string */
		private $message;
		/** @var mixed */
		private $data;

		/**
		 * @param string $code    Error code.
		 * @param string $message Message.
		 * @param mixed  $data    Optional data.
		 */
		public function __construct( string $code = '', string $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			$this->data    = $data;
		}

		public function get_error_code(): string {
			return $this->code;
		}

		public function get_error_message(): string {
			return $this->message;
		}

		/**
		 * @return mixed
		 */
		public function get_error_data() {
			return $this->data;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	/**
	 * @param mixed $thing Value.
	 */
	function is_wp_error( $thing ): bool {
		return $thing instanceof WP_Error;
	}
}

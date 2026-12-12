<?php
// Global-namespace doubles of the WordPress classes the Google sign-in tests need (WordPress is not loaded).

if ( ! class_exists( 'WP_REST_Response' ) ) {
	// phpcs:ignore
	class WP_REST_Response {
		/** @var array<string,string> */
		public array $headers = array();
		public function __construct( public mixed $data = null, public int $status = 200 ) {}
		public function header( string $key, string $value ): void { $this->headers[ $key ] = $value; }
	}
}
if ( ! class_exists( 'WC_Customer' ) ) {
	// phpcs:ignore
	class WC_Customer {
		/** @var array<int,bool> user id => paying customer */
		public static array $paying = array();
		public function __construct( private int $id = 0 ) {}
		public function get_is_paying_customer(): bool { return self::$paying[ $this->id ] ?? false; }
	}
}
if ( ! class_exists( 'WP_User' ) ) {
	// phpcs:ignore
	class WP_User {
		public function __construct( public int $ID = 0, public string $user_login = '' ) {}
	}
}

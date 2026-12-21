<?php
// Global-namespace doubles for the AdminExperience tests (WordPress is not loaded in unit tests):
// - WP_Admin_Bar: node store with the core semantics we rely on (add_node() merges into an existing node,
//   remove_node() drops one node, get_nodes() returns stdClass objects);
// - WP_Post_Type: the public properties get_post_types( ..., 'objects' ) exposes.

if ( ! class_exists( 'WP_Admin_Bar' ) ) {
	// phpcs:ignore
	class WP_Admin_Bar {
		/** @var array<string,object> */
		public array $nodes = array();

		public function add_node( $args ) {
			$current = isset( $this->nodes[ $args['id'] ] ) ? get_object_vars( $this->nodes[ $args['id'] ] ) : array( 'parent' => false, 'href' => false );
			$this->nodes[ $args['id'] ] = (object) array_merge( $current, $args );
		}

		public function remove_node( $id ) {
			unset( $this->nodes[ $id ] );
		}

		public function get_node( $id ) {
			return $this->nodes[ $id ] ?? null;
		}

		public function get_nodes() {
			return $this->nodes;
		}
	}
}

if ( ! class_exists( 'WP_Post_Type' ) ) {
	// phpcs:ignore
	class WP_Post_Type {
		public $name;
		public $label;
		public $labels;
		public $show_in_menu;

		public function __construct( string $name, string $menu_name, $show_in_menu = true ) {
			$this->name         = $name;
			$this->label        = $menu_name;
			$this->labels       = (object) array( 'menu_name' => $menu_name );
			$this->show_in_menu = $show_in_menu;
		}
	}
}

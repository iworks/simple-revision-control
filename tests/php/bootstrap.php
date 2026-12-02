<?php
/**
 * Unit test bootstrap.
 *
 * Loads the plugin's real PHP classes with a minimal WordPress function
 * stub set, so tests can run without a WordPress install.
 *
 * The stubs are deliberately faithful where security matters:
 * - nonces are action-bound (a nonce for action "post" is invalid for "page"),
 * - current_user_can() is capability-list driven (default: no capabilities),
 * - wp_send_json_error()/success() throw, so the AJAX gate is observable,
 * - $wpdb records every prepare()/get_col() call for SQL-bridge assertions.
 *
 * @package simple-revision-control
 */

// --- Constants ---------------------------------------------------------------

define( 'WPINC', 'wp-includes' );
define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

// --- Request superglobals ----------------------------------------------------

$_POST = array();
$_GET  = array();

// --- Global test state -------------------------------------------------------

$wp_options     = array();
$wp_actions     = array();
$wp_filters     = array();
$wpdb           = null;
$wp_deleted_ids = array();
$wp_cron        = array();
$wp_post_types_by_id = array();
$wp_post_parents     = array();
$wp_post_type_objects = array();

// --- Hooks -------------------------------------------------------------------

function add_action( $hook, $cb, $priority = 10, $args = 1 ) {
	return true;
}
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) {
	global $wp_filters;
	$wp_filters[ $hook ][] = $cb;
	return true;
}
function apply_filters( $hook, $value, ...$args ) {
	global $wp_filters;
	if ( empty( $wp_filters[ $hook ] ) ) {
		return $value;
	}
	foreach ( $wp_filters[ $hook ] as $cb ) {
		$value = call_user_func( $cb, $value, ...$args );
	}
	return $value;
}
function do_action( $hook, ...$args ) {
}
function remove_query_arg( $keys, $url = '' ) {
	return $url;
}
function add_query_arg( $args, $url = '' ) {
	return $url . '?' . http_build_query( $args );
}

// --- Options API -------------------------------------------------------------

function get_option( $name, $default = false ) {
	global $wp_options;
	return isset( $wp_options[ $name ] ) ? $wp_options[ $name ] : $default;
}
function update_option( $name, $value ) {
	global $wp_options;
	$wp_options[ $name ] = $value;
	return true;
}
function delete_option( $name ) {
	global $wp_options;
	unset( $wp_options[ $name ] );
	return true;
}
function register_setting( $group, $name, $args = array() ) {
}

function wp_list_pluck( $list, $field ) {
	$out = array();
	foreach ( $list as $key => $item ) {
		$value = is_object( $item ) ? ( $item->$field ?? null ) : ( $item[ $field ] ?? null );
		if ( null === $value ) {
			continue;
		}
		$out[ $key ] = $value;
	}
	return $out;
}

// --- Capabilities ------------------------------------------------------------

function current_user_can( $cap, ...$args ) {
	global $wp_current_user_caps;
	if ( null === $wp_current_user_caps ) {
		return false; // secure default: nobody can do anything.
	}
	return in_array( $cap, (array) $wp_current_user_caps, true );
}

// --- Nonces (action-bound, like real WP) --------------------------------------

function wp_create_nonce( $action ) {
	return 'nonce|' . $action;
}
function wp_verify_nonce( $nonce, $action ) {
	return is_string( $nonce ) && $nonce === wp_create_nonce( $action ) ? 1 : false;
}

// --- Sanitizing / escaping -----------------------------------------------------

function sanitize_text_field( $value ) {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
}
function wp_unslash( $value ) {
	return $value;
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8', false );
}
function esc_url( $url ) {
	return $url;
}
function esc_html__( $text, $domain = 'default' ) {
	return esc_html( $text );
}
function esc_attr__( $text, $domain = 'default' ) {
	return esc_attr( $text );
}
function __( $text, $domain = 'default' ) {
	return $text;
}
function _n( $single, $plural, $number, $domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}
function wp_strip_all_tags( $string, $remove_breaks = false ) {
	$string = preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', (string) $string );
	$string = strip_tags( $string );
	if ( $remove_breaks ) {
		$string = preg_replace( '/[\r\n\t ]+/', ' ', $string );
	}
	return trim( $string );
}
function wp_kses_post( $string ) {
	return $string;
}
function absint( $value ) {
	return abs( (int) $value );
}

// --- JSON responses (throw so gates are testable) ------------------------------

class WP_Send_Json_Exception extends RuntimeException {
	public $success;
	public $data;
	public function __construct( $success, $data = null ) {
		$this->success = $success;
		$this->data    = $data;
		parent::__construct( $success ? 'wp_send_json_success' : 'wp_send_json_error' );
	}
}
function wp_send_json_error( $data = null ) {
	throw new WP_Send_Json_Exception( false, $data );
}
function wp_send_json_success( $data = null ) {
	throw new WP_Send_Json_Exception( true, $data );
}

// --- Misc WP functions -----------------------------------------------------------

function plugin_basename( $file ) {
	return basename( dirname( $file ) ) . '/' . basename( $file );
}
function plugin_dir_path( $file ) {
	return trailingslashit_stub( dirname( $file ) );
}
function trailingslashit_stub( $s ) {
	return rtrim( $s, '/' ) . '/';
}
function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . $path;
}
function wp_register_script( ...$args ) {
}
function load_plugin_textdomain( ...$args ) {
	return true;
}
function wp_delete_post( $id, $force = false ) {
	global $wp_deleted_ids;
	$wp_deleted_ids[] = $id;
	return true;
}
function get_post_type( $post ) {
	if ( is_numeric( $post ) ) {
		global $wp_post_types_by_id;
		return isset( $wp_post_types_by_id[ $post ] ) ? $wp_post_types_by_id[ $post ] : false;
	}
	return false;
}
function wp_get_post_parent_id( $post ) {
	global $wp_post_parents;
	return isset( $wp_post_parents[ $post ] ) ? $wp_post_parents[ $post ] : false;
}
function wp_next_scheduled( $hook ) {
	global $wp_cron;
	return isset( $wp_cron[ $hook ] ) ? $wp_cron[ $hook ] : false;
}
function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	global $wp_cron;
	$wp_cron[ $hook ] = $timestamp;
	return true;
}
function wp_unschedule_event( $timestamp, $hook ) {
	global $wp_cron;
	unset( $wp_cron[ $hook ] );
	return true;
}
function wp_get_post_revisions( $post_id, $args = null ) {
	return array();
}
function post_type_supports( $name, $feature ) {
	return true;
}
function get_post_types( $args = array(), $output = 'names' ) {
	return array();
}
function get_post_type_object( $name ) {
	global $wp_post_type_objects;
	return isset( $wp_post_type_objects[ $name ] ) ? $wp_post_type_objects[ $name ] : null;
}

// --- $wpdb stub -----------------------------------------------------------------

/**
 * Records every call. prepare() keeps query + arguments apart, exactly the
 * property the SQL-bridge tests assert: user input must always arrive as a
 * placeholder argument, never interpolated into the SQL text.
 */
class WPDB_Security_Test_Stub {
	public $posts         = 'wp_posts';
	public $calls         = array();
	public $prepared_args = array();
	public $get_col_queue = array();

	public function prepare( $query, ...$args ) {
		$this->calls[]         = 'prepare';
		$this->prepared_args[] = array( 'query' => $query, 'args' => $args );
		return 'PREPARED(' . $query . ')';
	}
	public function get_col( $query ) {
		$this->calls[] = 'get_col';
		return array_shift( $this->get_col_queue ) ?? array();
	}
	public function get_results( $query, $mode = null ) {
		$this->calls[] = 'get_results';
		return array();
	}
	public function get_var( $query ) {
		$this->calls[] = 'get_var';
		return 0;
	}
	public function query( $query ) {
		$this->calls[] = 'query';
		return 0;
	}
}
global $wpdb;
$wpdb = new WPDB_Security_Test_Stub();

// --- iworks_options stub ---------------------------------------------------------

/**
 * Minimal stand-in for the vendored options framework: reads/writes through the
 * stubbed options API with the plugin's real prefix. Wrong data inserted
 * directly into $wp_options simulates an attacker (or a bug) storing a
 * malformed setting.
 */
class iworks_options {
	private $prefix = '';
	private $option_function_name = '';

	public function set_option_prefix( $prefix ) {
		$this->prefix = $prefix;
	}
	public function set_option_function_name( $name ) {
		$this->option_function_name = $name;
	}
	public function set_plugin( $file ) {
	}
	public function options_init() {
	}
	public function get_option( $name, $index = null ) {
		return get_option( $this->prefix . $name );
	}
	public function update_option( $name, $value ) {
		update_option( $this->prefix . $name, $value );
	}
	public function get_pagehook() {
		return 'simple-revision-control';
	}
	public function get_options_by_group( $group ) {
		$opts = array();
		foreach ( simple_revision_control_options()['index']['options'] ?? array() as $one ) {
			if ( ! isset( $one['name'], $one['type'] ) ) {
				continue;
			}
			if ( ! isset( $one['group'] ) || $group !== $one['group'] ) {
				continue;
			}
			$opts[] = $one;
		}
		return $opts;
	}
}

// The plugin's base constructor calls this — defined by the main plugin file in
// production, provided here because the main file contains build placeholders.
function simple_revision_control_get_options() {
	static $options = null;
	if ( null === $options ) {
		$options = new iworks_options();
		$options->set_option_function_name( 'simple_revision_control_options' );
		$options->set_option_prefix( 'simple_revision_control_' );
	}
	return $options;
}

// --- Load plugin files -----------------------------------------------------------

require dirname( __DIR__, 2 ) . '/etc/options.php';
require dirname( __DIR__, 2 ) . '/includes/iworks/simple-revision-control/class-simple-revision-control.php';

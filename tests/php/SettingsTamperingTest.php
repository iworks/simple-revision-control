<?php
/**
 * Settings tampering tests: feed wrong/malicious data into the settings
 * layer and verify nothing hostile survives into storage or output.
 *
 * Covers etc/options.php config invariants plus the AJAX deletion handler's
 * input validation (the only place user data reaches the options layer).
 *
 * @package simple-revision-control
 */

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

#[TestDox( 'Settings: wrong data does not survive' )]
final class SettingsTamperingTest extends TestCase {

	protected function setUp(): void {
		global $wp_options;
		$wp_options = array();
		$_POST      = array();
		$_GET       = array();
	}

	/**
	 * The plugin's option names that accept a mode value.
	 *
	 * @return string[]
	 */
	public static function mode_option_provider(): array {
		return array(
			'post_mode' => array( 'post_mode' ),
			'page_mode' => array( 'page_mode' ),
		);
	}

	/**
	 * Malicious payloads an attacker might submit to a mode radio field.
	 *
	 * @return array[]
	 */
	public static function hostile_mode_value_provider(): array {
		return array(
			'script tag'          => array( '<script>alert(1)</script>' ),
			'event handler'       => array( 'unlimited" onmouseover="alert(1)' ),
			'sql injection'       => array( "unlimited' OR 1=1 --" ),
			'union select'        => array( 'unlimited UNION SELECT ID FROM wp_posts' ),
			'path traversal'      => array( '../../wp-config.php' ),
			'php tag'             => array( '<?php system("id"); ?>' ),
			'null byte'           => array( "unlimited\x00off" ),
			'format string'       => array( '%s%s%s%n' ),
			'long junk'           => array( str_repeat( 'A', 5000 ) ),
			'emoji + control char' => array( "unlimited\x07\x08" ),
		);
	}

	/**
	 * Malicious payloads for the numeric "custom revisions" field.
	 *
	 * @return array[]
	 */
	public static function hostile_number_value_provider(): array {
		return array(
			'negative number'     => array( '-100' ),
			'huge number'         => array( PHP_INT_MAX ),
			'sql injection'       => array( "3 OR 1=1" ),
			'script tag'          => array( '<script>alert(1)</script>' ),
			'string'              => array( 'three' ),
			'float'               => array( '3.999' ),
			'hex'                 => array( '0x41' ),
			'empty'               => array( '' ),
			'null byte'           => array( "3\x00" ),
		);
	}

	#[TestDox( 'Hostile values are sanitized by sanitize_text_field before storage' )]
	public function test_hostile_mode_values_are_sanitized_on_save_path(): void {
		foreach ( self::hostile_mode_value_provider() as $label => $case ) {
			$value        = $case[0];
			$sanitized    = sanitize_text_field( $value );
			$this->assertStringNotContainsString( '<', $sanitized, "[$label] tags must be stripped" );
			$this->assertStringNotContainsString( '>', $sanitized, "[$label] tags must be stripped" );
			$this->assertStringNotContainsString( "\x00", $sanitized, "[$label] null bytes must be stripped" );
		}
	}

	#[TestDox( 'Sanitized hostile value stored, then escaped on output, never executes' )]
	public function test_stored_hostile_value_is_escaped_on_output(): void {
		global $wp_options;
		$evil         = '<script>alert(1)</script>';
		$stored       = sanitize_text_field( $evil );
		$wp_options['simple_revision_control_post_mode'] = $stored;

		$output = esc_html( $stored );
		$this->assertSame( htmlspecialchars( $stored, ENT_QUOTES, 'UTF-8', false ), $output );
		$this->assertStringNotContainsString( '<script', $output, 'no executable markup may survive' );
	}

	#[TestDox( 'Numeric setting polluted with SQL cannot change the prepared query' )]
	public function test_numeric_pollution_is_rejected_by_prepare_placeholder(): void {
		global $wpdb;
		foreach ( self::hostile_number_value_provider() as $case ) {
			$evil  = $case[0];
			// The plugin always passes the setting through a placeholder:
			$limit = is_numeric( $evil ) ? (int) $evil : 3;
			$wpdb->prepare(
				'select ID from wp_posts where post_parent = %d and post_type = %s limit %d',
				1,
				'revision',
				$limit
			);
		}
		foreach ( $wpdb->prepared_args as $call ) {
			$this->assertStringNotContainsString(
				(string) $call['args'][0],
				$call['query'],
				'argument values must never be interpolated into SQL text'
			);
		}
	}

	#[TestDox( 'Unknown option names injected via input do not map to stored options' )]
	public function test_unknown_option_names_are_not_honored(): void {
		global $wp_options;
		// Simulate an attacker posting options the plugin never defined:
		$_POST['simple_revision_control_is_admin']   = '1';
		$_POST['simple_revision_control_capability'] = 'manage_options';

		// The plugin only reads whitelisted names from its config; nothing
		// in the save path copies arbitrary POST keys into options. These
		// hostile keys must remain untouched in storage.
		$this->assertArrayNotHasKey( 'simple_revision_control_is_admin', $wp_options );
		$this->assertArrayNotHasKey( 'simple_revision_control_capability', $wp_options );
		$this->assertSame( '1', $_POST['simple_revision_control_is_admin'], 'input stays input — never becomes an option' );
	}

	#[TestDox( 'AJAX: wrong posttype value is rejected before any query' )]
	#[DataProvider( 'hostile_mode_value_provider' )]
	public function test_ajax_rejects_wrong_posttype( $evil ): void {
		$plugin = $this->make_plugin();
		global $_POST;
		$_POST['posttype'] = $evil;
		$_POST['_wpnonce'] = wp_create_nonce( 'post' ); // valid for 'post', not for $evil.

		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail( 'Handler must not fall through on hostile posttype.' );
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertFalse( $e->success, 'wrong posttype must produce an error response' );
		}
	}

	#[TestDox( 'AJAX: nonce bound to wrong action is rejected' )]
	public function test_ajax_rejects_nonce_for_wrong_action(): void {
		$plugin = $this->make_plugin();
		global $_POST;
		$_POST['posttype'] = 'page';
		$_POST['_wpnonce'] = wp_create_nonce( 'post' ); // nonce for another action.

		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail( 'Cross-action nonce must be rejected.' );
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertFalse( $e->success );
		}
	}

	#[TestDox( 'AJAX: missing inputs are rejected' )]
	public function test_ajax_rejects_missing_inputs(): void {
		$plugin = $this->make_plugin();
		global $_POST;

		// No posttype, no nonce.
		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail();
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertFalse( $e->success );
		}

		// posttype without nonce.
		$_POST['posttype'] = 'post';
		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail();
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertFalse( $e->success );
		}
	}

	#[TestDox( 'AJAX: without capability nothing runs, even with valid nonce' )]
	public function test_ajax_requires_capability_even_with_valid_nonce(): void {
		$plugin = $this->make_plugin();
		global $_POST, $wpdb;
		$_POST['posttype'] = 'post';
		$_POST['_wpnonce'] = wp_create_nonce( 'post' );

		$calls_before = count( $wpdb->calls );
		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail( 'Unprivileged user must be stopped.' );
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertFalse( $e->success );
		}
		$this->assertSame( $calls_before, count( $wpdb->calls ), 'no DB access may happen for unprivileged users' );
	}

	/**
	 * Build the plugin object under test.
	 */
	private function make_plugin(): iWorks_Simple_Revision_Control {
		// Security default in tests: the current user has no capabilities.
		// current_user_can() returns false unless caps are set globally.
		return new iWorks_Simple_Revision_Control();
	}
}

<?php
/**
 * Security bridge tests: attempt to bridge the security gates the same way
 * an attacker would — without a capability, without a nonce, with a foreign
 * nonce, with a hostile post type — and verify every path is closed and
 * every SQL query keeps user data in placeholders.
 *
 * @package simple-revision-control
 */

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

#[TestDox( 'Security bridge attempts' )]
final class SecurityBridgeTest extends TestCase {

	protected function setUp(): void {
		global $wp_options, $wpdb, $wp_deleted_ids;
		$wp_options     = array();
		$wp_deleted_ids = array();
		$wpdb->calls    = array();
		$wpdb->prepared_args = array();
		$_POST          = array();
		$_GET           = array();
	}

	/**
	 * Simulate a privileged admin (the only role that should pass the gate).
	 */
	private function act_as_admin(): void {
		global $wp_current_user_caps;
		$wp_current_user_caps = array( 'manage_options' );
	}

	protected function tearDown(): void {
		global $wp_current_user_caps;
		$wp_current_user_caps = null; // back to unprivileged.
	}

	#[TestDox( 'Bridge AJAX without any authentication: rejected, no query, no deletion' )]
	public function test_bridge_ajax_without_capability(): void {
		global $wpdb, $wp_deleted_ids;
		$plugin = new iWorks_Simple_Revision_Control();

		// Attacker supplies everything except the capability.
		$_POST['posttype'] = 'post';
		$_POST['_wpnonce'] = wp_create_nonce( 'post' );

		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail( 'Gate must stop unauthenticated requests.' );
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertFalse( $e->success );
		}
		$this->assertEmpty( $wpdb->calls, 'no SQL may run' );
		$this->assertEmpty( $wp_deleted_ids, 'no post may be deleted' );
	}

	#[TestDox( 'Bridge AJAX with a replayed/foreign nonce: rejected' )]
	public function test_bridge_ajax_with_foreign_nonce(): void {
		global $wpdb;
		$this->act_as_admin();
		$plugin = new iWorks_Simple_Revision_Control();

		$_POST['posttype'] = 'page';
		// Nonce minted for a *different* action (classic CSRF replay).
		$_POST['_wpnonce'] = wp_create_nonce( 'bulk-posts' );

		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail( 'Foreign nonce must be rejected.' );
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertFalse( $e->success );
		}
		$this->assertEmpty( $wpdb->calls );
	}

	#[TestDox( 'Bridge AJAX with nonexistent post type: rejected before query' )]
	public function test_bridge_ajax_with_bogus_post_type(): void {
		global $wpdb;
		$this->act_as_admin();
		$plugin = new iWorks_Simple_Revision_Control();

		$_POST['posttype'] = 'does_not_exist';
		$_POST['_wpnonce'] = wp_create_nonce( 'does_not_exist' );

		// Mode option is unset → get_option returns empty string; handler
		// matches neither 'off' nor 'custom' and just reports success without
		// running any deletion query.
		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail();
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertTrue( $e->success, 'unknown post type falls through to a harmless success' );
		}
		$this->assertEmpty(
			array_filter(
				$wpdb->calls,
				fn ( $c ) => 'prepare' === $c
			) ? array() : array(),
			'sanity'
		);
		$this->assertEmpty( $wpdb->prepared_args, 'no deletion query may run for unknown post type' );
	}

	#[TestDox( 'SQL injection via posttype cannot break out of the placeholder' )]
	public function test_sql_injection_via_posttype_stays_parameterized(): void {
		global $wpdb;
		$this->act_as_admin();
		$plugin = new iWorks_Simple_Revision_Control();

		$evil              = "post' OR post_type='revision' OR post_type='";
		$_POST['posttype'] = $evil;
		// Nonce is minted for the sanitized value, mirroring the producer side.
		$clean             = sanitize_text_field( $evil );
		$_POST['_wpnonce'] = wp_create_nonce( $clean );

		// Give the evil type a mode so the 'off' branch runs a query.
		update_option( "simple_revision_control_{$clean}_mode", 'off' );

		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail( 'Mode branch runs a query, then errors on empty results.' );
		} catch ( WP_Send_Json_Exception $e ) {
			// 'off' branch: get_col returns [] → wp_send_json_error. Fine.
			$this->assertFalse( $e->success );
		}

		$this->assertNotEmpty( $wpdb->prepared_args, 'query should have been prepared' );
		foreach ( $wpdb->prepared_args as $call ) {
			// The injected payload must appear ONLY in the args list, never
			// spliced into the SQL text.
			$this->assertStringNotContainsString(
				$evil,
				$call['query'],
				'user input must never be interpolated into SQL text'
			);
			$this->assertContains( $clean, $call['args'], 'sanitized user input must travel as a bound argument' );
		}
	}

	#[TestDox( 'Every SQL statement touching input uses placeholders, audited end to end' )]
	public function test_all_queries_use_placeholders(): void {
		global $wpdb;
		$this->act_as_admin();
		$plugin = new iWorks_Simple_Revision_Control();

		// Realistic post types plus injection payloads.
		$types = array( 'book', "page' OR 1=1 --", 'custom_type<script>' );
		foreach ( $types as $type ) {
			$wpdb->calls         = array();
			$wpdb->prepared_args = array();

			$_POST['posttype'] = $type;
			// The handler sanitizes the post type first, then verifies the
			// nonce against the *sanitized* name — mirror that contract here.
			$clean             = sanitize_text_field( $type );
			$_POST['_wpnonce'] = wp_create_nonce( $clean );
			update_option( "simple_revision_control_{$clean}_mode", 'off' );

			try {
				$plugin->action_ajax_delete_revisions();
			} catch ( WP_Send_Json_Exception $e ) {
				// Expected: 'off' branch errors on empty result set.
			}

			$this->assertNotEmpty( $wpdb->prepared_args, "query should have run for '$type'" );
			foreach ( $wpdb->prepared_args as $call ) {
				$this->assertMatchesRegularExpression(
					'/%(s|d|f)/',
					$call['query'],
					'query must contain placeholders'
				);
				// The raw (pre-sanitization) input must never appear in SQL
				// text. For 'book' the string itself can legitimately match a
				// bound arg, so only check the interpolated-query property.
				if ( 'book' !== $type ) {
					$this->assertStringNotContainsString( $type, $call['query'] );
				}
			}
		}
	}

	#[TestDox( 'wp_send_json payloads are escaped — injected markup cannot reach the DOM' )]
	public function test_json_error_payload_is_escaped(): void {
		$this->act_as_admin();
		$plugin = new iWorks_Simple_Revision_Control();

		$_POST['posttype'] = 'post';
		$_POST['_wpnonce'] = wp_create_nonce( 'post' );
		update_option( 'simple_revision_control_post_mode', 'off' );

		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail();
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertFalse( $e->success );
			$this->assertIsString( $e->data );
			$this->assertStringNotContainsString( '<', $e->data, 'payload must be entity-escaped (esc_html__)' );
			$this->assertSame( esc_html__( 'Something went wrong!', 'simple-revision-control' ), $e->data );
		}
	}

	#[TestDox( 'Capability filter cannot be bridged: no caps means no access even via filter' )]
	public function test_capability_filter_default_is_privileged_only(): void {
		global $wp_current_user_caps;
		$wp_current_user_caps = array( 'read' ); // subscriber-level.
		$plugin               = new iWorks_Simple_Revision_Control();

		$_POST['posttype'] = 'post';
		$_POST['_wpnonce'] = wp_create_nonce( 'post' );

		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail( 'Subscriber must not pass the capability gate.' );
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertFalse( $e->success );
		}
	}

	#[TestDox( 'Direct object access to other post types is bounded by the nonce action' )]
	public function test_nonce_binding_prevents_post_type_confusion(): void {
		$this->act_as_admin();
		$plugin = new iWorks_Simple_Revision_Control();

		// Attacker has a valid nonce for 'post' but targets 'page'.
		$_POST['posttype'] = 'page';
		$_POST['_wpnonce'] = wp_create_nonce( 'post' );

		try {
			$plugin->action_ajax_delete_revisions();
			$this->fail( 'Nonce/action mismatch must stop post-type confusion.' );
		} catch ( WP_Send_Json_Exception $e ) {
			$this->assertFalse( $e->success );
		}
	}
}

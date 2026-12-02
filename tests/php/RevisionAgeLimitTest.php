<?php
/**
 * Revision age limit feature: per-post-type "keep revisions for N days",
 * daily cron cleanup. Verifies configuration parsing, cron scheduling,
 * deletion scoping and SQL parameterization.
 *
 * @package simple-revision-control
 */

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

#[TestDox( 'Revision age limit' )]
final class RevisionAgeLimitTest extends TestCase {

	protected function setUp(): void {
		global $wp_options, $wpdb, $wp_deleted_ids, $wp_cron;
		global $wp_post_types_by_id, $wp_post_parents;
		$wp_options          = array();
		$wp_deleted_ids      = array();
		$wp_cron             = array();
		$wp_post_types_by_id = array();
		$wp_post_parents     = array();
		$wpdb->calls         = array();
		$wpdb->prepared_args = array();
		$wpdb->get_col_queue = array();
		$_POST               = array();
		$_GET                = array();
	}

	#[TestDox( 'Age options are registered for both built-in post types' )]
	public function test_age_options_exist_in_config(): void {
		$options = simple_revision_control_options();
		$names   = wp_list_pluck( $options['index']['options'], 'name' );
		$this->assertContains( 'post_age', $names );
		$this->assertContains( 'page_age', $names );
		$this->assertCount( 1, array_filter( $names, fn( $n ) => 'post_age' === $n ), 'exactly one post_age' );
		$this->assertCount( 1, array_filter( $names, fn( $n ) => 'page_age' === $n ), 'exactly one page_age' );
	}

	#[TestDox( 'Default age limit is "always" (no cleanup)' )]
	public function test_default_is_always(): void {
		$options = simple_revision_control_options();
		foreach ( $options['index']['options'] as $one ) {
			if ( in_array( $one['name'] ?? '', array( 'post_age', 'page_age' ), true ) ) {
				$this->assertSame( 'always', $one['default'] );
			}
		}
	}

	#[TestDox( 'Cron is scheduled when an age limit is set' )]
	public function test_cron_scheduled_when_limit_set(): void {
		update_option( 'simple_revision_control_post_age', '30' );
		$plugin = new iWorks_Simple_Revision_Control();
		$plugin->admin_init();
		$this->assertArrayHasKey( 'simple_revision_control_delete_old_revisions', $GLOBALS['wp_cron'] );
	}

	#[TestDox( 'Cron is not scheduled when all limits are "always"' )]
	public function test_cron_not_scheduled_without_limits(): void {
		$plugin = new iWorks_Simple_Revision_Control();
		$plugin->admin_init();
		$this->assertArrayNotHasKey( 'simple_revision_control_delete_old_revisions', $GLOBALS['wp_cron'] );
	}

	#[TestDox( 'Cron deletes only revisions of the limited post type' )]
	public function test_cron_deletes_only_matching_post_type(): void {
		global $wpdb, $wp_deleted_ids, $wp_post_types_by_id, $wp_post_parents;
		update_option( 'simple_revision_control_post_age', '30' );

		// Revision 101 → parent 1 (post). Revision 102 → parent 2 (page).
		$wpdb->get_col_queue = array( array( 101, 102 ) );
		$wp_post_types_by_id = array(
			101 => 'revision',
			102 => 'revision',
			1   => 'post',
			2   => 'page',
		);
		$wp_post_parents     = array(
			101 => 1,
			102 => 2,
		);

		$plugin = new iWorks_Simple_Revision_Control();
		$plugin->action_cron_delete_old_revisions();

		$this->assertContains( 101, $wp_deleted_ids, 'post revision must be deleted' );
		$this->assertNotContains( 102, $wp_deleted_ids, 'page revision must NOT be deleted' );
	}

	#[TestDox( 'Cron does nothing when no limits are configured' )]
	public function test_cron_noop_without_limits(): void {
		global $wpdb, $wp_deleted_ids;
		$wpdb->get_col_queue = array( array( 101 ) );

		$plugin = new iWorks_Simple_Revision_Control();
		$plugin->action_cron_delete_old_revisions();

		$this->assertEmpty( $wp_deleted_ids );
		$this->assertNotContains( 'get_col', $wpdb->calls, 'no query may run without limits' );
	}

	#[TestDox( 'Cron cutoff date travels as a bound argument, not in SQL text' )]
	public function test_cron_query_is_parameterized(): void {
		global $wpdb;
		update_option( 'simple_revision_control_post_age', '30' );
		$plugin = new iWorks_Simple_Revision_Control();
		$plugin->action_cron_delete_old_revisions();

		$this->assertNotEmpty( $wpdb->prepared_args );
		foreach ( $wpdb->prepared_args as $call ) {
			$this->assertMatchesRegularExpression( '/%s/', $call['query'] );
			// The cutoff timestamp must be an argument, never inline SQL.
			$this->assertMatchesRegularExpression(
				'/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
				(string) $call['args'][1],
				'second argument must be the cutoff datetime'
			);
		}
	}

	#[TestDox( 'Cutoff is computed from the configured number of days' )]
	public function test_cutoff_matches_configured_days(): void {
		global $wpdb;
		update_option( 'simple_revision_control_post_age', '7' );
		$plugin = new iWorks_Simple_Revision_Control();
		$plugin->action_cron_delete_old_revisions();

		$call  = $wpdb->prepared_args[0];
		$cutoff = strtotime( $call['args'][1] );
		$this->assertEqualsWithDelta(
			time() - 7 * DAY_IN_SECONDS,
			$cutoff,
			60,
			'cutoff must be ~7 days back'
		);
	}

	#[TestDox( 'Negative age value is rejected — no cron, no deletion' )]
	public function test_negative_age_value_is_rejected(): void {
		global $wpdb, $wp_deleted_ids, $wp_cron;

		update_option( 'simple_revision_control_post_age', '-30' );
		$plugin = new iWorks_Simple_Revision_Control();

		// get_age_limits() must not treat a negative number as a limit…
		$rm = new ReflectionMethod( $plugin, 'get_age_limits' );
		$this->assertSame( array(), $rm->invoke( $plugin ), 'negative days must not become a limit' );

		// …so the cron handler must be a no-op.
		$plugin->action_cron_delete_old_revisions();
		$this->assertEmpty( $wp_deleted_ids, 'nothing may be deleted with a negative limit' );
		$this->assertNotContains( 'get_col', $wpdb->calls, 'no query may run with a negative limit' );

		// …and the cron must not be scheduled.
		$plugin->admin_init();
		$this->assertArrayNotHasKey( 'simple_revision_control_delete_old_revisions', $wp_cron, 'cron must not be scheduled with a negative limit' );
	}

	#[TestDox( 'Negative age value cannot produce a future cutoff' )]
	public function test_negative_age_never_future_cutoff(): void {
		global $wpdb;

		update_option( 'simple_revision_control_post_age', '-1' );
		$wpdb->get_col_queue = array( array( 101 ) );

		$plugin = new iWorks_Simple_Revision_Control();
		$plugin->action_cron_delete_old_revisions();

		$this->assertEmpty( $wpdb->prepared_args, 'negative days must not reach a prepared query' );
	}

	#[TestDox( 'Zero and non-numeric age values are rejected' )]
	public function test_zero_and_non_numeric_age_rejected(): void {
		$plugin = new iWorks_Simple_Revision_Control();
		$rm     = new ReflectionMethod( $plugin, 'get_age_limits' );

		foreach ( array( '0', 0, 'abc', '', null, array(), '-0' ) as $value ) {
			update_option( 'simple_revision_control_post_age', $value );
			$this->assertSame(
				array(),
				$rm->invoke( $plugin ),
				'age value must be rejected: ' . var_export( $value, true )
			);
		}
	}
}

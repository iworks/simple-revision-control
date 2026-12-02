<?php
/**
 * WP_POST_REVISIONS constant handling: the "Respect WP_POST_REVISIONS"
 * toggle decides whether "unlimited" mode forces unlimited or lets core's
 * constant-derived value flow through.
 *
 * @package simple-revision-control
 */

use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/bootstrap.php';

#[TestDox( 'WP_POST_REVISIONS respect toggle' )]
final class RespectWpPostRevisionsTest extends TestCase {

	protected function setUp(): void {
		global $wp_options;
		$wp_options = array();
		$_POST      = array();
		$_GET       = array();
	}

	private function make_post( $type = 'post' ) {
		$post          = new stdClass();
		$post->ID      = 1;
		$post->post_type = $type;
		return $post;
	}

	#[TestDox( 'Option exists in config with default off' )]
	public function test_option_exists_with_default_off(): void {
		$options = simple_revision_control_options();
		$found   = false;
		foreach ( $options['index']['options'] as $one ) {
			if ( ( $one['name'] ?? '' ) === 'respect_wp_post_revisions' ) {
				$found = true;
				$this->assertSame( 'checkbox', $one['type'] );
				$this->assertSame( 0, $one['default'], 'default must be off: plugin keeps overriding the constant' );
			}
		}
		$this->assertTrue( $found, 'respect_wp_post_revisions option must be registered' );
	}

	#[TestDox( 'Toggle is removed when WP_POST_REVISIONS is core default true' )]
	public function test_toggle_removed_when_constant_is_default_true(): void {
		if ( ! defined( 'WP_POST_REVISIONS' ) ) {
			define( 'WP_POST_REVISIONS', true );
		}
		if ( true !== WP_POST_REVISIONS ) {
			$this->markTestSkipped( 'WP_POST_REVISIONS is set to a limiting value in this environment' );
		}
		$plugin  = new iWorks_Simple_Revision_Control();
		$rc      = new ReflectionMethod( $plugin, 'filter_add_post_types_options' );
		$options = $rc->invoke( $plugin, simple_revision_control_options(), 'simple-revision-control' );
		foreach ( $options['index']['options'] as $one ) {
			$this->assertNotSame( 'respect_wp_post_revisions', $one['name'] ?? '', 'toggle must be removed when the constant is true' );
		}
	}

	#[TestDox( 'Unlimited mode with toggle off forces -1 (constant overridden)' )]
	public function test_unlimited_default_overrides_constant(): void {
		update_option( 'simple_revision_control_post_mode', 'unlimited' );
		update_option( 'simple_revision_control_respect_wp_post_revisions', 0 );

		$plugin = new iWorks_Simple_Revision_Control();
		$this->assertSame( -1, $plugin->wp_revisions_to_keep( 5, $this->make_post() ) );
	}

	#[TestDox( 'Unlimited mode with toggle on lets core value flow through' )]
	public function test_unlimited_respect_passes_constant_through(): void {
		update_option( 'simple_revision_control_post_mode', 'unlimited' );
		update_option( 'simple_revision_control_respect_wp_post_revisions', 1 );

		$plugin = new iWorks_Simple_Revision_Control();
		// $num arrives from core already computed from WP_POST_REVISIONS.
		$this->assertSame( 5, $plugin->wp_revisions_to_keep( 5, $this->make_post() ) );
		$this->assertSame( -1, $plugin->wp_revisions_to_keep( -1, $this->make_post() ) );
		$this->assertSame( 0, $plugin->wp_revisions_to_keep( 0, $this->make_post() ) );
	}

	#[TestDox( 'Custom and off modes ignore the toggle' )]
	public function test_custom_and_off_unaffected(): void {
		update_option( 'simple_revision_control_respect_wp_post_revisions', 1 );

		$plugin = new iWorks_Simple_Revision_Control();

		update_option( 'simple_revision_control_post_mode', 'custom' );
		update_option( 'simple_revision_control_post', 3 );
		$this->assertSame( 3, $plugin->wp_revisions_to_keep( 5, $this->make_post() ) );

		update_option( 'simple_revision_control_post_mode', 'off' );
		$this->assertSame( 0, $plugin->wp_revisions_to_keep( 5, $this->make_post() ) );
	}

	#[TestDox( 'Toggle respects post type scoping' )]
	public function test_scoping(): void {
		update_option( 'simple_revision_control_respect_wp_post_revisions', 1 );
		update_option( 'simple_revision_control_post_mode', 'unlimited' );
		update_option( 'simple_revision_control_page_mode', 'custom' );
		update_option( 'simple_revision_control_page', 7 );

		$plugin = new iWorks_Simple_Revision_Control();
		$this->assertSame( 5, $plugin->wp_revisions_to_keep( 5, $this->make_post( 'post' ) ) );
		$this->assertSame( 7, $plugin->wp_revisions_to_keep( 5, $this->make_post( 'page' ) ) );
	}

	#[TestDox( 'Unlimited mode ignores the incoming value when override is active' )]
	public function test_override_ignores_incoming_value(): void {
		update_option( 'simple_revision_control_post_mode', 'unlimited' );
		update_option( 'simple_revision_control_respect_wp_post_revisions', 0 );

		$plugin = new iWorks_Simple_Revision_Control();
		// Whatever core computed (from a restrictive constant), override wins —
		// except 0: core sends 0 when the post type does not support revisions,
		// and forcing -1 there would wrongly re-enable revisions.
		foreach ( array( -1, 1, 5, 100 ) as $num ) {
			$this->assertSame(
				-1,
				$plugin->wp_revisions_to_keep( $num, $this->make_post() ),
				"override must force -1 even when core says $num"
			);
		}
		$this->assertSame(
			0,
			$plugin->wp_revisions_to_keep( 0, $this->make_post() ),
			'0 means core disabled revisions for this post type; override must not re-enable them'
		);
	}

	#[TestDox( 'Respect mode passes through every core value unchanged' )]
	public function test_respect_passes_every_value(): void {
		update_option( 'simple_revision_control_respect_wp_post_revisions', 1 );

		$plugin = new iWorks_Simple_Revision_Control();
		foreach ( array( -1, 0, 1, 5, 100 ) as $num ) {
			$this->assertSame(
				$num,
				$plugin->wp_revisions_to_keep( $num, $this->make_post() ),
				"respect must pass $num through unchanged"
			);
		}
	}

	#[TestDox( 'Toggle value is sanitized: truthy strings behave as on, zero as off' )]
	public function test_toggle_value_normalization(): void {
		update_option( 'simple_revision_control_post_mode', 'unlimited' );
		$plugin = new iWorks_Simple_Revision_Control();

		update_option( 'simple_revision_control_respect_wp_post_revisions', '1' );
		$this->assertSame( 5, $plugin->wp_revisions_to_keep( 5, $this->make_post() ), 'string "1" means respect' );

		update_option( 'simple_revision_control_respect_wp_post_revisions', '' );
		$this->assertSame( -1, $plugin->wp_revisions_to_keep( 5, $this->make_post() ), 'empty string means override' );

		update_option( 'simple_revision_control_respect_wp_post_revisions', 0 );
		$this->assertSame( -1, $plugin->wp_revisions_to_keep( 5, $this->make_post() ), 'zero means override' );
	}

	#[TestDox( 'Unknown mode falls back to core value in both toggle states' )]
	public function test_unknown_mode_falls_back(): void {
		update_option( 'simple_revision_control_post_mode', 'something-else' );
		$plugin = new iWorks_Simple_Revision_Control();

		update_option( 'simple_revision_control_respect_wp_post_revisions', 0 );
		$this->assertSame( 5, $plugin->wp_revisions_to_keep( 5, $this->make_post() ) );

		update_option( 'simple_revision_control_respect_wp_post_revisions', 1 );
		$this->assertSame( 5, $plugin->wp_revisions_to_keep( 5, $this->make_post() ) );
	}

	#[TestDox( 'Description reflects a defined constant value' )]
	public function test_description_with_defined_constant(): void {
		if ( ! defined( 'WP_POST_REVISIONS' ) ) {
			define( 'WP_POST_REVISIONS', 5 );
		}
		$plugin   = new iWorks_Simple_Revision_Control();
		$rc       = new ReflectionMethod( $plugin, 'filter_add_post_types_options' );
		$options  = $rc->invoke( $plugin, simple_revision_control_options(), 'simple-revision-control' );
		$found    = null;
		foreach ( $options['index']['options'] as $one ) {
			if ( ( $one['name'] ?? '' ) === 'respect_wp_post_revisions' ) {
				$found = $one['description'] ?? '';
			}
		}
		if ( true === WP_POST_REVISIONS ) {
			$this->assertNull( $found, 'toggle must be removed when the constant is core default true' );
		} else {
			$this->assertNotNull( $found, 'option must exist' );
			$this->assertStringContainsString( 'wp-config.php', $found );
		}
	}
}

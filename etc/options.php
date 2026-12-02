<?php
defined( 'ABSPATH' ) || exit;

function simple_revision_control_options() {
	$options = array();

	/**
	 * main settings
	 *
	 * Options new in 2.3.0 carry a 'since' key documenting the
	 * plugin version that introduced them.
	 */
	$options['index'] = array(
		'use_tabs'        => true,
		'version'         => 'PLUGIN_VERSION',
		'page_title'      => esc_html__( 'Revisions configuration', 'simple-revision-control' ),
		'menu_title'      => esc_html__( 'Revisions', 'simple-revision-control' ),
		'menu'            => 'options',
		'enqueue_scripts' => array(
			'simple-revision-control-admin',
		),
		'enqueue_styles'  => array(),
		'options'         => array(
			array(
				'type'  => 'heading',
				'label' => esc_html__( 'Post', 'simple-revision-control' ),
			),
			array(
				'name'      => 'post_mode',
				'type'      => 'radio',
				'th'        => esc_html__( 'Mode', 'simple-revision-control' ),
				'default'   => 'unlimited',
				'options'   => array(
					'unlimited' => array(
						'label' => esc_html__( 'Unlimited revisions', 'simple-revision-control' ),
					),
					'off'       => array(
						'label' => esc_html__( 'No revisions', 'simple-revision-control' ),
					),
					'custom'    => array(
						'label' => esc_html__( 'Custom number of revisions', 'simple-revision-control' ),
					),
				),
				'group'     => 'post_type_mode',
				'post_type' => 'post',
			),
			array(
				'name'    => 'post',
				'class'   => 'small-text',
				'type'    => 'number',
				'default' => 3,
				'min'     => 1,
				'group'   => 'post_type',
			),
			array(
				'name'      => 'post_age',
				'type'      => 'select',
				'since'     => '2.3.0',
				'th'        => esc_html__( 'Keep revisions for', 'simple-revision-control' ),
				'default'   => 'always',
				'options'   => array(
					'always' => esc_html__( 'Forever (no age limit)', 'simple-revision-control' ),
					'7'      => esc_html__( '7 days', 'simple-revision-control' ),
					'30'     => esc_html__( '30 days', 'simple-revision-control' ),
					'90'     => esc_html__( '90 days', 'simple-revision-control' ),
					'180'    => esc_html__( '180 days', 'simple-revision-control' ),
					'365'    => esc_html__( '1 year', 'simple-revision-control' ),
				),
				'group'     => 'post_type_age',
				'post_type' => 'post',
			),
			array(
				'type'  => 'heading',
				'label' => esc_html__( 'Page', 'simple-revision-control' ),
			),
			array(
				'name'      => 'page_mode',
				'type'      => 'radio',
				'th'        => esc_html__( 'Mode', 'simple-revision-control' ),
				'default'   => 'unlimited',
				'options'   => array(
					'unlimited' => array(
						'label' => esc_html__( 'Unlimited revisions', 'simple-revision-control' ),
					),
					'off'       => array(
						'label' => esc_html__( 'No revisions', 'simple-revision-control' ),
					),
					'custom'    => array(
						'label' => esc_html__( 'Custom number of revisions', 'simple-revision-control' ),
					),
				),
				'group'     => 'post_type_mode',
				'post_type' => 'page',
			),
			array(
				'name'    => 'page',
				'class'   => 'small-text',
				'type'    => 'number',
				'default' => 3,
				'min'     => 1,
				'group'   => 'post_type',
			),
			array(
				'name'      => 'page_age',
				'type'      => 'select',
				'since'     => '2.3.0',
				'th'        => esc_html__( 'Keep revisions for', 'simple-revision-control' ),
				'default'   => 'always',
				'options'   => array(
					'always' => esc_html__( 'Forever (no age limit)', 'simple-revision-control' ),
					'7'      => esc_html__( '7 days', 'simple-revision-control' ),
					'30'     => esc_html__( '30 days', 'simple-revision-control' ),
					'90'     => esc_html__( '90 days', 'simple-revision-control' ),
					'180'    => esc_html__( '180 days', 'simple-revision-control' ),
					'365'    => esc_html__( '1 year', 'simple-revision-control' ),
				),
				'group'     => 'post_type_age',
				'post_type' => 'page',
			),
			array(
				'type'  => 'heading',
				'label' => esc_html__( 'Info & Tools', 'simple-revision-control' ),
			),
			array(
				'name'          => 'utilization',
				'type'          => 'serialize',
				'th'            => esc_html__( 'Data', 'simple-revision-control' ),
				'call_user_func' => 'simple_revision_control_utilization_table',
				'call_user_data' => array(),
			),
			array(
				'name'      => 'respect_wp_post_revisions',
				'type'      => 'checkbox',
				'class'     => 'switch-button',
				'since'     => '2.3.0',
				'th'        => esc_html__( 'Respect WP_POST_REVISIONS', 'simple-revision-control' ),
				'default'   => 0,
				'group'     => 'misc',
			),
		),
		'metaboxes'       => array(
			'assistance' => array(
				'title'    => esc_html__( 'We are waiting for your message', 'simple-revision-control' ),
				'callback' => 'simple_revision_control_options_need_assistance',
				'context'  => 'side',
				'priority' => 'core',
			),
			'love'       => array(
				'title'    => esc_html__( 'I love what I do!', 'simple-revision-control' ),
				'callback' => 'simple_revision_control_options_loved_this_plugin',
				'context'  => 'side',
				'priority' => 'core',
			),
		),
	);
	return apply_filters( 'iworks_plugin_get_options', $options, 'simple-revision-control' );
}

/**
 * Utilization table for the Info & Tools section (serialize type).
 *
 * Delegates to the plugin's `simple_revision_control_utilization` filter.
 * The framework's serialize handler captures *echoed* output
 * (ob_start → call → ob_get_contents), so this must echo, not return.
 *
 * @since 2.3.0
 */
function simple_revision_control_utilization_table() {
	echo apply_filters( 'simple_revision_control_utilization', '' ); // phpcs:ignore WordPress.Security.EscapeOutput
}

function simple_revision_control_options_loved_this_plugin( $iworks_iworks_seo_improvements ) {
	$content = apply_filters( 'iworks_rate_love', '', 'simple-revision-control' );
	if ( ! empty( $content ) ) {
		echo wp_kses_post( $content );
		return;
	}
	?>
<p><?php esc_html_e( 'Below are some links to help spread this plugin to other users', 'simple-revision-control' ); ?></p>
<ul>
	<li><a href="https://wordpress.org/support/plugin/simple-revision-control/reviews/#new-post"><?php esc_html_e( 'Give it a five stars on WordPress.org', 'simple-revision-control' ); ?></a></li>
	<li><a href="<?php echo esc_url( _x( 'https://wordpress.org/plugins/simple-revision-control/', 'plugin home page on WordPress.org', 'simple-revision-control' ) ); ?>"><?php esc_html_e( 'Link to it so others can easily find it', 'simple-revision-control' ); ?></a></li>
</ul>
	<?php
}

function simple_revision_control_options_need_assistance( $iworks_iworks_seo_improvementss ) {
	$content = apply_filters( 'iworks_rate_assistance', '', 'simple-revision-control' );
	if ( ! empty( $content ) ) {
		echo wp_kses_post( $content );
		return;
	}

	?>
<p><?php esc_html_e( 'We are waiting for your message', 'simple-revision-control' ); ?></p>
<ul>
	<li><a href="<?php echo esc_url( _x( 'https://wordpress.org/support/plugin/simple-revision-control/', 'link to support forum on WordPress.org', 'simple-revision-control' ) ); ?>"><?php esc_html_e( 'WordPress Help Forum', 'simple-revision-control' ); ?></a></li>
</ul>
	<?php
}

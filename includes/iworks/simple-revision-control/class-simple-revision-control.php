<?php
/*

Copyright 2013-PLUGIN_TILL_YEAR Marcin Pietrzak (marcin@iworks.pl)

this program is free software; you can redistribute it and/or modify
it under the terms of the GNU General Public License, version 2, as
published by the Free Software Foundation.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program; if not, write to the Free Software
Foundation, Inc., 51 Franklin St, Fifth Floor, Boston, MA  02110-1301  USA

 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

if ( class_exists( 'iWorks_Simple_Revision_Control' ) ) {
	return;
}

require_once 'class-simple-revision-control-base.php';

class iWorks_Simple_Revision_Control extends iWorks_Simple_Revision_Control_Base {

	/**
	 * Plugin file name
	 *
	 * @since 1.2.2
	 */
	private $file;

	/**
	 * Plugin file base name
	 *
	 * @since 1.2.2
	 */
	private $plugin_file;

	public function __construct() {
		parent::__construct();
		/**
		 * basic settings
		 */
		$this->file        = dirname( dirname( dirname( dirname( __FILE__ ) ) ) ) . '/simple-revision-control.php';
		$this->plugin_file = plugin_basename( $this->file );
		/**
		 * WordPress Hooks
		 */
		add_action( 'init', array( $this, 'action_init_register_iworks_rate' ), PHP_INT_MAX );
		add_action( 'admin_init', array( $this, 'admin_init' ) );
		add_action( 'admin_notices', array( $this, 'action_maybe_show_notice_after_delete_revisions' ) );
		add_action( 'init', array( $this, 'change_post_type_revision_support' ), PHP_INT_MAX );
		add_action( 'init', array( $this, 'check_db_version' ) );
		add_action( 'init', array( $this, 'register_assets' ), 0 );
		add_action( 'wp_ajax_simple_revision_control_delete_revisions', array( $this, 'action_ajax_delete_revisions' ) );
		add_filter( 'handle_bulk_actions-edit-post', array( $this, 'filter_delete_revisions' ), 10, 3 );
		add_filter( 'post_row_actions', array( $this, 'filter_maybe_add_post_row_actions' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_revisions_to_keep', array( $this, 'wp_revisions_to_keep' ), PHP_INT_MAX, 2 );
		/**
		 * Cron: delete revisions older than the configured age.
		 */
		add_action( 'simple_revision_control_delete_old_revisions', array( $this, 'action_cron_delete_old_revisions' ) );
		/**
		 * Plugin Hooks
		 */
		add_filter( 'iworks_plugin_get_options', array( $this, 'filter_add_post_types_options' ), 10, 2 );
		add_action( 'iworks/options/show_page/form/before', array( $this, 'action_show_wp_post_revisions_notice' ), 10, 1 );
		add_filter( 'simple_revision_control_utilization', array( $this, 'filter_get_utilization' ) );
		/**
		 * iWorks Rate Class
		 */
		add_filter( 'iworks_rate_notice_logo_style', array( $this, 'filter_plugin_logo' ), 10, 2 );
		/**
		 * load github class
		 */
		$filename = __DIR__ . '/class-simple-revision-control-github.php';
		if ( is_file( $filename ) ) {
			include_once $filename;
			new iworks_simple_revision_control_github();
		}
	}

	/**
	 * register styles
	 *
	 * @since 2.1.0
	 */
	public function register_assets() {
		$filename = sprintf( '/assets/scripts/admin%s.js', $this->debug ? '' : '.min' );
		$filepath = sprintf( '%s%s', dirname( $this->base ), $filename );
		$file     = plugins_url( $filename, $this->base );
		wp_register_script(
			'simple-revision-control-admin',
			$file,
			array( 'jquery' ),
			$this->debug ? filemtime( $filepath ) : $this->version,
			array(
				'in_footer' => true
			)
		);
	}

	public function wp_revisions_to_keep( $num, $post ) {
		switch ( $this->options->get_option( $post->post_type . '_mode' ) ) {
			case 'unlimited':
				/**
				 * Default: the plugin wins over a restrictive
				 * WP_POST_REVISIONS constant. When the user asks to
				 * respect the constant, let core's value flow through.
				 * A 0 arriving here means core already decided (post
				 * type does not support revisions) and must be kept.
				 */
				if ( $this->options->get_option( 'respect_wp_post_revisions' ) || 0 === $num ) {
					return $num;
				}
				return -1;
			case 'custom':
				return $this->options->get_option( $post->post_type );
			case 'off':
				return 0;
		}
		return $num;
	}

	public function admin_init() {
		$this->options->options_init();
		add_filter( 'plugin_action_links_' . $this->plugin_file, array( $this, 'add_settings_link' ) );
		$this->schedule_age_cron();
	}

	/**
	 * Schedule the daily old-revisions cleanup when any post type has an
	 * age limit; unschedule when none does.
	 *
	 * @since 2.3.0
	 */
	private function schedule_age_cron() {
		$hook = 'simple_revision_control_delete_old_revisions';
		if ( $this->get_age_limits() ) {
			if ( ! wp_next_scheduled( $hook ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $hook );
			}
		} elseif ( wp_next_scheduled( $hook ) ) {
			wp_unschedule_event( wp_next_scheduled( $hook ), $hook );
		}
	}

	/**
	 * Get per-post-type age limits (in days) that are active.
	 *
	 * @since 2.3.0
	 *
	 * @return array {post_type: days} Only post types with a numeric limit.
	 */
	private function get_age_limits() {
		$limits = array();
		$config = $this->options->get_options_by_group( 'post_type_age' );
		foreach ( $config as $one ) {
			$days = $this->options->get_option( $one['name'] );
			if ( ! is_numeric( $days ) || 1 > intval( $days ) ) {
				continue;
			}
			$limits[ $one['post_type'] ] = intval( $days );
		}
		return $limits;
	}

	/**
	 * Daily cron: delete revisions older than the configured age.
	 *
	 * Runs without a logged-in user: authorization comes from the stored
	 * configuration itself (limits exist), not from current_user_can().
	 * Only post types with an active limit are processed, and every
	 * deletion goes through the same filter as the manual handlers.
	 *
	 * @since 2.3.0
	 */
	public function action_cron_delete_old_revisions() {
		global $wpdb;
		$limits = $this->get_age_limits();
		if ( empty( $limits ) ) {
			return;
		}
		foreach ( $limits as $post_type => $days ) {
			$cutoff  = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );
			$query   = sprintf(
				'select ID from %s where post_type = %%s and post_date_gmt < %%s',
				$wpdb->posts
			);
			$query   = $wpdb->prepare( $query, 'revision', $cutoff );
			$results = $wpdb->get_col( $query );
			foreach ( $results as $ID ) {
				if ( ! apply_filters( 'iworks/simple-revision-control/delete', 'revision' === get_post_type( $ID ), $ID ) ) {
					continue;
				}
				$parent_type = get_post_type( wp_get_post_parent_id( $ID ) );
				if ( $post_type !== $parent_type ) {
					continue;
				}
				wp_delete_post( $ID, true );
			}
		}
	}

	/**
	 * Add settings link to plugin_action_links.
	 *
	 * @since 2.1.2
	 *
	 * @param array $actions An array of plugin action links.
	 * @return array Filtered action links.
	 */
	public function add_settings_link( $actions ) {
		$page      = $this->options->get_pagehook();
		$url       = add_query_arg( 'page', $page, admin_url( 'options-general.php' ) );
		$actions[] = sprintf( '<a href="%s">%s</a>', esc_url( $url ), esc_html__( 'Settings', 'simple-revision-control' ) );
		return $actions;
	}

	/**
	 * Plugin logo for rate messages
	 *
	 * @since 1.3.5
	 *
	 * @param string $logo Logo, can be empty.
	 * @param object $plugin Plugin basic data.
	 * @return string The plugin logo URL or the passed logo.
	 */
	public function filter_plugin_logo( $logo, $plugin ) {
		if ( is_object( $plugin ) ) {
			$plugin = (array) $plugin;
		}
		if ( 'simple-revision-control' === $plugin['slug'] ) {
			return plugin_dir_url( $this->base  ) . 'assets/images/logo.svg';
		}
		return $logo;
	}

	/**
	 * Filter options for custom added post types
	 */
	/**
	 * Notice right after the options page title (before the tabs) when
	 * WP_POST_REVISIONS is defined in wp-config.php: explain what it is
	 * set to and whether the plugin respects or overrides it.
	 *
	 * Fired on `iworks/options/show_page/form/before`.
	 *
	 * @since 2.3.0
	 *
	 * @param string $option_name Options group name.
	 */
	public function action_show_wp_post_revisions_notice( $option_name ) {
		/**
		 * Core defines WP_POST_REVISIONS as true when wp-config.php does
		 * not set it, so a plain defined() check is meaningless. Show the
		 * notice only when the constant actually limits something
		 * (false, 0, or N) — that is the only case worth reporting.
		 */
		if ( ! preg_match( '/(index)?$/', (string) $option_name ) || ! defined( 'WP_POST_REVISIONS' ) || true === WP_POST_REVISIONS ) {
			return;
		}
		$constant = false === WP_POST_REVISIONS
			? __( 'false — revisions are disabled site-wide', 'simple-revision-control' )
			: sprintf(
				/* translators: %d: value of the WP_POST_REVISIONS constant */
				__( 'limited to %d revisions', 'simple-revision-control' ),
				(int) WP_POST_REVISIONS
			);
		if ( get_option( 'simple_revision_control_respect_wp_post_revisions', 0 ) ) {
			$message = sprintf(
				/* translators: %s: current value of the WP_POST_REVISIONS constant */
				__(
					'The WP_POST_REVISIONS constant is defined in wp-config.php (currently %s). The "Respect WP_POST_REVISIONS" option <strong>is enabled</strong>, so this value is used and the plugin\'s revision number settings are not applied.',
					'simple-revision-control'
				),
				$constant
			);
		} else {
			$message = sprintf(
				/* translators: %s: current value of the WP_POST_REVISIONS constant */
				__(
					'The WP_POST_REVISIONS constant is defined in wp-config.php (currently %s), and the "Respect WP_POST_REVISIONS" option <strong>is disabled</strong>, so the plugin overrides this setting — the plugin\'s revision settings apply instead.',
					'simple-revision-control'
				),
				$constant
			);
		}
		/**
		 * false means revisions are off site-wide: every per-post-type
		 * setting is ignored — surface that as an error notice.
		 */
		if ( false === WP_POST_REVISIONS && get_option( 'simple_revision_control_respect_wp_post_revisions', 0 ) ) {
			$message .= ' ' . __(
				'Settings of post types revisions is not available.',
				'simple-revision-control'
			);
		}
		printf(
			'<div class="notice notice-%s inline" style="margin:10px 0 0"><p>%s</p></div>',
			( false === WP_POST_REVISIONS && get_option( 'simple_revision_control_respect_wp_post_revisions', 0 ) )
				? 'error'
				: ( get_option( 'simple_revision_control_respect_wp_post_revisions', 0 ) ? 'warning' : 'success' ),
			wp_kses_post( $message )
		);
	}

	public function filter_add_post_types_options( $options, $plugin ) {
		if ( 'simple-revision-control' !== $plugin ) {
			return $options;
		}
		/**
		 * Dynamic description for the WP_POST_REVISIONS respect toggle:
		 * report the actual constant value from wp-config.php. When the
		 * constant is not limiting (not defined, or core's default true),
		 * the toggle is pointless — remove it entirely.
		 */
		foreach ( $options['index']['options'] as $index => $option ) {
			if ( ! isset( $option['name'] ) || 'respect_wp_post_revisions' !== $option['name'] ) {
				continue;
			}
			if ( defined( 'WP_POST_REVISIONS' ) && true !== WP_POST_REVISIONS ) {
				$constant = false === WP_POST_REVISIONS
					? __( 'false — revisions are disabled site-wide', 'simple-revision-control' )
					: sprintf(
						/* translators: %d: value of the WP_POST_REVISIONS constant */
						__( 'limited to %d revisions', 'simple-revision-control' ),
						(int) WP_POST_REVISIONS
					);
				$options['index']['options'][ $index ]['description'] = sprintf(
					/* translators: %s: current value of the WP_POST_REVISIONS constant */
					__( 'Defined in wp-config.php, currently %s. When enabled, post types in "Unlimited revisions" mode use this value instead of unlimited.', 'simple-revision-control' ),
					$constant
				);
				/**
				 * Pass the constant's nature to the admin script:
				 * a number makes the per-post-type "Mode" and "number of
				 * revisions" settings meaningless, and false disables
				 * revisions site-wide, ignoring all of them (mode, number
				 * and age). options.js disables the inputs accordingly
				 * while the toggle is on.
				 */
				if ( is_numeric( WP_POST_REVISIONS ) ) {
					$options['index']['options'][ $index ]['data'] = array(
						'limit' => (int) WP_POST_REVISIONS,
					);
				} elseif ( false === WP_POST_REVISIONS ) {
					$options['index']['options'][ $index ]['data'] = array(
						'limit' => 'false',
					);
				}
			} else {
				unset( $options['index']['options'][ $index ] );
			}
			break;
		}
		$custom_post_types = get_post_types( array( '_builtin' => false ), 'object' );
		if ( empty( $custom_post_types ) ) {
			return $options;
		}
		$opts = array();
		foreach ( $custom_post_types as $name => $post_type ) {
			if ( ! $post_type->public ) {
				continue;
			}
			$default = 'unlimited';
			if ( ! post_type_supports( $name, 'revisions' ) ) {
				$default = 'off';
			}
			/**
			 * The label is escaped once here, as plain text: the vendored
			 * options framework renders 'th' raw (see etc/options.php for
			 * the same convention), and the utilization table strips the
			 * markup back with wp_strip_all_tags() before escaping.
			 */
			$label   = esc_html( $post_type->label );
			$opts[] = array(
				'type'  => 'heading',
				'label' => $label,
			);
			$opts[] = array(
				'name'      => $name . '_mode',
				'type'      => 'radio',
				'th'        => esc_html__( 'Mode', 'simple-revision-control' ),
				'default'   => $default,
				'options'   => array(
					'unlimited' => array(
						'label' => __( 'Unlimited revisions', 'simple-revision-control' ),
					),
					'off'       => array(
						'label' => __( 'No revisions', 'simple-revision-control' ),
					),
					'custom'    => array(
						'label' => __( 'Custom number of revisions', 'simple-revision-control' ),
					),
				),
				'group'     => 'post_type_mode',
				'post_type' => $name,
			);
			$opts[] = array(
				'name'        => $name,
				'class'       => 'small-text',
				'type'        => 'number',
				'min'         => 1,
				'default'     => 3,
				'description' => $post_type->description,
				'group'       => 'post_type',
			);
			$opts[] = array(
				'name'      => $name . '_age',
				'type'      => 'select',
				'th'        => esc_html__( 'Keep revisions for', 'simple-revision-control' ),
				'default'   => 'always',
				'options'   => array(
					'always' => __( 'Forever (no age limit)', 'simple-revision-control' ),
					'7'      => __( '7 days', 'simple-revision-control' ),
					'30'     => __( '30 days', 'simple-revision-control' ),
					'90'     => __( '90 days', 'simple-revision-control' ),
					'180'    => __( '180 days', 'simple-revision-control' ),
					'365'    => __( '1 year', 'simple-revision-control' ),
				),
				'group'     => 'post_type_age',
				'post_type' => $name,
			);
		}
		if ( empty( $opts ) ) {
			return $options;
		}
		/**
		 * Append the custom post type options after the built-in ones,
		 * keeping the trailing "Info & Tools" section as the last tab.
		 * (Positional splicing — the old array_chunk(…, 5) — broke
		 * whenever the built-in layout changed, leaving a heading with
		 * an empty section.)
		 */
		$insert_at = count( $options['index']['options'] );
		foreach ( $options['index']['options'] as $index => $option ) {
			if (
				isset( $option['type'], $option['label'] )
				&& 'heading' === $option['type']
				&& esc_html__( 'Info & Tools', 'simple-revision-control' ) === $option['label']
			) {
				$insert_at = $index;
				break;
			}
		}
		$options['index']['options'] = array_merge(
			array_slice( $options['index']['options'], 0, $insert_at ),
			$opts,
			array_slice( $options['index']['options'], $insert_at )
		);
		return $options;
	}

	/**
	 * helper to build SQL query
	 *
	 * @since 2.1.0
	 *
	 * @param mixed $a Ignored value passed by array_map().
	 * @return string The SQL placeholder.
	 */
	private function filter_get_utilization_helper_array_map( $a ) {
		return '%d';
	}

	/**
	 * get utlization data
	 *
	 * @since 2.1.0
	 *
	 * @return string The utilization table HTML.
	 */
	public function filter_get_utilization() {
		$post_types = $this->options->get_options_by_group( 'post_type_mode' );
		global $wpdb;
		$print = array();
		foreach ( $post_types as $post_type ) {
			$one           = $post_type;
			$one['value']  = $this->options->get_option( $post_type['name'] );
			$one['limit']  = $this->options->get_option( $post_type['post_type'] );
			$one['extend'] = 0;
			if ( 0 === $one['value'] ) {
				$print[] = $one;
				continue;
			}
			/**
			 * get all ids
			 */
			$args         = array(
				'post_type' => $post_type['post_type'],
				'nopaging'  => true,
				'fields'    => 'ids',
			);
			$query        = new WP_Query( $args );
			$one['count'] = count( $query->posts );
			if ( 'unlimited' !== $one['value'] && 0 < $one['count'] ) {
				$sql = sprintf(
					'select count(*) from %s where post_type = %%s and post_parent in ( %s ) group by post_parent having count(*) > %%d',
					$wpdb->posts,
					implode( ', ', array_map( array( $this, 'filter_get_utilization_helper_array_map' ), $query->posts ) )
				);
				$p   = $query->posts;
				array_unshift( $p, 'revision' );
				if ( 'off' === $one['value'] ) {
					array_push( $p, 0 );
				} else {
					array_push( $p, $one['limit'] );
				}
				$query         = $wpdb->prepare( $sql, $p );
				$result        = $wpdb->get_results( $query, ARRAY_A );
				$one['extend'] = count( $result );
			}
			$print[] = $one;
		}
		/**
		 * print
		 */
		$content  = '<table class="striped widefat fixed">';
		$content .= '<thead>';
		$content .= '<tr>';
		$content .= sprintf( '<td>%s</td>', esc_html__( 'Post type name', 'simple-revision-control' ) );
		$content .= sprintf( '<td>%s</td>', esc_html__( 'Info', 'simple-revision-control' ) );
		$content .= sprintf( '<td>%s</td>', esc_html__( 'Actions', 'simple-revision-control' ) );
		$content .= '</tr>';
		$content .= '<tbody>';
		foreach ( $print as $one ) {
			$content .= '<tr>';
			$post_type_object = get_post_type_object( $one['post_type'] );
			$content .= sprintf(
				'<td>%s</td>',
				esc_html(
					$post_type_object && isset( $post_type_object->labels->name )
						? $post_type_object->labels->name
						: wp_strip_all_tags( $one['post_type'] )
				)
			);
			/**
			 * third column: info
			 */
			switch ( $one['value'] ) {
				case 'off':
					if ( 0 === $one['extend'] ) {
						$content .= sprintf(
							'<td>%s</td><td>&mdash;</td>',
							esc_html__( 'This post type does not supports revisions.', 'simple-revision-control' )
						);
					} else {
						$content .= sprintf(
							'<td>%s</td>',
							esc_html(
								sprintf(
									/* translators: %d number of entries */
									_n(
										'This post type does not supports revisions, but there is %d entry with revisions.',
										'This post type does not supports revisions, but there are %d entries with revisions.',
										$one['extend'],
										'simple-revision-control'
									),
									$one['extend']
								)
							)
						);
						$content .= sprintf(
							'<td><span class="spinner" style="float: left"></span><button class="button delete" data-posttype="%s" data-nonce="%s">%s</button></td>',
							esc_attr( $one['post_type'] ),
							esc_attr( wp_create_nonce( $one['post_type'] ) ),
							esc_html__( 'Delete revisions', 'simple-revision-control' )
						);
					}
					break;
				case 'custom':
					if ( isset( $one['extend'] ) && 0 < $one['extend'] ) {
						$content .= sprintf(
							'<td><span class="wp-ui-text-notification">%s</span></td>',
							esc_html(
								sprintf(
									 /* translators: %1$s number of revisions, %2$s number of entries */
									_n(
										'There is %2$s with more than %1$d revision.',
										'There is %2$s with more than %1$d revisions.',
										$one['limit'],
										'simple-revision-control'
									),
									$one['limit'],
									sprintf(
										/* translators: %1$s number of entries */
										_n(
											'%d entry',
											'%d entries',
											$one['extend'],
											'simple-revision-control'
										),
										$one['extend']
									)
								)
							)
						);
						$content .= sprintf(
							'<td><span class="spinner" style="float: left"></span><button class="button delete" data-posttype="%s" data-nonce="%s">%s</button></td>',
							esc_attr( $one['post_type'] ),
							esc_attr( wp_create_nonce( $one['post_type'] ) ),
							esc_html__( 'Delete revisions', 'simple-revision-control' )
						);
					} else {
						$content .= sprintf(
							'<td>%s</td><td>&mdash;</td>',
							esc_html(
								sprintf(
									/* translators: %1$s number of revisions */
									_n(
										'There is no entries with more than %1$d revision.',
										'There is no entries with more than %1$d revisions.',
										$one['limit'],
										'simple-revision-control'
									),
									$one['limit']
								)
							)
						);
					}
					break;
				case 'unlimited':
					$content .= sprintf(
						'<td>%s</td><td>&mdash;</td>',
						esc_html__( 'There is no limit for this post type.', 'simple-revision-control' )
					);
					break;
				default:
					$content .= '<td>&mdash;</td><td>&mdash;</td>';
					break;
			}
			/**
			 * close tr
			 */
			$content .= '</tr>';
		}
		$content .= '</tbody>';
		$content .= '</table>';
		return $content;
	}

	/**
	 * Change post type support, depend on settings
	 *
	 * @since 2.1.0
	 */
	public function change_post_type_revision_support() {
		$config = $this->options->get_options_by_group( 'post_type_mode' );
		foreach ( $config as $one ) {
			$value = $this->options->get_option( $one['name'] );
			if ( 'off' === $value ) {
				remove_post_type_support( $one['post_type'], 'revisions' );
			} else {
				add_post_type_support( $one['post_type'], 'revisions' );
			}
		}
	}

	/**
	 * check and update (if needed) data in DB
	 *
	 * @since 2.1.0
	 */
	public function check_db_version() {
		$db_version = intval( $this->options->get_option( 'db_version' ) );
		/**
		 * version 210
		 */
		if ( empty( $db_version ) || $this->db_version > $db_version ) {
			$config = $this->options->get_options_by_group( 'post_type_mode' );
			foreach ( $config as $one ) {
				$option_name = $this->options->get_option_name( $one['post_type'] );
				$value       = get_option( $option_name );
				/**
				 * Old "0" - unlimited
				 */
				if ( '0' === $value ) {
					$this->options->update_option( $one['name'], 'unlimited' );
					continue;
				}
				/**
				 * old "1" - rutn off versions
				 */
				if ( '1' === $value ) {
					$this->options->update_option( $one['name'], 'off' );
					continue;
				}
				$value = intval( $value );
				if ( 1 < $value ) {
					$this->options->update_option( $one['name'], 'custom' );
				}
			}
			$this->options->update_option( 'db_version', $this->db_version );
		}
	}

	/**
	 * add row action to remove unwanted revisions
	 *
	 * @since 2.1.0
	 *
	 * @param array   $actions An array of plugin action links.
	 * @param WP_Post $post    The current post.
	 * @return array Filtered actions.
	 */
	public function filter_maybe_add_post_row_actions( $actions, $post ) {
		global $wpdb;
		$mode  = $this->options->get_option( $post->post_type . '_mode' );
		$limit = $this->options->get_option( $post->post_type );
		switch ( $mode ) {
			case 'off':
			case 'custom':
				$query = sprintf(
					'select count(*) from %s where post_parent = %%d and post_type = %%s',
					$wpdb->posts
				);
				$query = $wpdb->prepare( $query, $post->ID, 'revision' );
				$count = $wpdb->get_var( $query );
				if ( $count > $limit ) {
					$nonce = wp_create_nonce( 'bulk-posts' );
					$actions[ $this->delete_revision_action_name ] = sprintf(
						'<a href="%s" aria-label="%s" class="submitdelete" data-id="%d" data-nonce="%s">%s</a>',
						esc_url(
							add_query_arg(
								array(
									'post[]'   => $post->ID,
									'action'   => $this->delete_revision_action_name,
									'_wpnonce' => $nonce,
								)
							)
						),
						esc_attr__( 'Delete revisions', 'simple-revision-control' ),
						$post->ID,
						esc_attr( $nonce ),
						esc_html__( 'Delete revisions', 'simple-revision-control' )
					);
				}
				break;
		}
		return $actions;
	}

	public function action_ajax_delete_revisions() {
		if ( ! current_user_can( $this->capability ) ) {
			wp_send_json_error();
		}
		if ( ! isset( $_POST['posttype'] ) ) {
			wp_send_json_error();
		}
		if ( ! isset( $_POST['_wpnonce'] ) ) {
			wp_send_json_error();
		}
		$post_type = isset( $_POST['posttype'] ) ? sanitize_text_field( wp_unslash( $_POST['posttype'] ) ) : '';
		if ( empty( $post_type ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), $post_type ) ) {
			wp_send_json_error();
		}
		global $wpdb;
		$mode  = $this->options->get_option( $post_type . '_mode' );
		$limit = $this->options->get_option( $post_type );
		switch ( $mode ) {
			case 'off':
				$query = sprintf(
					'select s.post_parent from %1$s s where s.post_parent in ( select p.ID from %1$s p where p.post_type = %%s ) and s.post_type = %%s group by s.post_parent having count(s.post_parent) > 0',
					$wpdb->posts
				);
				$query = $wpdb->prepare( $query, $post_type, 'revision' );

				$results = $wpdb->get_col( $query );
				if ( empty( $results ) ) {
					wp_send_json_error( esc_html__( 'Something went wrong!', 'simple-revision-control' ) );
				}
				$query     = sprintf(
					'select ID from %s where post_parent in ( %%s ) and post_type = %%%%s',
					$wpdb->posts
				);
				$query     = sprintf(
					$query,
					implode( ', ', array_map( array( $this, 'filter_get_utilization_helper_array_map' ), $results ) )
				);
				$results[] = 'revision';
				$query     = $wpdb->prepare( $query, $results );
				$results2  = $wpdb->get_col( $query );
				foreach ( $results2 as $ID ) {
					if ( apply_filters( 'iworks/simple-revision-control/delete', 'revision' === get_post_type( $ID ), $ID ) ) {
						wp_delete_post( $ID, true );
					}
				}
				break;
			case 'custom':
				$query   = sprintf(
					'select s.post_parent from %1$s s where s.post_parent in ( select p.ID from %1$s p where p.post_type = %%s ) and s.post_type = %%s group by s.post_parent having count(s.post_parent) > %%d',
					$wpdb->posts
				);
				$query   = $wpdb->prepare( $query, $post_type, 'revision', $limit );
				$results = $wpdb->get_col( $query );
				if ( empty( $results ) ) {
					wp_send_json_error( esc_html__( 'Something went wrong!', 'simple-revision-control' ) );
				}
				foreach ( $results as $parent_id ) {
					$query    = sprintf(
						'select ID from %s where post_parent = %%d and post_type = %%s order by ID desc limit 65535 offset %%d',
						$wpdb->posts
					);
					$query    = $wpdb->prepare( $query, $parent_id, 'revision', $limit );
					$results2 = $wpdb->get_col( $query );
					foreach ( $results2 as $ID ) {
						if ( apply_filters( 'iworks/simple-revision-control/delete', 'revision' === get_post_type( $ID ), $ID ) ) {
							wp_delete_post( $ID, true );
						}
					}
				}
				break;
		}
		wp_send_json_success();
	}

	/**
	 * Delete revisions when it is needed!
	 *
	 * @since 2.1.0
	 *
	 * @param string $sendback The redirect URL.
	 * @param string $doaction The current bulk action.
	 * @param array  $post_ids The post IDs the action applies to.
	 * @return string The filtered redirect URL.
	 */
	public function filter_delete_revisions( $sendback, $doaction, $post_ids ) {
		if ( $this->delete_revision_action_name !== $doaction ) {
			return $sendback;
		}
		$post_id  = $post_ids[0];
		$sendback = remove_query_arg( array( 'msg', 'post_id', 'post_ids' ), $sendback );
		/**
		 * get settings
		 */
		$post_type = get_post_type( $post_id );
		$mode      = $this->options->get_option( $post_type . '_mode' );
		$limit     = $this->options->get_option( $post_type );
		$query     = 'select ID from %s where post_parent = %%s and post_type = %%s';
		switch ( $mode ) {
			case 'unlimited':
				return $sendback;
			case 'custom':
				$query .= ' order by ID desc limit 65535 offset %%d';
				break;
		}
		if ( empty( $query ) ) {
			return $sendback;
		}
		global $wpdb;
		$query   = sprintf( $query, $wpdb->posts );
		$query   = $wpdb->prepare( $query, $post_id, 'revision', $limit );
		$results = $wpdb->get_col( $query );
		foreach ( $results as $ID ) {
			if ( apply_filters( 'iworks/simple-revision-control/delete', 'revision' === get_post_type( $ID ), $ID ) ) {
				wp_delete_post( $ID, true );
			}
		}

		return add_query_arg(
			array(
				'msg'     => 'src_delete_revisions',
				'post_id' => $post_id,
				'count'   => count( $results ),
			),
			$sendback
		);
	}

	/**
	 * show message
	 *
	 * @since 2.1.0
	 */
	public function action_maybe_show_notice_after_delete_revisions() {
		if ( ! isset( $_GET['msg'] ) ) {
			return;
		}
		if ( $this->delete_revision_action_name !== $_GET['msg'] ) {
			return;
		}
		$post_id = isset( $_GET['post_id'] ) ? absint( wp_unslash( $_GET['post_id'] ) ) : 0;
		$count   = isset( $_GET['count'] ) ? absint( wp_unslash( $_GET['count'] ) ) : 0;
		/* translators: %1$s number of deleted revisions */
		$message = __( 'All revisions of "%1$s" was successful deleted.', 'simple-revision-control' );
		if ( 0 < $count ) {
			/* translators: %1$s number of all revisions, %2$d - numnber of deleted revisions */
			$message = _n(
				'%2$d revision of "%1$s" was successful deleted',
				'%2$d revisions of "%1$s" was successful deleted',
				$count,
				'simple-revision-control'
			);
		}
		$title = esc_html__( 'Unknown', 'simple-revision-control' );
		if ( 0 < $post_id ) {
			$title = get_the_title( $post_id );
		}
		echo '<div class="notice notice-info">';
		echo wpautop(
			wp_kses_post(
				sprintf( $message, sprintf( '<strong>%s</strong>', esc_html( $title ) ), $count )
			)
		);;
		echo '</div>';
	}

	/**
	 * register plugin to iWorks Rate Helper
	 *
	 * @since 1.0.0
	 */
	public function action_init_register_iworks_rate() {
		if ( ! class_exists( 'iworks_rate' ) ) {
			include_once dirname( __DIR__ ) . '/rate/rate.php';
		}
		do_action(
			'iworks-register-plugin',
			plugin_basename( __FILE__ ),
			__( 'Simple Revision Control', 'simple-revision-control' ),
			'simple-revision-control'
		);
	}
}


<?php
/**
 * Plugin Name: Agent Post Text
 * Description: Deprecated: use Waygate 1.6.0+, which provides waygate/update-post-text. Registers the agent/update-post-text ability, a dry-run-first find/replace on the visible text of a post, for AI agents.
 * Version:     0.2.0
 * Requires at least: 6.9
 * Requires PHP:      8.0
 * Author:      Imagewize
 * Author URI:  https://github.com/imagewize
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/old-licenses/gpl-2.0.html
 *
 * @package agent-post-text
 */

namespace Imagewize\Agent_Post_Text;

/**
 * Register the ability category.
 */
function register_category() {
	if ( ! function_exists( 'wp_register_ability_category' ) ) {
		return;
	}

	wp_register_ability_category(
		'agent-content',
		array(
			'label'       => __( 'Agent content', 'agent-post-text' ),
			'description' => __( 'Safe, human-reviewed text edits for AI agents.', 'agent-post-text' ),
		)
	);
}
add_action( 'wp_abilities_api_categories_init', __NAMESPACE__ . '\register_category' );

/**
 * Register the update-post-text ability.
 */
function register_ability() {
	if ( ! function_exists( 'wp_register_ability' ) ) {
		return;
	}

	wp_register_ability(
		'agent/update-post-text',
		array(
			'category'     => 'agent-content',
			'label'        => __( 'Update post text', 'agent-post-text' ),
			'description'  => __( 'Find/replace visible text in a post. Dry run by default; refuses published posts unless explicitly allowed.', 'agent-post-text' ),
			'input_schema' => array(
				'type'     => 'object',
				'required' => array( 'post_id', 'replacements' ),
				'properties' => array(
					'post_id' => array(
						'type'        => 'integer',
						'description' => __( 'ID of the post to edit.', 'agent-post-text' ),
					),
					'replacements' => array(
						'type'  => 'array',
						'items' => array(
							'type'     => 'object',
							'required' => array( 'find', 'replace' ),
							'properties' => array(
								'find' => array(
									'type'        => 'string',
									'description' => __( 'Exact text run to find. Must match exactly once.', 'agent-post-text' ),
								),
								'replace' => array(
									'type'        => 'string',
									'description' => __( 'Replacement text. Plain text; markup is not allowed.', 'agent-post-text' ),
								),
							),
						),
					),
					'apply' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => __( 'False (default) returns a preview. True writes the change.', 'agent-post-text' ),
					),
					'allow_published' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => __( 'Permit applying to a published post. Dry runs are always allowed.', 'agent-post-text' ),
					),
				),
			),
			'output_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'applied' => array( 'type' => 'boolean' ),
					'post_id' => array( 'type' => 'integer' ),
					'status'  => array( 'type' => 'string' ),
					'changes' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'before' => array( 'type' => 'string' ),
								'after'  => array( 'type' => 'string' ),
							),
						),
					),
				),
			),
			'execute_callback'    => __NAMESPACE__ . '\update_post_text',
			'permission_callback' => static function () {
				return current_user_can( 'edit_posts' );
			},
			'meta' => array(
				'show_in_rest' => true,
				'annotations'  => array(
					'readonly'     => false,
					'destructive'  => false,
					'idempotent'   => true,
					'instructions' => __( 'Dry run first (apply false), review the returned changes, then call again with apply true.', 'agent-post-text' ),
				),
			),
		)
	);
}
add_action( 'wp_abilities_api_init', __NAMESPACE__ . '\register_ability' );

/**
 * Execute agent/update-post-text.
 *
 * Only text runs between tags are edited. Block comments, tags and attributes
 * are never touched, so the block markup keeps validating. Content is matched
 * and replaced unslashed, and re-slashed before it is saved.
 *
 * @param array $input Ability input.
 * @return array|\WP_Error Ability result.
 */
function update_post_text( array $input ) {
	$post_id = isset( $input['post_id'] ) ? (int) $input['post_id'] : 0;
	$post    = $post_id ? get_post( $post_id ) : null;

	if ( ! $post ) {
		return new \WP_Error( 'agent_post_text_not_found', __( 'Post not found.', 'agent-post-text' ), array( 'status' => 404 ) );
	}

	if ( ! current_user_can( 'edit_post', $post->ID ) ) {
		return new \WP_Error( 'agent_post_text_forbidden', __( 'You are not allowed to edit this post.', 'agent-post-text' ), array( 'status' => 403 ) );
	}

	$replacements = isset( $input['replacements'] ) && is_array( $input['replacements'] ) ? $input['replacements'] : array();
	if ( array() === $replacements ) {
		return new \WP_Error( 'agent_post_text_no_replacements', __( 'No replacements given.', 'agent-post-text' ), array( 'status' => 400 ) );
	}

	$apply = ! empty( $input['apply'] );
	if ( $apply && 'publish' === $post->post_status && empty( $input['allow_published'] ) ) {
		return new \WP_Error(
			'agent_post_text_published',
			__( 'Post is published; set allow_published to true to apply.', 'agent-post-text' ),
			array( 'status' => 400 )
		);
	}

	// WordPress stores slashed content; match and replace the unslashed text.
	$content = wp_unslash( $post->post_content );

	// Split into delimiters (block comments, tags) and text runs; only text runs are edited.
	$parts = preg_split( '#(<!--.*?-->|<[^>]+>)#s', $content, -1, PREG_SPLIT_DELIM_CAPTURE );

	if ( ! is_array( $parts ) ) {
		return new \WP_Error( 'agent_post_text_split_failed', __( 'Could not split the post content.', 'agent-post-text' ), array( 'status' => 500 ) );
	}

	$changes = array();

	foreach ( $replacements as $replacement ) {
		$find    = isset( $replacement['find'] ) ? (string) $replacement['find'] : '';
		$replace = isset( $replacement['replace'] ) ? (string) $replacement['replace'] : '';

		if ( '' === $find ) {
			return new \WP_Error( 'agent_post_text_empty_find', __( 'A find string is empty.', 'agent-post-text' ), array( 'status' => 400 ) );
		}

		$hits  = array();
		$count = 0;

		foreach ( $parts as $i => $part ) {
			if ( '' === $part || '<' === $part[0] ) {
				continue; // Block comments, tags and attributes are never touched.
			}

			$found = substr_count( $part, $find );

			if ( $found > 0 ) {
				$hits[] = $i;
				$count += $found;
			}
		}

		if ( 1 !== $count ) {
			return new \WP_Error(
				'agent_post_text_ambiguous',
				sprintf(
					/* translators: 1: find string, 2: number of matches. */
					__( 'Find "%1$s" matched %2$d times; exactly 1 match is required.', 'agent-post-text' ),
					$find,
					$count
				),
			array( 'status' => 400 )
			);
		}

		$parts[ $hits[0] ] = str_replace( $find, $replace, $parts[ $hits[0] ] );
		$changes[]         = array(
			'before' => $find,
			'after'  => $replace,
		);
	}

	$new_content = implode( '', $parts );

	if ( $apply ) {
		$result = wp_update_post(
			array(
				'ID'           => $post->ID,
				'post_content' => wp_slash( $new_content ),
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}
	}

	$response = array(
		'applied' => $apply,
		'post_id' => $post->ID,
		'status'  => $post->post_status,
		'changes' => $changes,
	);

	if ( $apply ) {
		$response['revisions_enabled'] = wp_revisions_enabled( $post );
	}

	return $response;
}

/**
 * Tell administrators this plugin is replaced by Waygate.
 *
 * Waygate 1.6.0 added waygate/update-post-text, which uses the same whole-text-run rules as
 * Waygate's page editing, sanitizes replacements and only edits pages and posts. This plugin
 * keeps working until it is deactivated.
 */
function deprecation_notice() {
	if ( ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	$has_waygate = function_exists( 'wp_get_ability' ) && null !== wp_get_ability( 'waygate/update-post-text' );

	$message = $has_waygate
		? __( 'Agent Post Text is deprecated. Waygate now provides the same edit as waygate/update-post-text; point your agents at it and deactivate this plugin.', 'agent-post-text' )
		: __( 'Agent Post Text is deprecated. Install or update Waygate (1.6.0 or later) for waygate/update-post-text, then deactivate this plugin.', 'agent-post-text' );

	printf(
		'<div class="notice notice-warning"><p>%s</p></div>',
		esc_html( $message )
	);
}
add_action( 'admin_notices', __NAMESPACE__ . '\deprecation_notice' );

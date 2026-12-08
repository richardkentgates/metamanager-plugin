<?php
/**
 * MM_Page_Generator — generates and stores page content for schema page templates.
 *
 * About and Contact pages are generated from the business profile.
 * Calendar page is generated from Event posts.
 * Content is stored in post_content so WordPress renders it without runtime interception.
 *
 * @package Metamanager
 */

defined( 'ABSPATH' ) || exit;

class MM_Page_Generator {

	/** Guard flag to prevent save_meta recursion during page regeneration. */
	private static bool $regenerating = false;

	/** Check if page generator is currently regenerating (for save_meta guard). */
	public static function is_regenerating(): bool {
		return self::$regenerating;
	}

	/**
	 * Register hooks.
	 */
	public static function init(): void {
		// Auto-regenerate when business profile is saved.
		add_action( 'mm_business_profile_saved', [ __CLASS__, 'regenerate_about_and_contact' ] );

		// Auto-regenerate Calendar when events are created, updated, or deleted.
		add_action( 'save_post_mm_event', [ __CLASS__, 'regenerate_calendar' ] );
		add_action( 'before_delete_post', [ __CLASS__, 'on_before_delete_post' ] );
		add_action( 'transition_post_status', [ __CLASS__, 'on_transition_post_status' ], 10, 3 );

		// Admin AJAX for manual regeneration.
		add_action( 'wp_ajax_mm_regenerate_page', [ __CLASS__, 'ajax_regenerate' ] );
	}

	// -------------------------------------------------------------------------
	// Public regeneration methods
	// -------------------------------------------------------------------------

	/**
	 * Regenerate both About and Contact pages.
	 */
	public static function regenerate_about_and_contact(): void {
		self::regenerate_page( 'mm-about' );
		self::regenerate_page( 'mm-contact' );
	}

	/**
	 * Regenerate the Calendar page.
	 */
	public static function regenerate_calendar(): void {
		self::regenerate_page( 'mm-calendar' );
	}

	/**
	 * Create the auto-pages that are missing, never duplicating an existing one.
	 *
	 * A page already owning the slug or path (any status except trash) counts
	 * as existing and is left untouched — its content and template are not
	 * modified. A trashed page frees the slot, so a removed page is
	 * regenerated on the next activation, plugin update, or admin action.
	 *
	 * @param string|null $template Single template slug (mm-about, mm-contact,
	 *                              mm-calendar) or null for all three.
	 * @return array<string,int> Map of template slug => page ID (created or found).
	 */
	public static function ensure_pages( ?string $template = null ): array {
		$auto_pages = [
			'mm-about'    => [ 'title' => 'About Us',  'slug' => 'about' ],
			'mm-contact'  => [ 'title' => 'Contact',   'slug' => 'contact' ],
			'mm-calendar' => [ 'title' => 'Calendar',  'slug' => 'calendar' ],
		];
		if ( null !== $template ) {
			if ( ! isset( $auto_pages[ $template ] ) ) {
				return [];
			}
			$auto_pages = [ $template => $auto_pages[ $template ] ];
		}

		$result = [];
		foreach ( $auto_pages as $tpl => $cfg ) {
			$existing = get_posts( [
				'post_type'   => 'page',
				'meta_key'    => '_wp_page_template',
				'meta_value'  => $tpl,
				'numberposts' => 1,
				'post_status' => 'publish',
			] );
			if ( ! empty( $existing ) ) {
				$result[ $tpl ] = (int) $existing[0]->ID;
				continue;
			}
			$existing_slug = get_posts( [
				'post_type'   => 'page',
				'name'        => $cfg['slug'],
				'post_status' => 'any',
				'numberposts' => 1,
			] );
			if ( ! empty( $existing_slug ) ) {
				$result[ $tpl ] = (int) $existing_slug[0]->ID;
				continue;
			}
			if ( $page_by_path = get_page_by_path( $cfg['slug'], OBJECT, 'page' ) ) {
				$result[ $tpl ] = (int) $page_by_path->ID;
				continue;
			}
			$page_id = wp_insert_post( [
				'post_type'    => 'page',
				'post_title'   => $cfg['title'],
				'post_name'    => $cfg['slug'],
				'post_content' => '',
				'post_status'  => 'publish',
			] );
			if ( is_int( $page_id ) && $page_id > 0 ) {
				update_post_meta( $page_id, '_wp_page_template', $tpl );
				$result[ $tpl ] = $page_id;
			}
		}
		return $result;
	}

	/**
	 * Regenerate a specific page by template slug.
	 */
	public static function regenerate_page( string $template ): void {
		$page_id = self::find_page_by_template( $template );
		if ( ! $page_id ) {
			return;
		}

		// Templates render dynamically from settings (page-mm-contact.php etc.).
		// post_content is never displayed — writing it is dead weight (rule 18:
		// no wasted work that creates false confidence).
		// Only noindex needs updating on regeneration.

		// Apply noindex if the templates setting says so.
		$settings = MM_Site_Settings::get_instance();
		$noindex_map = [
			'mm-about'    => 'templates.noindex_about',
			'mm-contact'  => 'templates.noindex_contact',
			'mm-calendar' => 'templates.noindex_calendar',
		];
		if ( isset( $noindex_map[ $template ] ) ) {
			$noindex = (bool) $settings->get( $noindex_map[ $template ], false );
			$fields = get_post_meta( $page_id, 'mm_schema_fields', true );
			if ( ! is_array( $fields ) ) {
				$fields = [];
			}
			if ( $noindex ) {
				$fields['noindex'] = true;
			} else {
				unset( $fields['noindex'] );
			}
			update_post_meta( $page_id, 'mm_schema_fields', $fields );
		}
	}

	// -------------------------------------------------------------------------
	// Content generation
	// -------------------------------------------------------------------------

	// -------------------------------------------------------------------------
	// Page lookup
	// -------------------------------------------------------------------------

	/**
	 * Find a page by its template slug.
	 *
	 * @param string $template Template slug (mm-about, mm-contact, mm-calendar).
	 * @return int|null Page ID, or null if not found.
	 */
	public static function find_page_by_template( string $template ): ?int {
		$pages = get_posts( [
			'post_type'   => 'page',
			'meta_key'    => '_wp_page_template',
			'meta_value'  => $template,
			'numberposts' => 1,
			'post_status' => 'publish',
		] );

		return ! empty( $pages ) ? $pages[0]->ID : null;
	}

	// -------------------------------------------------------------------------
	// Event hooks
	// -------------------------------------------------------------------------

	/**
	 * Handle before_delete_post for events.
	 */
	public static function on_before_delete_post( int $post_id ): void {
		if ( 'mm_event' === get_post_type( $post_id ) ) {
			// Defer regeneration to after the delete completes.
			add_action( 'deleted_post', [ __CLASS__, 'deferred_calendar_regenerate' ] );
		}
	}

	/**
	 * Deferred Calendar regeneration after event deletion.
	 */
	public static function deferred_calendar_regenerate(): void {
		remove_action( 'deleted_post', [ __CLASS__, 'deferred_calendar_regenerate' ] );
		self::regenerate_calendar();
	}

	/**
	 * Handle transition_post_status for events (trashing/untrashing).
	 */
	public static function on_transition_post_status( string $new_status, string $old_status, \WP_Post $post ): void {
		if ( 'mm_event' !== $post->post_type ) {
			return;
		}
		if ( $new_status === $old_status ) {
			return;
		}
		// Only regenerate if status actually changed (publish → draft, etc.).
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			self::regenerate_calendar();
		}
	}

	// -------------------------------------------------------------------------
	// AJAX handler
	// -------------------------------------------------------------------------

	/**
	 * Handle manual page regeneration from admin.
	 */
	public static function ajax_regenerate(): void {
		check_ajax_referer( 'mm_regenerate_page', 'nonce' );

		if ( ! current_user_can( 'edit_pages' ) ) {
			wp_send_json_error( [ 'message' => 'Insufficient permissions.' ] );
		}

		$template = sanitize_text_field( wp_unslash( $_POST['template'] ?? '' ) );
		if ( ! isset( MM_Schema_Post_Types::TEMPLATES[ $template ] ) ) {
			wp_send_json_error( [ 'message' => 'Invalid template.' ] );
		}

		$pages = self::ensure_pages( $template );
		if ( empty( $pages[ $template ] ) ) {
			wp_send_json_error( [ 'message' => 'Page could not be created.' ] );
		}
		$page_id = $pages[ $template ];

		$has_template = get_post_meta( $page_id, '_wp_page_template', true ) === $template;
		if ( $has_template ) {
			self::regenerate_page( $template );
			wp_send_json_success( [
				'message' => 'Page content regenerated.',
				'edit_url' => get_edit_post_link( $page_id, 'raw' ),
				'view_url' => get_permalink( $page_id ),
			] );
		}

		wp_send_json_success( [
			'message' => 'A page already owns this slug and was left untouched. Assign the "' . $template . '" template to it to enable regeneration.',
			'edit_url' => get_edit_post_link( $page_id, 'raw' ),
			'view_url' => get_permalink( $page_id ),
		] );
	}
}

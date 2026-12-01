<?php
/**
 * Admin AJAX handlers.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Handles the scan and fix actions from the report screen. Every handler
 * verifies the nonce and the caller's capability (the report capability from
 * Settings: manage_options, or edit_others_posts when editors may use the
 * report; Create redirect always needs manage_options, since it changes the
 * site's routing); content-mutating actions additionally require edit rights
 * on the specific post.
 */
class Ajax {

	/**
	 * Nonce action shared with the admin screen.
	 */
	const NONCE = 'dragonbrokenlinks_admin';

	/**
	 * Register handlers.
	 */
	public function init_hooks(): void {
		add_action( 'wp_ajax_dragonbrokenlinks_scan_tick', array( $this, 'scan_tick' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_recheck', array( $this, 'recheck' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_edit', array( $this, 'edit' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_remove', array( $this, 'remove' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_dismiss', array( $this, 'dismiss' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_restore', array( $this, 'restore' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_create_redirect', array( $this, 'create_redirect' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_use_final_url', array( $this, 'use_final_url' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_report_list', array( $this, 'report_list' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_report_detail', array( $this, 'report_detail' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_undo', array( $this, 'undo' ) );
	}

	/**
	 * A success payload with where the address stands now, every view's
	 * count, and the undo token for a content change (or '').
	 *
	 * @param array<string,mixed> $data   Response fields.
	 * @param int                 $url_id URL acted on.
	 * @param string              $undo   Undo token.
	 * @return array<string,mixed>
	 */
	private static function with_after( array $data, int $url_id, string $undo = '' ): array {
		return $data + array(
			'after'  => Report_Data::after( $url_id ),
			'counts' => Report_Data::counts(),
			'undo'   => $undo,
		);
	}

	/**
	 * A fix's success message, saying so when the fix cannot be undone from
	 * the report (the post is very large, or the undo record could not be
	 * stored): the change itself is written either way.
	 *
	 * @param string $message Success message.
	 * @param string $undo    Undo token ('' when there is none).
	 * @return string
	 */
	private static function undo_note( string $message, string $undo ): string {
		return '' === $undo ? $message . ' ' . __( 'Undo is not available for this change.', 'dragon-broken-links' ) : $message;
	}

	/**
	 * Where a brought-back link went: "Back in Broken."
	 *
	 * @param array<string,mixed> $row URL row after Bring it back.
	 * @return string
	 */
	private static function back_in( array $row ): string {
		$state = Report_Data::state_key( $row );
		if ( in_array( $state, array( 'broken', 'review', 'suspected', 'redirected' ), true ) ) {
			return sprintf(
				/* translators: %s: report view name, e.g. Broken or Needs review. */
				__( 'Back in %s.', 'dragon-broken-links' ),
				Labels::state_label( $state )
			);
		}
		return __( 'Link brought back. It is checked again in the background.', 'dragon-broken-links' );
	}

	/**
	 * A post's content as stored, or '' when there is no such post.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private static function post_content( int $post_id ): string {
		$post = get_post( $post_id );
		return $post instanceof \WP_Post ? (string) $post->post_content : '';
	}

	/**
	 * The report list: every view's count and one page of addresses.
	 */
	public function report_list(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Settings::report_capability() ) ) {
			$this->deny();
		}

		$args = array(
			'view' => isset( $_POST['view'] ) ? sanitize_key( wp_unslash( $_POST['view'] ) ) : '',
			'q'    => isset( $_POST['q'] ) ? sanitize_text_field( wp_unslash( $_POST['q'] ) ) : '',
			'type' => isset( $_POST['type'] ) ? sanitize_key( wp_unslash( $_POST['type'] ) ) : '',
			'sort' => isset( $_POST['sort'] ) ? sanitize_key( wp_unslash( $_POST['sort'] ) ) : '',
			'dir'  => isset( $_POST['dir'] ) ? sanitize_key( wp_unslash( $_POST['dir'] ) ) : '',
			'page' => isset( $_POST['page'] ) ? absint( wp_unslash( $_POST['page'] ) ) : 1,
		);

		wp_send_json_success( Report_Data::list_payload( $args ) );
	}

	/**
	 * One address with every place it appears.
	 */
	public function report_detail(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Settings::report_capability() ) ) {
			$this->deny();
		}

		$url_id = isset( $_POST['url_id'] ) ? absint( wp_unslash( $_POST['url_id'] ) ) : 0;
		$detail = Report_Data::detail_payload( $url_id );
		if ( null === $detail ) {
			wp_send_json_error( array( 'message' => __( 'This link is no longer in any post, so it has left the report.', 'dragon-broken-links' ) ), 404 );
		}

		wp_send_json_success( $detail );
	}

	/**
	 * Undo a change made from the report, while the post still holds exactly
	 * what the change wrote.
	 */
	public function undo(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Settings::report_capability() ) ) {
			$this->deny();
		}

		$token  = isset( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		$store  = new Url_Store();
		$result = Undo::apply( $token, $store, new Fixer() );
		if ( ! $result['ok'] ) {
			wp_send_json_error( array( 'message' => $result['message'] ) );
		}

		wp_send_json_success( self::with_after( array( 'message' => $result['message'] ), (int) $result['url_id'] ) );
	}

	/**
	 * Refuse the request with a 403 JSON error and stop.
	 */
	private function deny(): void {
		wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dragon-broken-links' ) ), 403 );
	}

	/**
	 * Run one scan tick and return progress.
	 */
	public function scan_tick(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Settings::report_capability() ) ) {
			$this->deny();
		}

		$scanner = new Scanner();
		if ( isset( $_POST['start'] ) && ! empty( sanitize_text_field( wp_unslash( $_POST['start'] ) ) ) ) {
			$scanner->begin();
		}

		// Stay well inside the PHP time limit: one tick is one admin-ajax request.
		$limit    = (int) ini_get( 'max_execution_time' );
		$budget   = $limit > 0 ? min( 20, max( 5, $limit - 8 ) ) : 20;
		$progress = $scanner->tick( 'manual', microtime( true ) + $budget );

		$progress['message'] = self::progress_message( (array) $progress );

		wp_send_json_success( $progress );
	}

	/**
	 * Human progress line for a scan tick.
	 *
	 * @param array<string,mixed> $progress Progress snapshot from Scanner::tick().
	 * @return string
	 */
	public static function progress_message( array $progress ): string {
		$scanned = (int) ( $progress['posts_scanned'] ?? 0 );
		$total   = (int) ( $progress['posts_total'] ?? 0 );
		if ( $scanned < $total ) {
			return sprintf(
				/* translators: 1: posts read so far, 2: total posts. */
				_n( 'Reading post %1$s of %2$s…', 'Reading posts %1$s of %2$s…', $total, 'dragon-broken-links' ),
				number_format_i18n( $scanned ),
				number_format_i18n( $total )
			);
		}
		$due = (int) ( $progress['due'] ?? 0 );
		return sprintf(
			/* translators: %s: number of links still to check. */
			_n( 'Checking links - %s remaining…', 'Checking links - %s remaining…', $due, 'dragon-broken-links' ),
			number_format_i18n( $due )
		);
	}

	/**
	 * Re-check a single URL now.
	 */
	public function recheck(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Settings::report_capability() ) ) {
			$this->deny();
		}

		$url_id = isset( $_POST['url_id'] ) ? absint( wp_unslash( $_POST['url_id'] ) ) : 0;
		$store  = new Url_Store();
		$row    = $store->get_url( $url_id );
		if ( null === $row ) {
			wp_send_json_error( array( 'message' => __( 'Link not found.', 'dragon-broken-links' ) ), 404 );
		}

		( new Checker( $store ) )->check_url_row( $row );
		$after = $store->get_url( $url_id );

		wp_send_json_success(
			self::with_after(
				array(
					'state'       => is_array( $after ) ? $after['state'] : '',
					'http_status' => is_array( $after ) ? $after['http_status'] : null,
					'reason'      => is_array( $after ) ? $after['reason'] : null,
					'message'     => __( 'Link re-checked.', 'dragon-broken-links' ),
					'note'        => is_array( $after ) ? Report_Data::new_address_note( $after ) : '',
				),
				$url_id
			)
		);
	}

	/**
	 * Edit (replace) a link URL in its post.
	 */
	public function edit(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Settings::report_capability() ) ) {
			$this->deny();
		}

		$occurrence_id = isset( $_POST['occurrence_id'] ) ? absint( wp_unslash( $_POST['occurrence_id'] ) ) : 0;
		$new_url       = isset( $_POST['new_url'] ) && is_string( $_POST['new_url'] ) ? esc_url_raw( wp_unslash( $_POST['new_url'] ), array( 'http', 'https' ) ) : '';

		// esc_url_raw keeps single quotes; a URL written into a single-quoted href
		// could otherwise break out of the attribute. Percent-encode it.
		$new_url = str_replace( array( "'", '"' ), array( '%27', '%22' ), $new_url );

		if ( '' === $new_url ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid http or https URL.', 'dragon-broken-links' ) ), 400 );
		}

		$occurrence = ( new Url_Store() )->get_occurrence( $occurrence_id );
		if ( null === $occurrence ) {
			wp_send_json_error( array( 'message' => __( 'Link not found.', 'dragon-broken-links' ) ), 404 );
		}

		$post_id = (int) $occurrence['post_id'];
		if ( ! current_user_can( 'edit_post', $post_id ) || ( Site_Sources::is_theme_type( self::post_type( $post_id ) ) && ! current_user_can( 'edit_theme_options' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit that post.', 'dragon-broken-links' ) ), 403 );
		}
		$this->send_menu_error( $post_id );

		$before  = self::post_content( $post_id );
		$url_row = ( new Url_Store() )->get_url( (int) $occurrence['url_id'] );
		$fixer   = new Fixer();
		$ok      = $fixer->replace_url( $post_id, (string) $occurrence['raw_url'], $new_url );
		if ( ! $ok ) {
			$this->send_builder_error( $fixer, $post_id );
			$this->send_pattern_error( $fixer, $post_id, (string) $occurrence['raw_url'] );
			$this->send_elsewhere_error( $fixer, $post_id, (string) $occurrence['raw_url'] );
			wp_send_json_error( array( 'message' => __( 'Nothing was changed - the link may already have been edited in the post.', 'dragon-broken-links' ) ) );
		}

		$undo = Undo::record( $post_id, $before, $url_row ?? array() );
		wp_send_json_success(
			self::with_after(
				array(
					'message'   => self::undo_note( __( 'Link updated.', 'dragon-broken-links' ), $undo ),
					'new_check' => self::check_new_address( $new_url ),
				),
				(int) $occurrence['url_id'],
				$undo
			)
		);
	}

	/**
	 * Check the address a fix just wrote, so a mistyped one shows at once
	 * instead of after the next scan. An address on this site is checked now
	 * (in the database; only a Media Library file served from another host
	 * is requested); an outside address that was never
	 * checked is left for the screen to re-check straight after the save, so
	 * a slow site does not hold up the save itself.
	 *
	 * @param string $new_url The address written into the post.
	 * @return array{url_id:int,note:string,pending:bool,works:bool}
	 */
	private static function check_new_address( string $new_url ): array {
		$none       = array(
			'url_id'  => 0,
			'note'    => '',
			'pending' => false,
			'works'   => false,
		);
		$normalized = Url_Tools::normalize( $new_url, home_url() );
		$store      = new Url_Store();
		$url_id     = null === $normalized ? 0 : $store->id_for_url( $normalized );
		$row        = $url_id > 0 ? $store->get_url( $url_id ) : null;
		if ( null === $row || in_array( (string) $row['state'], array( 'dismissed', 'excluded' ), true ) ) {
			return $none;
		}

		$internal = in_array( (string) $row['link_type'], array( 'internal', 'image_internal' ), true );
		if ( $internal ) {
			( new Checker( $store ) )->check_url_row( $row );
			$row = $store->get_url( $url_id );
		} elseif ( empty( $row['last_checked_at'] ) ) {
			return array(
				'url_id'  => $url_id,
				'note'    => '',
				'pending' => true,
				'works'   => false,
			);
		}

		return array(
			'url_id'  => $url_id,
			'note'    => null === $row ? '' : Report_Data::new_address_note( $row ),
			'pending' => false,
			'works'   => null !== $row && 'ok' === (string) $row['state'],
		);
	}

	/**
	 * Point a link that permanently redirects at its final address, through
	 * the same block-aware edit as a typed fix. The final address is read from
	 * the store, never from the request, and only while the link is still
	 * listed under Redirected.
	 */
	public function use_final_url(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Settings::report_capability() ) ) {
			$this->deny();
		}

		$occurrence_id = isset( $_POST['occurrence_id'] ) ? absint( wp_unslash( $_POST['occurrence_id'] ) ) : 0;
		$store         = new Url_Store();
		$occurrence    = $store->get_occurrence( $occurrence_id );
		if ( null === $occurrence ) {
			wp_send_json_error( array( 'message' => __( 'Link not found.', 'dragon-broken-links' ) ), 404 );
		}

		$row = $store->get_url( (int) $occurrence['url_id'] );
		if ( null === $row || 'ok' !== (string) $row['state'] || 1 !== (int) ( $row['moved_permanently'] ?? 0 ) || ! in_array( (string) $row['link_type'], array( 'external', 'image_external' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'This link is no longer listed as permanently redirected, so nothing was changed. Reload the report to see its current state.', 'dragon-broken-links' ) ) );
		}

		$raw    = (string) $occurrence['raw_url'];
		$target = Url_Tools::final_target( $raw, (string) $row['final_url'] );
		if ( ! Url_Tools::is_writable_url( $target ) ) {
			wp_send_json_error( array( 'message' => __( 'The address this link redirects to contains characters that cannot be written into a link safely, so nothing was changed. Type the new address yourself instead.', 'dragon-broken-links' ) ) );
		}

		$post_id = (int) $occurrence['post_id'];
		if ( ! current_user_can( 'edit_post', $post_id ) || ( Site_Sources::is_theme_type( self::post_type( $post_id ) ) && ! current_user_can( 'edit_theme_options' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit that post.', 'dragon-broken-links' ) ), 403 );
		}
		$this->send_menu_error( $post_id );

		$before = self::post_content( $post_id );
		$fixer  = new Fixer();
		if ( ! $fixer->replace_url( $post_id, $raw, $target ) ) {
			$this->send_builder_error( $fixer, $post_id );
			$this->send_pattern_error( $fixer, $post_id, $raw );
			$this->send_elsewhere_error( $fixer, $post_id, $raw );
			wp_send_json_error( array( 'message' => __( 'Nothing was changed - the link may already have been edited in the post.', 'dragon-broken-links' ) ) );
		}

		$undo = Undo::record( $post_id, $before, $row );
		wp_send_json_success( self::with_after( array( 'message' => self::undo_note( __( 'Link updated to its final address.', 'dragon-broken-links' ), $undo ) ), (int) $occurrence['url_id'], $undo ) );
	}

	/**
	 * Remove (unlink) a link in its post.
	 */
	public function remove(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Settings::report_capability() ) ) {
			$this->deny();
		}

		$occurrence_id = isset( $_POST['occurrence_id'] ) ? absint( wp_unslash( $_POST['occurrence_id'] ) ) : 0;
		$occurrence    = ( new Url_Store() )->get_occurrence( $occurrence_id );
		if ( null === $occurrence ) {
			wp_send_json_error( array( 'message' => __( 'Link not found.', 'dragon-broken-links' ) ), 404 );
		}

		$post_id = (int) $occurrence['post_id'];
		if ( ! current_user_can( 'edit_post', $post_id ) || ( Site_Sources::is_theme_type( self::post_type( $post_id ) ) && ! current_user_can( 'edit_theme_options' ) ) ) {
			wp_send_json_error( array( 'message' => __( 'You cannot edit that post.', 'dragon-broken-links' ) ), 403 );
		}
		$this->send_menu_error( $post_id );

		$before  = self::post_content( $post_id );
		$url_row = ( new Url_Store() )->get_url( (int) $occurrence['url_id'] );
		$fixer   = new Fixer();
		$ok      = $fixer->remove_link( $post_id, (string) $occurrence['raw_url'] );
		if ( ! $ok ) {
			$this->send_builder_error( $fixer, $post_id );
			$this->send_attribute_link_error( $fixer, $post_id, (string) $occurrence['raw_url'] );
			$this->send_pattern_error( $fixer, $post_id, (string) $occurrence['raw_url'] );
			$this->send_elsewhere_error( $fixer, $post_id, (string) $occurrence['raw_url'] );
			wp_send_json_error( array( 'message' => __( 'Nothing was changed - the link may already have been removed from the post.', 'dragon-broken-links' ) ) );
		}

		$undo    = Undo::record( $post_id, $before, $url_row ?? array() );
		$removed = $fixer->last_removed();
		if ( $removed['embeds'] > 0 && $removed['links'] > 0 ) {
			$message = __( 'Embed taken out of the post and link removed.', 'dragon-broken-links' );
		} elseif ( $removed['embeds'] > 0 ) {
			$message = __( 'Embed taken out of the post.', 'dragon-broken-links' );
		} else {
			$message = __( 'Link removed.', 'dragon-broken-links' );
		}
		wp_send_json_success( self::with_after( array( 'message' => self::undo_note( $message, $undo ) ), (int) $occurrence['url_id'], $undo ) );
	}

	/**
	 * A post's type, or '' when there is no such post.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private static function post_type( int $post_id ): string {
		$post = get_post( $post_id );
		return $post instanceof \WP_Post ? (string) $post->post_type : '';
	}

	/**
	 * A link in a classic menu is changed in the menu itself: say so, with
	 * the menu's address for those who may edit menus. Returns without
	 * sending for any other post.
	 *
	 * @param int $post_id Post the link was found in.
	 */
	private function send_menu_error( int $post_id ): void {
		if ( Site_Sources::MENU_ITEM !== self::post_type( $post_id ) ) {
			return;
		}
		$data = array(
			'message' => __( 'This link is in a navigation menu, so it is changed under Appearance > Menus, not from here.', 'dragon-broken-links' ),
		);
		$menu = Site_Sources::menu_of_item( $post_id );
		if ( null !== $menu && current_user_can( 'edit_theme_options' ) ) {
			$data['edit_url'] = Site_Sources::menu_edit_url( (int) $menu->term_id );
			$data['open']     = 'menu';
		}
		wp_send_json_error( $data );
	}

	/**
	 * A navigation link or social icon is the link itself, so it cannot be
	 * unlinked while keeping its text: say so. Returns without sending for
	 * any other link.
	 *
	 * @param Fixer  $fixer   Fixer.
	 * @param int    $post_id Post the link was found in.
	 * @param string $raw_url The link as recorded.
	 */
	private function send_attribute_link_error( Fixer $fixer, int $post_id, string $raw_url ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! $fixer->is_block_attribute_link( (string) $post->post_content, $raw_url ) ) {
			return;
		}
		$data = array(
			'message' => __( 'This is a navigation link or social icon, which is the link itself, so it cannot be removed while keeping its text. Change its address instead, or remove the item in the editor.', 'dragon-broken-links' ),
		);
		$edit = get_edit_post_link( $post_id, 'raw' );
		if ( is_string( $edit ) && '' !== $edit ) {
			$data['edit_url'] = $edit;
			$data['open']     = 'post';
		}
		wp_send_json_error( $data );
	}

	/**
	 * When a fix was refused because a page builder renders the post from its
	 * own copy of the content, say so and point to the builder. Returns
	 * without sending for ordinary posts.
	 *
	 * @param Fixer $fixer   Fixer.
	 * @param int   $post_id Post the link was found in.
	 */
	private function send_builder_error( Fixer $fixer, int $post_id ): void {
		$builder = $fixer->page_builder( $post_id );
		if ( '' === $builder ) {
			return;
		}

		$data     = array(
			'message' => sprintf(
				/* translators: %1$s, %2$s: page builder name, e.g. Elementor. */
				__( 'This page is built with %1$s, which keeps its own copy of the content, so the link cannot be changed from here. Edit it in %2$s; the report updates on the next scan.', 'dragon-broken-links' ),
				$builder,
				$builder
			),
		);
		$edit_url = $fixer->builder_edit_url( $post_id, $builder );
		if ( '' !== $edit_url && current_user_can( 'edit_post', $post_id ) ) {
			$data['edit_url'] = $edit_url;
			$data['open']     = 'post';
		}
		wp_send_json_error( $data );
	}

	/**
	 * When a fix changed nothing because the link lives in a synced pattern,
	 * say so (and where to edit it) instead of suggesting it was already fixed.
	 * Returns without sending when the link is not in a pattern.
	 *
	 * @param Fixer  $fixer   Fixer.
	 * @param int    $post_id Post the link was found in.
	 * @param string $raw_url The link as recorded.
	 */
	private function send_pattern_error( Fixer $fixer, int $post_id, string $raw_url ): void {
		$post       = get_post( $post_id );
		$pattern_id = $post instanceof \WP_Post ? $fixer->synced_pattern_holding( (string) $post->post_content, $raw_url ) : 0;
		if ( $pattern_id <= 0 ) {
			return;
		}

		$data = array(
			'message' => sprintf(
				/* translators: %s: synced pattern title. */
				__( 'This link is inside the synced pattern "%s", so it cannot be changed from this post. Edit the pattern to fix it everywhere the pattern is used.', 'dragon-broken-links' ),
				wp_strip_all_tags( get_the_title( $pattern_id ) )
			),
		);
		if ( current_user_can( 'edit_post', $pattern_id ) ) {
			$data['edit_url'] = (string) get_edit_post_link( $pattern_id, 'raw' );
		}
		wp_send_json_error( $data );
	}

	/**
	 * When a fix changed nothing because the link is not in the post's content,
	 * say where it is: in another source an add-on scans (a custom field or a
	 * comment), or nowhere any more, so the report needs a fresh scan. Returns
	 * without sending when the link is still in the content.
	 *
	 * @param Fixer  $fixer   Fixer.
	 * @param int    $post_id Post the link was found in.
	 * @param string $raw_url The link as recorded.
	 */
	private function send_elsewhere_error( Fixer $fixer, int $post_id, string $raw_url ): void {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || '' === $raw_url ) {
			return;
		}

		$location = $fixer->link_location( $post, $raw_url );
		if ( 'missing' === $location ) {
			wp_send_json_error(
				array(
					'message' => __( 'Nothing was changed - this link is no longer in the post, so the report is out of date. Click "Scan now" to refresh it.', 'dragon-broken-links' ),
				)
			);
		}
		if ( 'elsewhere' !== $location ) {
			return;
		}

		$data = array(
			'message' => __( 'This link is not in the post content. It was found in another part of the post, such as a custom field or a comment, which cannot be changed from here. Fix it in place, where it is stored.', 'dragon-broken-links' ),
		);
		if ( current_user_can( 'edit_post', $post_id ) ) {
			$data['edit_url'] = (string) get_edit_post_link( $post_id, 'raw' );
			$data['open']     = 'post';
		}
		wp_send_json_error( $data );
	}

	/**
	 * Dismiss (ignore) a URL.
	 */
	public function dismiss(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Settings::report_capability() ) ) {
			$this->deny();
		}

		$url_id = isset( $_POST['url_id'] ) ? absint( wp_unslash( $_POST['url_id'] ) ) : 0;
		$store  = new Url_Store();
		if ( null === $store->get_url( $url_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Link not found.', 'dragon-broken-links' ) ), 404 );
		}

		$undo = Undo::record_dismiss( (array) $store->get_url( $url_id ) );
		if ( ! $store->dismiss_url( $url_id ) ) {
			if ( '' !== $undo ) {
				delete_transient( Undo::PREFIX . $undo );
			}
			wp_send_json_error( array( 'message' => __( 'The link could not be dismissed: the database refused the change. Try again.', 'dragon-broken-links' ) ) );
		}
		wp_send_json_success( self::with_after( array( 'message' => __( 'Link dismissed everywhere it appears.', 'dragon-broken-links' ) ), $url_id, $undo ) );
	}

	/**
	 * Undo a dismissal: the URL returns to the report after its next check.
	 */
	public function restore(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( Settings::report_capability() ) ) {
			$this->deny();
		}

		$url_id = isset( $_POST['url_id'] ) ? absint( wp_unslash( $_POST['url_id'] ) ) : 0;
		$store  = new Url_Store();
		$row    = $store->get_url( $url_id );
		if ( null === $row ) {
			wp_send_json_error( array( 'message' => __( 'Link not found.', 'dragon-broken-links' ) ), 404 );
		}

		// A dismissal that kept the link's check fields puts them back and
		// queues the next background check; an older or imported one is
		// checked again now.
		$back = 'dismissed' === (string) $row['state'] ? $store->bring_back( $url_id ) : 'none';
		if ( 'failed' === $back || ( 'none' === $back && ! $store->restore_url( $url_id ) ) ) {
			wp_send_json_error( array( 'message' => __( 'The link could not be brought back: the database refused the change. Try again.', 'dragon-broken-links' ) ) );
		}
		if ( 'restored' === $back ) {
			wp_send_json_success( self::with_after( array( 'message' => self::back_in( $store->get_url( $url_id ) ?? $row ) ), $url_id ) );
		}
		( new Checker( $store ) )->check_url_row( $store->get_url( $url_id ) ?? $row );
		wp_send_json_success( self::with_after( array( 'message' => __( 'Link restored and re-checked.', 'dragon-broken-links' ) ), $url_id ) );
	}

	/**
	 * Create a redirect for a broken internal link (requires Redirect Manager).
	 */
	public function create_redirect(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			$this->deny();
		}

		if ( ! Redirect_Bridge::available() ) {
			wp_send_json_error( array( 'message' => __( 'Dragon Redirect Manager is not active.', 'dragon-broken-links' ) ) );
		}

		$url_id = isset( $_POST['url_id'] ) ? absint( wp_unslash( $_POST['url_id'] ) ) : 0;
		$target = isset( $_POST['target'] ) && is_string( $_POST['target'] ) ? esc_url_raw( wp_unslash( $_POST['target'] ), array( 'http', 'https' ) ) : '';

		if ( '' === $target ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid destination URL.', 'dragon-broken-links' ) ), 400 );
		}

		$row = ( new Url_Store() )->get_url( $url_id );
		if ( null === $row ) {
			wp_send_json_error( array( 'message' => __( 'Link not found.', 'dragon-broken-links' ) ), 404 );
		}

		// Only internal links map to a local path a redirect can catch. An external
		// URL's path would create a redirect for an unrelated local request.
		if ( ! in_array( $row['link_type'], array( 'internal', 'image_internal' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Only internal links can be redirected.', 'dragon-broken-links' ) ) );
		}

		// A redirect rule matches on the path alone: a query-style link (/?p=12)
		// or the site root would create a rule that catches the homepage.
		$from_path = (string) wp_parse_url( (string) $row['url'], PHP_URL_PATH );
		$has_query = '' !== (string) wp_parse_url( (string) $row['url'], PHP_URL_QUERY );
		if ( $has_query || in_array( rtrim( $from_path, '/' ), array( '', '/index.php' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Only links with their own path (like /old-page/) can be redirected - this one is a query-string link.', 'dragon-broken-links' ) ) );
		}

		$ok = Redirect_Bridge::create_redirect( $from_path, $target );
		if ( ! $ok ) {
			wp_send_json_error( array( 'message' => __( 'Could not create the redirect.', 'dragon-broken-links' ) ) );
		}

		$store = new Url_Store();
		self::settle_redirected( $store, new Checker( $store ), $url_id );

		wp_send_json_success( self::with_after( array( 'message' => __( 'Redirect created.', 'dragon-broken-links' ) ), $url_id ) );
	}

	/**
	 * After a redirect is created for a URL, re-check it so the report stops
	 * listing it as broken. When the check still says broken (a Redirect
	 * Manager too old to be looked up), the row is marked redirected directly.
	 *
	 * @param Url_Store $store   Store.
	 * @param Checker   $checker Checker.
	 * @param int       $url_id  URL id.
	 */
	public static function settle_redirected( Url_Store $store, Checker $checker, int $url_id ): void {
		$row = $store->get_url( $url_id );
		if ( null === $row ) {
			return;
		}

		$checker->check_url_row( $row );

		$after = $store->get_url( $url_id );
		if ( null === $after || 'broken' !== (string) $after['state'] ) {
			return;
		}
		$store->set_state(
			$url_id,
			array(
				'state'           => 'ok',
				'reason'          => 'redirected',
				'http_status'     => null,
				'retry_count'     => 0,
				'last_checked_at' => current_time( 'mysql', true ),
			)
		);
	}
}

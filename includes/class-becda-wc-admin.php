<?php
/**
 * Product screens: suggestion box on the edit screen, list column, bulk suggest and bulk apply.
 *
 * @package BecdaForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class Becda_WC_Admin {

	const META_SUGGESTION = '_becda_wc_suggestion';
	const BULK_LIMIT      = 100;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'add_meta_boxes_product', array( __CLASS__, 'meta_box' ) );
		add_action( 'save_post_product', array( __CLASS__, 'save_box' ), 5 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_becda_wc_predict', array( __CLASS__, 'ajax_predict' ) );
		add_filter( 'bulk_actions-edit-product', array( __CLASS__, 'bulk_actions' ) );
		add_filter( 'handle_bulk_actions-edit-product', array( __CLASS__, 'handle_bulk' ), 10, 3 );
		add_filter( 'manage_edit-product_columns', array( __CLASS__, 'columns' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_filter( 'removable_query_args', array( __CLASS__, 'removable_args' ) );
	}

	/**
	 * Route names shown to people.
	 *
	 * @return array<string,string>
	 */
	private static function routes() {
		return array(
			'confident'     => __( 'Becda is confident', 'becda-for-woocommerce' ),
			'known_pattern' => __( 'Known pattern, please check', 'becda-for-woocommerce' ),
			'ask_human'     => __( 'Unsure, please choose', 'becda-for-woocommerce' ),
			'no_suggestion' => __( 'No suggestion', 'becda-for-woocommerce' ),
		);
	}

	/**
	 * Ask Becda for one product and store the suggestion. Uses one decision of the quota.
	 *
	 * @param WC_Product  $product Product.
	 * @param string|null $title   Unsaved title from the edit screen.
	 * @return array|WP_Error Suggestion for display.
	 */
	public static function suggest( $product, $title = null ) {
		$s = Becda_WC_Settings::get();
		$p = Becda_WC_Fields::payload( $product, $s, $title );
		if ( ! Becda_WC_Fields::has_signal( $p ) ) {
			return new WP_Error( 'no_fields', __( 'This product has none of the fields chosen in the Becda settings yet.', 'becda-for-woocommerce' ) );
		}
		$r = Becda_WC_Api::call( 'POST', 'predict', $p, array( 'interactive' => true ) );
		if ( is_wp_error( $r ) ) {
			return $r;
		}
		$code = isset( $r['code'] ) && is_string( $r['code'] ) ? $r['code'] : null;
		$term = Becda_WC_Fields::term_for_code( $code );
		$sug  = array(
			'code'       => $code,
			'term_id'    => $term ? (int) $term->term_id : 0,
			'confidence' => isset( $r['confidence'] ) ? max( 0, min( 1, (float) $r['confidence'] ) ) : 0,
			'auto'       => ! empty( $r['auto_approved'] ) && $term,
			'route'      => isset( $r['route'] ) ? sanitize_key( $r['route'] ) : 'no_suggestion',
			'reason'     => isset( $r['reason'] ) ? sanitize_text_field( $r['reason'] ) : '',
			'alarm'      => ! empty( $r['alarm'] ),
			'notice'     => ! empty( $r['code_change_notice'] ),
			'cold_start' => ! empty( $r['cold_start'] ),
			'audit'      => ! empty( $r['audit'] ),
			'at'         => time(),
		);
		update_post_meta( $product->get_id(), self::META_SUGGESTION, $sug );
		return $sug;
	}

	/**
	 * Becda's standard reasons arrive in English; show them in the site language. Other texts (for example the reason
	 * of a rule written by the store) are shown as they are.
	 *
	 * @param string $reason Reason from Becda.
	 * @return string
	 */
	private static function reason_text( $reason ) {
		$known = array(
			'Consistent with your past approved decisions.' => __( 'Consistent with your past approved decisions.', 'becda-for-woocommerce' ),
			'No similar approved decision yet. A person should decide.' => __( 'No similar approved decision yet. A person should decide.', 'becda-for-woocommerce' ),
			'Early suggestion from few records. A person should confirm.' => __( 'Early suggestion from few records. A person should confirm.', 'becda-for-woocommerce' ),
			"Not sure enough. The suggested code needs a person's confirmation." => __( 'Not sure enough. A person should confirm the suggested category.', 'becda-for-woocommerce' ),
			'Random quality audit: this confident decision is sent to a person on purpose.' => __( 'Random quality check: this confident decision is sent to a person on purpose.', 'becda-for-woocommerce' ),
			'Automatic processing is paused: recent decisions changed in bulk. A person should review.' => __( 'Automatic suggestions are paused: recent decisions changed in bulk. A person should review.', 'becda-for-woocommerce' ),
			'The code plan changed: this code is closed or being replaced. A person should decide.' => __( 'The category plan changed: this category is closed or being replaced. A person should decide.', 'becda-for-woocommerce' ),
		);
		return isset( $known[ $reason ] ) ? $known[ $reason ] : $reason;
	}

	/**
	 * Whether a suggestion may be pre-selected or ticked: Becda approved it and raised no flag (alarm, random quality
	 * check, early account, closed category).
	 *
	 * @param array $sug Stored suggestion.
	 * @return bool
	 */
	public static function is_sure( $sug ) {
		if ( ! is_array( $sug ) || empty( $sug['auto'] ) || empty( $sug['term_id'] ) ) {
			return false;
		}
		foreach ( array( 'alarm', 'notice', 'cold_start', 'audit' ) as $flag ) {
			if ( ! empty( $sug[ $flag ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Suggestion with display texts, for JSON.
	 *
	 * @param array $sug Stored suggestion.
	 * @return array
	 */
	public static function present( $sug ) {
		$routes = self::routes();
		$term   = $sug['term_id'] ? get_term( $sug['term_id'], 'product_cat' ) : null;
		$out    = $sug;

		$out['reason']     = self::reason_text( $sug['reason'] );
		$out['label']      = $term instanceof WP_Term ? Becda_WC_Fields::label( $term ) : '';
		$out['route_text'] = isset( $routes[ $sug['route'] ] ) ? $routes[ $sug['route'] ] : $sug['route'];
		$out['percent']    = (int) round( 100 * $sug['confidence'] );
		$out['sure']       = self::is_sure( $sug );
		$out['preselect']  = $out['sure'] && ! empty( Becda_WC_Settings::get()['preselect'] );
		$out['warnings']   = array();
		if ( $sug['code'] && ! $term ) {
			/* translators: %s: code suggested by Becda */
			$out['warnings'][] = sprintf( __( 'Becda suggested "%s", which is not a category in this store.', 'becda-for-woocommerce' ), $sug['code'] );
		}
		if ( $sug['alarm'] ) {
			$out['warnings'][] = __( 'Becda noticed a large change in recent decisions and paused confident suggestions. Please choose by hand.', 'becda-for-woocommerce' );
		}
		if ( $sug['notice'] ) {
			$out['warnings'][] = __( 'The suggested category was closed in Becda. Please choose by hand.', 'becda-for-woocommerce' );
		}
		if ( $sug['cold_start'] ) {
			$out['warnings'][] = __( 'Becda has seen few products so far; this is an early suggestion.', 'becda-for-woocommerce' );
		}
		if ( $sug['audit'] ) {
			$out['warnings'][] = __( 'Random quality check: Becda asks you on purpose even though it is confident.', 'becda-for-woocommerce' );
		}
		return $out;
	}

	/**
	 * AJAX: suggestion for the product being edited.
	 */
	public static function ajax_predict() {
		check_ajax_referer( 'becda_wc_predict', 'nonce' );
		$id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		if ( ! $id || ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'becda-for-woocommerce' ) ), 403 );
		}
		$product = wc_get_product( $id );
		if ( ! $product ) {
			wp_send_json_error( array( 'message' => __( 'Product not found.', 'becda-for-woocommerce' ) ), 404 );
		}
		$title = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : null;
		$sug   = self::suggest( $product, $title );
		if ( is_wp_error( $sug ) ) {
			wp_send_json_error( array( 'message' => Becda_WC_Api::error_text( $sug ) ) );
		}
		wp_send_json_success( self::present( $sug ) );
	}

	/**
	 * The side box on the product edit screen.
	 */
	public static function meta_box() {
		add_meta_box( 'becda-wc-box', __( 'Becda category suggestion', 'becda-for-woocommerce' ), array( __CLASS__, 'render_box' ), 'product', 'side', 'high' );
	}

	/**
	 * Box contents. The suggestion itself is drawn by admin.js.
	 *
	 * @param WP_Post $post Post.
	 */
	public static function render_box( $post ) {
		if ( ! Becda_WC_Settings::configured() ) {
			echo '<p>' . esc_html__( 'Becda is not set up yet.', 'becda-for-woocommerce' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . Becda_WC_Settings::PAGE ) ) . '">' . esc_html__( 'Settings', 'becda-for-woocommerce' ) . '</a></p>';
			return;
		}
		$sug  = get_post_meta( $post->ID, self::META_SUGGESTION, true );
		$data = is_array( $sug ) && isset( $sug['route'] ) ? self::present( $sug ) : null;
		?>
		<div id="becda-wc-result" aria-live="polite" data-initial="<?php echo esc_attr( wp_json_encode( $data ) ); ?>"></div>
		<?php wp_nonce_field( 'becda_wc_box', 'becda_wc_box_nonce' ); ?>
		<input type="hidden" name="becda_wc_auto" id="becda-wc-auto" value="">
		<input type="hidden" name="becda_wc_confirm" id="becda-wc-confirm" value="">
		<p><button type="button" class="button" id="becda-wc-ask"><?php esc_html_e( 'Ask Becda', 'becda-for-woocommerce' ); ?></button>
			<span class="spinner" id="becda-wc-spinner"></span></p>
		<?php self::render_sync( $post->ID ); ?>
		<?php
	}

	/**
	 * Edit screen save: remember whether the saved category is Becda's pre-selection that no person confirmed.
	 * admin.js fills becda_wc_auto when it pre-selects, and becda_wc_confirm when a person clicks "Use this category"
	 * or changes the categories by hand. Runs before WooCommerce saves the product, so the queued teaching sees it.
	 *
	 * @param int $id Product ID.
	 */
	public static function save_box( $id ) {
		if ( ! isset( $_POST['becda_wc_box_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['becda_wc_box_nonce'] ) ), 'becda_wc_box' ) ) {
			return; // Not the edit screen (quick edit, REST, import ...).
		}
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $id ) ) {
			return;
		}
		$auto    = isset( $_POST['becda_wc_auto'] ) ? absint( $_POST['becda_wc_auto'] ) : 0;
		$confirm = ! empty( $_POST['becda_wc_confirm'] );
		$primary = Becda_WC_Fields::primary_category( $id );
		$code    = $primary ? Becda_WC_Fields::code( $primary ) : '';
		$stored  = (string) get_post_meta( $id, Becda_WC_Sync::META_UNSURE, true );
		if ( $auto && ! $confirm && $primary && (int) $primary->term_id === $auto ) {
			update_post_meta( $id, Becda_WC_Sync::META_UNSURE, $code );
		} elseif ( '' !== $stored && ( $confirm || $stored !== $code ) ) {
			delete_post_meta( $id, Becda_WC_Sync::META_UNSURE );
			Becda_WC_Sync::maybe_queue( $id );
		}
	}

	/**
	 * One line on what was last taught to Becda.
	 *
	 * @param int $id Product ID.
	 */
	private static function render_sync( $id ) {
		$sync = get_post_meta( $id, Becda_WC_Sync::META_SYNC, true );
		if ( ! is_array( $sync ) || empty( $sync['state'] ) ) {
			echo '<p class="becda-wc-sync description">' . esc_html__( 'Not taught to Becda yet. The category is taught when you save.', 'becda-for-woocommerce' ) . '</p>';
			return;
		}
		$when = isset( $sync['at'] ) ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $sync['at'] ) : '';
		$code = isset( $sync['code'] ) ? $sync['code'] : '';
		$act  = isset( $sync['action'] ) ? $sync['action'] : '';
		if ( 'pending' === $sync['state'] && 'rolling_back' === $act ) {
			$text = __( 'Becda is undoing the earlier category; the new one is taught right after ...', 'becda-for-woocommerce' );
		} elseif ( 'pending' === $sync['state'] ) {
			$text = __( 'Teaching Becda in the background ...', 'becda-for-woocommerce' );
		} elseif ( 'ok' === $sync['state'] && 'unconfirmed' === $act ) {
			$text = __( 'Not taught: Becda pre-selected this category and no one confirmed it. Click "Use this category" and save to teach it.', 'becda-for-woocommerce' );
		} elseif ( 'ok' === $sync['state'] && in_array( $act, array( 'learned', 'relearned', 'unchanged' ), true ) ) {
			/* translators: 1: category code, 2: date */
			$text = sprintf( __( 'Becda knows this product as "%1$s" (%2$s).', 'becda-for-woocommerce' ), $code, $when );
			if ( 'relearned' === $act ) {
				$text .= ' ' . __( 'The earlier category was undone.', 'becda-for-woocommerce' );
			}
		} elseif ( 'ok' === $sync['state'] && 'rolled_back' === $act ) {
			/* translators: 1: category code, 2: date */
			$text = sprintf( __( 'Earlier teaching "%1$s" was undone (%2$s).', 'becda-for-woocommerce' ), $code, $when );
		} elseif ( 'ok' === $sync['state'] ) {
			$text = __( 'Nothing to teach: the product has no category or none of the chosen fields.', 'becda-for-woocommerce' );
		} else {
			/* translators: %s: error message */
			$text = sprintf( __( 'Teaching did not go through: %s', 'becda-for-woocommerce' ), isset( $sync['message'] ) ? $sync['message'] : '' );
			if ( 'retry' === $sync['state'] ) {
				$text .= ' ' . __( 'It will be retried.', 'becda-for-woocommerce' );
			}
		}
		echo '<p class="becda-wc-sync description">' . esc_html( $text ) . '</p>';
	}

	/**
	 * Term ID of a saved, unconfirmed Becda pre-selection, or 0.
	 *
	 * @param int $id Product ID.
	 * @return int
	 */
	private static function unconfirmed_term( $id ) {
		if ( ! $id || ! Becda_WC_Sync::unconfirmed( $id ) ) {
			return 0;
		}
		$primary = Becda_WC_Fields::primary_category( $id );
		return $primary ? (int) $primary->term_id : 0;
	}

	/**
	 * Scripts and styles on product screens only.
	 *
	 * @param string $hook Admin page.
	 */
	public static function assets( $hook ) {
		$screen = get_current_screen();
		if ( ! $screen || 'product' !== $screen->post_type ) {
			return;
		}
		$s = Becda_WC_Settings::get();
		wp_enqueue_style( 'becda-wc-admin', BECDA_WC_URL . 'assets/admin.css', array(), BECDA_WC_VERSION );
		if ( in_array( $hook, array( 'post.php', 'post-new.php' ), true ) ) {
			wp_enqueue_script( 'becda-wc-edit', BECDA_WC_URL . 'assets/admin.js', array( 'jquery' ), BECDA_WC_VERSION, true );
			wp_localize_script(
				'becda-wc-edit',
				'becdaWc',
				array(
					'ajax'          => admin_url( 'admin-ajax.php' ),
					'nonce'         => wp_create_nonce( 'becda_wc_predict' ),
					'postId'        => (int) get_the_ID(),
					'askOnOpen'     => ! empty( $s['suggest_on_open'] ) && Becda_WC_Settings::configured(),
					'defaultCat'    => (int) get_option( 'default_product_cat', 0 ),
					'unconfirmed'   => self::unconfirmed_term( (int) get_the_ID() ),
					'i18n'          => array(
						'suggested'   => __( 'Suggested category', 'becda-for-woocommerce' ),
						'confidence'  => __( 'Confidence', 'becda-for-woocommerce' ),
						'reason'      => __( 'Reason', 'becda-for-woocommerce' ),
						'preselected' => __( 'Pre-selected in Categories. Click "Use this category" to confirm it: only a confirmed category is taught to Becda.', 'becda-for-woocommerce' ),
						'unconfirmed' => __( 'This category was pre-selected by Becda and not confirmed yet, so it was not taught.', 'becda-for-woocommerce' ),
						'use'         => __( 'Use this category', 'becda-for-woocommerce' ),
						'badge'       => __( 'Becda', 'becda-for-woocommerce' ),
						'none'        => __( 'Becda has no suggestion for this product yet.', 'becda-for-woocommerce' ),
						'failed'      => __( 'Could not get a suggestion.', 'becda-for-woocommerce' ),
					),
				)
			);
		} elseif ( 'edit.php' === $hook ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only; ids are cast to int.
			$conf = isset( $_GET['becda_conf'] ) ? array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_GET['becda_conf'] ) ) ) ) ) : array();
			wp_enqueue_script( 'becda-wc-list', BECDA_WC_URL . 'assets/list.js', array( 'jquery' ), BECDA_WC_VERSION, true );
			wp_localize_script( 'becda-wc-list', 'becdaWcList', array( 'confident' => array_values( $conf ) ) );
		}
	}

	/**
	 * Bulk actions on the product list.
	 *
	 * @param array $actions Actions.
	 * @return array
	 */
	public static function bulk_actions( $actions ) {
		if ( Becda_WC_Settings::configured() ) {
			$actions['becda_suggest'] = __( 'Becda: suggest category', 'becda-for-woocommerce' );
			$actions['becda_apply']   = __( 'Becda: apply suggestion', 'becda-for-woocommerce' );
		}
		return $actions;
	}

	/**
	 * Run a bulk action. The "bulk-posts" nonce of the product list form and the capability are checked here.
	 *
	 * @param string $sendback Redirect URL.
	 * @param string $action   Action.
	 * @param int[]  $ids      Post IDs.
	 * @return string
	 */
	public static function handle_bulk( $sendback, $action, $ids ) {
		if ( ! in_array( $action, array( 'becda_suggest', 'becda_apply' ), true ) ) {
			return $sendback;
		}
		check_admin_referer( 'bulk-posts' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_die( esc_html__( 'You are not allowed to edit products.', 'becda-for-woocommerce' ), 403 );
		}
		$sendback = remove_query_arg( array( 'becda_done', 'becda_conf', 'becda_skip', 'becda_err', 'becda_applied', 'becda_kept', 'becda_unsure' ), $sendback );
		// Rows the person ticked one by one (list.js).
		$picked   = isset( $_REQUEST['becda_picked'] ) ? array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_REQUEST['becda_picked'] ) ) ) ) : array();
		$ids      = array_slice( array_map( 'absint', (array) $ids ), 0, self::BULK_LIMIT );
		$done     = 0;
		$skip     = 0;
		$kept     = 0;
		$unsure   = 0;
		$conf     = array();
		$err      = '';
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product || ! current_user_can( 'edit_post', $id ) ) {
				++$skip;
				continue;
			}
			if ( 'becda_suggest' === $action ) {
				$sug = self::suggest( $product );
				if ( is_wp_error( $sug ) ) {
					++$skip;
					if ( Becda_WC_Api::is_transient( $sug ) || in_array( $sug->get_error_code(), array( 'unauthorized', 'forbidden', 'quota_exceeded', 'plan_expired', 'not_configured' ), true ) ) {
						$err = $sug->get_error_code();
						break;
					}
					continue;
				}
				++$done;
				if ( self::is_sure( $sug ) ) {
					$conf[] = $id;
				}
			} else {
				$sug = get_post_meta( $id, self::META_SUGGESTION, true );
				if ( ! is_array( $sug ) || empty( $sug['term_id'] ) || ! get_term( $sug['term_id'], 'product_cat' ) ) {
					++$skip;
					continue;
				}
				// A category a person already gave is never replaced.
				if ( Becda_WC_Fields::primary_category( $id ) ) {
					++$kept;
					continue;
				}
				// An unsure suggestion is applied only to a row the person ticked themselves.
				if ( ! self::is_sure( $sug ) && ! in_array( $id, $picked, true ) ) {
					++$unsure;
					continue;
				}
				// The person approved it: it replaces "Uncategorized" and is taught.
				delete_post_meta( $id, Becda_WC_Sync::META_UNSURE );
				wp_set_object_terms( $id, array( (int) $sug['term_id'] ), 'product_cat', false );
				wc_delete_product_transients( $id );
				++$done;
			}
		}
		$args = array(
			'becda_done' => $done,
			'becda_skip' => $skip,
		);
		if ( 'becda_apply' === $action ) {
			$args['becda_applied'] = 1;
			$args['becda_kept']    = $kept;
			$args['becda_unsure']  = $unsure;
		} elseif ( $conf ) {
			$args['becda_conf'] = implode( ',', $conf );
		}
		if ( $err ) {
			$args['becda_err'] = $err;
		}
		return add_query_arg( $args, $sendback );
	}

	/**
	 * Result notice after a bulk action.
	 */
	public static function notices() {
		$screen = get_current_screen();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only display of counts.
		if ( ! $screen || 'edit-product' !== $screen->id || ! isset( $_GET['becda_done'] ) ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$done    = absint( $_GET['becda_done'] );
		$skip    = isset( $_GET['becda_skip'] ) ? absint( $_GET['becda_skip'] ) : 0;
		$conf    = isset( $_GET['becda_conf'] ) ? count( array_filter( explode( ',', sanitize_text_field( wp_unslash( $_GET['becda_conf'] ) ) ) ) ) : 0;
		$applied = ! empty( $_GET['becda_applied'] );
		$err     = isset( $_GET['becda_err'] ) ? sanitize_key( $_GET['becda_err'] ) : '';
		$kept    = isset( $_GET['becda_kept'] ) ? absint( $_GET['becda_kept'] ) : 0;
		$unsure  = isset( $_GET['becda_unsure'] ) ? absint( $_GET['becda_unsure'] ) : 0;
		// phpcs:enable
		if ( $applied ) {
			/* translators: %d: number of products */
			$msg = sprintf( _n( 'Becda suggestion applied to %d product. It is taught to Becda in the background.', 'Becda suggestion applied to %d products. They are taught to Becda in the background.', $done, 'becda-for-woocommerce' ), $done );
		} else {
			/* translators: 1: products with a suggestion, 2: confident ones */
			$msg = sprintf( __( 'Becda suggested a category for %1$d products; it is confident for %2$d of them. The confident ones are ticked below: check them and choose "Becda: apply suggestion". Nothing was changed yet.', 'becda-for-woocommerce' ), $done, $conf );
		}
		if ( $kept ) {
			/* translators: %d: number of products */
			$msg .= ' ' . sprintf( _n( '%d product already had a category and was left as it was.', '%d products already had a category and were left as they were.', $kept, 'becda-for-woocommerce' ), $kept );
		}
		if ( $unsure ) {
			/* translators: %d: number of products */
			$msg .= ' ' . sprintf( _n( '%d product has an unsure suggestion: tick it yourself to apply it.', '%d products have an unsure suggestion: tick them yourself to apply them.', $unsure, 'becda-for-woocommerce' ), $unsure );
		}
		if ( $skip ) {
			/* translators: %d: number of products */
			$msg .= ' ' . sprintf( _n( '%d product skipped.', '%d products skipped.', $skip, 'becda-for-woocommerce' ), $skip );
		}
		if ( $err ) {
			$msg .= ' ' . Becda_WC_Api::error_text( new WP_Error( $err, $err ) );
		}
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $err ? 'warning' : 'success' ), esc_html( $msg ) );
	}

	/**
	 * Our query args are removed from the address bar after display.
	 *
	 * @param array $args Args.
	 * @return array
	 */
	public static function removable_args( $args ) {
		return array_merge( $args, array( 'becda_done', 'becda_skip', 'becda_applied', 'becda_err', 'becda_kept', 'becda_unsure' ) );
	}

	/**
	 * Column after Categories.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public static function columns( $cols ) {
		$out = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( 'product_cat' === $k ) {
				$out['becda'] = __( 'Becda suggestion', 'becda-for-woocommerce' );
			}
		}
		if ( ! isset( $out['becda'] ) ) {
			$out['becda'] = __( 'Becda suggestion', 'becda-for-woocommerce' );
		}
		return $out;
	}

	/**
	 * Column cell.
	 *
	 * @param string $col Column.
	 * @param int    $id  Post ID.
	 */
	public static function column( $col, $id ) {
		if ( 'becda' !== $col ) {
			return;
		}
		$sug = get_post_meta( $id, self::META_SUGGESTION, true );
		if ( ! is_array( $sug ) || ! isset( $sug['route'] ) ) {
			echo '<span class="na">&ndash;</span>';
			return;
		}
		$d       = self::present( $sug );
		$primary = Becda_WC_Fields::primary_category( $id );
		$matches = $primary && $sug['code'] === Becda_WC_Fields::code( $primary );
		$class   = $d['sure'] ? 'becda-wc-sure' : 'becda-wc-check';
		echo '<div class="becda-wc-cell ' . esc_attr( $class ) . '">';
		if ( $d['label'] ) {
			echo '<strong>' . esc_html( $d['label'] ) . '</strong> ';
		} elseif ( $sug['code'] ) {
			echo '<code>' . esc_html( $sug['code'] ) . '</code> ';
		}
		echo '<span class="becda-wc-pct">' . esc_html( $d['percent'] . '%' ) . '</span><br>';
		echo '<span class="becda-wc-route">' . esc_html( $d['route_text'] ) . '</span>';
		if ( $matches ) {
			echo ' <span class="becda-wc-match">&#10003; ' . esc_html__( 'applied', 'becda-for-woocommerce' ) . '</span>';
		}
		if ( $d['reason'] ) {
			echo '<br><span class="becda-wc-reason">' . esc_html( wp_trim_words( $d['reason'], 18 ) ) . '</span>';
		}
		echo '</div>';
	}
}

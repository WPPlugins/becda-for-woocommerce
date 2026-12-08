<?php
/**
 * Teaching: keeps what Becda learned in step with the category a person saved.
 *
 * One idempotent step, "reconcile", compares the product's saved category and fields with the record last taught
 * to Becda. If they differ, the earlier record is undone exactly (/rollback) and the new one is taught (/learn).
 * Saving, quick edit, bulk actions, trash and restore all go through it. Network calls run in Action Scheduler
 * (bundled with WooCommerce), so a slow or unreachable Becda never delays a product save.
 *
 * @package BecdaForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Learn / rollback queue.
 */
class Becda_WC_Sync {

	const HOOK          = 'becda_wc_reconcile';
	const HOOK_ROLLBACK = 'becda_wc_rollback_deleted';
	const GROUP         = 'becda';
	const META_TAUGHT   = '_becda_wc_taught';
	const META_SYNC     = '_becda_wc_sync';
	const META_LOCK     = '_becda_wc_lock';
	const HOOK_BATCH    = 'becda_wc_warmup_batch';
	const META_UNSURE   = '_becda_wc_unconfirmed';
	const MAX_ATTEMPTS  = 5;
	const POLL_SECONDS  = 20;
	const BATCH         = 100;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_new_product', array( __CLASS__, 'maybe_queue' ) );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'maybe_queue' ) );
		add_action( 'set_object_terms', array( __CLASS__, 'on_terms' ), 10, 4 );
		add_action( 'transition_post_status', array( __CLASS__, 'on_status' ), 10, 3 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_delete' ) );
		add_action( self::HOOK, array( __CLASS__, 'reconcile' ), 10, 2 );
		add_action( self::HOOK_ROLLBACK, array( __CLASS__, 'rollback_deleted' ), 10, 3 );
		add_action( self::HOOK_BATCH, array( __CLASS__, 'warmup_batch' ), 10, 2 );
	}

	/**
	 * Category changes made anywhere (edit screen, quick edit, bulk edit, REST, code).
	 *
	 * @param int    $object_id Object ID.
	 * @param array  $terms     Terms.
	 * @param array  $tt_ids    Term taxonomy IDs.
	 * @param string $taxonomy  Taxonomy.
	 */
	public static function on_terms( $object_id, $terms, $tt_ids, $taxonomy ) {
		if ( 'product_cat' === $taxonomy ) {
			self::maybe_queue( $object_id );
		}
	}

	/**
	 * Trash and restore.
	 *
	 * @param string  $new  New status.
	 * @param string  $old  Old status.
	 * @param WP_Post $post Post.
	 */
	public static function on_status( $new, $old, $post ) {
		if ( 'product' === $post->post_type && $new !== $old && ( 'trash' === $new || 'trash' === $old ) ) {
			self::maybe_queue( $post->ID );
		}
	}

	/**
	 * A permanently deleted product loses its meta, so its last taught record is handed to the queue directly.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_delete( $post_id ) {
		if ( 'product' !== get_post_type( $post_id ) || ! function_exists( 'as_enqueue_async_action' ) ) {
			return;
		}
		$taught = get_post_meta( $post_id, self::META_TAUGHT, true );
		if ( is_array( $taught ) && ! empty( $taught['payload'] ) ) {
			as_enqueue_async_action( self::HOOK_ROLLBACK, array( $taught['payload'], $taught['seq'], 0 ), self::GROUP );
		}
	}

	/**
	 * Queue a reconcile for a product changed by a person who may edit it.
	 *
	 * @param int $id Product ID.
	 */
	public static function maybe_queue( $id ) {
		$id = (int) $id;
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		$s = Becda_WC_Settings::get();
		if ( empty( $s['teach'] ) || ! Becda_WC_Settings::configured() ) {
			return;
		}
		if ( 'product' !== get_post_type( $id ) || wp_is_post_revision( $id ) || 'auto-draft' === get_post_status( $id ) ) {
			return;
		}
		// Only decisions of people are taught: an editor, a shop manager or an import run by one.
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return;
		}
		self::queue( $id, 0, 0 ); // A pending reconcile for the same product is reused; it reads the state when it runs.
		update_post_meta( $id, self::META_SYNC, array( 'state' => 'pending', 'at' => time() ) );
	}

	/**
	 * Put a reconcile on the queue (or run it now if Action Scheduler is missing).
	 *
	 * @param int $id      Product ID.
	 * @param int $attempt Attempt number.
	 * @param int $delay   Seconds.
	 */
	public static function queue( $id, $attempt, $delay ) {
		if ( ! function_exists( 'as_enqueue_async_action' ) ) {
			self::reconcile( $id, $attempt );
			return;
		}
		$args = array( (int) $id, (int) $attempt );
		if ( $delay > 0 ) {
			as_schedule_single_action( time() + $delay, self::HOOK, $args, self::GROUP );
		} elseif ( ! as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
			as_enqueue_async_action( self::HOOK, $args, self::GROUP );
		}
	}

	/**
	 * Teach every published product that already has a category. Returns how many were queued.
	 *
	 * @return int
	 */
	public static function queue_warmup() {
		if ( ! Becda_WC_Settings::configured() ) {
			return 0;
		}
		$default = (int) get_option( 'default_product_cat', 0 );
		$ids     = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- runs once, on request.
					array(
						'taxonomy' => 'product_cat',
						'operator' => 'EXISTS',
					),
					array(
						'taxonomy' => 'product_cat',
						'terms'    => array( $default ),
						'operator' => 'NOT IN',
					),
				),
			)
		);
		// Products never taught go in packages of 100 to /learn-batch (one call per package); the others take the
		// normal reconcile path, which can also undo an earlier teaching.
		$new = array();
		foreach ( $ids as $id ) {
			if ( get_post_meta( $id, self::META_TAUGHT, true ) ) {
				self::queue( $id, 0, 0 );
			} else {
				$new[] = (int) $id;
			}
		}
		foreach ( array_chunk( $new, self::BATCH ) as $chunk ) {
			if ( function_exists( 'as_enqueue_async_action' ) ) {
				as_enqueue_async_action( self::HOOK_BATCH, array( $chunk, 0 ), self::GROUP );
			} else {
				self::warmup_batch( $chunk, 0 );
			}
		}
		return count( $ids );
	}

	/**
	 * The record Becda should have for this product now, or null.
	 *
	 * @param int $id Product ID.
	 * @return array|null
	 */
	public static function desired( $id ) {
		$product = wc_get_product( $id );
		if ( ! $product || $product->is_type( 'variation' ) ) {
			return null;
		}
		if ( ! in_array( get_post_status( $id ), array( 'publish', 'draft', 'pending', 'private', 'future' ), true ) ) {
			return null;
		}
		$term = Becda_WC_Fields::primary_category( $id );
		if ( ! $term || self::unconfirmed( $id, $term ) ) {
			return null;
		}
		$p = Becda_WC_Fields::payload( $product, Becda_WC_Settings::get() );
		if ( ! Becda_WC_Fields::has_signal( $p ) ) {
			return null;
		}
		$p['code'] = Becda_WC_Fields::code( $term );
		return $p;
	}

	/**
	 * Whether the product's category was pre-selected by Becda and saved without a person confirming it. Such a
	 * category is not taught: Becda would only learn its own guess back.
	 *
	 * @param int          $id   Product ID.
	 * @param WP_Term|null $term Primary category (looked up when null).
	 * @return bool
	 */
	public static function unconfirmed( $id, $term = null ) {
		$code = (string) get_post_meta( $id, self::META_UNSURE, true );
		if ( '' === $code ) {
			return false;
		}
		$term = $term ? $term : Becda_WC_Fields::primary_category( $id );
		return $term && Becda_WC_Fields::code( $term ) === $code;
	}

	/**
	 * Date of the decision: the day the product was last saved (YYYYMMDD, site time zone). Becda weighs and checks
	 * its confidence day by day, so a catalog taught at once keeps the days its categories were really chosen.
	 *
	 * @param int $id Product ID.
	 * @return int
	 */
	private static function record_date( $id ) {
		$product = wc_get_product( $id );
		$when    = $product ? $product->get_date_modified() : null;
		return (int) ( $when ? $when->date_i18n( 'Ymd' ) : wp_date( 'Ymd' ) );
	}

	/**
	 * Same record apart from the date?
	 *
	 * @param array $a Payload.
	 * @param array $b Payload.
	 * @return bool
	 */
	private static function same( $a, $b ) {
		foreach ( array( 'code', 'fields', 'text', 'item_id' ) as $k ) {
			// Compared as JSON: a loose comparison would treat "007" and "7" as equal.
			if ( wp_json_encode( isset( $a[ $k ] ) ? $a[ $k ] : null ) !== wp_json_encode( isset( $b[ $k ] ) ? $b[ $k ] : null ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Becda's answer when there is nothing to undo: the record was already undone or never stored. Becda gives the
	 * same code (invalid_request) for other refusals, so the message is checked too.
	 *
	 * @param string $code    Error code.
	 * @param string $message Error message.
	 * @return bool
	 */
	private static function nothing_to_undo( $code, $message ) {
		return 'invalid_request' === $code && false !== stripos( $message, 'no matching learned record' );
	}

	/**
	 * Start undoing one taught record. Becda undoes in a background job (202 + job id); a server that answers at
	 * once (200) has already finished.
	 *
	 * @param array  $payload Taught payload (with date).
	 * @param string $key     Idempotency key: the same key never starts a second job.
	 * @return array|WP_Error {done: bool, job: string}
	 */
	private static function rollback_start( $payload, $key ) {
		$r = Becda_WC_Api::call( 'POST', 'rollback', $payload, array( 'timeout' => 15, 'idempotency_key' => $key ) );
		if ( is_wp_error( $r ) ) {
			return self::nothing_to_undo( $r->get_error_code(), $r->get_error_message() ) ? array( 'done' => true, 'job' => '' ) : $r;
		}
		$job = isset( $r['job_id'] ) && is_string( $r['job_id'] ) ? sanitize_text_field( $r['job_id'] ) : '';
		return array( 'done' => '' === $job, 'job' => $job );
	}

	/**
	 * State of a rollback job.
	 *
	 * @param string $job Job id.
	 * @return string|WP_Error done | running | lost (Becda no longer knows the job: start again).
	 */
	private static function rollback_check( $job ) {
		$r = Becda_WC_Api::call( 'GET', 'jobs/' . rawurlencode( $job ) );
		if ( is_wp_error( $r ) ) {
			return 'not_found' === $r->get_error_code() ? 'lost' : $r;
		}
		$state = isset( $r['status'] ) ? (string) $r['status'] : '';
		if ( 'done' === $state ) {
			return 'done';
		}
		if ( 'failed' !== $state ) {
			return 'running';
		}
		$err  = isset( $r['error'] ) && is_array( $r['error'] ) ? $r['error'] : array();
		$code = ! empty( $err['code'] ) ? sanitize_key( $err['code'] ) : 'rollback_failed';
		$msg  = ! empty( $err['message'] ) ? sanitize_text_field( $err['message'] ) : __( 'Becda could not undo the earlier teaching.', 'becda-for-woocommerce' );
		if ( self::nothing_to_undo( $code, $msg ) ) {
			return 'done';
		}
		// An internal error is worth another try with a new job; any other refusal is final.
		return new WP_Error( $code, $msg, array( 'transient' => 'internal_error' === $code, 'job_failed' => true ) );
	}

	/**
	 * Reconcile one product with Becda. Runs in Action Scheduler.
	 *
	 * @param int $id      Product ID.
	 * @param int $attempt Attempt number.
	 */
	public static function reconcile( $id, $attempt = 0 ) {
		$id = (int) $id;
		$s  = Becda_WC_Settings::get();
		if ( empty( $s['teach'] ) || ! Becda_WC_Settings::configured() ) {
			return;
		}
		// One reconcile per product at a time (two queue runners may run in parallel). A stale lock expires.
		if ( ! add_post_meta( $id, self::META_LOCK, time(), true ) ) {
			if ( time() - (int) get_post_meta( $id, self::META_LOCK, true ) < 300 ) {
				self::queue( $id, $attempt, 60 );
				return;
			}
			update_post_meta( $id, self::META_LOCK, time() );
		}
		try {
			self::reconcile_locked( $id, $attempt );
		} finally {
			delete_post_meta( $id, self::META_LOCK );
		}
	}

	/**
	 * Body of reconcile, under the product lock.
	 *
	 * @param int $id      Product ID.
	 * @param int $attempt Attempt number.
	 */
	private static function reconcile_locked( $id, $attempt ) {
		$desired = self::desired( $id );
		$taught  = get_post_meta( $id, self::META_TAUGHT, true );
		$taught  = is_array( $taught ) && ! empty( $taught['payload'] ) ? $taught : null;

		// A "pending" record was sent but its answer was lost (timeout): it may or may not be in Becda. It is undone
		// (a no-op if it was never stored) and taught again, so Becda never keeps two copies.
		// A record whose rollback has started is on its way out, even if the product matches it again.
		if ( $taught && empty( $taught['pending'] ) && empty( $taught['rollback_job'] ) && $desired && self::same( $taught['payload'], $desired ) ) {
			self::status( $id, 'ok', 'unchanged', $desired['code'] );
			return;
		}
		if ( $taught ) {
			// The new record is taught only after Becda has finished undoing the old one: otherwise a late rollback
			// could remove the new record too (for example after a lost /learn answer, when both are the same).
			if ( empty( $taught['rollback_job'] ) ) {
				$key = 'wc-' . $taught['seq'] . ( $attempt ? '-' . $attempt : '' );
				$r   = self::rollback_start( $taught['payload'], $key );
				if ( is_wp_error( $r ) ) {
					self::fail( $id, $attempt, $r );
					return;
				}
				if ( ! $r['done'] ) {
					$taught['rollback_job'] = $r['job'];
					update_post_meta( $id, self::META_TAUGHT, $taught );
					self::wait( $id, $attempt );
					return;
				}
			} else {
				$r = self::rollback_check( $taught['rollback_job'] );
				if ( 'running' === $r ) {
					self::wait( $id, $attempt );
					return;
				}
				if ( 'done' !== $r ) {
					$data = is_wp_error( $r ) ? $r->get_error_data() : array();
					if ( 'lost' === $r || ! empty( $data['job_failed'] ) ) {
						unset( $taught['rollback_job'] ); // Lost or failed job: the next try starts a new one.
						update_post_meta( $id, self::META_TAUGHT, $taught );
					}
					if ( 'lost' === $r ) {
						self::queue( $id, $attempt, 1 );
					} else {
						self::fail( $id, $attempt, $r );
					}
					return;
				}
			}
			delete_post_meta( $id, self::META_TAUGHT );
		}
		if ( ! $desired ) {
			$action = $taught ? 'rolled_back' : ( self::unconfirmed( $id ) ? 'unconfirmed' : 'nothing' );
			self::status( $id, 'ok', $action, $taught ? $taught['payload']['code'] : (string) get_post_meta( $id, self::META_UNSURE, true ) );
			return;
		}
		$desired['date'] = self::record_date( $id );
		$record          = array(
			'payload' => $desired,
			'seq'     => wp_generate_uuid4(),
			'at'      => time(),
			'pending' => 1,
		);
		update_post_meta( $id, self::META_TAUGHT, $record ); // Written before the call: see "pending" above.
		$r = Becda_WC_Api::call( 'POST', 'learn', $desired, array( 'timeout' => 15 ) );
		if ( is_wp_error( $r ) ) {
			if ( ! Becda_WC_Api::is_transient( $r ) ) {
				delete_post_meta( $id, self::META_TAUGHT ); // A clear refusal: nothing was stored.
			}
			self::fail( $id, $attempt, $r );
			return;
		}
		unset( $record['pending'] );
		update_post_meta( $id, self::META_TAUGHT, $record );
		self::status( $id, 'ok', $taught ? 'relearned' : 'learned', $desired['code'] );
	}

	/**
	 * Teach a package of never-taught products with one /learn-batch call. Runs in Action Scheduler.
	 *
	 * @param int[] $ids     Product IDs.
	 * @param int   $attempt Attempt number.
	 */
	public static function warmup_batch( $ids, $attempt = 0 ) {
		if ( ! Becda_WC_Settings::configured() ) {
			return;
		}
		$records = array();
		$owners  = array();
		foreach ( array_map( 'absint', (array) $ids ) as $id ) {
			if ( get_post_meta( $id, self::META_TAUGHT, true ) ) {
				self::queue( $id, 0, 0 ); // Taught meanwhile: let reconcile decide.
				continue;
			}
			$d = self::desired( $id );
			if ( $d ) {
				$d['date'] = self::record_date( $id );
				$records[] = $d;
				$owners[]  = $id;
			}
		}
		if ( ! $records ) {
			return;
		}
		$r = Becda_WC_Api::call( 'POST', 'learn-batch', array( 'records' => $records ), array( 'timeout' => 60 ) );
		if ( is_wp_error( $r ) ) {
			$retry = Becda_WC_Api::is_transient( $r ) && $attempt < self::MAX_ATTEMPTS && function_exists( 'as_schedule_single_action' );
			if ( $retry ) {
				as_schedule_single_action( time() + 120 * ( $attempt + 1 ), self::HOOK_BATCH, array( $owners, $attempt + 1 ), self::GROUP );
			}
			foreach ( $owners as $id ) {
				self::status( $id, $retry ? 'retry' : 'error', $r->get_error_code(), '', Becda_WC_Api::error_text( $r ) );
			}
			return;
		}
		$results = isset( $r['results'] ) && is_array( $r['results'] ) ? $r['results'] : array();
		foreach ( $owners as $i => $id ) {
			$ok = isset( $results[ $i ]['status'] ) && 'learned' === $results[ $i ]['status'];
			if ( ! $ok ) {
				self::status( $id, 'error', 'learn_batch', '', __( 'Becda did not accept this product in the batch.', 'becda-for-woocommerce' ) );
				continue;
			}
			update_post_meta(
				$id,
				self::META_TAUGHT,
				array(
					'payload' => $records[ $i ],
					'seq'     => wp_generate_uuid4(),
					'at'      => time(),
				)
			);
			self::status( $id, 'ok', 'learned', $records[ $i ]['code'] );
		}
	}

	/**
	 * Undo the record of a product that was deleted permanently.
	 *
	 * @param array  $payload Payload.
	 * @param string $seq     Teaching id.
	 * @param int    $attempt Attempt.
	 */
	public static function rollback_deleted( $payload, $seq, $attempt = 0 ) {
		if ( ! Becda_WC_Settings::configured() ) {
			return;
		}
		// The product is gone, so there is no meta to keep a job id in: the job is started and Becda finishes it.
		$r = self::rollback_start( (array) $payload, 'wc-' . $seq . ( $attempt ? '-' . $attempt : '' ) );
		if ( is_wp_error( $r ) && Becda_WC_Api::is_transient( $r ) && $attempt < self::MAX_ATTEMPTS ) {
			as_schedule_single_action( time() + 120 * ( $attempt + 1 ), self::HOOK_ROLLBACK, array( $payload, $seq, $attempt + 1 ), self::GROUP );
		}
	}

	/**
	 * Becda is still undoing the earlier record: look again shortly. Waiting does not use up an attempt.
	 *
	 * @param int $id      Product ID.
	 * @param int $attempt Attempt.
	 */
	private static function wait( $id, $attempt ) {
		update_post_meta( $id, self::META_SYNC, array( 'state' => 'pending', 'action' => 'rolling_back', 'at' => time() ) );
		self::queue( $id, $attempt, self::POLL_SECONDS );
	}

	/**
	 * Record an error; retry later when it is temporary.
	 *
	 * @param int      $id      Product ID.
	 * @param int      $attempt Attempt.
	 * @param WP_Error $e       Error.
	 */
	private static function fail( $id, $attempt, $e ) {
		$retry = Becda_WC_Api::is_transient( $e ) && $attempt < self::MAX_ATTEMPTS;
		self::status( $id, $retry ? 'retry' : 'error', $e->get_error_code(), '', Becda_WC_Api::error_text( $e ) );
		if ( $retry ) {
			self::queue( $id, $attempt + 1, 120 * ( $attempt + 1 ) );
		}
	}

	/**
	 * Store the last sync result for the product screen.
	 *
	 * @param int    $id      Product ID.
	 * @param string $state   ok | retry | error.
	 * @param string $action  What happened.
	 * @param string $code    Becda code.
	 * @param string $message Message.
	 */
	private static function status( $id, $state, $action, $code, $message = '' ) {
		update_post_meta(
			$id,
			self::META_SYNC,
			array(
				'state'   => $state,
				'action'  => $action,
				'code'    => $code,
				'message' => $message,
				'at'      => time(),
			)
		);
	}
}

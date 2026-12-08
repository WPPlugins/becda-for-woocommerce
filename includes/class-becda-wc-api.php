<?php
/**
 * Becda API client (v2). Every call has a timeout; an error never blocks a product screen or save.
 *
 * @package BecdaForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Thin HTTP client over the WordPress HTTP API.
 */
class Becda_WC_Api {

	/** Integration name sent in X-Becda-Client (pattern name/version). */
	const CLIENT = 'woocommerce/' . BECDA_WC_VERSION;

	/** After a connection error, interactive calls pause this many seconds. */
	const CIRCUIT_SECONDS = 30;

	/**
	 * Call an endpoint under /v2/tenants/{tenant}/.
	 *
	 * @param string     $method      GET or POST.
	 * @param string     $path        Endpoint, e.g. "predict".
	 * @param array|null $body        JSON body.
	 * @param array      $opts        interactive (bool), timeout (int).
	 * @return array|WP_Error Parsed response or error with data {status, transient}.
	 */
	public static function call( $method, $path, $body = null, $opts = array() ) {
		$s = Becda_WC_Settings::get();
		if ( ! Becda_WC_Settings::configured() ) {
			return new WP_Error( 'not_configured', __( 'Becda is not set up yet (tenant ID and API key).', 'becda-for-woocommerce' ), array( 'transient' => false ) );
		}
		$interactive = ! empty( $opts['interactive'] );
		if ( $interactive && get_transient( 'becda_wc_circuit' ) ) {
			return new WP_Error( 'circuit_open', __( 'Becda did not answer a moment ago; trying again shortly.', 'becda-for-woocommerce' ), array( 'transient' => true ) );
		}
		$url = $s['base_url'] . '/v2/tenants/' . rawurlencode( $s['tenant'] ) . '/' . ltrim( $path, '/' );
		if ( ! Becda_WC_Settings::url_allowed( $url ) ) {
			return new WP_Error( 'bad_url', __( 'The Becda address must start with https:// (plain http:// only for localhost).', 'becda-for-woocommerce' ), array( 'transient' => false ) );
		}
		$headers = array(
			'Authorization'  => 'Bearer ' . $s['api_key'],
			'Accept'         => 'application/json',
			'Content-Type'   => 'application/json',
			'X-Becda-Client' => self::CLIENT,
		);
		if ( ! empty( $opts['idempotency_key'] ) ) {
			$headers['Idempotency-Key'] = $opts['idempotency_key'];
		}
		$args = array(
			'method'     => strtoupper( $method ),
			'timeout'    => isset( $opts['timeout'] ) ? (int) $opts['timeout'] : (int) $s['timeout'],
			'headers'    => $headers,
			'user-agent' => 'becda-for-woocommerce/' . BECDA_WC_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		// The address is set by a store administrator and may be a self-hosted Becda on the store's own network, which
		// wp_safe_remote_request would refuse. Instead the key is sent over https only (see url_allowed), and
		// redirects are not followed, so the key cannot be carried to another address.
		$args['redirection'] = 0;
		$res                 = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			set_transient( 'becda_wc_circuit', 1, self::CIRCUIT_SECONDS );
			return new WP_Error( 'unreachable', __( 'Becda could not be reached.', 'becda-for-woocommerce' ), array( 'transient' => true ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $res );
		$data   = json_decode( wp_remote_retrieve_body( $res ), true );
		$data   = is_array( $data ) ? $data : array();
		if ( $status >= 300 ) { // Redirects are not followed (see above): an unfollowed 3xx is not a success.
			$err       = isset( $data['error'] ) && is_array( $data['error'] ) ? $data['error'] : array();
			$transient = $status >= 500 || 429 === $status;
			if ( $transient ) {
				set_transient( 'becda_wc_circuit', 1, self::CIRCUIT_SECONDS );
			}
			$code = ! empty( $err['code'] ) ? sanitize_key( $err['code'] ) : 'http_' . $status;
			$msg  = ! empty( $err['message'] ) ? sanitize_text_field( $err['message'] ) : 'HTTP ' . $status;
			return new WP_Error( $code, $msg, array( 'status' => $status, 'transient' => $transient ) );
		}
		delete_transient( 'becda_wc_circuit' );
		return $data;
	}

	/**
	 * Whether an error is worth retrying later.
	 *
	 * @param WP_Error $e Error.
	 * @return bool
	 */
	public static function is_transient( $e ) {
		$d = $e->get_error_data();
		return is_array( $d ) && ! empty( $d['transient'] );
	}

	/**
	 * A short message for screens.
	 *
	 * @param WP_Error $e Error.
	 * @return string
	 */
	public static function error_text( $e ) {
		$known = array(
			'unauthorized'   => __( 'The API key was not accepted. Check it in the Becda settings.', 'becda-for-woocommerce' ),
			'forbidden'      => __( 'This key belongs to another tenant.', 'becda-for-woocommerce' ),
			'plan_expired'   => __( 'The Becda plan has expired.', 'becda-for-woocommerce' ),
			'quota_exceeded' => __( 'The Becda decision quota is used up.', 'becda-for-woocommerce' ),
			'rate_limited'   => __( 'Too many requests; try again in a second.', 'becda-for-woocommerce' ),
			'read_only_key'  => __( 'This is a read-only key; teaching needs a full key.', 'becda-for-woocommerce' ),
		);
		$code = $e->get_error_code();
		return isset( $known[ $code ] ) ? $known[ $code ] : $e->get_error_message();
	}
}

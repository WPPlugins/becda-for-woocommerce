<?php
/**
 * Settings: one option array, a page under WooCommerce, connection test and catalog warm-up.
 *
 * @package BecdaForWooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings page and option access.
 */
class Becda_WC_Settings {

	const OPTION     = 'becda_wc_settings';
	const PAGE       = 'becda-for-woocommerce';
	const DEFAULT_URL = 'https://api.becda.com';
	const PRIVACY_URL = 'https://becda.com/gizlilik';
	const TERMS_URL   = 'https://becda.com/kosullar';

	/**
	 * Product fields the store owner can choose to send. Keys are the field names Becda sees.
	 *
	 * @return array<string,string>
	 */
	public static function product_field_choices() {
		return array(
			'name'           => __( 'Product name (sent as short text)', 'becda-for-woocommerce' ),
			'sku'            => __( 'SKU', 'becda-for-woocommerce' ),
			'brand'          => __( 'Brand (WooCommerce Brands)', 'becda-for-woocommerce' ),
			'tags'           => __( 'Product tags', 'becda-for-woocommerce' ),
			'shipping_class' => __( 'Shipping class', 'becda-for-woocommerce' ),
			'type'           => __( 'Product type (simple, variable ...)', 'becda-for-woocommerce' ),
		);
	}

	/**
	 * Default values.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'enabled'           => 1,
			'base_url'          => self::DEFAULT_URL,
			'tenant'            => '',
			'api_key'           => '',
			'timeout'           => 5,
			'preselect'         => 1,
			'suggest_on_open'   => 1,
			'teach'             => 1,
			'product_fields'    => array( 'name', 'brand', 'tags' ),
			'attributes'        => array(),
			'custom_attributes' => array(),
			'meta_keys'         => array(),
		);
	}

	/**
	 * Current settings merged with defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function get() {
		$saved = get_option( self::OPTION, array() );
		$s     = wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
		$s['base_url'] = untrailingslashit( $s['base_url'] ? $s['base_url'] : self::DEFAULT_URL );
		return $s;
	}

	/**
	 * Whether the plugin can call Becda.
	 *
	 * @return bool
	 */
	public static function configured() {
		$s = self::get();
		return ! empty( $s['enabled'] ) && '' !== $s['tenant'] && '' !== $s['api_key'];
	}

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		// options.php asks for manage_options by default; the page itself is for shop managers too.
		add_filter( 'option_page_capability_' . self::PAGE, array( __CLASS__, 'capability' ) );
		// The option holds the API key: it is not loaded on every page of the site.
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'no_autoload' ) );
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'no_autoload' ) );
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_becda_wc_test', array( __CLASS__, 'handle_test' ) );
		add_action( 'admin_post_becda_wc_warmup', array( __CLASS__, 'handle_warmup' ) );
		add_action( 'admin_init', array( __CLASS__, 'privacy_text' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( BECDA_WC_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Capability needed to save the settings form.
	 *
	 * @return string
	 */
	public static function capability() {
		return 'manage_woocommerce';
	}

	/**
	 * Keep the option out of autoload.
	 */
	public static function no_autoload() {
		if ( function_exists( 'wp_set_option_autoload' ) ) {
			wp_set_option_autoload( self::OPTION, false );
		}
	}

	/**
	 * Whether the plugin may send the API key to this address: https always; plain http only to this computer
	 * (localhost), unless a developer allows it with the becda_wc_allow_http filter (for example a self-hosted Becda
	 * on a closed network).
	 *
	 * @param string $url Address.
	 * @return bool
	 */
	public static function url_allowed( $url ) {
		$scheme = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
		$host   = strtolower( trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' ) );
		if ( 'https' === $scheme && '' !== $host ) {
			return true;
		}
		if ( 'http' !== $scheme || '' === $host ) {
			return false;
		}
		$local = in_array( $host, array( 'localhost', '127.0.0.1', '::1' ), true ) || '.localhost' === substr( $host, -10 );
		return (bool) apply_filters( 'becda_wc_allow_http', $local, $host );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		$url = admin_url( 'admin.php?page=' . self::PAGE );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'becda-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Suggested text for the site's privacy policy (Settings > Privacy).
	 */
	public static function privacy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$text = '<p>' . esc_html__( 'This store uses Becda to suggest product categories. When a catalog editor opens or saves a product, the product fields chosen in the Becda settings (for example product name, brand, attributes such as model, year or OEM number) and the chosen category are sent to the Becda API (api.becda.com). No customer, order or personal data is sent.', 'becda-for-woocommerce' ) . '</p>'
			. '<p>' . sprintf(
				/* translators: %s: privacy policy URL */
				esc_html__( 'Becda privacy policy: %s', 'becda-for-woocommerce' ),
				'<a href="' . esc_url( self::PRIVACY_URL ) . '">' . esc_html( self::PRIVACY_URL ) . '</a>'
			) . '</p>';
		wp_add_privacy_policy_content( 'Becda for WooCommerce', wp_kses_post( $text ) );
	}

	/**
	 * Menu entry under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Becda', 'becda-for-woocommerce' ),
			__( 'Becda', 'becda-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Register the option with its sanitize callback.
	 */
	public static function register() {
		register_setting(
			self::PAGE,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);
	}

	/**
	 * Split a comma or newline list into clean unique items.
	 *
	 * @param mixed    $raw      Input.
	 * @param callable $cleaner  Per-item cleaner.
	 * @return string[]
	 */
	private static function clean_list( $raw, $cleaner ) {
		if ( is_array( $raw ) ) {
			$items = $raw;
		} else {
			$items = preg_split( '/[,\r\n]+/', (string) $raw );
		}
		$out = array();
		foreach ( $items as $item ) {
			$item = call_user_func( $cleaner, trim( wp_unslash( (string) $item ) ) );
			if ( '' !== $item && ! in_array( $item, $out, true ) ) {
				$out[] = $item;
			}
		}
		return array_slice( $out, 0, 50 );
	}

	/**
	 * Sanitize the whole option array.
	 *
	 * @param mixed $in Raw input.
	 * @return array
	 */
	public static function sanitize( $in ) {
		$old = self::get();
		$in  = is_array( $in ) ? $in : array();
		$out = self::defaults();

		foreach ( array( 'enabled', 'preselect', 'suggest_on_open', 'teach' ) as $flag ) {
			$out[ $flag ] = empty( $in[ $flag ] ) ? 0 : 1;
		}

		$url = isset( $in['base_url'] ) ? esc_url_raw( trim( (string) $in['base_url'] ), array( 'https', 'http' ) ) : '';
		$out['base_url'] = $url ? untrailingslashit( $url ) : self::DEFAULT_URL;
		if ( ! self::url_allowed( $out['base_url'] ) ) {
			add_settings_error( self::OPTION, 'base_url', __( 'The Becda address must start with https:// (plain http:// only for localhost).', 'becda-for-woocommerce' ) );
			$out['base_url'] = $old['base_url'];
		}

		$tenant = isset( $in['tenant'] ) ? sanitize_text_field( (string) $in['tenant'] ) : '';
		if ( '' !== $tenant && ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', $tenant ) ) {
			add_settings_error( self::OPTION, 'tenant', __( 'The tenant ID may only contain letters, digits, "_" and "-" (at most 64).', 'becda-for-woocommerce' ) );
			$tenant = $old['tenant'];
		}
		$out['tenant'] = $tenant;

		// An empty key field keeps the stored key; the stored key is never printed back.
		$key = isset( $in['api_key'] ) ? trim( sanitize_text_field( (string) $in['api_key'] ) ) : '';
		$out['api_key'] = '' !== $key ? $key : $old['api_key'];
		if ( ! empty( $in['forget_key'] ) ) {
			$out['api_key'] = '';
		}
		// A stored key is never carried to a new address: whoever runs that address would receive it.
		if ( '' === $key && '' !== $out['api_key'] && untrailingslashit( $old['base_url'] ) !== $out['base_url'] ) {
			$out['api_key'] = '';
			add_settings_error( self::OPTION, 'api_key', __( 'The Becda address changed, so the stored API key was removed. Enter the key for the new address.', 'becda-for-woocommerce' ), 'warning' );
		}

		$out['timeout'] = isset( $in['timeout'] ) ? max( 1, min( 30, absint( $in['timeout'] ) ) ) : 5;

		$choices               = array_keys( self::product_field_choices() );
		$fields                = isset( $in['product_fields'] ) ? (array) $in['product_fields'] : array();
		$out['product_fields'] = array_values( array_intersect( $choices, array_map( 'sanitize_key', $fields ) ) );

		$taxes             = array_map( 'wc_attribute_taxonomy_name', wp_list_pluck( wc_get_attribute_taxonomies(), 'attribute_name' ) );
		$attrs             = isset( $in['attributes'] ) ? (array) $in['attributes'] : array();
		$out['attributes'] = array_values( array_intersect( $taxes, array_map( 'sanitize_title', $attrs ) ) );

		$out['custom_attributes'] = self::clean_list( isset( $in['custom_attributes'] ) ? $in['custom_attributes'] : '', 'sanitize_text_field' );
		$out['meta_keys']         = self::clean_list(
			isset( $in['meta_keys'] ) ? $in['meta_keys'] : '',
			static function ( $k ) {
				return preg_replace( '/[^A-Za-z0-9_\-]/', '', $k );
			}
		);
		return $out;
	}

	/**
	 * Connection test: whoami uses no quota.
	 */
	public static function handle_test() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'becda-for-woocommerce' ) );
		}
		check_admin_referer( 'becda_wc_test' );
		$r = Becda_WC_Api::call( 'GET', 'whoami' );
		if ( is_wp_error( $r ) ) {
			$msg  = Becda_WC_Api::error_text( $r );
			$type = 'error';
		} elseif ( ! empty( $r['read_only'] ) ) {
			$msg  = __( 'Connected, but this is a read-only key. Suggestions work; teaching needs a full key.', 'becda-for-woocommerce' );
			$type = 'warning';
		} else {
			/* translators: %s: tenant id */
			$msg  = sprintf( __( 'Connected to Becda as tenant %s.', 'becda-for-woocommerce' ), isset( $r['tenant_id'] ) ? $r['tenant_id'] : '?' );
			$type = 'success';
		}
		set_transient( 'becda_wc_notice_' . get_current_user_id(), array( $type, $msg ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * Warm-up: teach the categories that already exist in the catalog (they were chosen by people).
	 */
	public static function handle_warmup() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'becda-for-woocommerce' ) );
		}
		check_admin_referer( 'becda_wc_warmup' );
		$n = Becda_WC_Sync::queue_warmup();
		/* translators: %d: number of products */
		$msg = sprintf( _n( '%d product queued for teaching. It runs in the background.', '%d products queued for teaching. They run in the background.', $n, 'becda-for-woocommerce' ), $n );
		set_transient( 'becda_wc_notice_' . get_current_user_id(), array( 'success', $msg ), 60 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE ) );
		exit;
	}

	/**
	 * A checkbox row.
	 *
	 * @param string $name    Key.
	 * @param string $label   Label.
	 * @param array  $s       Settings.
	 */
	private static function checkbox( $name, $label, $s ) {
		printf(
			'<label><input type="checkbox" name="%1$s[%2$s]" value="1" %3$s> %4$s</label>',
			esc_attr( self::OPTION ),
			esc_attr( $name ),
			checked( ! empty( $s[ $name ] ), true, false ),
			esc_html( $label )
		);
	}

	/**
	 * The settings page.
	 */
	public static function render() {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$s      = self::get();
		$o      = self::OPTION;
		$notice = get_transient( 'becda_wc_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'becda_wc_notice_' . get_current_user_id() );
		}
		$taxes = wc_get_attribute_taxonomies();
		?>
		<div class="wrap becda-wc-settings">
			<h1><?php esc_html_e( 'Becda product categories', 'becda-for-woocommerce' ); ?></h1>
			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>
			<?php settings_errors( self::OPTION ); ?>

			<div class="notice notice-info inline becda-wc-disclosure">
				<p><strong><?php esc_html_e( 'What is sent to Becda', 'becda-for-woocommerce' ); ?></strong></p>
				<p><?php esc_html_e( 'Only the product fields and attributes you tick below, and the category a catalog editor saved, are sent to the Becda API at the address below. Customer, order, user and personal data are never read or sent. Nothing is sent until you enter a tenant ID and an API key.', 'becda-for-woocommerce' ); ?>
				<a href="<?php echo esc_url( self::PRIVACY_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Becda privacy policy', 'becda-for-woocommerce' ); ?></a> &middot;
				<a href="<?php echo esc_url( self::TERMS_URL ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Becda terms of use', 'becda-for-woocommerce' ); ?></a></p>
			</div>

			<form method="post" action="options.php">
				<?php settings_fields( self::PAGE ); ?>
				<h2><?php esc_html_e( 'Connection', 'becda-for-woocommerce' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enabled', 'becda-for-woocommerce' ); ?></th>
						<td><?php self::checkbox( 'enabled', __( 'Use Becda on product screens', 'becda-for-woocommerce' ), $s ); ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="becda-base-url"><?php esc_html_e( 'API base address', 'becda-for-woocommerce' ); ?></label></th>
						<td><input type="url" id="becda-base-url" class="regular-text" name="<?php echo esc_attr( $o ); ?>[base_url]" value="<?php echo esc_attr( $s['base_url'] ); ?>">
							<p class="description"><?php esc_html_e( 'Default: https://api.becda.com', 'becda-for-woocommerce' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="becda-tenant"><?php esc_html_e( 'Tenant ID', 'becda-for-woocommerce' ); ?></label></th>
						<td><input type="text" id="becda-tenant" class="regular-text" name="<?php echo esc_attr( $o ); ?>[tenant]" value="<?php echo esc_attr( $s['tenant'] ); ?>" autocomplete="off"></td>
					</tr>
					<tr>
						<th scope="row"><label for="becda-key"><?php esc_html_e( 'API key', 'becda-for-woocommerce' ); ?></label></th>
						<td><input type="password" id="becda-key" class="regular-text" name="<?php echo esc_attr( $o ); ?>[api_key]" value="" autocomplete="new-password"
							placeholder="<?php echo esc_attr( $s['api_key'] ? __( 'Stored. Leave empty to keep it.', 'becda-for-woocommerce' ) : 'becda_...' ); ?>">
							<?php if ( $s['api_key'] ) : ?>
								<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[forget_key]" value="1"> <?php esc_html_e( 'Remove the stored key', 'becda-for-woocommerce' ); ?></label>
							<?php endif; ?></td>
					</tr>
					<tr>
						<th scope="row"><label for="becda-timeout"><?php esc_html_e( 'Timeout (seconds)', 'becda-for-woocommerce' ); ?></label></th>
						<td><input type="number" id="becda-timeout" min="1" max="30" name="<?php echo esc_attr( $o ); ?>[timeout]" value="<?php echo esc_attr( (string) $s['timeout'] ); ?>" class="small-text"></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Behaviour', 'becda-for-woocommerce' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><?php esc_html_e( 'Suggestions', 'becda-for-woocommerce' ); ?></th>
						<td><?php self::checkbox( 'suggest_on_open', __( 'Ask Becda automatically when a product without a category is opened', 'becda-for-woocommerce' ), $s ); ?><br>
							<?php self::checkbox( 'preselect', __( 'When Becda is confident, pre-select the category (it is saved only when you save the product)', 'becda-for-woocommerce' ), $s ); ?></td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Teaching', 'becda-for-woocommerce' ); ?></th>
						<td><?php self::checkbox( 'teach', __( 'Teach the saved category to Becda, and undo the earlier teaching when the category changes', 'becda-for-woocommerce' ), $s ); ?></td></tr>
				</table>

				<h2><?php esc_html_e( 'Fields sent to Becda', 'becda-for-woocommerce' ); ?></h2>
				<p class="description"><?php esc_html_e( 'Choose a few fields that repeat across many products, such as the supplier product group and the part brand. Every extra field splits the catalog into smaller groups. Fields unique to each product (OEM number, SKU, model year) make every product look new to Becda, so it can only suggest and never becomes confident; they are already in the product name. Keep this list the same over time. Price and stock are not offered on purpose.', 'becda-for-woocommerce' ); ?></p>
				<table class="form-table" role="presentation">
					<tr><th scope="row"><?php esc_html_e( 'Product fields', 'becda-for-woocommerce' ); ?></th><td>
						<?php foreach ( self::product_field_choices() as $key => $label ) : ?>
							<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[product_fields][]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $s['product_fields'], true ) ); ?>> <?php echo esc_html( $label ); ?></label><br>
						<?php endforeach; ?>
					</td></tr>
					<tr><th scope="row"><?php esc_html_e( 'Global attributes', 'becda-for-woocommerce' ); ?></th><td>
						<?php if ( ! $taxes ) : ?>
							<p class="description"><?php esc_html_e( 'No global attributes yet (Products > Attributes).', 'becda-for-woocommerce' ); ?></p>
						<?php endif; ?>
						<?php foreach ( $taxes as $tax ) : ?>
							<?php $tn = wc_attribute_taxonomy_name( $tax->attribute_name ); ?>
							<label><input type="checkbox" name="<?php echo esc_attr( $o ); ?>[attributes][]" value="<?php echo esc_attr( $tn ); ?>" <?php checked( in_array( $tn, $s['attributes'], true ) ); ?>> <?php echo esc_html( $tax->attribute_label ); ?></label><br>
						<?php endforeach; ?>
					</td></tr>
					<tr><th scope="row"><label for="becda-custom-attrs"><?php esc_html_e( 'Custom product attributes', 'becda-for-woocommerce' ); ?></label></th><td>
						<input type="text" id="becda-custom-attrs" class="large-text" name="<?php echo esc_attr( $o ); ?>[custom_attributes]" value="<?php echo esc_attr( implode( ', ', $s['custom_attributes'] ) ); ?>">
						<p class="description"><?php esc_html_e( 'Names of attributes added on single products, comma separated. Example: Side, Material', 'becda-for-woocommerce' ); ?></p>
					</td></tr>
					<tr><th scope="row"><label for="becda-meta-keys"><?php esc_html_e( 'Custom fields (meta keys)', 'becda-for-woocommerce' ); ?></label></th><td>
						<input type="text" id="becda-meta-keys" class="large-text" name="<?php echo esc_attr( $o ); ?>[meta_keys]" value="<?php echo esc_attr( implode( ', ', $s['meta_keys'] ) ); ?>">
						<p class="description"><?php esc_html_e( 'Comma separated. Example: oem_number. Do not list fields that hold personal data.', 'becda-for-woocommerce' ); ?></p>
					</td></tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Tools', 'becda-for-woocommerce' ); ?></h2>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="becda-wc-inline">
				<input type="hidden" name="action" value="becda_wc_test">
				<?php wp_nonce_field( 'becda_wc_test' ); ?>
				<?php submit_button( __( 'Test connection', 'becda-for-woocommerce' ), 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="becda-wc-inline">
				<input type="hidden" name="action" value="becda_wc_warmup">
				<?php wp_nonce_field( 'becda_wc_warmup' ); ?>
				<?php submit_button( __( 'Teach existing catalog', 'becda-for-woocommerce' ), 'secondary', 'submit', false ); ?>
			</form>
			<p class="description"><?php esc_html_e( 'Teach existing catalog: sends every published product that already has a category, once. Use it only if those categories were checked by people.', 'becda-for-woocommerce' ); ?></p>

			<?php self::render_preview( $s ); ?>
		</div>
		<?php
	}

	/**
	 * Shows exactly what would be sent for the most recently edited product.
	 *
	 * @param array $s Settings.
	 */
	private static function render_preview( $s ) {
		$ids = wc_get_products(
			array(
				'limit'   => 1,
				'orderby' => 'modified',
				'order'   => 'DESC',
				'status'  => array( 'publish', 'draft', 'private', 'pending' ),
				'return'  => 'ids',
			)
		);
		if ( ! $ids ) {
			return;
		}
		$product = wc_get_product( $ids[0] );
		$data    = Becda_WC_Fields::payload( $product, $s );
		?>
		<h2><?php esc_html_e( 'Preview', 'becda-for-woocommerce' ); ?></h2>
		<p class="description">
			<?php
			/* translators: %s: product name */
			printf( esc_html__( 'This is what a suggestion request for "%s" contains, with the settings saved above:', 'becda-for-woocommerce' ), esc_html( $product->get_name() ) );
			?>
		</p>
		<pre class="becda-wc-preview"><?php echo esc_html( wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ); ?></pre>
		<?php
	}
}

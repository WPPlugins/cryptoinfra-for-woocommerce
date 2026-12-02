<?php
/**
 * The Cryptoinfra payment gateway for WooCommerce.
 *
 * The API decides everything about a payment (price, coin, status); this class
 * only maps it onto a WooCommerce order, following integrations/README.md:
 * create on checkout, verify + RE-READ on the webhook, re-read on the return page.
 *
 * @package Cryptoinfra\WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use Cryptoinfra\Gateway\ApiException;
use Cryptoinfra\Gateway\Client;
use Cryptoinfra\Gateway\Webhook;

/**
 * Gateway id 'cryptoinfra'. Order meta it keeps (all through the WC_Order API, HPOS-safe):
 *   _cryptoinfra_payment_id    the payment (pay_…) the order is waiting on
 *   _cryptoinfra_order_ref     the order_id sent to the API for that payment
 *   _cryptoinfra_order_base    that reference without a retry suffix
 *   _cryptoinfra_attempt       1, 2, … — the retry suffix in use ("-2" from the second)
 *   _cryptoinfra_checkout_url  the hosted checkout
 *   _cryptoinfra_needs_review  set when money arrived but the order could not be completed
 *
 * The option `cryptoinfra_wc_install_id` holds this site's install id: 8 hex
 * characters made once, never regenerated, and kept by uninstall.php (so a
 * delete-and-reinstall still recognises its old orders). With no prefix configured it becomes the order_id prefix, and it
 * is sent as metadata.install — two stores sharing one Cryptoinfra project can
 * never be handed (or complete an order on) each other's payment.
 */
class Cryptoinfra_WC_Gateway extends WC_Payment_Gateway {

	const META_PAYMENT_ID   = '_cryptoinfra_payment_id';
	const META_ORDER_REF    = '_cryptoinfra_order_ref';
	const META_ORDER_BASE   = '_cryptoinfra_order_base';
	const META_ATTEMPT      = '_cryptoinfra_attempt';
	const META_CHECKOUT_URL = '_cryptoinfra_checkout_url';
	const META_NEEDS_REVIEW = '_cryptoinfra_needs_review';

	/** How many retry suffixes a single checkout tries before giving up. */
	const MAX_ATTEMPTS = 5;

	/** Its own option, outside the settings array; uninstall.php leaves it. */
	const INSTALL_OPTION = 'cryptoinfra_wc_install_id';

	/** @var string this instance's copy of the install id */
	private $install_id = '';

	/** The API's order_id alphabet: letters, digits and . : @ / # - _ (max 128). */
	const ORDER_ID_DISALLOWED = '/[^A-Za-z0-9_.:@\/#-]/';

	public function __construct() {
		$this->id                 = 'cryptoinfra';
		$this->method_title       = __( 'Cryptoinfra', 'cryptoinfra-for-woocommerce' );
		$this->method_description = __( 'Crypto payments (USDT, USDC, BTC and more) through the Cryptoinfra payment page — on its own page, or embedded in your order page. The order is marked paid when the payment confirms.', 'cryptoinfra-for-woocommerce' );
		$this->has_fields         = false;
		$this->supports           = array( 'products' );
		$this->icon               = (string) apply_filters( 'cryptoinfra_wc_icon', '' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = (string) $this->get_option( 'title' );
		$this->description = (string) $this->get_option( 'description' );

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
		add_action( 'woocommerce_api_cryptoinfra', array( $this, 'handle_webhook' ) );
		add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );
		add_action( 'woocommerce_receipt_' . $this->id, array( $this, 'receipt_page' ) );
	}

	// ── settings ────────────────────────────────────────────────────────────

	public function init_form_fields() {
		$callback = $this->callback_url();
		$this->form_fields = array(
			'enabled'         => array(
				'title'   => __( 'Enable/Disable', 'cryptoinfra-for-woocommerce' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable crypto payments', 'cryptoinfra-for-woocommerce' ),
				'default' => 'no',
			),
			'title'           => array(
				'title'       => __( 'Title', 'cryptoinfra-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'What the customer sees at checkout.', 'cryptoinfra-for-woocommerce' ),
				'default'     => __( 'Pay with crypto', 'cryptoinfra-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'description'     => array(
				'title'       => __( 'Description', 'cryptoinfra-for-woocommerce' ),
				'type'        => 'textarea',
				'description' => __( 'Shown under the title at checkout.', 'cryptoinfra-for-woocommerce' ),
				'default'     => __( 'USDT, USDC, BTC and more — pick the coin on the next step.', 'cryptoinfra-for-woocommerce' ),
				'desc_tip'    => true,
			),
			'api_key'         => array(
				'title'       => __( 'API key', 'cryptoinfra-for-woocommerce' ),
				'type'        => 'cryptoinfra_secret',
				'description' => __( 'From the Cryptoinfra dashboard (Projects & API). A sandbox key for sandbox mode, a live key otherwise.', 'cryptoinfra-for-woocommerce' ),
				'default'     => '',
			),
			'callback_secret' => array(
				'title'       => __( 'Callback secret', 'cryptoinfra-for-woocommerce' ),
				'type'        => 'cryptoinfra_secret',
				'description' => sprintf(
					/* translators: %s: the webhook URL of this store */
					__( 'Gateway → Gateway settings in the dashboard. Left empty, it is fetched with the API key when you save. Payment notifications arrive at %s (only an https address receives them; the thank-you page checks the payment either way).', 'cryptoinfra-for-woocommerce' ),
					'<code>' . esc_html( $callback ) . '</code>'
				),
				'default'     => '',
			),
			'display'         => array(
				'title'       => __( 'Payment page', 'cryptoinfra-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Embedded: the customer pays on your own order page, in a frame that fits the page; once paid they land on your thank-you page. Redirect: the customer goes to the Cryptoinfra payment page and comes back.', 'cryptoinfra-for-woocommerce' ),
				'default'     => 'redirect',
				'options'     => array(
					'redirect' => __( 'Redirect to the payment page', 'cryptoinfra-for-woocommerce' ),
					'embedded' => __( 'Embedded on your site', 'cryptoinfra-for-woocommerce' ),
				),
			),
			'embed_theme'     => array(
				'title'       => __( 'Embedded theme', 'cryptoinfra-for-woocommerce' ),
				'type'        => 'select',
				'description' => __( 'Light or dark to match your store; Automatic follows the customer\'s device.', 'cryptoinfra-for-woocommerce' ),
				'default'     => 'light',
				'options'     => array(
					'light' => __( 'Light', 'cryptoinfra-for-woocommerce' ),
					'dark'  => __( 'Dark', 'cryptoinfra-for-woocommerce' ),
					'auto'  => __( 'Automatic', 'cryptoinfra-for-woocommerce' ),
				),
				'desc_tip'    => true,
			),
			'sandbox'         => array(
				'title'       => __( 'Sandbox', 'cryptoinfra-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Use the sandbox (test payments with fake money)', 'cryptoinfra-for-woocommerce' ),
				'default'     => 'no',
			),
			'order_prefix'    => array(
				'title'       => __( 'Order id prefix', 'cryptoinfra-for-woocommerce' ),
				'type'        => 'text',
				'description' => __( 'Optional, e.g. "shop1-". Left empty, a code unique to this site is used (e.g. "3f9a0c1d-1001"), so several stores can share one Cryptoinfra project. Letters, digits and . : @ / # - _ only.', 'cryptoinfra-for-woocommerce' ),
				'default'     => '',
				'desc_tip'    => true,
			),
			'debug'           => array(
				'title'       => __( 'Debug log', 'cryptoinfra-for-woocommerce' ),
				'type'        => 'checkbox',
				'label'       => __( 'Log gateway events to WooCommerce → Status → Logs (source "cryptoinfra"). Keys and secrets are never logged.', 'cryptoinfra-for-woocommerce' ),
				'default'     => 'no',
			),
		);
	}

	/**
	 * A secret field that never prints the saved value back into the page:
	 * blank means "keep what is saved".
	 *
	 * @param string $key  Field key.
	 * @param array  $data Field definition.
	 * @return string
	 */
	public function generate_cryptoinfra_secret_html( $key, $data ) {
		$field_key = $this->get_field_key( $key );
		$data      = wp_parse_args(
			$data,
			array(
				'title'       => '',
				'description' => '',
				'desc_tip'    => false,
			)
		);
		$saved       = '' !== (string) $this->get_option( $key );
		$placeholder = $saved ? __( 'Saved — leave blank to keep it', 'cryptoinfra-for-woocommerce' ) : '';
		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr( $field_key ); ?>"><?php echo wp_kses_post( $data['title'] ); ?> <?php echo $this->get_tooltip_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WC builds it escaped. ?></label>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text"><span><?php echo wp_kses_post( $data['title'] ); ?></span></legend>
					<input class="input-text regular-input" type="password" name="<?php echo esc_attr( $field_key ); ?>" id="<?php echo esc_attr( $field_key ); ?>" value="" autocomplete="new-password" placeholder="<?php echo esc_attr( $placeholder ); ?>" />
					<?php echo $this->get_description_html( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WC runs it through wp_kses_post. ?>
				</fieldset>
			</td>
		</tr>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * @param string      $key   Field key.
	 * @param string|null $value Posted value.
	 * @return string
	 */
	public function validate_cryptoinfra_secret_field( $key, $value ) {
		$value = null === $value ? '' : trim( sanitize_text_field( wp_unslash( (string) $value ) ) );
		return '' === $value ? (string) $this->get_option( $key ) : $value;
	}

	/**
	 * @param string      $key   Field key.
	 * @param string|null $value Posted value.
	 * @return string
	 */
	public function validate_order_prefix_field( $key, $value ) {
		$value = null === $value ? '' : sanitize_text_field( wp_unslash( (string) $value ) );
		return substr( (string) preg_replace( self::ORDER_ID_DISALLOWED, '', $value ), 0, 40 );
	}

	/** Save, then fetch the callback secret with the API key when it was left empty. */
	public function process_admin_options() {
		$saved = parent::process_admin_options();
		if ( '' !== $this->api_key() && '' === $this->callback_secret() ) {
			try {
				$s = $this->client()->settings();
				if ( ! empty( $s['callback_secret'] ) && is_string( $s['callback_secret'] ) ) {
					$this->update_option( 'callback_secret', $s['callback_secret'] );
					if ( class_exists( 'WC_Admin_Settings' ) ) {
						WC_Admin_Settings::add_message( __( 'The callback secret was fetched from Cryptoinfra and saved.', 'cryptoinfra-for-woocommerce' ) );
					}
				} elseif ( class_exists( 'WC_Admin_Settings' ) ) {
					WC_Admin_Settings::add_error( __( 'This API key may not read the callback secret. Paste it from Gateway → Gateway settings.', 'cryptoinfra-for-woocommerce' ) );
				}
			} catch ( \Throwable $e ) {
				$this->log( 'error', 'fetching gateway settings failed: ' . $this->describe( $e ), true );
				if ( class_exists( 'WC_Admin_Settings' ) ) {
					WC_Admin_Settings::add_error( __( 'Could not reach Cryptoinfra with this API key to fetch the callback secret. Check the key and the sandbox setting, or paste the secret yourself.', 'cryptoinfra-for-woocommerce' ) );
				}
			}
		}
		return $saved;
	}

	public function admin_options() {
		$currency = get_woocommerce_currency();
		if ( 'USD' !== $currency ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html(
				sprintf(
					/* translators: %s: the store currency code */
					__( 'Crypto payments are priced in US dollars, and this store sells in %s. The payment method stays hidden at checkout until the store currency is USD (WooCommerce → Settings → General).', 'cryptoinfra-for-woocommerce' ),
					$currency
				)
			) . '</p></div>';
		}
		$key = $this->api_key();
		if ( '' !== $key ) {
			$sandbox_key = 0 === strpos( $key, 'ck_sandbox_' );
			if ( $sandbox_key && ! $this->is_sandbox() ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The saved API key is a sandbox key but Sandbox is off.', 'cryptoinfra-for-woocommerce' ) . '</p></div>';
			} elseif ( ! $sandbox_key && $this->is_sandbox() ) {
				echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Sandbox is on but the saved API key is not a sandbox key.', 'cryptoinfra-for-woocommerce' ) . '</p></div>';
			}
		}
		parent::admin_options();
	}

	// ── availability ────────────────────────────────────────────────────────

	public function is_available() {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}
		if ( '' === $this->api_key() ) {
			return false;
		}
		if ( 'USD' !== get_woocommerce_currency() ) {
			return false;
		}
		return parent::is_available();
	}

	// ── checkout ────────────────────────────────────────────────────────────

	/**
	 * @param int $order_id Order id.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			wc_add_notice( __( 'That order could not be found.', 'cryptoinfra-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}
		$generic = __( 'We could not start the crypto payment. Please try again, or choose another payment method.', 'cryptoinfra-for-woocommerce' );

		if ( 'USD' !== $order->get_currency() ) {
			$this->log( 'error', sprintf( 'order %d is in %s; the gateway takes USD only', $order->get_id(), $order->get_currency() ), true );
			wc_add_notice( $generic, 'error' );
			return array( 'result' => 'failure' );
		}

		try {
			$amount = Client::usd( (string) $order->get_total() );
			$client = $this->client();
		} catch ( \InvalidArgumentException $e ) {
			$this->log( 'error', sprintf( 'order %d: %s', $order->get_id(), $e->getMessage() ), true );
			wc_add_notice( $generic, 'error' );
			return array( 'result' => 'failure' );
		}

		$base = (string) $order->get_meta( self::META_ORDER_BASE );
		if ( '' === $base ) {
			$base = $this->order_reference( $order );
		}
		$attempt = max( 1, (int) $order->get_meta( self::META_ATTEMPT ) );

		$params = array(
			'amount'      => $amount,
			/* translators: %s: order number */
			'description' => substr( sprintf( __( 'Order #%s', 'cryptoinfra-for-woocommerce' ), $order->get_order_number() ), 0, 200 ),
			'return_url'  => $this->get_return_url( $order ),
			'metadata'    => array(
				'platform' => 'woocommerce',
				'order'    => (int) $order->get_id(),
				'install'  => $this->install_id(),
			),
		);
		$email = (string) $order->get_billing_email();
		if ( '' !== $email && is_email( $email ) ) {
			$params['customer_email'] = $email;
		}
		$callback = $this->callback_url();
		if ( 0 === strpos( $callback, 'https://' ) ) {
			$params['callback_url'] = $callback;
		}

		$payment = null;
		$ref     = '';
		try {
			for ( $tries = 0; $tries < self::MAX_ATTEMPTS; $tries++ ) {
				$ref = $this->with_suffix( $base, $attempt );
				try {
					$candidate = $client->createPayment( array( 'order_id' => $ref ) + $params );
				} catch ( ApiException $e ) {
					if ( 'order_id_conflict' === $e->errorCode ) {
						// This reference already has a payment with other terms (the total
						// changed since): open a new one under the next suffix.
						$this->log( 'info', sprintf( 'order %d: %s is taken with other terms, trying the next suffix', $order->get_id(), $ref ) );
						++$attempt;
						continue;
					}
					throw $e;
				}
				if ( null !== $this->ownership_problem( $order, $candidate, false ) ) {
					// Same reference, same terms, but another store's (or another order's)
					// payment: never adopt it, take the next suffix.
					$this->log( 'error', sprintf( 'order %d: %s already belongs to another store or order, trying the next suffix', $order->get_id(), $ref ), true );
					++$attempt;
					continue;
				}
				$action = Webhook::action( (string) ( isset( $candidate['status'] ) ? $candidate['status'] : '' ) );
				if ( 'cancel' === $action ) {
					// The same terms replayed a payment that has expired or was cancelled: a new one.
					$this->log( 'info', sprintf( 'order %d: payment for %s is closed (%s), opening a new one', $order->get_id(), $ref, (string) $candidate['status'] ) );
					++$attempt;
					continue;
				}
				$payment = $candidate;
				break;
			}
		} catch ( ApiException $e ) {
			$this->log( 'error', sprintf( 'order %d: creating the payment failed: %s', $order->get_id(), $this->describe( $e ) ), true );
			wc_add_notice( $generic, 'error' );
			return array( 'result' => 'failure' );
		}

		if ( null === $payment || empty( $payment['id'] ) || empty( $payment['checkout_url'] ) ) {
			$this->log( 'error', sprintf( 'order %d: no usable payment after %d attempts', $order->get_id(), self::MAX_ATTEMPTS ), true );
			wc_add_notice( $generic, 'error' );
			return array( 'result' => 'failure' );
		}

		$order->update_meta_data( self::META_PAYMENT_ID, (string) $payment['id'] );
		$order->update_meta_data( self::META_ORDER_REF, $ref );
		$order->update_meta_data( self::META_ORDER_BASE, $base );
		$order->update_meta_data( self::META_ATTEMPT, (string) $attempt );
		$order->update_meta_data( self::META_CHECKOUT_URL, (string) $payment['checkout_url'] );
		$order->save();

		$action = Webhook::action( (string) $payment['status'] );
		if ( 'paid' === $action ) {
			// Already paid (a replay after a payment the store missed): settle and say thanks.
			// (Lock busy: the webhook is applying it right now; the thank-you page shows the result.)
			$this->apply_with_lock( $order->get_id(), $payment );
			return array(
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			);
		}
		if ( 'review' === $action ) {
			$this->apply_with_lock( $order->get_id(), $payment );
			wc_add_notice( __( 'A payment already arrived for this order and is being reviewed by the store. Please contact us.', 'cryptoinfra-for-woocommerce' ), 'error' );
			return array( 'result' => 'failure' );
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: payment id, 2: order reference, 3: USD amount */
				__( 'Awaiting crypto payment %1$s (reference %2$s, %3$s USD).', 'cryptoinfra-for-woocommerce' ),
				(string) $payment['id'],
				$ref,
				$amount
			)
		);
		if ( ! $order->has_status( 'pending' ) ) {
			$order->set_status( 'pending' );
		}
		$order->save();
		$this->log( 'debug', sprintf( 'order %d: payment %s created for %s (%s USD)', $order->get_id(), (string) $payment['id'], $ref, $amount ) );

		return array(
			'result'   => 'success',
			// embedded: the order's own pay page, where receipt_page() frames the checkout
			'redirect' => $this->is_embedded() ? $order->get_checkout_payment_url( true ) : (string) $payment['checkout_url'],
		);
	}

	/**
	 * The order's pay page in embedded mode: the payment page in a frame on the
	 * store's own page (its theme, header and footer). Once paid, the frame sends
	 * the window to the thank-you page (the payment's return_url).
	 *
	 * @param int $order_id Order id.
	 */
	public function receipt_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$url = (string) $order->get_meta( self::META_CHECKOUT_URL );
		if ( '' === $url || ! $order->has_status( 'pending' ) ) {
			return;
		}
		$theme = (string) $this->get_option( 'embed_theme', 'light' );
		// the bundled script (assets/js/embed.js) turns the box into the frame; without
		// JavaScript the customer still has the link
		wp_enqueue_script( 'cryptoinfra-wc-embed', plugins_url( 'assets/js/embed.js', CRYPTOINFRA_WC_FILE ), array(), CRYPTOINFRA_WC_VERSION, true );
		$label = __( 'Pay with crypto', 'cryptoinfra-for-woocommerce' );
		printf(
			'<div class="cryptoinfra-checkout" data-checkout="%1$s"%2$s data-title="%3$s"><p><a href="%4$s" rel="noopener">%5$s</a></p></div>',
			esc_attr( $url ),
			in_array( $theme, array( 'light', 'dark' ), true ) ? ' data-theme="' . esc_attr( $theme ) . '"' : '',
			esc_attr( $label ),
			esc_url( $url ),
			esc_html( $label )
		);
	}

	/** The payment page embedded in the store's own order page (setting "Payment page"). */
	protected function is_embedded() {
		return 'embedded' === $this->get_option( 'display', 'redirect' );
	}

	// ── webhook ─────────────────────────────────────────────────────────────

	/** woocommerce_api_cryptoinfra — ?wc-api=cryptoinfra or /wc-api/cryptoinfra/. */
	public function handle_webhook() {
		$raw = (string) file_get_contents( 'php://input' );
		list( $status, $body ) = $this->process_webhook( $raw, Webhook::signatureFromRequest() );
		nocache_headers();
		wp_send_json( $body, $status );
	}

	/**
	 * The webhook, minus the HTTP plumbing (so it can be tested).
	 *
	 * @param string      $raw       Raw request body.
	 * @param string|null $signature x-cryptoinfra-signature.
	 * @return array{0:int,1:array} HTTP status and JSON body
	 */
	public function process_webhook( $raw, $signature ) {
		$secret = $this->callback_secret();
		if ( '' === $secret || ! Webhook::verify( (string) $raw, $signature, $secret ) ) {
			$this->log( 'error', '' === $secret ? 'webhook refused: no callback secret is saved' : 'webhook refused: bad signature', true );
			return array( 401, array( 'ok' => false, 'error' => 'bad_signature' ) );
		}
		$event = json_decode( (string) $raw, true );
		$payment_id = is_array( $event ) && isset( $event['id'] ) && is_string( $event['id'] ) ? Webhook::paymentId( sanitize_text_field( $event['id'] ) ) : null;
		if ( null === $payment_id ) {
			return array( 400, array( 'ok' => false, 'error' => 'bad_payload' ) );
		}

		$order = $this->find_order( $payment_id, $event );
		if ( ! $order ) {
			$this->log( 'info', sprintf( 'webhook for %s: no order here has that payment, ignored', $payment_id ) );
			return array( 200, array( 'ok' => true ) );
		}

		// Never act on the body alone: the API's answer is the truth.
		try {
			$payment = $this->client()->getPayment( $payment_id );
		} catch ( \Throwable $e ) {
			$this->log( 'error', sprintf( 'webhook for %s: re-reading the payment failed: %s', $payment_id, $this->describe( $e ) ), true );
			return array( 503, array( 'ok' => false, 'error' => 'reread_failed' ) );
		}

		$result = $this->apply_with_lock( $order->get_id(), $payment );
		if ( null === $result ) {
			// Another request (the thank-you page, a duplicate delivery) holds this
			// payment; the API retries the delivery.
			$this->log( 'info', sprintf( 'webhook for %s on order %d: busy, asking for a retry', $payment_id, $order->get_id() ) );
			return array( 503, array( 'ok' => false, 'error' => 'busy' ) );
		}
		$this->log( 'debug', sprintf( 'webhook for %s on order %d: %s', $payment_id, $order->get_id(), $result ) );
		return array( 200, array( 'ok' => true ) );
	}

	/**
	 * The order a payment belongs to: the one storing its id, else the order its
	 * metadata names (an earlier payment of that order, superseded by a retry).
	 *
	 * @param string $payment_id pay_…
	 * @param array  $event      Verified webhook body.
	 * @return WC_Order|null
	 */
	protected function find_order( $payment_id, array $event ) {
		$hint = null;
		if ( isset( $event['metadata']['order'] ) && is_numeric( $event['metadata']['order'] ) ) {
			$o = wc_get_order( absint( $event['metadata']['order'] ) );
			if ( $o && $o->get_payment_method() === $this->id ) {
				$hint = $o;
				if ( (string) $o->get_meta( self::META_PAYMENT_ID ) === $payment_id ) {
					return $o;
				}
			}
		}
		$found = wc_get_orders(
			array(
				'limit'          => 1,
				'payment_method' => $this->id,
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one indexed lookup per webhook.
					array(
						'key'     => self::META_PAYMENT_ID,
						'value'   => $payment_id,
						'compare' => '=',
					),
				),
			)
		);
		if ( ! empty( $found ) ) {
			return reset( $found );
		}
		return $hint;
	}

	// ── return page ─────────────────────────────────────────────────────────

	/**
	 * woocommerce_thankyou_cryptoinfra: the webhook may be late or blocked, so a
	 * pending order re-reads its payment here too.
	 *
	 * @param int $order_id Order id.
	 */
	public function thankyou_page( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order ) {
			return;
		}
		$this->refresh_order( $order );
		if ( $order->has_status( 'pending' ) ) {
			echo '<p class="cryptoinfra-pending">' . esc_html__( 'Your crypto payment is being confirmed on the network. Your order updates as soon as it is — you will get an email.', 'cryptoinfra-for-woocommerce' ) . '</p>';
		}
	}

	/**
	 * Re-read a pending order's payment and apply it.
	 *
	 * @param WC_Order $order Order.
	 * @return string what was done
	 */
	public function refresh_order( $order ) {
		if ( ! $order->has_status( 'pending' ) ) {
			return 'not_pending';
		}
		$payment_id = (string) $order->get_meta( self::META_PAYMENT_ID );
		if ( '' === $payment_id ) {
			return 'no_payment';
		}
		try {
			$payment = $this->client()->getPayment( $payment_id );
		} catch ( \Throwable $e ) {
			$this->log( 'error', sprintf( 'order %d: re-reading payment %s failed: %s', $order->get_id(), $payment_id, $this->describe( $e ) ), true );
			return 'reread_failed';
		}
		$result = $this->apply_with_lock( $order->get_id(), $payment );
		return null === $result ? 'busy' : $result;
	}

	/**
	 * apply_payment under a MySQL named lock per payment, on a freshly loaded
	 * order: the webhook and the thank-you page can arrive in the same second,
	 * and only one of them may complete the order.
	 *
	 * @param int   $order_id Order id.
	 * @param array $payment  Payment as read from the API.
	 * @return string|null what was done, or null when the lock was not obtained
	 */
	public function apply_with_lock( $order_id, array $payment ) {
		global $wpdb;
		$id   = (string) preg_replace( '/[^A-Za-z0-9_]/', '', (string) ( isset( $payment['id'] ) ? $payment['id'] : '' ) );
		$name = substr( 'cryptoinfra_' . $id, 0, 64 );
		// a MySQL named lock: nothing to cache, it is the database's own mutex
		$got  = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $name, 10 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( '1' !== (string) $got ) {
			$this->log( 'error', sprintf( 'order %d: could not take the lock %s', (int) $order_id, $name ), true );
			return null;
		}
		try {
			$fresh = $this->fresh_order( (int) $order_id ); // the other request may have just paid it
			if ( ! $fresh ) {
				return 'no_order';
			}
			return $this->apply_payment( $fresh, $payment );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	// ── status → order (shared by the webhook and the return page) ──────────

	/**
	 * Map a payment READ FROM THE API onto the order. Idempotent.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $payment GET /v1/payments/{id}.
	 * @return string what was done
	 */
	public function apply_payment( $order, array $payment ) {
		$payment_id = (string) ( isset( $payment['id'] ) ? $payment['id'] : '' );
		$status     = (string) ( isset( $payment['status'] ) ? $payment['status'] : '' );
		$action     = Webhook::action( $status );

		// A payment this order is no longer waiting on (superseded by a retry).
		$stored_id = (string) $order->get_meta( self::META_PAYMENT_ID );
		if ( '' !== $stored_id && $stored_id !== $payment_id ) {
			if ( 'paid' !== $action && 'review' !== $action ) {
				return 'ignored_stale';
			}
			return $this->hold_for_review(
				$order,
				sprintf(
					/* translators: 1: payment id, 2: status, 3: payment id the order waits on */
					__( 'An earlier crypto payment %1$s for this order reads %2$s; the order is waiting on %3$s. Check both in the Cryptoinfra dashboard before fulfilling.', 'cryptoinfra-for-woocommerce' ),
					$payment_id,
					$status,
					$stored_id
				)
			);
		}

		if ( 'wait' === $action ) {
			return 'waiting';
		}

		// The payment must be this order's, for this order's price, in USD.
		$problem = $this->mismatch( $order, $payment );
		if ( null !== $problem ) {
			if ( 'cancel' === $action ) {
				return 'ignored_mismatch';
			}
			$this->log( 'error', sprintf( 'order %d: payment %s does not match: %s', $order->get_id(), $payment_id, $problem ), true );
			return $this->hold_for_review(
				$order,
				sprintf(
					/* translators: 1: payment id, 2: status, 3: what does not match */
					__( 'Crypto payment %1$s reads %2$s but does not match this order (%3$s). The order was NOT completed — check it in the Cryptoinfra dashboard.', 'cryptoinfra-for-woocommerce' ),
					$payment_id,
					$status,
					$problem
				)
			);
		}

		if ( 'paid' === $action ) {
			if ( $order->is_paid() ) {
				return 'already_paid';
			}
			$order->add_order_note(
				sprintf(
					/* translators: 1: payment id, 2: status, 3: amount paid with coin */
					__( 'Crypto payment %1$s is %2$s (%3$s).', 'cryptoinfra-for-woocommerce' ),
					$payment_id,
					$status,
					$this->paid_summary( $payment )
				)
			);
			$order->payment_complete( $payment_id );
			return 'completed';
		}

		if ( 'review' === $action ) {
			if ( $order->is_paid() ) {
				return 'already_paid';
			}
			$why = 'underpaid' === $status
				? __( 'less than the price arrived before the deadline', 'cryptoinfra-for-woocommerce' )
				: __( 'the money arrived after the deadline', 'cryptoinfra-for-woocommerce' );
			return $this->hold_for_review(
				$order,
				sprintf(
					/* translators: 1: payment id, 2: status, 3: reason, 4: amount summary */
					__( 'Crypto payment %1$s is %2$s: %3$s (%4$s). Decide by hand: complete the order, or refund from the Cryptoinfra dashboard.', 'cryptoinfra-for-woocommerce' ),
					$payment_id,
					$status,
					$why,
					$this->paid_summary( $payment )
				)
			);
		}

		// 'cancel': nothing arrived and the payment closed.
		if ( $order->is_paid() || ! $order->has_status( array( 'pending', 'on-hold' ) ) || '' !== (string) $order->get_meta( self::META_NEEDS_REVIEW ) ) {
			return 'unchanged';
		}
		$order->update_status(
			'cancelled',
			sprintf(
				/* translators: 1: payment id, 2: status */
				__( 'Crypto payment %1$s is %2$s: nothing arrived before the deadline.', 'cryptoinfra-for-woocommerce' ),
				$payment_id,
				$status
			)
		);
		return 'cancelled';
	}

	/**
	 * @param WC_Order $order Order.
	 * @param string   $note  Why.
	 * @return string
	 */
	protected function hold_for_review( $order, $note ) {
		if ( $order->is_paid() ) {
			if ( '' === (string) $order->get_meta( self::META_NEEDS_REVIEW ) ) {
				$order->update_meta_data( self::META_NEEDS_REVIEW, '1' );
				$order->add_order_note( $note );
				$order->save();
			}
			return 'noted';
		}
		if ( $order->has_status( 'on-hold' ) && '' !== (string) $order->get_meta( self::META_NEEDS_REVIEW ) ) {
			return 'already_on_hold';
		}
		$order->update_meta_data( self::META_NEEDS_REVIEW, '1' );
		$order->update_status( 'on-hold', $note );
		return 'on_hold';
	}

	/**
	 * @param WC_Order $order   Order.
	 * @param array    $payment Payment as read from the API.
	 * @return string|null what does not match, or null
	 */
	protected function mismatch( $order, array $payment ) {
		$owner = $this->ownership_problem( $order, $payment, true );
		if ( null !== $owner ) {
			return $owner;
		}
		$currency = (string) ( isset( $payment['currency'] ) ? $payment['currency'] : '' );
		if ( 'USD' !== $currency ) {
			return sprintf( 'currency %s, expected USD', $currency );
		}
		try {
			$want = Client::usd( (string) $order->get_total() );
		} catch ( \InvalidArgumentException $e ) {
			return 'the order total is not a payable amount';
		}
		try {
			$have = Client::usd( (string) ( isset( $payment['amount'] ) ? $payment['amount'] : '' ) );
		} catch ( \InvalidArgumentException $e ) {
			$have = (string) ( isset( $payment['amount'] ) ? $payment['amount'] : '' );
		}
		if ( $have !== $want ) {
			return sprintf( 'amount %s USD, order total %s USD', $have, $want );
		}
		return null;
	}

	/**
	 * Is this payment this store's, for this order? metadata.install must be this
	 * site's install id and metadata.order this order's id (and, once stored,
	 * order_id the reference this order sent).
	 *
	 * @param WC_Order $order      Order.
	 * @param array    $payment    Payment as read from the API.
	 * @param bool     $check_ref  Also compare order_id with the stored reference.
	 * @return string|null the problem, or null
	 */
	protected function ownership_problem( $order, array $payment, $check_ref ) {
		$meta    = isset( $payment['metadata'] ) && is_array( $payment['metadata'] ) ? $payment['metadata'] : array();
		$install = isset( $meta['install'] ) && is_scalar( $meta['install'] ) ? (string) $meta['install'] : '';
		if ( $install !== $this->install_id() ) {
			return sprintf( 'payment belongs to another store (install %s, this store is %s)', '' === $install ? 'missing' : $install, $this->install_id() );
		}
		$for = isset( $meta['order'] ) && is_scalar( $meta['order'] ) ? (string) $meta['order'] : '';
		if ( $for !== (string) $order->get_id() ) {
			return sprintf( 'payment belongs to another order (order %s, expected %d)', '' === $for ? 'missing' : $for, $order->get_id() );
		}
		if ( $check_ref ) {
			$ref = (string) $order->get_meta( self::META_ORDER_REF );
			$got = (string) ( isset( $payment['order_id'] ) ? $payment['order_id'] : '' );
			if ( '' === $ref || $got !== $ref ) {
				return sprintf( 'order id %s, expected %s', $got, $ref );
			}
		}
		return null;
	}

	/**
	 * This site's install id: 8 lowercase hex, in its own option
	 * (cryptoinfra_wc_install_id). Made on first use; a value from 1.0.0's
	 * settings array (`install_id`) is migrated, never replaced. Never
	 * regenerated, and not deleted on uninstall.
	 *
	 * @return string
	 */
	public function install_id() {
		if ( self::valid_install_id( $this->install_id ) ) {
			return $this->install_id;
		}
		$id = (string) get_option( self::INSTALL_OPTION, '' );
		if ( ! self::valid_install_id( $id ) ) {
			$id = $this->create_install_id();
		}
		$this->install_id = $id;
		return $id;
	}

	/**
	 * Migrate or make the install id, under a named lock so two first requests
	 * cannot each make a different one. Inside the lock the option is read
	 * again past the cache: the other request may have just written it.
	 *
	 * @return string
	 */
	private function create_install_id() {
		global $wpdb;
		$locked = isset( $wpdb ) && '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', self::INSTALL_OPTION, 10 ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		try {
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( self::INSTALL_OPTION, 'options' );
				wp_cache_delete( 'notoptions', 'options' );
				wp_cache_delete( 'alloptions', 'options' );
			}
			$id = (string) get_option( self::INSTALL_OPTION, '' );
			if ( self::valid_install_id( $id ) ) {
				return $id;
			}
			// 1.0.0 kept it in the settings array: carry that value over.
			$settings = get_option( $this->get_option_key(), array() );
			$id       = is_array( $settings ) && isset( $settings['install_id'] ) ? (string) $settings['install_id'] : '';
			if ( ! self::valid_install_id( $id ) ) {
				$id = (string) $this->get_option( 'install_id', '' );
			}
			if ( ! self::valid_install_id( $id ) ) {
				$id = bin2hex( random_bytes( 4 ) );
			}
			update_option( self::INSTALL_OPTION, $id, false );
			return $id;
		} finally {
			if ( $locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::INSTALL_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * @param string $id Candidate.
	 * @return bool
	 */
	private static function valid_install_id( $id ) {
		return is_string( $id ) && 1 === preg_match( '/^[0-9a-f]{8}$/', $id );
	}

	/**
	 * "49.99 USDT of 49.99, paid 49.99" — the coin side of a payment, for notes.
	 *
	 * @param array $p Payment.
	 * @return string
	 */
	protected function paid_summary( array $p ) {
		$symbol = isset( $p['symbol'] ) && is_string( $p['symbol'] ) ? $p['symbol'] : ( isset( $p['asset_id'] ) ? (string) $p['asset_id'] : '' );
		$parts  = array();
		if ( isset( $p['amount'] ) ) {
			$parts[] = sprintf( 'price %s USD', (string) $p['amount'] );
		}
		if ( isset( $p['payer_amount'] ) && null !== $p['payer_amount'] ) {
			$parts[] = trim( sprintf( 'asked %s %s', (string) $p['payer_amount'], $symbol ) );
		}
		if ( isset( $p['paid_amount'] ) && null !== $p['paid_amount'] ) {
			$parts[] = trim( sprintf( 'paid %s %s', (string) $p['paid_amount'], $symbol ) );
		}
		if ( ! empty( $p['paid_late_amount'] ) && '0' !== (string) $p['paid_late_amount'] ) {
			$parts[] = trim( sprintf( 'late %s %s', (string) $p['paid_late_amount'], $symbol ) );
		}
		return implode( ', ', $parts );
	}

	// ── plumbing ────────────────────────────────────────────────────────────

	/**
	 * The order as the database has it NOW. wc_get_order() alone answers from
	 * this request's caches (the order was already loaded to find it), which
	 * would hide a payment_complete() another request just committed — seen live:
	 * three simultaneous webhooks each completed the same order.
	 *
	 * @param int $order_id Order id.
	 * @return WC_Order|false
	 */
	protected function fresh_order( $order_id ) {
		if ( function_exists( 'wc_get_container' ) && class_exists( '\\Automattic\\WooCommerce\\Caches\\OrderCache' ) ) {
			try {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
			} catch ( \Throwable $e ) {
				// no order cache on this version: nothing to clear
				unset( $e );
			}
		}
		if ( function_exists( 'clean_post_cache' ) ) {
			clean_post_cache( $order_id ); // posts storage, and HPOS's placeholder post
		}
		return wc_get_order( $order_id );
	}

	/**
	 * The API client. Its options pass through the filter
	 * 'cryptoinfra_wc_client_options' (array $opts, Cryptoinfra_WC_Gateway $gateway):
	 * for development and tests only — e.g. `base_url` to point at a local
	 * sandbox, or `transport` to record requests. A live store needs no filter.
	 *
	 * @return Client
	 */
	protected function client() {
		$opts = array(
			'sandbox'    => $this->is_sandbox(),
			'user_agent' => 'cryptoinfra-for-woocommerce/' . ( defined( 'CRYPTOINFRA_WC_VERSION' ) ? CRYPTOINFRA_WC_VERSION : '1.0.0' )
				. ( defined( 'WC_VERSION' ) ? ' woocommerce/' . WC_VERSION : '' ),
		);
		$opts = apply_filters( 'cryptoinfra_wc_client_options', $opts, $this );
		return new Client( $this->api_key(), is_array( $opts ) ? $opts : array() );
	}

	/**
	 * prefix + order number, in the API's order_id alphabet (else the order id).
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	protected function order_reference( $order ) {
		$prefix = (string) preg_replace( self::ORDER_ID_DISALLOWED, '', (string) $this->get_option( 'order_prefix' ) );
		if ( '' === $prefix ) {
			$prefix = $this->install_id() . '-';
		}
		$number = (string) preg_replace( self::ORDER_ID_DISALLOWED, '-', (string) $order->get_order_number() );
		if ( '' === trim( $number, '-' ) ) {
			$number = (string) $order->get_id();
		}
		// room for a "-NN" retry suffix inside the API's 128
		return substr( $prefix . $number, 0, 120 );
	}

	/**
	 * @param string $base    Reference.
	 * @param int    $attempt 1, 2, …
	 * @return string
	 */
	protected function with_suffix( $base, $attempt ) {
		return $attempt > 1 ? $base . '-' . $attempt : $base;
	}

	/** @return string */
	protected function callback_url() {
		if ( function_exists( 'WC' ) && WC() ) {
			return (string) WC()->api_request_url( 'cryptoinfra' );
		}
		return '';
	}

	/** @return string */
	protected function api_key() {
		return trim( (string) $this->get_option( 'api_key' ) );
	}

	/** @return string */
	protected function callback_secret() {
		return trim( (string) $this->get_option( 'callback_secret' ) );
	}

	/** @return bool */
	protected function is_sandbox() {
		return 'yes' === $this->get_option( 'sandbox' );
	}

	/**
	 * @param \Throwable $e Error.
	 * @return string
	 */
	protected function describe( $e ) {
		if ( $e instanceof ApiException ) {
			return sprintf( '%s (HTTP %d): %s', $e->errorCode, $e->httpStatus, $e->getMessage() );
		}
		return get_class( $e ) . ': ' . $e->getMessage();
	}

	/**
	 * wc_get_logger, source "cryptoinfra". Errors are always logged, the rest
	 * only with the Debug log setting on. The key and the secret are scrubbed.
	 *
	 * @param string $level  debug|info|error.
	 * @param string $message Message.
	 * @param bool   $always  Log even with debug off.
	 */
	protected function log( $level, $message, $always = false ) {
		if ( ! $always && 'yes' !== $this->get_option( 'debug' ) ) {
			return;
		}
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		foreach ( array( $this->api_key(), $this->callback_secret() ) as $secret ) {
			if ( strlen( $secret ) >= 8 ) {
				$message = str_replace( $secret, '[redacted]', $message );
			}
		}
		wc_get_logger()->log( $level, $message, array( 'source' => 'cryptoinfra' ) );
	}
}

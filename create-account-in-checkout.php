<?php
/**
 * Plugin Name: Create Account in Checkout
 * Description: Shows a sign-in/sign-up popup on WooCommerce checkout for logged-out users and creates/logs in customers with a one-time email code.
 * Version: 1.0.0
 * Author: Sablu Hasan
 * Author URI: https://sablu-hasan.vercel.app/
 * Requires Plugins: woocommerce
 * Text Domain: create-account-in-checkout
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class CAC_Create_Account_In_Checkout {
	private const NONCE_ACTION = 'cac_checkout_auth';
	private const OTP_TTL      = 10 * MINUTE_IN_SECONDS;
	private const LOGO_URL     = 'https://www.pepstationlabs.com/wp-content/uploads/2026/06/Untitled-design-2026-06-10T063434.660.png';
	private const RESEARCHER_GLOSSARY = '1';

	private bool $popup_rendered = false;

	public function __construct() {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'body_class', array( $this, 'add_body_class' ) );
		add_filter( 'the_content', array( $this, 'inject_popup_into_checkout_content' ), 5 );
		add_action( 'woocommerce_before_checkout_form', array( $this, 'render_popup' ), 1 );
		add_action( 'wp_footer', array( $this, 'render_popup' ), 1 );
		add_action( 'wp_ajax_nopriv_cac_send_checkout_code', array( $this, 'send_checkout_code' ) );
		add_action( 'wp_ajax_nopriv_cac_verify_checkout_code', array( $this, 'verify_checkout_code' ) );
	}

	public function add_body_class( array $classes ): array {
		if ( $this->should_show_popup() ) {
			$classes[] = 'cac-checkout-auth-active';
		}

		return $classes;
	}

	public function inject_popup_into_checkout_content( string $content ): string {
		if ( ! is_main_query() || ! in_the_loop() || $this->popup_rendered || ! $this->should_show_popup() ) {
			return $content;
		}

		ob_start();
		$this->render_popup();
		$popup = ob_get_clean();

		return $popup . $content;
	}

	public function enqueue_assets(): void {
		if ( ! $this->should_show_popup() ) {
			return;
		}	

		wp_register_style( 'cac-checkout-auth', false, array(), '1.0.0' );
		wp_enqueue_style( 'cac-checkout-auth' );
		wp_add_inline_style( 'cac-checkout-auth', $this->get_css() );

		wp_register_script( 'cac-checkout-auth', false, array(), '1.0.0', true );
		wp_enqueue_script( 'cac-checkout-auth' );
		wp_add_inline_script(
			'cac-checkout-auth',
			'window.cacCheckoutAuth = ' . wp_json_encode(
				array(
					'ajaxUrl' => admin_url( 'admin-ajax.php' ),
					'nonce'   => wp_create_nonce( self::NONCE_ACTION ),
				)
			) . ';',
			'before'
		);
		wp_add_inline_script( 'cac-checkout-auth', $this->get_js() );
	}

	public function render_popup(): void {
		if ( $this->popup_rendered || ! $this->should_show_popup() ) {
			return;
		}

		$this->popup_rendered = true;
		?>
		<div class="cac-checkout-lock" role="dialog" aria-modal="true" aria-labelledby="cac-auth-title">
			<div class="cac-checkout-lock__shell">
				<p class="cac-checkout-lock__eyebrow"><?php esc_html_e( 'Checkout', 'create-account-in-checkout' ); ?></p>
				<h2><?php esc_html_e( 'Sign in to complete your order', 'create-account-in-checkout' ); ?></h2>
				<p class="cac-checkout-lock__subcopy"><?php esc_html_e( "Create your password - we'll also send a one-time code.", 'create-account-in-checkout' ); ?></p>

				<div class="cac-auth-card">
					<div class="cac-auth-card__mark<?php echo self::LOGO_URL ? ' has-logo' : ''; ?>" aria-hidden="true">
						<?php if ( self::LOGO_URL ) : ?>
							<img src="<?php echo esc_url( self::LOGO_URL ); ?>" alt="">
						<?php else : ?>
							<span></span>
						<?php endif; ?>
					</div>
					<h3 id="cac-auth-title"><?php esc_html_e( 'Sign in or sign up', 'create-account-in-checkout' ); ?></h3>
					<p><?php esc_html_e( "We'll email you a one-time code.", 'create-account-in-checkout' ); ?></p>

					<form class="cac-auth-form" novalidate>
						<div class="cac-auth-form__step is-active" data-cac-step="email">
							<div class="cac-auth-grid">
								<div class="cac-auth-field">
									<label for="cac-first-name"><?php esc_html_e( 'First name', 'create-account-in-checkout' ); ?></label>
									<input id="cac-first-name" name="first_name" type="text" autocomplete="given-name" required>
								</div>

								<div class="cac-auth-field">
									<label for="cac-last-name"><?php esc_html_e( 'Last name', 'create-account-in-checkout' ); ?></label>
									<input id="cac-last-name" name="last_name" type="text" autocomplete="family-name" required>
								</div>
							</div>

							<div class="cac-auth-grid">
								<div class="cac-auth-field">
									<label for="cac-auth-email"><?php esc_html_e( 'Email address', 'create-account-in-checkout' ); ?></label>
									<input id="cac-auth-email" name="email" type="email" autocomplete="email" placeholder="you@example.com" required>
								</div>

								<div class="cac-auth-field">
									<label for="cac-auth-password"><?php esc_html_e( 'Password', 'create-account-in-checkout' ); ?></label>
									<input id="cac-auth-password" name="password" type="password" autocomplete="new-password" minlength="8" required>
								</div>
							</div>

							<div class="cac-auth-grid">
								<div class="cac-auth-field">
									<label for="cac-date-of-birth"><?php esc_html_e( 'Date of Birth', 'create-account-in-checkout' ); ?></label>
									<input id="cac-date-of-birth" name="date_of_birth" type="date" max="<?php echo esc_attr( $this->get_minimum_age_birthdate() ); ?>" required>
								</div>

								<div class="cac-auth-field">
									<label for="cac-researcher-type"><?php esc_html_e( 'What type of researcher are you?', 'create-account-in-checkout' ); ?></label>
									<select id="cac-researcher-type" name="what_type_of_researcher_are_you" required>
										<option value=""><?php esc_html_e( 'Select researcher type', 'create-account-in-checkout' ); ?></option>
										<?php $researcher_type_options = $this->get_researcher_type_options(); ?>
										<?php if ( $researcher_type_options ) : ?>
											<?php foreach ( $researcher_type_options as $value => $label ) : ?>
												<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
											<?php endforeach; ?>
										<?php else : ?>
											<option value="" disabled><?php esc_html_e( 'Researcher options not found', 'create-account-in-checkout' ); ?></option>
										<?php endif; ?>
									</select>
								</div>
							</div>

							<label class="cac-auth-check" for="cac-accept-terms">
								<input id="cac-accept-terms" name="accept_terms" type="checkbox" value="1" required>
								<span>
									<?php esc_html_e( 'Accept', 'create-account-in-checkout' ); ?>
									<a href="https://www.pepstationlabs.com/terms-and-conditions/" target="_blank" rel="noopener noreferrer">
										<?php esc_html_e( 'Terms & Conditions', 'create-account-in-checkout' ); ?>
									</a>
								</span>
							</label>

							<button type="submit" class="cac-auth-button">
								<?php esc_html_e( 'Sign in or sign up', 'create-account-in-checkout' ); ?>
								<span aria-hidden="true">-></span>
							</button>
						</div>

						<div class="cac-auth-form__step" data-cac-step="code">
							<label for="cac-auth-code"><?php esc_html_e( 'One-time code', 'create-account-in-checkout' ); ?></label>
							<input id="cac-auth-code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="123456" required>
							<button type="submit" class="cac-auth-button">
								<?php esc_html_e( 'Verify code', 'create-account-in-checkout' ); ?>
								<span aria-hidden="true">-></span>
							</button>
							<button type="button" class="cac-auth-link" data-cac-back>
								<?php esc_html_e( 'Use a different email', 'create-account-in-checkout' ); ?>
							</button>
						</div>

						<div class="cac-auth-message" role="status" aria-live="polite"></div>
					</form>
				</div>
			</div>
		</div>
		<?php
	}

	public function send_checkout_code(): void {
		$this->verify_nonce();

		$first_name      = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( $_POST['first_name'] ) ) : '';
		$last_name       = isset( $_POST['last_name'] ) ? sanitize_text_field( wp_unslash( $_POST['last_name'] ) ) : '';
		$email           = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$password        = isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : '';
		$date_of_birth   = isset( $_POST['date_of_birth'] ) ? sanitize_text_field( wp_unslash( $_POST['date_of_birth'] ) ) : '';
		$researcher_type = isset( $_POST['what_type_of_researcher_are_you'] ) ? sanitize_text_field( wp_unslash( $_POST['what_type_of_researcher_are_you'] ) ) : '';
		$accept_terms    = isset( $_POST['accept_terms'] ) && '1' === (string) wp_unslash( $_POST['accept_terms'] );

		if ( '' === $first_name || '' === $last_name ) {
			wp_send_json_error( array( 'message' => __( 'Please enter your first and last name.', 'create-account-in-checkout' ) ), 400 );
		}

		if ( ! $accept_terms ) {
			wp_send_json_error( array( 'message' => __( 'Please accept the Terms & Conditions.', 'create-account-in-checkout' ) ), 400 );
		}

		if ( ! is_email( $email ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'create-account-in-checkout' ) ), 400 );
		}

		if ( ! email_exists( $email ) && strlen( $password ) < 8 ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a password with at least 8 characters.', 'create-account-in-checkout' ) ), 400 );
		}

		if ( ! $this->is_valid_date_of_birth( $date_of_birth ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid date of birth.', 'create-account-in-checkout' ) ), 400 );
		}

		if ( ! $this->is_customer_21_or_older( $date_of_birth ) ) {
			wp_send_json_error( array( 'message' => __( 'You must be at least 21 years old to create an account.', 'create-account-in-checkout' ) ), 400 );
		}

		$researcher_type_options = $this->get_researcher_type_options();

		if ( ! $researcher_type_options ) {
			wp_send_json_error( array( 'message' => __( 'Researcher type options are not available. Please check the JetEngine glossary.', 'create-account-in-checkout' ) ), 400 );
		}

		if ( ! array_key_exists( $researcher_type, $researcher_type_options ) ) {
			wp_send_json_error( array( 'message' => __( 'Please select what type of researcher you are.', 'create-account-in-checkout' ) ), 400 );
		}

		$rate_key = 'cac_otp_rate_' . md5( strtolower( $email ) . wp_get_session_token() );
		if ( get_transient( $rate_key ) ) {
			wp_send_json_error( array( 'message' => __( 'Please wait a moment before requesting another code.', 'create-account-in-checkout' ) ), 429 );
		}

		$code = (string) wp_rand( 100000, 999999 );
		set_transient(
			$this->get_otp_key( $email ),
			wp_hash_password( $code ),
			self::OTP_TTL
		);
		set_transient(
			$this->get_profile_key( $email ),
			array(
				'first_name'                       => $first_name,
				'last_name'                        => $last_name,
				'password'                         => $password,
				'date_of_birth'                    => $date_of_birth,
				'what_type_of_researcher_are_you' => $researcher_type,
			),
			self::OTP_TTL
		);
		set_transient( $rate_key, 1, MINUTE_IN_SECONDS );

		$subject = sprintf(
			/* translators: %s: site name */
			__( 'Your %s checkout code', 'create-account-in-checkout' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);

		$message = sprintf(
			/* translators: 1: one-time code, 2: expiry in minutes */
			__( "Your checkout sign-in code is: %1\$s\n\nThis code expires in %2\$d minutes.", 'create-account-in-checkout' ),
			$code,
			(int) ( self::OTP_TTL / MINUTE_IN_SECONDS )
		);

		if ( ! wp_mail( $email, $subject, $message ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not send the code. Please try again.', 'create-account-in-checkout' ) ), 500 );
		}

		wp_send_json_success( array( 'message' => __( 'Code sent. Please check your email.', 'create-account-in-checkout' ) ) );
	}

	public function verify_checkout_code(): void {
		$this->verify_nonce();

		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$code  = isset( $_POST['code'] ) ? preg_replace( '/\D+/', '', (string) wp_unslash( $_POST['code'] ) ) : '';

		if ( ! is_email( $email ) || 6 !== strlen( $code ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter the email and 6-digit code.', 'create-account-in-checkout' ) ), 400 );
		}

		$key  = $this->get_otp_key( $email );
		$hash = get_transient( $key );

		if ( ! $hash || ! wp_check_password( $code, $hash ) ) {
			wp_send_json_error( array( 'message' => __( 'That code is invalid or expired.', 'create-account-in-checkout' ) ), 400 );
		}

		delete_transient( $key );

		$user = get_user_by( 'email', $email );
		if ( ! $user ) {
			$profile = get_transient( $this->get_profile_key( $email ) );
			$password = is_array( $profile ) && ! empty( $profile['password'] ) ? (string) $profile['password'] : wp_generate_password( 24, true );
			$user_id = wc_create_new_customer( $email, $this->generate_username( $email ), $password );

			if ( is_wp_error( $user_id ) ) {
				wp_send_json_error( array( 'message' => $user_id->get_error_message() ), 400 );
			}

			$wp_user = new WP_User( $user_id );
			$wp_user->set_role( 'subscriber' );

			$user = get_user_by( 'id', $user_id );
		}

		$this->save_customer_meta( $user->ID, $email );

		wp_set_current_user( $user->ID );
		wp_set_auth_cookie( $user->ID, true );

		if ( function_exists( 'wc_set_customer_auth_cookie' ) ) {
			wc_set_customer_auth_cookie( $user->ID );
		}

		wp_send_json_success( array( 'message' => __( 'Signed in. Returning to checkout...', 'create-account-in-checkout' ) ) );
	}

	private function should_show_popup(): bool {
		return function_exists( 'is_checkout' )
			&& is_checkout()
			&& ! is_user_logged_in()
			&& ! is_order_received_page();
	}

	private function verify_nonce(): void {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh and try again.', 'create-account-in-checkout' ) ), 403 );
		}
	}

	private function get_otp_key( string $email ): string {
		return 'cac_otp_' . md5( strtolower( $email ) );
	}

	private function get_profile_key( string $email ): string {
		return 'cac_profile_' . md5( strtolower( $email ) );
	}

	private function get_researcher_type_options(): array {
		$options = $this->get_jet_engine_glossary_options( self::RESEARCHER_GLOSSARY );

		if ( ! $options ) {
			$options = array(
				'private'    => __( 'Private Researcher', 'create-account-in-checkout' ),
				'lap'        => __( 'Lab/Company Researcher', 'create-account-in-checkout' ),
				'government' => __( 'Government Entity Researcher', 'create-account-in-checkout' ),
			);
		}

		return apply_filters( 'cac_researcher_type_options', $options );
	}

	private function get_jet_engine_glossary_options( string $glossary_name ): array {
		$options = $this->get_jet_engine_glossary_options_from_manager( $glossary_name );

		if ( $options ) {
			return $options;
		}

		return $this->get_jet_engine_glossary_options_from_wp_options( $glossary_name );
	}

	private function get_jet_engine_glossary_options_from_manager( string $glossary_name ): array {
		if ( ! function_exists( 'jet_engine' ) || empty( jet_engine()->glossaries ) ) {
			return array();
		}

		$glossaries = jet_engine()->glossaries;
		$candidates = array();
		$direct_id  = absint( $glossary_name );

		if ( $direct_id ) {
			foreach ( array( 'get_glossary', 'get_item', 'get' ) as $method ) {
				if ( is_callable( array( $glossaries, $method ) ) ) {
					$glossary = $glossaries->{$method}( $direct_id );

					if ( $glossary ) {
						return $this->normalize_glossary_options( $glossary );
					}
				}
			}
		}

		foreach ( array( 'get_glossaries', 'get_items', 'get_all' ) as $method ) {
			if ( is_callable( array( $glossaries, $method ) ) ) {
				$candidates = $glossaries->{$method}();
				break;
			}
		}

		if ( ! is_array( $candidates ) ) {
			return array();
		}

		foreach ( $candidates as $key => $glossary ) {
			if ( ! $this->is_matching_glossary( $glossary, $glossary_name, $key ) ) {
				continue;
			}

			return $this->normalize_glossary_options( $glossary );
		}

		return array();
	}

	private function get_jet_engine_glossary_options_from_wp_options( string $glossary_name ): array {
		$option_names = array(
			'jet_engine_glossaries',
			'jet_engine_glossary',
			'jet_engine_glossaries_list',
			'jet_engine_glossary_' . $glossary_name,
			'jet_engine_glossaries_' . $glossary_name,
		);

		foreach ( $option_names as $option_name ) {
			$glossaries = get_option( $option_name );

			if ( ! is_array( $glossaries ) ) {
				continue;
			}

			if ( $this->is_single_glossary( $glossaries ) && $this->is_matching_glossary( $glossaries, $glossary_name, $glossary_name ) ) {
				return $this->normalize_glossary_options( $glossaries );
			}

			if ( array_key_exists( $glossary_name, $glossaries ) && is_array( $glossaries[ $glossary_name ] ) ) {
				return $this->normalize_glossary_options( $glossaries[ $glossary_name ] );
			}

			foreach ( $glossaries as $key => $glossary ) {
				if ( ! $this->is_matching_glossary( $glossary, $glossary_name, $key ) ) {
					continue;
				}

				return $this->normalize_glossary_options( $glossary );
			}
		}

		return $this->get_jet_engine_glossary_options_from_option_search( $glossary_name );
	}

	private function get_jet_engine_glossary_options_from_option_search( string $glossary_name ): array {
		global $wpdb;

		if ( empty( $wpdb ) ) {
			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT 50",
				'%glossar%'
			),
			ARRAY_A
		);

		if ( ! $rows ) {
			return array();
		}

		foreach ( $rows as $row ) {
			$value = maybe_unserialize( $row['option_value'] );

			if ( ! is_array( $value ) ) {
				continue;
			}

			if ( $this->is_single_glossary( $value ) && $this->is_matching_glossary( $value, $glossary_name, $row['option_name'] ) ) {
				return $this->normalize_glossary_options( $value );
			}

			if ( array_key_exists( $glossary_name, $value ) && is_array( $value[ $glossary_name ] ) ) {
				return $this->normalize_glossary_options( $value[ $glossary_name ] );
			}

			foreach ( $value as $key => $glossary ) {
				if ( ! $this->is_matching_glossary( $glossary, $glossary_name, $key ) ) {
					continue;
				}

				return $this->normalize_glossary_options( $glossary );
			}
		}

		return array();
	}

	private function is_single_glossary( array $value ): bool {
		foreach ( array( 'fields', 'options', 'items', 'glossary_items', 'choices' ) as $key ) {
			if ( isset( $value[ $key ] ) && is_array( $value[ $key ] ) ) {
				return true;
			}
		}

		return false;
	}

	private function is_matching_glossary( $glossary, string $glossary_name, $glossary_key = null ): bool {
		$wanted = sanitize_title( $glossary_name );

		if ( null !== $glossary_key && sanitize_title( (string) $glossary_key ) === $wanted ) {
			return true;
		}

		foreach ( array( 'name', 'label', 'title', 'slug', 'id', 'ID', '_id' ) as $key ) {
			$value = $this->array_value( $glossary, $key );

			if ( is_scalar( $value ) && sanitize_title( (string) $value ) === $wanted ) {
				return true;
			}
		}

		return false;
	}

	private function normalize_glossary_options( $glossary ): array {
		$raw_options = array();

		foreach ( array( 'fields', 'options', 'items', 'glossary_items', 'choices' ) as $key ) {
			$value = $this->array_value( $glossary, $key );

			if ( is_array( $value ) ) {
				$raw_options = $value;
				break;
			}
		}

		$options = array();

		foreach ( $raw_options as $key => $item ) {
			if ( is_array( $item ) || is_object( $item ) ) {
				$value = $this->array_value( $item, 'value' );
				$label = $this->array_value( $item, 'label' );

				if ( null === $value ) {
					$value = $this->array_value( $item, 'key' );
				}

				if ( null === $label ) {
					$label = $this->array_value( $item, 'name' );
				}
			} else {
				$value = is_string( $key ) ? $key : $item;
				$label = $item;
			}

			if ( ! is_scalar( $value ) || ! is_scalar( $label ) ) {
				continue;
			}

			$value = sanitize_text_field( (string) $value );
			$label = sanitize_text_field( (string) $label );

			if ( 'select' === strtolower( $value ) ) {
				continue;
			}

			if ( '' !== $value && '' !== $label ) {
				$options[ $value ] = $label;
			}
		}

		return $options;
	}

	private function array_value( $source, string $key ) {
		if ( is_array( $source ) && array_key_exists( $key, $source ) ) {
			return $source[ $key ];
		}

		if ( is_object( $source ) && isset( $source->{$key} ) ) {
			return $source->{$key};
		}

		return null;
	}

	private function is_valid_date_of_birth( string $date ): bool {
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			return false;
		}

		$parts = array_map( 'absint', explode( '-', $date ) );

		return checkdate( $parts[1], $parts[2], $parts[0] ) && strtotime( $date ) <= time();
	}

	private function is_customer_21_or_older( string $date ): bool {
		try {
			$birth_date = new DateTimeImmutable( $date, wp_timezone() );
			$today      = new DateTimeImmutable( 'today', wp_timezone() );
		} catch ( Exception $exception ) {
			return false;
		}

		return $birth_date->modify( '+21 years' ) <= $today;
	}

	private function get_minimum_age_birthdate(): string {
		return ( new DateTimeImmutable( 'today', wp_timezone() ) )->modify( '-21 years' )->format( 'Y-m-d' );
	}

	private function save_customer_meta( int $user_id, string $email ): void {
		$profile = get_transient( $this->get_profile_key( $email ) );

		if ( ! is_array( $profile ) ) {
			return;
		}

		$first_name = ! empty( $profile['first_name'] ) ? sanitize_text_field( $profile['first_name'] ) : '';
		$last_name  = ! empty( $profile['last_name'] ) ? sanitize_text_field( $profile['last_name'] ) : '';

		if ( $first_name || $last_name ) {
			update_user_meta( $user_id, 'first_name', $first_name );
			update_user_meta( $user_id, 'last_name', $last_name );

			wp_update_user(
				array(
					'ID'           => $user_id,
					'display_name' => trim( $first_name . ' ' . $last_name ),
				)
			);
		}

		if ( ! empty( $profile['date_of_birth'] ) && $this->is_valid_date_of_birth( $profile['date_of_birth'] ) ) {
			update_user_meta( $user_id, 'date_of_birth', $profile['date_of_birth'] );
		}

		if ( ! empty( $profile['what_type_of_researcher_are_you'] ) && array_key_exists( $profile['what_type_of_researcher_are_you'], $this->get_researcher_type_options() ) ) {
			update_user_meta( $user_id, 'what_type_of_researcher_are_you', $profile['what_type_of_researcher_are_you'] );
		}

		delete_transient( $this->get_profile_key( $email ) );
	}

	private function generate_username( string $email ): string {
		$base     = sanitize_user( current( explode( '@', $email ) ), true );
		$base     = $base ? $base : 'customer';
		$username = $base;
		$suffix   = 1;

		while ( username_exists( $username ) ) {
			$username = $base . $suffix;
			$suffix++;
		}

		return $username;
	}

	private function get_css(): string {
		return <<<'CSS'
body.cac-checkout-auth-active .woocommerce-info:has(.showlogin) {
	display: none;
}

.cac-checkout-lock {
	position: relative;
	left: 50%;
	z-index: 2;
	display: grid;
	place-items: center;
	width: 100vw;
	min-height: clamp(600px, 72vh, 760px);
	margin: 0;
	padding: 54px 20px 64px;
	transform: translateX(-50%);
	background:
		radial-gradient(circle at 50% 16%, rgba(5, 212, 213, .16) 0, rgba(5, 212, 213, 0) 30%),
		linear-gradient(180deg, #111414 0%, #061112 100%);
	color: #fff;
	font-family: Arial, Helvetica, sans-serif;
}

.cac-checkout-lock__shell {
	width: min(100%, 440px);
	text-align: center;
}

.cac-checkout-lock__eyebrow {
	margin: 0 0 26px;
	color: #05d4d5;
	font-size: 32px;
	font-weight: 800;
	letter-spacing: 4px;
	text-transform: uppercase;
}

.cac-checkout-lock h2 {
	margin: 0 0 12px;
	color: #fff;
	font-size: 22px;
	line-height: 1.2;
	font-weight: 800;
}

.cac-checkout-lock__subcopy {
	margin: 0 0 24px;
	color: #fff;
	font-size: 14px;
	font-weight: 700;
}

.cac-auth-card {
	width: 100%;
	padding: 26px 28px 28px;
	border-radius: 16px;
	background: #fff;
	box-shadow: 0 22px 60px rgba(0, 0, 0, .36);
	color: #0f1724;
}

.cac-auth-card__mark {
	position: relative;
	display: grid;
	place-items: center;
	width: 118px;
	height: 118px;
	margin: 0 auto 12px;
	background: linear-gradient(145deg, #030607, #001f24 56%, #020709);
	overflow: hidden;
}

.cac-auth-card__mark.has-logo {
	background: transparent;
}

.cac-auth-card__mark.has-logo::before,
.cac-auth-card__mark.has-logo::after {
	display: none;
}

.cac-auth-card__mark::before {
	content: "";
	position: absolute;
	width: 82px;
	height: 82px;
	border: 4px solid #02d4d6;
	transform: rotate(30deg);
	box-shadow: 0 0 18px rgba(0, 214, 216, .88), inset 0 0 18px rgba(0, 214, 216, .3);
}

.cac-auth-card__mark::after {
	content: "";
	position: absolute;
	width: 30px;
	height: 82px;
	border: solid #02d4d6;
	border-width: 0 5px;
	border-radius: 50%;
	box-shadow: 0 0 14px rgba(0, 214, 216, .72);
}

.cac-auth-card__mark span {
	position: relative;
	z-index: 1;
	width: 42px;
	height: 68px;
	border-top: 5px solid #02d4d6;
	border-bottom: 5px solid #02d4d6;
	border-radius: 50%;
}

.cac-auth-card__mark img {
	position: relative;
	z-index: 2;
	display: block;
	width: 100%;
	height: 100%;
	object-fit: contain;
}

.cac-auth-card h3 {
	margin: 0 0 10px;
	color: #111827;
	font-size: 22px;
	line-height: 1.2;
	font-weight: 800;
}

.cac-auth-card p {
	margin: 0 0 20px;
	color: #687386;
	font-size: 15px;
}

.cac-auth-form {
	text-align: left;
}

.cac-auth-form__step {
	display: none;
}

.cac-auth-form__step.is-active {
	display: block;
}

.cac-auth-form label {
	display: block;
	margin: 0 0 10px;
	color: #111827;
	font-size: 14px;
	font-weight: 800;
}

.cac-auth-grid {
	display: grid;
	grid-template-columns: repeat(2, minmax(0, 1fr));
	gap: 14px;
}

.cac-auth-field {
	min-width: 0;
}

.cac-auth-form input,
.cac-auth-form select {
	width: 100%;
	min-height: 54px;
	margin: 0 0 22px;
	padding: 0 14px;
	border: 1px solid #6f7785;
	border-radius: 12px;
	background: #fff;
	box-shadow: 0 0 0 3px rgba(17, 24, 39, .08);
	color: #111827;
	font-size: 16px;
}

.cac-auth-form select {
	cursor: pointer;
	appearance: auto;
}

.cac-auth-form input:focus,
.cac-auth-form select:focus {
	border-color: #111827;
	outline: 2px solid #cbd5e1;
	outline-offset: 2px;
}

.cac-auth-check {
	display: flex !important;
	align-items: flex-start;
	gap: 10px;
	margin: 0 0 24px !important;
	color: #111827;
	font-size: 14px !important;
	font-weight: 700 !important;
	line-height: 1.4;
}

.cac-auth-check input {
	flex: 0 0 auto;
	width: 18px;
	min-height: 18px;
	height: 18px;
	margin: 1px 0 0;
	box-shadow: none;
}

.cac-auth-check a {
	color: #0b63ce;
	font-weight: 800;
	text-decoration: underline;
}

.cac-auth-button {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 14px;
	width: 100%;
	min-height: 48px;
	border: 0;
	border-radius: 999px;
	background: #526073;
	color: #fff;
	cursor: pointer;
	font-size: 14px;
	font-weight: 900;
	text-transform: uppercase;
	transition: background .18s ease, transform .18s ease;
}

.cac-auth-button:hover,
.cac-auth-button:focus {
	background: #3f4b5d;
	transform: translateY(-1px);
}

.cac-auth-button:disabled {
	cursor: wait;
	opacity: .72;
	transform: none;
}

.cac-auth-link {
	display: block;
	margin: 16px auto 0;
	border: 0;
	background: transparent;
	color: #526073;
	cursor: pointer;
	font-size: 14px;
	font-weight: 800;
	text-decoration: underline;
}

.cac-auth-message {
	min-height: 22px;
	margin-top: 16px;
	color: #526073;
	font-size: 14px;
	font-weight: 700;
	text-align: center;
}

.cac-auth-message.is-error {
	color: #b91c1c;
}

@media (max-width: 520px) {
	.cac-checkout-lock {
		padding-inline: 14px;
		min-height: 620px;
	}

	.cac-checkout-lock__eyebrow {
		margin-bottom: 24px;
		font-size: 26px;
	}

	.cac-auth-card {
		padding: 24px 20px;
	}

	.cac-auth-grid {
		grid-template-columns: 1fr;
		gap: 0;
	}

	.cac-auth-form input {
		margin-bottom: 18px;
	}

	.cac-auth-form select {
		margin-bottom: 18px;
	}
}
CSS;
	}

	private function get_js(): string {
		return <<<'JS'
(function () {
	const lock = document.querySelector('.cac-checkout-lock');
	const checkoutArea = document.querySelector(
		'body.woocommerce-checkout main .woocommerce, body.woocommerce-checkout #main .woocommerce, body.woocommerce-checkout .site-main .woocommerce, body.woocommerce-checkout main, body.woocommerce-checkout #main, body.woocommerce-checkout .site-main'
	);

	if (lock && checkoutArea && !checkoutArea.contains(lock)) {
		checkoutArea.insertBefore(lock, checkoutArea.firstChild);
	}

	const form = document.querySelector('.cac-auth-form');
	if (!form || !window.cacCheckoutAuth) {
		return;
	}

	const emailStep = form.querySelector('[data-cac-step="email"]');
	const codeStep = form.querySelector('[data-cac-step="code"]');
	const firstNameInput = form.querySelector('#cac-first-name');
	const lastNameInput = form.querySelector('#cac-last-name');
	const emailInput = form.querySelector('#cac-auth-email');
	const passwordInput = form.querySelector('#cac-auth-password');
	const dobInput = form.querySelector('#cac-date-of-birth');
	const researcherTypeInput = form.querySelector('#cac-researcher-type');
	const acceptTermsInput = form.querySelector('#cac-accept-terms');
	const codeInput = form.querySelector('#cac-auth-code');
	const message = form.querySelector('.cac-auth-message');
	const backButton = form.querySelector('[data-cac-back]');
	let email = '';
	let currentStep = 'email';

	function setMessage(text, isError) {
		message.textContent = text || '';
		message.classList.toggle('is-error', Boolean(isError));
	}

	function setLoading(isLoading) {
		form.querySelectorAll('button').forEach((button) => {
			button.disabled = isLoading;
		});
	}

	function showStep(step) {
		currentStep = step;
		emailStep.classList.toggle('is-active', step === 'email');
		codeStep.classList.toggle('is-active', step === 'code');
		setMessage('');
		window.setTimeout(() => {
			(step === 'email' ? emailInput : codeInput).focus();
		}, 50);
	}

	function post(action, data) {
		const body = new URLSearchParams({
			action,
			nonce: window.cacCheckoutAuth.nonce,
			...data,
		});

		return fetch(window.cacCheckoutAuth.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
			},
			body,
		}).then((response) => response.json());
	}

	form.addEventListener('submit', function (event) {
		event.preventDefault();
		setLoading(true);

		if (currentStep === 'email') {
			email = emailInput.value.trim();
			post('cac_send_checkout_code', {
				first_name: firstNameInput.value.trim(),
				last_name: lastNameInput.value.trim(),
				email,
				password: passwordInput.value,
				date_of_birth: dobInput.value.trim(),
				what_type_of_researcher_are_you: researcherTypeInput.value,
				accept_terms: acceptTermsInput.checked ? '1' : '0',
			})
				.then((result) => {
					if (!result.success) {
						throw new Error(result.data && result.data.message ? result.data.message : 'Something went wrong.');
					}
					showStep('code');
					setMessage(result.data.message || 'Code sent.');
				})
				.catch((error) => setMessage(error.message, true))
				.finally(() => setLoading(false));
			return;
		}

		post('cac_verify_checkout_code', {
			email,
			code: codeInput.value.trim(),
		})
			.then((result) => {
				if (!result.success) {
					throw new Error(result.data && result.data.message ? result.data.message : 'Something went wrong.');
				}
				setMessage(result.data.message || 'Signed in.');
				window.setTimeout(() => window.location.reload(), 700);
			})
			.catch((error) => {
				setMessage(error.message, true);
				setLoading(false);
			});
	});

	backButton.addEventListener('click', function () {
		codeInput.value = '';
		showStep('email');
	});

	emailInput.focus();
})();
JS;
	}
}

add_action(
	'plugins_loaded',
	static function () {
		if ( class_exists( 'WooCommerce' ) ) {
			new CAC_Create_Account_In_Checkout();
		}
	}
);

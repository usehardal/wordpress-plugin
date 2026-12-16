<?php
/**
 * Settings → Hardal.
 *
 * @package Hardal_Analytics
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings API registration, sanitization, and the settings screen.
 *
 * @since 1.0.0
 */
class Hardal_Analytics_Settings {

	/**
	 * Rejected values for this form render only. Never used by get().
	 *
	 * @var array
	 */
	private static $submitted = array();

	/**
	 * Option name deleted on uninstall.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const OPTION = 'hardal_analytics_settings';

	/**
	 * Settings API group.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const GROUP = 'hardal_analytics';

	/**
	 * Settings page slug. The menu reads Settings → Hardal.
	 *
	 * @since 1.0.0
	 * @var string
	 */
	const PAGE = 'hardal-analytics';

	/**
	 * Defaults used before anything has been saved.
	 *
	 * Auto-track and SPA tracking default to on, which is also the tracker default.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'tracking_domain'     => '',
			'tenant_id'           => '',
			'source_id'           => '',
			'auto_track'          => true,
			'spa'                 => true,
			'woocommerce_enabled' => true,
			'identify_enabled'    => false,
		);
	}

	/**
	 * Stored settings merged with defaults.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string,mixed>
	 */
	public static function get() {
		$stored = get_option( self::OPTION, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		// Older forms saved true even when the merchant left the default untouched.
		if ( true !== ( $stored['identify_opt_in'] ?? false ) ) {
			unset( $stored['identify_enabled'] );
		}

		$settings                        = array_merge( self::defaults(), $stored );
		$settings['tracking_domain']     = is_string( $settings['tracking_domain'] ) ? $settings['tracking_domain'] : '';
		$settings['tenant_id']           = is_string( $settings['tenant_id'] ) ? $settings['tenant_id'] : '';
		$settings['source_id']           = is_string( $settings['source_id'] ) ? $settings['source_id'] : '';
		$settings['auto_track']          = Hardal_Analytics_Validator::to_bool( $settings['auto_track'] );
		$settings['spa']                 = Hardal_Analytics_Validator::to_bool( $settings['spa'] );
		$settings['woocommerce_enabled'] = Hardal_Analytics_Validator::to_bool( $settings['woocommerce_enabled'] );
		$settings['identify_enabled']    = Hardal_Analytics_Validator::to_bool( $settings['identify_enabled'] );
		$settings['identify_opt_in']     = $settings['identify_enabled'];

		return $settings;
	}

	/**
	 * Register the option, section, and fields.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register() {
		register_setting(
			self::GROUP,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
				'show_in_rest'      => false,
			)
		);

		add_settings_section(
			'hardal_analytics_beacon',
			__( 'Beacon setup', 'hardal-analytics' ),
			array( __CLASS__, 'render_section' ),
			self::PAGE
		);

		add_settings_field(
			'hardal_analytics_tracking_domain',
			__( 'Tracking domain', 'hardal-analytics' ),
			array( __CLASS__, 'field_tracking_domain' ),
			self::PAGE,
			'hardal_analytics_beacon',
			array( 'label_for' => 'hardal-analytics-tracking-domain' )
		);

		add_settings_field(
			'hardal_analytics_tenant_id',
			__( 'Tenant ID', 'hardal-analytics' ),
			array( __CLASS__, 'field_tenant_id' ),
			self::PAGE,
			'hardal_analytics_beacon',
			array( 'label_for' => 'hardal-analytics-tenant-id' )
		);

		add_settings_field(
			'hardal_analytics_source_id',
			__( 'Source ID', 'hardal-analytics' ),
			array( __CLASS__, 'field_source_id' ),
			self::PAGE,
			'hardal_analytics_beacon',
			array( 'label_for' => 'hardal-analytics-source-id' )
		);

		add_settings_field(
			'hardal_analytics_auto_track',
			__( 'Auto-track', 'hardal-analytics' ),
			array( __CLASS__, 'field_auto_track' ),
			self::PAGE,
			'hardal_analytics_beacon'
		);

		add_settings_field(
			'hardal_analytics_spa',
			__( 'SPA tracking', 'hardal-analytics' ),
			array( __CLASS__, 'field_spa' ),
			self::PAGE,
			'hardal_analytics_beacon'
		);

		add_settings_section(
			'hardal_analytics_woocommerce',
			__( 'WooCommerce', 'hardal-analytics' ),
			array( __CLASS__, 'render_woocommerce_section' ),
			self::PAGE
		);

		add_settings_field(
			'hardal_analytics_woocommerce_enabled',
			__( 'Send WooCommerce events', 'hardal-analytics' ),
			array( __CLASS__, 'field_woocommerce_enabled' ),
			self::PAGE,
			'hardal_analytics_woocommerce'
		);

		add_settings_field(
			'hardal_analytics_identify_enabled',
			__( 'Identify logged-in customers', 'hardal-analytics' ),
			array( __CLASS__, 'field_identify_enabled' ),
			self::PAGE,
			'hardal_analytics_woocommerce'
		);
	}

	/**
	 * Sanitize a settings submission.
	 *
	 * Keep the previous destination together if any required field is invalid.
	 * The settings form verifies the nonce before invoking the registered sanitizer.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $input Submitted option value.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ) {
		$previous = self::get();

		if ( ! current_user_can( 'manage_options' ) ) {
			add_settings_error(
				self::OPTION,
				'hardal_analytics_forbidden',
				__( 'You do not have permission to change Hardal settings.', 'hardal-analytics' ),
				'error'
			);
			return $previous;
		}

		if ( ! is_array( $input ) ) {
			add_settings_error(
				self::OPTION,
				'hardal_analytics_invalid_payload',
				__( 'Hardal settings could not be read. Nothing was changed.', 'hardal-analytics' ),
				'error'
			);
			return $previous;
		}

		$clean                        = $previous;
		$clean['auto_track']          = self::checkbox_enabled( $input, 'auto_track' );
		$clean['spa']                 = self::checkbox_enabled( $input, 'spa' );
		$clean['woocommerce_enabled'] = self::checkbox_enabled( $input, 'woocommerce_enabled' );

		// Honor withdrawals immediately, but never enable identity for a rejected destination.
		$identify = self::checkbox_enabled( $input, 'identify_opt_in' )
			&& ( ! array_key_exists( 'identify_enabled', $input ) || self::checkbox_enabled( $input, 'identify_enabled' ) );
		if ( ! $identify ) {
			$clean['identify_enabled'] = false;
			$clean['identify_opt_in']  = false;
		}

		// update_option and add_option can sanitize the same result again.
		if ( $input === $clean && get_settings_errors( self::OPTION ) ) {
			return $clean;
		}

		$domain_raw = isset( $input['tracking_domain'] ) && is_string( $input['tracking_domain'] ) ? $input['tracking_domain'] : '';
		$domain     = Hardal_Analytics_Validator::normalize_domain( $domain_raw );
		$tenant     = Hardal_Analytics_Validator::sanitize_identifier( $input['tenant_id'] ?? '', 'tenant' );
		$source     = Hardal_Analytics_Validator::sanitize_identifier( $input['source_id'] ?? '', 'source' );

		if ( is_multisite() && ! current_user_can( 'unfiltered_html' ) && $domain_raw !== $previous['tracking_domain'] ) {
			add_settings_error( self::OPTION, 'hardal_analytics_domain_forbidden', self::domain_notice(), 'error' );
			return $clean;
		}

		foreach ( compact( 'domain', 'tenant', 'source' ) as $field => $result ) {
			if ( ! $result['valid'] ) {
				add_settings_error( self::OPTION, 'hardal_analytics_' . $field, $result['message'], 'error' );
			}
		}
		if ( $domain['valid'] && $tenant['valid'] && $source['valid'] ) {
			$clean['tracking_domain']  = $domain['value'];
			$clean['tenant_id']        = $tenant['value'];
			$clean['source_id']        = $source['value'];
			$clean['identify_enabled'] = $identify;
			$clean['identify_opt_in']  = $identify;
			if ( $domain['normalized'] ) {
				self::notify_domain_normalized( $domain_raw, $domain['value'] );
			}
		} else {
			self::$submitted = array( 'identify_opt_in' => $identify );
			foreach ( array( 'tracking_domain', 'tenant_id', 'source_id' ) as $key ) {
				self::$submitted[ $key ] = isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? $input[ $key ] : '';
			}
			if ( preg_match( '/[@?#]/', $domain_raw ) ) {
				self::$submitted['tracking_domain'] = '';
			}
		}

		return $clean;
	}

	/**
	 * Render the settings page.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage Hardal settings.', 'hardal-analytics' ) );
		}

		// Leave custom option-page permission checks to WordPress when present.
		$custom_access = has_filter( 'option_page_capability_' . self::GROUP );
		$action        = $custom_access ? 'options.php' : 'options-general.php?page=' . self::PAGE;

		// Render rejected values in this request, without storing a draft.
		self::$submitted = array();
		if ( ! $custom_access && isset( $_POST[ self::OPTION ] ) ) {
			check_admin_referer( self::GROUP . '-options' );
			$clean = sanitize_option( self::OPTION, wp_unslash( $_POST[ self::OPTION ] ) );
			update_option( self::OPTION, $clean );
			if ( ! get_settings_errors( self::OPTION ) ) {
				add_settings_error( self::OPTION, 'settings_updated', __( 'Settings saved.', 'hardal-analytics' ), 'success' );
			}
			settings_errors( self::OPTION );
		}

		echo '<div class="wrap">';
		echo '<h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		if ( ! self::$submitted ) {
			self::render_status( self::get() );
		}
		echo '<form action="' . esc_url( admin_url( $action ) ) . '" method="post">';
		settings_fields( self::GROUP );
		do_settings_sections( self::PAGE );
		self::$submitted = array();
		submit_button( __( 'Save settings', 'hardal-analytics' ) );
		echo '</form>';
		echo '</div>';
	}

	/**
	 * Intro copy for the Beacon setup section.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function render_section() {
		echo '<p>';
		echo esc_html__( 'Copy the tracking domain, tenant ID, and source ID from Manage → Configuration → Setup in Hardal. The tracker is added to public pages only after all three are valid.', 'hardal-analytics' );
		echo '</p>';
		echo '<p><a href="' . esc_url( 'https://docs.usehardal.com/setup/web' ) . '">';
		echo esc_html__( 'Hardal web setup reference', 'hardal-analytics' );
		echo '</a></p>';

		$privacy = '<a href="' . esc_url( 'https://usehardal.com/legal/privacy' ) . '">';
		$terms   = '<a href="' . esc_url( 'https://usehardal.com/legal/terms' ) . '">';
		echo '<p>';
		echo wp_kses(
			sprintf(
				/* translators: 1: opening anchor tag for the privacy policy, 2: closing anchor tag, 3: opening anchor tag for the terms, 4: closing anchor tag */
				__( 'Public pages load the tracker from your tracking domain and send analytics there. See the %1$sHardal privacy policy%2$s and %3$sterms of service%4$s.', 'hardal-analytics' ),
				$privacy,
				'</a>',
				$terms,
				'</a>'
			),
			array(
				'a' => array(
					'href' => array(),
				),
			)
		);
		echo '</p>';
		echo '<p class="description">';
		echo esc_html__( 'If the theme or another plugin already prints the Hardal tracker, remove that copy. Two tags count page views twice.', 'hardal-analytics' );
		echo '</p>';
	}

	/**
	 * Explain the multisite script permission.
	 *
	 * @return string
	 */
	private static function domain_notice() {
		return __( 'Changing the tracking domain on multisite requires the unfiltered_html capability. Ask a network administrator to update it.', 'hardal-analytics' );
	}

	/**
	 * Tracking domain field.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function field_tracking_domain() {
		$settings = self::$submitted + self::get();
		$locked   = is_multisite() && ! current_user_can( 'unfiltered_html' );
		if ( $locked ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html( self::domain_notice() ) . '</p></div>';
		}
		echo '<input type="text" inputmode="url" ' . ( $locked ? 'readonly="readonly" ' : '' ) . 'class="regular-text hardal-analytics-field" id="hardal-analytics-tracking-domain" name="' . esc_attr( self::OPTION ) . '[tracking_domain]" value="' . esc_attr( $settings['tracking_domain'] ) . '" placeholder="' . esc_attr( 'https://analytics.example.com' ) . '" spellcheck="false" autocapitalize="off" autocomplete="off" required="required" aria-describedby="hardal-analytics-tracking-domain-description" />';
		echo '<p class="description" id="hardal-analytics-tracking-domain-description">';
		echo esc_html__( 'Enter a domain such as analytics.example.com. We use HTTPS and remove any path. Leave out usernames, passwords, query strings and fragments.', 'hardal-analytics' );
		echo '</p>';
	}

	/**
	 * Tenant ID field.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function field_tenant_id() {
		self::render_identifier_field(
			'tenant_id',
			'hardal-analytics-tenant-id',
			__( 'Enter the 36-character UUID from Hardal Setup.', 'hardal-analytics' )
		);
	}

	/**
	 * Source ID field.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function field_source_id() {
		self::render_identifier_field(
			'source_id',
			'hardal-analytics-source-id',
			__( 'Enter the 36-character UUID from Hardal Setup.', 'hardal-analytics' )
		);
	}

	/**
	 * Auto-track switch. Maps to data-auto-track.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function field_auto_track() {
		self::render_switch(
			'auto_track',
			'hardal-analytics-auto-track',
			__( 'Collect the initial page view, scroll milestones, and outbound clicks.', 'hardal-analytics' ),
			__( 'Turn this off if another integration already tracks these actions.', 'hardal-analytics' )
		);
	}

	/**
	 * SPA tracking switch. Maps to data-spa.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function field_spa() {
		self::render_switch(
			'spa',
			'hardal-analytics-spa',
			__( 'Count page views when visitors navigate without reloading the page.', 'hardal-analytics' ),
			__( 'Useful for single-page sites that update the address as visitors browse.', 'hardal-analytics' )
		);
	}

	/**
	 * WooCommerce section intro.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function render_woocommerce_section() {
		echo '<p>';
		echo esc_html__( 'Store events are on by default when WooCommerce is active. Turn them off if a tag manager already sends these events.', 'hardal-analytics' );
		echo '</p>';
	}

	/**
	 * Send WooCommerce events switch.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public static function field_woocommerce_enabled() {
		self::render_switch(
			'woocommerce_enabled',
			'hardal-analytics-woocommerce-enabled',
			__( 'Send the standard store events, including cart, checkout, purchase, login, and sign up.', 'hardal-analytics' ),
			__( 'Turn this off to keep tracking visits and leads without sending store events.', 'hardal-analytics' )
		);
	}

	/**
	 * Identify logged-in customers switch.
	 *
	 * @since 1.2.0
	 *
	 * @return void
	 */
	public static function field_identify_enabled() {
		self::render_switch(
			'identify_opt_in',
			'hardal-analytics-identify-enabled',
			__( 'Identify signed-in customers only after they grant analytics consent.', 'hardal-analytics' ),
			__( 'Hardal receives their WordPress user ID and, when available, email, first name, last name, phone, city, state, postcode and country.', 'hardal-analytics' )
		);
	}

	/**
	 * Enqueue the settings stylesheet on this screen only.
	 *
	 * @since 1.0.0
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public static function enqueue_admin_assets( $hook ) {
		if ( 'settings_page_' . self::PAGE !== $hook ) {
			return;
		}

		wp_enqueue_style(
			'hardal-analytics-admin',
			plugins_url( 'assets/css/admin.css', HARDAL_ANALYTICS_FILE ),
			array(),
			HARDAL_ANALYTICS_VERSION . '-fields'
		);
	}

	/**
	 * Status banner describing whether the tracker will print.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $settings Stored settings.
	 * @return void
	 */
	private static function render_status( array $settings ) {
		$resolved = Hardal_Analytics_Validator::resolve( $settings );

		if ( null === $resolved ) {
			echo '<div class="notice notice-warning hardal-analytics-status"><p>';
			echo esc_html__( 'Hardal is not running on this site. The tracker is omitted until the tracking domain, tenant ID, and source ID are all valid.', 'hardal-analytics' );
			echo '</p>';
			$problems = Hardal_Analytics_Validator::problems( $settings );
			if ( $problems ) {
				echo '<ul>';
				foreach ( $problems as $problem ) {
					echo '<li>' . esc_html( $problem ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</div>';
			return;
		}

		echo '<div class="notice notice-success hardal-analytics-status"><p>';
		echo esc_html(
			sprintf(
				/* translators: %s: normalized tracking domain */
				__( 'Hardal is active. Public pages load the tracker from %s.', 'hardal-analytics' ),
				$resolved['tracking_domain']
			)
		);
		echo '</p><ul>';
		echo '<li>' . esc_html(
			$resolved['auto_track']
			? __( 'Auto-track is on.', 'hardal-analytics' )
			: __( 'Auto-track is off.', 'hardal-analytics' )
		) . '</li>';
		echo '<li>' . esc_html(
			$resolved['spa']
			? __( 'SPA tracking is on.', 'hardal-analytics' )
			: __( 'SPA tracking is off.', 'hardal-analytics' )
		) . '</li>';
		if ( Hardal_Analytics_Consent::is_api_active() ) {
			echo '<li>' . esc_html__( 'WP Consent API is active. Your consent banner must declare a consent type for saved statistics permissions to apply on later pages.', 'hardal-analytics' ) . '</li>';
		} else {
			echo '<li>' . esc_html__( 'WP Consent API is not active. Your banner can share analytics consent directly with Hardal.', 'hardal-analytics' ) . '</li>';
		}
		if ( ! empty( $settings['woocommerce_enabled'] ) && class_exists( 'WooCommerce' ) ) {
			echo '<li>' . esc_html__( 'WooCommerce events are on. Hardal tracks product views, cart activity, checkouts and purchases.', 'hardal-analytics' ) . '</li>';
		} elseif ( ! empty( $settings['woocommerce_enabled'] ) ) {
			echo '<li>' . esc_html__( 'Send WooCommerce events is on. Ecommerce events start when WooCommerce is active.', 'hardal-analytics' ) . '</li>';
		} else {
			echo '<li>' . esc_html__( 'WooCommerce events are off. The tracker still loads.', 'hardal-analytics' ) . '</li>';
		}
		echo '</ul></div>';
	}

	/**
	 * Record that a tracking domain was normalized on save.
	 *
	 * @since 1.0.0
	 *
	 * @param string $raw        Submitted value.
	 * @param string $normalized Canonical origin.
	 * @return void
	 */
	private static function notify_domain_normalized( $raw, $normalized ) {
		$display = self::display_value( $raw );
		if ( '' === $display ) {
			add_settings_error(
				self::OPTION,
				'hardal_analytics_domain_normalized',
				sprintf(
					/* translators: %s: normalized https origin */
					__( 'Tracking domain was saved as %s.', 'hardal-analytics' ),
					$normalized
				),
				'info'
			);
			return;
		}

		add_settings_error(
			self::OPTION,
			'hardal_analytics_domain_normalized',
			sprintf(
				/* translators: 1: value entered in the form, 2: normalized https origin */
				__( 'Tracking domain "%1$s" was saved as %2$s.', 'hardal-analytics' ),
				$display,
				$normalized
			),
			'info'
		);
	}

	/**
	 * Plain-text form value safe to place inside an admin notice.
	 *
	 * @since 1.0.0
	 *
	 * @param string $value Submitted value.
	 * @return string
	 */
	private static function display_value( $value ) {
		$value = preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $value );
		if ( ! is_string( $value ) ) {
			return '';
		}
		if ( false !== strpos( $value, '<' ) || false !== strpos( $value, '>' ) ) {
			return '';
		}
		if ( strlen( $value ) > 180 ) {
			return substr( $value, 0, 177 ) . '...';
		}
		return $value;
	}

	/**
	 * Whether a settings checkbox was submitted as on.
	 *
	 * An absent checkbox is off. The form always posts the field when it is checked.
	 *
	 * @since 1.0.0
	 *
	 * @param array<string,mixed> $input Submitted settings.
	 * @param string              $key   Field key.
	 * @return bool
	 */
	private static function checkbox_enabled( array $input, $key ) {
		if ( ! array_key_exists( $key, $input ) ) {
			return false;
		}
		return Hardal_Analytics_Validator::to_bool( $input[ $key ] );
	}

	/**
	 * Shared identifier input.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key         Settings key.
	 * @param string $id          Element id.
	 * @param string $description Already translated description.
	 * @return void
	 */
	private static function render_identifier_field( $key, $id, $description ) {
		$settings = self::$submitted + self::get();
		$value    = isset( $settings[ $key ] ) ? (string) $settings[ $key ] : '';

		echo '<input type="text" class="regular-text hardal-analytics-field" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::OPTION . '[' . $key . ']' ) . '" value="' . esc_attr( $value ) . '" maxlength="36" spellcheck="false" autocapitalize="off" autocomplete="off" required="required" pattern="' . esc_attr( Hardal_Analytics_Validator::UUID_PATTERN ) . '" aria-describedby="' . esc_attr( $id ) . '-description" />';
		echo '<p class="description" id="' . esc_attr( $id ) . '-description">' . esc_html( $description ) . '</p>';
	}

	/**
	 * Checkbox exposed as a switch.
	 *
	 * @since 1.0.0
	 *
	 * @param string $key         Settings key.
	 * @param string $id          Element id.
	 * @param string $label       Already translated label.
	 * @param string $description Already translated description.
	 * @return void
	 */
	private static function render_switch( $key, $id, $label, $description ) {
		$settings = self::$submitted + self::get();
		$enabled  = ! empty( $settings[ $key ] );

		echo '<label for="' . esc_attr( $id ) . '">';
		echo '<input type="checkbox" role="switch" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::OPTION . '[' . $key . ']' ) . '" value="1"';
		checked( $enabled );
		echo ' /> ';
		echo esc_html( $label );
		echo '</label>';
		echo '<p class="description" id="' . esc_attr( $id ) . '-description">' . esc_html( $description ) . '</p>';
	}
}

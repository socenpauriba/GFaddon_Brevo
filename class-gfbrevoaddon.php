<?php

GFForms::include_feed_addon_framework();

class GFBrevoAddOn extends GFFeedAddOn {

	protected $_version                  = GF_BREVO_ADDON_VERSION;
	protected $_min_gravityforms_version = '1.9.16';
	protected $_slug                     = 'brevo';
	protected $_path                     = 'Brevo_CFaddon/brevo.php';
	protected $_full_path                = __FILE__;
	protected $_title                    = 'Gravity Forms Brevo Add-On';
	protected $_short_title              = 'Brevo';

	private static $_instance = null;

	/**
	 * Get an instance of this class.
	 *
	 * @return GFBrevoAddOn
	 */
	public static function get_instance() {
		if ( self::$_instance == null ) {
			self::$_instance = new GFBrevoAddOn();
		}

		return self::$_instance;
	}

	/**
	 * Plugin starting point. Handles hooks, loading of language files and PayPal delayed payment support.
	 */
	public function init() {

		parent::init();

		// Load translations
		load_plugin_textdomain( 'brevo', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

		$this->add_delayed_payment_support(
			array(
				'option_label' => esc_html__( 'Subscribe contact to Brevo only when payment is received.', 'brevo' ),
			)
		);

	}


	// # BREVO API HELPERS --------------------------------------------------------------------------------------------

	/**
	 * Fetch contact attributes from Brevo API.
	 * Results are cached as a transient for 5 minutes.
	 *
	 * @return array Array of attribute entries for dynamic_field_map, or empty array on failure.
	 */
	private function get_brevo_attributes() {

		$settings = $this->get_plugin_settings();
		if ( empty( $settings['api_key'] ) ) {
			return array();
		}

		// Check transient cache
		$cached = get_transient( 'gf_brevo_attributes' );
		if ( $cached !== false ) {
			return $cached;
		}

		// Fetch from Brevo API
		$response = wp_remote_get( 'https://api.brevo.com/v3/contacts/attributes', array(
			'headers' => array(
				'api-key' => $settings['api_key'],
				'Accept'  => 'application/json',
			),
			'timeout' => 15,
		) );

		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return array();
		}

		$body    = json_decode( wp_remote_retrieve_body( $response ), true );
		$choices = array();

		if ( ! empty( $body['attributes'] ) ) {
			foreach ( $body['attributes'] as $attr ) {
				// Only include normal and category attributes, exclude EMAIL (handled separately)
				if ( in_array( $attr['category'], array( 'normal', 'category' ), true ) && strtoupper( $attr['name'] ) !== 'EMAIL' ) {
					$choices[] = array(
						'name'     => strtoupper( $attr['name'] ),
						'label'    => strtoupper( $attr['name'] ),
						'required' => false,
					);
				}
			}
		}

		// Cache for 5 minutes
		set_transient( 'gf_brevo_attributes', $choices, 5 * MINUTE_IN_SECONDS );

		return $choices;
	}

	/**
	 * Fetch contact lists from Brevo API.
	 * Results are cached as a transient for 5 minutes.
	 *
	 * @return array Array of list choices for select field, or empty array on failure.
	 */
	private function get_brevo_lists() {

		$settings = $this->get_plugin_settings();
		if ( empty( $settings['api_key'] ) ) {
			return array();
		}

		// Check transient cache
		$cached = get_transient( 'gf_brevo_lists' );
		if ( $cached !== false ) {
			return $cached;
		}

		// Fetch from Brevo API
		$response = wp_remote_get( 'https://api.brevo.com/v3/contacts/lists?limit=50&offset=0', array(
			'headers' => array(
				'api-key' => $settings['api_key'],
				'Accept'  => 'application/json',
			),
			'timeout' => 15,
		) );

		if ( is_wp_error( $response ) || wp_remote_retrieve_response_code( $response ) !== 200 ) {
			return array();
		}

		$body    = json_decode( wp_remote_retrieve_body( $response ), true );
		$choices = array();

		if ( ! empty( $body['lists'] ) ) {
			foreach ( $body['lists'] as $list ) {
				$choices[] = array(
					'label' => $list['name'] . ' (ID: ' . $list['id'] . ')',
					'value' => $list['id'],
				);
			}
		}

		// Cache for 5 minutes
		set_transient( 'gf_brevo_lists', $choices, 5 * MINUTE_IN_SECONDS );

		return $choices;
	}

	/**
	 * Clear cached Brevo data when plugin settings are updated (e.g. API key change).
	 *
	 * @param array $settings The plugin settings being saved.
	 */
	public function update_plugin_settings( $settings ) {
		parent::update_plugin_settings( $settings );

		// Clear cached data so it refreshes with the new API key
		delete_transient( 'gf_brevo_attributes' );
		delete_transient( 'gf_brevo_lists' );
	}


	// # FEED PROCESSING -----------------------------------------------------------------------------------------------

	/**
	 * Process the feed e.g. subscribe the user to a list.
	 *
	 * @param array $feed The feed object to be processed.
	 * @param array $entry The entry object currently being processed.
	 * @param array $form The form object currently being processed.
	 *
	 * @return bool|void
	 */
	public function process_feed( $feed, $entry, $form ) {

		// Obtenir la configuració global del plugin
		$settings = $this->get_plugin_settings();

		// Validate we have the necessary configuration
		if ( empty( $settings['api_key'] ) ) {
			$this->add_feed_error( esc_html__( 'Brevo configuration incomplete. Please configure the API key.', 'brevo' ), $feed, $entry, $form );
			return false;
		}

		// Obtenir les llistes de subscripció seleccionades (IDs numèrics)
		$list_ids = array();
		$raw_lists = rgars( $feed, 'meta/subscribe_lists' );
		if ( ! empty( $raw_lists ) ) {
			// Multi-select returns array of string IDs; text fallback returns comma-separated string
			if ( is_array( $raw_lists ) ) {
				$list_ids = array_map( 'intval', $raw_lists );
			} else {
				$list_ids = array_map( 'intval', array_map( 'trim', explode( ',', $raw_lists ) ) );
			}
			$list_ids = array_values( array_filter( $list_ids ) );
		}

		// Obtenir l'email del field_map fix
		$email = '';
		$field_map = $this->get_field_map_fields( $feed, 'mapped_fields' );
		foreach ( $field_map as $brevo_field => $form_field_id ) {
			if ( ! empty( $form_field_id ) && $brevo_field === 'email' ) {
				$email = $this->get_field_value( $form, $entry, $form_field_id );
			}
		}

		// Validate we have at least an email
		if ( empty( $email ) ) {
			$this->add_feed_error( esc_html__( 'Contact email not found.', 'brevo' ), $feed, $entry, $form );
			return false;
		}

		// Obtenir atributs del dynamic_field_map
		$attributes = array();
		if ( ! empty( $feed['meta']['brevo_attributes'] ) && is_array( $feed['meta']['brevo_attributes'] ) ) {
			foreach ( $feed['meta']['brevo_attributes'] as $mapping ) {
				$attr_name     = rgar( $mapping, 'key' );
				$custom_key    = rgar( $mapping, 'custom_key' );
				$form_field_id = rgar( $mapping, 'value' );

				// Use custom_key if user typed a custom attribute name
				if ( ! empty( $custom_key ) ) {
					$attr_name = $custom_key;
				}

				if ( ! empty( $attr_name ) && ! empty( $form_field_id ) ) {
					$value = $this->get_field_value( $form, $entry, $form_field_id );
					if ( ! empty( $value ) ) {
						$attributes[ strtoupper( $attr_name ) ] = $value;
					}
				}
			}
		}

		// Preparar les dades per a l'API de Brevo
		$api_data = array(
			'email'         => $email,
			'updateEnabled' => true,
		);

		if ( ! empty( $attributes ) ) {
			$api_data['attributes'] = $attributes;
		}

		if ( ! empty( $list_ids ) ) {
			$api_data['listIds'] = $list_ids;
		}

		// Enviar les dades a Brevo
		$response = $this->send_to_brevo( $settings['api_key'], $api_data );

		// Check the response
		if ( is_wp_error( $response ) ) {
			$this->add_feed_error( sprintf( esc_html__( 'Error connecting to Brevo: %s', 'brevo' ), $response->get_error_message() ), $feed, $entry, $form );
			return false;
		}

		$response_code = wp_remote_retrieve_response_code( $response );
		$response_body = wp_remote_retrieve_body( $response );

		if ( $response_code !== 200 && $response_code !== 201 && $response_code !== 204 ) {
			$this->add_feed_error( sprintf( esc_html__( 'Brevo returned an error (Code %d): %s', 'brevo' ), $response_code, $response_body ), $feed, $entry, $form );
			return false;
		}

		// Add note to entry
		$this->add_note( $entry['id'], esc_html__( 'Contact successfully synced with Brevo.', 'brevo' ), 'success' );

		return true;
	}

	/**
	 * Send data to Brevo API
	 *
	 * @param string $api_key The Brevo API key
	 * @param array $data The data to send
	 *
	 * @return array|WP_Error
	 */
	private function send_to_brevo( $api_key, $data ) {

		$endpoint = 'https://api.brevo.com/v3/contacts';

		$args = array(
			'method'  => 'POST',
			'headers' => array(
				'api-key'      => $api_key,
				'Content-Type' => 'application/json',
				'Accept'       => 'application/json',
			),
			'body'    => json_encode( $data ),
			'timeout' => 30,
		);

		return wp_remote_request( $endpoint, $args );
	}

	/**
	 * Custom format the phone type field values before they are returned by $this->get_field_value().
	 *
	 * @param array $entry The Entry currently being processed.
	 * @param string $field_id The ID of the Field currently being processed.
	 * @param GF_Field_Phone $field The Field currently being processed.
	 *
	 * @return string
	 */
	public function get_phone_field_value( $entry, $field_id, $field ) {

		$field_value = rgar( $entry, $field_id );

		if ( ! empty( $field_value ) && $field->phoneFormat == 'standard' && preg_match( '/^\D?(\d{3})\D?\D?(\d{3})\D?(\d{4})$/', $field_value, $matches ) ) {
			$field_value = sprintf( '%s-%s-%s', $matches[1], $matches[2], $matches[3] );
		}

		return $field_value;
	}

	// # SCRIPTS & STYLES -----------------------------------------------------------------------------------------------

	/**
	 * Return the scripts which should be enqueued.
	 *
	 * @return array
	 */
	public function scripts() {
		$scripts = array(
			array(
				'handle'  => 'brevo_script_js',
				'src'     => $this->get_base_url() . '/js/my_script.js',
				'version' => $this->_version,
				'deps'    => array( 'jquery' ),
				'enqueue' => array(
					array(
						'admin_page' => array( 'form_settings' ),
						'tab'        => 'brevo',
					),
				),
			),
		);

		return array_merge( parent::scripts(), $scripts );
	}

	/**
	 * Return the stylesheets which should be enqueued.
	 *
	 * @return array
	 */
	public function styles() {

		$styles = array(
			array(
				'handle'  => 'brevo_styles_css',
				'src'     => $this->get_base_url() . '/css/my_styles.css',
				'version' => $this->_version,
				'enqueue' => array(
					array(
						'admin_page' => array( 'plugin_settings', 'form_settings' ),
					),
				),
			),
		);

		return array_merge( parent::styles(), $styles );
	}

	// # ADMIN FUNCTIONS -----------------------------------------------------------------------------------------------

	/**
	 * Configures the settings which should be rendered on the add-on settings tab.
	 *
	 * @return array
	 */
	public function plugin_settings_fields() {
		return array(
			array(
				'title'       => esc_html__( 'Brevo Configuration', 'brevo' ),
				'description' => esc_html__( 'Configure the connection to your Brevo account. You can find your API key in Brevo under SMTP & API > API Keys.', 'brevo' ),
				'fields'      => array(
					array(
						'name'     => 'api_key',
						'tooltip'  => esc_html__( 'Enter your Brevo API key (v3). You can find it in Brevo under SMTP & API > API Keys.', 'brevo' ),
						'label'    => esc_html__( 'API Key', 'brevo' ),
						'type'     => 'text',
						'class'    => 'medium',
						'required' => true,
					),
				),
			),
		);
	}

	/**
	 * Configures the settings which should be rendered on the feed edit page in the Form Settings > Brevo area.
	 *
	 * @return array
	 */
	public function feed_settings_fields() {

		// Fetch Brevo attributes dynamically from API
		$brevo_attributes = $this->get_brevo_attributes();

		// Fetch Brevo lists dynamically from API
		$brevo_lists = $this->get_brevo_lists();

		// Build list field: if API returns lists, show searchable multi-select; otherwise fallback to text input
		if ( ! empty( $brevo_lists ) ) {
			$list_field = array(
				'label'       => esc_html__( 'Subscription Lists', 'brevo' ),
				'type'        => 'select',
				'name'        => 'subscribe_lists',
				'multiple'    => true,
				'enhanced_ui' => true,
				'tooltip'     => esc_html__( 'Search and select the Brevo lists to subscribe the contact to.', 'brevo' ),
				'choices'     => array_merge(
					array( array( 'label' => '', 'value' => '' ) ),
					$brevo_lists
				),
			);
		} else {
			$list_field = array(
				'label'   => esc_html__( 'Subscription Lists', 'brevo' ),
				'type'    => 'text',
				'name'    => 'subscribe_lists',
				'tooltip' => esc_html__( 'Enter Brevo list IDs separated by commas (ex: 2, 5, 10). You can find list IDs in Brevo under Contacts > Lists.', 'brevo' ),
				'class'   => 'medium',
			);
		}

		// Build attributes field: if API returns attributes, show dynamic_field_map; otherwise fallback to generic_map
		if ( ! empty( $brevo_attributes ) ) {
			$attributes_field = array(
				'name'           => 'brevo_attributes',
				'label'          => esc_html__( 'Brevo Attributes', 'brevo' ),
				'type'           => 'dynamic_field_map',
				'tooltip'        => esc_html__( 'Map form fields to Brevo contact attributes. Add rows for each attribute you want to send. You can also type a custom attribute name.', 'brevo' ),
				'field_map'      => $brevo_attributes,
				'disable_custom' => false,
			);
		} else {
			$attributes_field = array(
				'name'    => 'brevo_attributes',
				'label'   => esc_html__( 'Brevo Attributes', 'brevo' ),
				'type'    => 'generic_map',
				'tooltip' => esc_html__( 'Map form fields to Brevo contact attributes. Enter the exact attribute name as configured in your Brevo account.', 'brevo' ),
				'key_field' => array(
					'title'        => esc_html__( 'Brevo Attribute Name', 'brevo' ),
					'allow_custom' => true,
					'placeholder'  => esc_html__( 'Ex: FIRSTNAME', 'brevo' ),
				),
				'value_field' => array(
					'title' => esc_html__( 'Form Field', 'brevo' ),
				),
			);
		}

		return array(
			array(
				'title'  => esc_html__( 'Brevo Feed Configuration', 'brevo' ),
				'fields' => array(
					array(
						'label'    => esc_html__( 'Feed Name', 'brevo' ),
						'type'     => 'text',
						'name'     => 'feedName',
						'tooltip'  => esc_html__( 'Enter a name to identify this feed.', 'brevo' ),
						'class'    => 'medium',
						'required' => true,
					),
					$list_field,
					array(
						'name'      => 'mapped_fields',
						'label'     => esc_html__( 'Email', 'brevo' ),
						'type'      => 'field_map',
						'tooltip'   => esc_html__( 'Select the form field that contains the contact email address.', 'brevo' ),
						'field_map' => array(
							array(
								'name'       => 'email',
								'label'      => esc_html__( 'Email', 'brevo' ),
								'required'   => true,
								'field_type' => array( 'email', 'hidden' ),
								'tooltip'    => esc_html__( 'Contact email address (required)', 'brevo' ),
							),
						),
					),
					$attributes_field,
					array(
						'name'           => 'condition',
						'label'          => esc_html__( 'Condition', 'brevo' ),
						'type'           => 'feed_condition',
						'checkbox_label' => esc_html__( 'Enable Condition', 'brevo' ),
						'instructions'   => esc_html__( 'Process this feed if', 'brevo' ),
					),
				),
			),
		);
	}

	/**
	 * Configures which columns should be displayed on the feed list page.
	 *
	 * @return array
	 */
	public function feed_list_columns() {
		return array(
			'feedName'        => esc_html__( 'Name', 'brevo' ),
			'subscribe_lists' => esc_html__( 'Lists', 'brevo' ),
		);
	}

	/**
	 * Format the value to be displayed in the subscribe_lists column.
	 *
	 * @param array $feed The feed being included in the feed list.
	 *
	 * @return string
	 */
	public function get_column_value_subscribe_lists( $feed ) {
		$lists = rgars( $feed, 'meta/subscribe_lists' );

		if ( empty( $lists ) ) {
			return '—';
		}

		// Multi-select stores array of IDs; text fallback stores comma string
		if ( is_array( $lists ) ) {
			$ids = array_filter( array_map( 'intval', $lists ) );
			if ( empty( $ids ) ) {
				return '—';
			}

			// Try to resolve list names from cache
			$brevo_lists = $this->get_brevo_lists();
			if ( ! empty( $brevo_lists ) ) {
				$names = array();
				$list_map = array();
				foreach ( $brevo_lists as $list ) {
					$list_map[ intval( $list['value'] ) ] = $list['label'];
				}
				foreach ( $ids as $id ) {
					$names[] = isset( $list_map[ $id ] ) ? $list_map[ $id ] : '#' . $id;
				}
				return esc_html( implode( ', ', $names ) );
			}

			return esc_html( implode( ', ', $ids ) );
		}

		return esc_html( $lists );
	}

	/**
	 * Prevent feeds being listed or created if an api key isn't valid.
	 *
	 * @return bool
	 */
	public function can_create_feed() {

		$settings = $this->get_plugin_settings();

		if ( empty( $settings['api_key'] ) ) {
			return false;
		}

		return true;
	}

}

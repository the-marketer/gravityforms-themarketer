<?php
/**
 * @copyright   Copyright (c) 2024 TheMarketer.com
 * @project     TheMarketer.com
 * @website     https://themarketer.com/
 * @author      TheMarketer
 * @license     https://opensource.org/licenses/osl-3.0.php - Open Software License (OSL 3.0)
 */

// don't load directly
if ( ! defined( 'ABSPATH' ) ) {
	die();
}

GFForms::include_feed_addon_framework();

class GFtheMarketer extends GFFeedAddOn {
	protected $_version = GF_THEMARKETER_VERSION;
	private static $_instance = null;
	protected $_min_gravityforms_version = '2.5.0';
	protected $_slug = 'gravityformsthemarketer';
	protected $_path = 'gravityformsthemarketer/themarketer.php';
	protected $_full_path = __FILE__;
	protected $_title = 'Gravity Forms theMarketer Add-On';
	protected $_short_title = 'theMarketer';
	protected $api = null;

	/**
	 * @var bool|null
	 */
	private $api_init_result = null;

	/**
	 * @var string
	 */
	private $api_init_credentials = '';

	/**
	 * @var string
	 */
	private $last_api_error = '';

	/**
	 * Get an instance of this class.
	 *
	 * @return GFtheMarketer
	 */
	public static function get_instance() {
		if ( self::$_instance == null ) {
			self::$_instance = new GFtheMarketer();
		}

		return self::$_instance;
	}


	/**
	 * Autoload the required libraries.
	 * @uses GFAddOn::is_gravityforms_supported()
	 */
	public function pre_init() {
		parent::pre_init();

		if ( $this->is_gravityforms_supported() ) {

			// Load the theMarketer API library.
			if ( ! class_exists( 'GF_theMarketer_API' ) ) {
				require_once( 'includes/class-gf-themarketer-api.php' );
			}

		}
	}

	/**
	 * Plugin starting point.
	 */
	public function init() {
		parent::init();

		$settings        = $this->get_plugin_settings();
		$has_credentials = is_array( $settings )
		                   && ! empty( rgar( $settings, 'rest_key' ) )
		                   && ! empty( rgar( $settings, 'customer_id' ) );

		if ( $has_credentials ) {
			// Add new subscriber on any form submission
			add_action( 'gform_after_submission', array( $this, 'process_submission' ), 10, 2 );

			// Deactivate on platform if plugin deactivated
			add_action( 'deactivate_gravityformsthemarketer/themarketer.php', array(
				$this,
				'uninstall'
			) );
		};
	}

	/**
	 * Return the plugin's icon for the plugin/form settings menu.
	 *
	 * @return string
	 * @since 4.7
	 *
	 */
	public function get_menu_icon() {
		return 'https://cdn1.mktr2.com/media/logo-for-gravityforms.svg';
	}

	// # FEED PROCESSING -----------------------------------------------------------------------------------------------

	/**
	 * @var array
	 */
	private static $first_name_labels = array( 'prenume', 'first name', 'firstname', 'first', 'given name' );

	/**
	 * @var array
	 */
	private static $last_name_labels = array( 'nume de familie', 'last name', 'lastname', 'last', 'surname', 'family name' );

	/**
	 * @var array
	 */
	private static $last_name_labels_next_to_first_name = array( 'nume' );

	/**
	 * @var array
	 */
	private static $county_label_parts = array( 'județ', 'judeţ', 'judet', 'county' );

	/**
	 * @param array $feed The feed object to be processed.
	 * @param array $entry The entry object currently being processed.
	 * @param array $form The form object currently being processed.
	 *
	 * @return array
	 */
	public function process_feed( $feed, $entry, $form ) {
		return $entry;
	}

	/**
	 * @param array $entry The entry that was just created.
	 * @param array $form The form that was submitted.
	 *
	 * @return void
	 */
	public function process_submission( $entry, $form ) {

		if ( ! is_array( $entry ) || ! is_array( $form ) || empty( $form['fields'] ) ) {
			return;
		}

		if ( rgar( $entry, 'status' ) === 'spam' ) {
			return;
		}

		$subscriber = $this->get_subscriber_data( $entry, $form );

		if ( empty( $subscriber['email'] ) ) {
			$this->log_debug( __METHOD__ . '(): No email found in form #' . rgar( $form, 'id' ) . '; nothing sent.' );

			return;
		}

		if ( ! $this->initialize_api() ) {
			$this->log_error( __METHOD__ . '(): Unable to send subscriber; API credentials are invalid or missing.' );

			return;
		}

		$subscriber['add_tags'] = 'GravityForms';

		$this->api->add_new_subscriber( $subscriber );
	}

	/**
	 * @param array $entry The entry that was just created.
	 * @param array $form The form that was submitted.
	 *
	 * @return array
	 */
	private function get_subscriber_data( $entry, $form ) {
		$data = array();

		foreach ( $form['fields'] as $field ) {
			$type = strtolower( (string) rgar( $field, 'type' ) );
			$id   = (string) rgar( $field, 'id' );

			if ( $id === '' ) {
				continue;
			}

			if ( $type === 'email' && empty( $data['email'] ) ) {
				$data['email'] = trim( (string) rgar( $entry, $id ) );
			}

			if ( $type === 'phone' && empty( $data['phone'] ) ) {
				$data['phone'] = trim( (string) rgar( $entry, $id ) );
			}

			if ( ( $type === 'select' || $type === 'text' ) && empty( $data['county'] )
			     && $this->field_label_contains( $field, self::$county_label_parts ) ) {
				$data['county'] = trim( (string) rgar( $entry, $id ) );
			}

			if ( $type === 'name' ) {
				if ( empty( $data['firstname'] ) ) {
					$data['firstname'] = trim( (string) rgar( $entry, $id . '.3' ) );
				}
				if ( empty( $data['lastname'] ) ) {
					$data['lastname'] = trim( (string) rgar( $entry, $id . '.6' ) );
				}
			}
		}

		$text_names = $this->get_names_from_text_fields( $entry, $form );

		if ( empty( $data['firstname'] ) && empty( $data['lastname'] ) ) {
			$data = array_merge( $data, $text_names );
		}

		return array_filter( $data, 'strlen' );
	}

	/**
	 * @param array $entry The entry that was just created.
	 * @param array $form The form that was submitted.
	 *
	 * @return array
	 */
	private function get_names_from_text_fields( $entry, $form ) {
		$first_name              = '';
		$last_name               = '';
		$last_name_next_to_first = '';

		foreach ( $form['fields'] as $field ) {
			if ( strtolower( (string) rgar( $field, 'type' ) ) !== 'text' ) {
				continue;
			}

			$value = trim( (string) rgar( $entry, (string) rgar( $field, 'id' ) ) );

			if ( $value === '' ) {
				continue;
			}

			if ( $first_name === '' && $this->field_has_label( $field, self::$first_name_labels ) ) {
				$first_name = $value;
			} elseif ( $last_name === '' && $this->field_has_label( $field, self::$last_name_labels ) ) {
				$last_name = $value;
			} elseif ( $last_name_next_to_first === '' && $this->field_has_label( $field, self::$last_name_labels_next_to_first_name ) ) {
				$last_name_next_to_first = $value;
			}
		}

		if ( $last_name === '' && $first_name !== '' ) {
			$last_name = $last_name_next_to_first;
		}

		return array(
			'firstname' => $first_name,
			'lastname'  => $last_name,
		);
	}

	/**
	 * @param array|GF_Field $field The form field.
	 * @param array $labels Lowercase labels to match.
	 *
	 * @return bool
	 */
	private function field_has_label( $field, $labels ) {
		foreach ( $this->get_field_labels( $field ) as $label ) {
			if ( in_array( $label, $labels, true ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param array|GF_Field $field The form field.
	 * @param array $parts Lowercase label fragments to look for.
	 *
	 * @return bool
	 */
	private function field_label_contains( $field, $parts ) {
		foreach ( $this->get_field_labels( $field ) as $label ) {
			foreach ( $parts as $part ) {
				if ( strpos( $label, $part ) !== false ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * @param array|GF_Field $field The form field.
	 *
	 * @return array
	 */
	private function get_field_labels( $field ) {
		$labels = array();

		foreach ( array( 'label', 'adminLabel' ) as $key ) {
			$label = trim( (string) rgar( $field, $key ), " \t\n\r\0\x0B:*" );
			$label = function_exists( 'mb_strtolower' ) ? mb_strtolower( $label, 'UTF-8' ) : strtolower( $label );

			if ( $label !== '' ) {
				$labels[] = $label;
			}
		}

		return $labels;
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
				'handle'  => 'script_js',
				'src'     => $this->get_base_url() . '/js/script.js',
				'version' => $this->_version,
				'deps'    => array( 'jquery' ),
				'strings' => array(
					'first'  => esc_html__( 'First Choice', 'themarketer' ),
					'second' => esc_html__( 'Second Choice', 'themarketer' ),
					'third'  => esc_html__( 'Third Choice', 'themarketer' ),
				),
				'enqueue' => array(
					array(
						'admin_page' => array( 'form_settings' ),
						'tab'        => 'themarketer',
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
				'handle'  => 'styles_css',
				'src'     => $this->get_base_url() . '/css/styles.css',
				'version' => $this->_version,
				'enqueue' => array(
					array( 'field_types' => array( 'poll' ) ),
				),
			),
		);

		return array_merge( parent::styles(), $styles );
	}

	/**
	 * Configures the settings which should be rendered on the add-on settings tab.
	 *
	 * @return array
	 */
	public function plugin_settings_fields() {
		return array(
			array(
				'title'       => '',
				'description' => $this->plugin_settings_description(),
				'fields'      => array(
					array(
						'name'                => 'rest_key',
						'label'               => esc_html__( 'REST Key', 'themarketer' ),
						'type'                => 'text',
						'class'               => 'medium',
						'feedback_callback'   => array( $this, 'initialize_api' ),
						'validation_callback' => array( $this, 'validate_field_setting' ),
						'error_message'       => esc_html__( 'REST KEY could be invalid.', 'themarketer' )
					),
					array(
						'name'                => 'customer_id',
						'label'               => esc_html__( 'Customer ID', 'themarketer' ),
						'type'                => 'text',
						'class'               => 'large',
						'feedback_callback'   => array( $this, 'initialize_api' ),
						'validation_callback' => array( $this, 'validate_field_setting' ),
						'error_message'       => esc_html__( 'Customer ID could be invalid.', 'themarketer' )
					),
					array(
						'name'          => 'validated_credentials',
						'type'          => 'hidden',
						'default_value' => false,
					),
					array(
						'type'     => 'save',
						'messages' => array(
							'success' => esc_html__( 'theMarketer settings have been updated.', 'themarketer' ),
							'error'   => esc_html__( 'Unable to validate credentials!', 'themarketer' )
						),
					),
				),
			),
		);
	}

	/**
	 * Custom setting validation for theMarketer setting fields
	 *
	 * @return void
	 */
	public function validate_field_setting( $field, $field_setting ) {
		if ( rgblank( $field_setting ) ) {
			$this->set_field_error( $field, esc_html__( 'This field is required.', 'themarketer' ) );
		}
	}

	/**
	 * Prepare plugin settings description.
	 *
	 * @return string
	 */
	public function plugin_settings_description() {
		$description = '<p>';
		$description .= esc_html__( 'Use Gravity Forms to collect customer information and automatically add it to your theMarketer account.', 'themarketer' );
		$description .= '</p>';

		$settings        = $this->get_plugin_settings();
		$has_credentials = is_array( $settings )
		                   && ! empty( rgar( $settings, 'rest_key' ) )
		                   && ! empty( rgar( $settings, 'customer_id' ) );

		if ( ! $has_credentials ) {

			$description .= '<p>';
			$description .= esc_html__( 'Gravity Forms theMarketer Add-On requires your REST Key and Customer ID, which can be found in the Technical Integration tab on the account settings page.', 'themarketer' );
			$description .= '</p>';

			$description .= '<p>';
			$description .= sprintf(
				esc_html__( 'If you don\'t have an account, you can %1$ssign up for one here.%2$s', 'themarketer' ),
				'<a href="https://www.themarketer.com/" target="_blank">',
				'</a>'
			);
			$description .= '</p>';
		} else {
			$verified = $this->initialize_api();

			if ( ! $verified ) {
				$error_detail = ! empty( $this->last_api_error )
					? $this->last_api_error
					: esc_html__( 'Please check your REST Key and Customer ID.', 'themarketer' );

				$description .= '<div class="notice notice-error inline" style="margin: 10px 0; padding: 10px 12px;">';
				$description .= '<p><strong>' . esc_html__( 'Credential verification failed.', 'themarketer' ) . '</strong> ';
				$description .= esc_html( $error_detail );
				$description .= '</p>';
				$description .= '<p>' . esc_html__( 'Your settings have been saved, but the credentials could not be verified with theMarketer API. Form submissions will not be sent until this is resolved.', 'themarketer' ) . '</p>';
				$description .= '</div>';
			}
		}

		return $description;
	}


	/*
	 * Checks validity of theMarketer API credentials and initializes API if valid.
	 *
	 * @return bool
	 */
	public function initialize_api() {

		if ( $this->api instanceof GF_theMarketer_API ) {
			return true;
		}

		/* Get the plugin settings */
		$settings = $this->get_saved_plugin_settings();

		$rest_key        = isset( $settings['rest_key'] ) ? $settings['rest_key'] : '';
		$customer_id     = isset( $settings['customer_id'] ) ? $settings['customer_id'] : '';
		$credentials_key = $rest_key . '|' . $customer_id;

		if ( $this->api_init_result !== null && $this->api_init_credentials === $credentials_key ) {
			return $this->api_init_result;
		}

		if ( rgempty( 'rest_key', $settings ) || rgempty( 'customer_id', $settings ) ) {
			$this->api_init_result      = false;
			$this->api_init_credentials = $credentials_key;

			return false;
		}

		/* Load theMarketer API library. */
		require_once 'includes/class-gf-themarketer-api.php';

		$credentials_hash = md5( $credentials_key );
		$transient        = get_transient( 'gf_mktr_verified' );

		if ( is_array( $transient ) && isset( $transient['hash'] ) && $transient['hash'] === $credentials_hash ) {
			$this->api_init_credentials = $credentials_key;

			if ( ! empty( $transient['valid'] ) ) {
				$this->api             = new GF_theMarketer_API( $settings['rest_key'], $settings['customer_id'] );
				$this->api_init_result = true;

				return true;
			}

			$this->api_init_result = false;

			return false;
		}

		$this->log_debug( __METHOD__ . "(): Validating API info for {$settings['rest_key']} / {$settings['customer_id']}." );

		$theMarketerAPI = new GF_theMarketer_API( $settings['rest_key'], $settings['customer_id'] );

		$is_valid = false;
		try {
			$is_valid = (bool) $theMarketerAPI->verify_credentials();
		} catch ( Exception $e ) {
			$this->log_error( __METHOD__ . '(): Unable to verify credentials; ' . $e->getMessage() );
		}

		if ( ! $is_valid && ! empty( $theMarketerAPI->last_error ) ) {
			$this->last_api_error = $theMarketerAPI->last_error;
		}

		set_transient( 'gf_mktr_verified', array(
			'hash'  => $credentials_hash,
			'valid' => $is_valid,
		), $is_valid ? 6 * HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );

		$this->api_init_credentials = $credentials_key;

		if ( $is_valid ) {
			$this->api             = $theMarketerAPI;
			$this->api_init_result = true;

			return true;
		}

		$this->api_init_result = false;

		return false;
	}

	/**
	 * Remove unneeded settings.
	 *
	 * @since  4.0
	 * @access public
	 */
	public function uninstall() {

		parent::uninstall();

		GFCache::delete( 'themarketer_plugin_settings' );
		delete_option( 'gravityformsaddon_gravityformsthemarketer_settings' );
		delete_option( 'gravityformsaddon_gravityformsthemarketer_version' );
		delete_transient( 'gf_mktr_verified' );

		if ( $this->api instanceof GF_theMarketer_API ) {
			$this->api->uninstall();
		}

	}

	/**
	 * Gets the saved plugin settings, either from the database or the post request.
	 *
	 * This is a helper method that ensures the feedback callback receives the right value if the newest values
	 * are posted to the settings page.
	 *
	 * @return array
	 * @since 1.0
	 *
	 */
	private function get_saved_plugin_settings() {
		$prefix                = $this->is_gravityforms_supported( '2.5' ) ? '_gform_setting' : '_gaddon_setting';
		$rest_key              = rgpost( "{$prefix}_rest_key" );
		$customer_id           = rgpost( "{$prefix}_customer_id" );
		$validated_credentials = rgpost( "{$prefix}_validated_credentials" );

		$settings = $this->get_plugin_settings();
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		if ( ! $this->is_plugin_settings( $this->_slug ) || ! ( $customer_id && $rest_key ) ) {
			return $settings;
		}

		$settings['customer_id']           = sanitize_text_field( $customer_id );
		$settings['rest_key']              = sanitize_text_field( $rest_key );
		$settings['validated_credentials'] = false;

		return $settings;
	}


	/**
	 * If the api keys are invalid or empty return the appropriate message.
	 *
	 * @return string
	 */
	public function configure_addon_message() {
		$settings_label = sprintf( esc_html__( '%s Settings', 'gravityforms' ), $this->get_short_title() );
		$settings_link  = sprintf( '<a href="%s">%s</a>', esc_url( $this->get_plugin_settings_url() ), $settings_label );

		$settings = $this->get_plugin_settings();
		$has_credentials = is_array( $settings ) && ! empty( rgar( $settings, 'rest_key' ) ) && ! empty( rgar( $settings, 'customer_id' ) );

		if ( !$has_credentials ) {
			return sprintf( esc_html__( 'To get started, please configure your %s.', 'gravityforms' ), $settings_link );
		}

		return sprintf( esc_html__( 'Please make sure you have entered valid API credentials on the %s page.', 'themarketer' ), $settings_link );
	}

	/**
	 * Configures the settings which should be rendered on the feed edit page in the Form Settings > Feed Add-On area.
	 *
	 * @return array
	 */
	public function feed_settings_fields() {
		return array(
			array(
				'title'  => esc_html__( 'Feed Settings', 'themarketer' ),
				'fields' => array(
					array(
						'label'   => esc_html__( 'Feed name', 'themarketer' ),
						'type'    => 'text',
						'name'    => 'feedName',
						'tooltip' => esc_html__( 'This is the tooltip', 'themarketer' ),
						'class'   => 'small',
					),
					array(
						'label'   => esc_html__( 'Textbox', 'themarketer' ),
						'type'    => 'text',
						'name'    => 'mytextbox',
						'tooltip' => esc_html__( 'This is the tooltip', 'themarketer' ),
						'class'   => 'small',
					),
					array(
						'label'   => esc_html__( 'Encrypted text', 'themarketer' ),
						'type'    => 'text',
						'name'    => 'encryptedtext',
						'encrypt' => true,
					),
					array(
						'label'   => esc_html__( 'My checkbox', 'themarketer' ),
						'type'    => 'checkbox',
						'name'    => 'mycheckbox',
						'tooltip' => esc_html__( 'This is the tooltip', 'themarketer' ),
						'choices' => array(
							array(
								'label' => esc_html__( 'Enabled', 'themarketer' ),
								'name'  => 'mycheckbox',
							),
						),
					),
					array(
						'name'      => 'mappedFields',
						'label'     => esc_html__( 'Map Fields', 'themarketer' ),
						'type'      => 'field_map',
						'field_map' => array(
							array(
								'name'       => 'email',
								'label'      => esc_html__( 'Email', 'themarketer' ),
								'required'   => 0,
								'field_type' => array( 'email', 'hidden' ),
								'tooltip'    => esc_html__( 'This is the tooltip', 'themarketer' ),
							),
							array(
								'name'     => 'name',
								'label'    => esc_html__( 'Name', 'themarketer' ),
								'required' => 0,
							),
							array(
								'name'       => 'phone',
								'label'      => esc_html__( 'Phone', 'themarketer' ),
								'required'   => 0,
								'field_type' => 'phone',
							),
						),
					),
					array(
						'name'           => 'condition',
						'label'          => esc_html__( 'Condition', 'themarketer' ),
						'type'           => 'feed_condition',
						'checkbox_label' => esc_html__( 'Enable Condition', 'themarketer' ),
						'instructions'   => esc_html__( 'Process this feed if', 'themarketer' ),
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
			'feedName'  => esc_html__( 'Name', 'themarketer' ),
			'mytextbox' => esc_html__( 'My Textbox', 'themarketer' ),
		);
	}

	/**
	 * Format the value to be displayed in the mytextbox column.
	 *
	 * @param array $feed The feed being included in the feed list.
	 *
	 * @return string
	 */
	public function get_column_value_mytextbox( $feed ) {
		return '<b>' . rgars( $feed, 'meta/mytextbox' ) . '</b>';
	}

	/**
	 * Prevent feeds being listed or created if an api key isn't valid.
	 *
	 * @return bool
	 */
	public function can_create_feed() {

		// Get the plugin settings.
		$settings    = $this->get_plugin_settings();
		$rest_key    = rgar( $settings, 'rest_key' );
		$customer_id = rgar( $settings, 'customer_id' );

		if ( ! $rest_key || ! $customer_id ) {
			return false;
		}

		return true;
	}


}

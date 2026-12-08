<?php

/**
 * The plugin bootstrap file
 *
 * This file is read by WordPress to generate the plugin information in the plugin
 * admin area. This file also includes all of the dependencies used by the plugin,
 * registers the activation and deactivation functions, and defines a function
 * that starts the plugin.
 *
 * @link              cinode.com
 * @since             1.0.0
 * @package           Cinode_Recruitment
 *
 * @wordpress-plugin
 * Plugin Name:       Cinode
 * Plugin URI:        cinode.com
 * Description:       Integrate your WordPress site with Cinode's Recruitment module. Capture candidate and subcontractor applications directly into your Cinode instance.
 * Version:           1.6.3
 * Author:            Cinode
 * Author URI:        cinode.com
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       cinode-recruitment
 */

// If this file is called directly, abort.
if (!defined('WPINC')) {
	die;
}

/**
 * Currently plugin version.
 */
define('CINODE_RECRUITMENT_VERSION', '1.6.3');

/**
 * The code that runs during plugin activation.
 * This action is documented in includes/class-cinode-recruitment-activator.php
 */
function activate_cinode_recruitment()
{
	require_once plugin_dir_path(__FILE__) . 'includes/class-cinode-recruitment-activator.php';
	Cinode_Recruitment_Activator::activate();
}

/**
 * The code that runs during plugin deactivation.
 * This action is documented in includes/class-cinode-recruitment-deactivator.php
 */
function deactivate_cinode_recruitment()
{
	require_once plugin_dir_path(__FILE__) . 'includes/class-cinode-recruitment-deactivator.php';
	Cinode_Recruitment_Deactivator::deactivate();
}

register_activation_hook(__FILE__, 'activate_cinode_recruitment');
register_deactivation_hook(__FILE__, 'deactivate_cinode_recruitment');

/**
 * The core plugin class that is used to define internationalization,
 * admin-specific hooks, and public-facing site hooks.
 */
require plugin_dir_path(__FILE__) . 'includes/class-cinode-recruitment.php';

/**
 * Begins execution of the plugin.
 *
 * Since everything within the plugin is registered via hooks,
 * then kicking off the plugin from this point in the file does
 * not affect the page life cycle.
 *
 * @since    1.0.0
 */
function run_cinode_recruitment()
{

	$plugin = new Cinode_Recruitment();
	$plugin->run();
}
run_cinode_recruitment();



function cinode_recruitment_route()
{
	register_rest_route(
		'cinode/v2',
		'cinode-recruitment',
		array(
			array(
				'methods'             => 'POST',
				'callback'            => 'cinodeRecruitmentPost',
				'permission_callback' => '__return_true',
				'args' =>  array(
					'firstName' => array(
						'required' => true,
						'type' => 'string',
						'description' => 'First name'
					),
					'lastName' => array(
						'required' => true,
						'type' => 'string',
						'description' => 'Last name'
					),
					'email' => array(
						'required' => true,
						'type' => 'string',
						'description' => 'Email address'
					),
					'phone' => array(
						'required' => true,
						'type' => 'string',
						'description' => 'Phone ID'
					),
					'description' => array(
						'required' => true,
						'type' => 'string',
						'description' => 'Description'
					),
					'linkedInUrl' => array(
						'required' => true,
						'type' => 'string',
						'description' => 'linkedIn  address'
					),
					'state' => array(
						'required' => true,
						'type' => 'string',
						'description' => 'State',
						'value' => 0,
					),
					'currencyId' => array(
						'required' => true,
						'type' => 'string',
						'description' => 'currencyId',
						'value' => 1,
					),
					'pipelineId' => array(
						'type' => 'int',
						'description' => 'pipelineId',
					),
					'pipelineStageId' => array(
						'type' => 'int',
						'description' => 'pipelineStageId',
					),
					'recruitmentManagerId' => array(
						'type' => 'int',
						'description' => 'recruitmentManagerId',
					),
					'teamId' => array(
						'type' => 'int',
						'description' => 'teamId',
					),
					'companyAddressId' => array(
						'type' => 'int',
						'description' => 'companyAddressId',
					),
					'recruitmentSourceId' => array(
						'type' => 'int',
						'description' => 'recruitmentSourceId',
					),
					'campaignCode' => array(
						'type' => 'string',
						'description' => 'campaignCode',
					),
					'availableFrom' => array(
						'type' => 'string',
						'description' => 'availableFrom',
					),

					'recipient_type' => array(
						'type' => 'string',
						'description' => 'candidate or subcontractor',
						'default' => 'candidate',
					),
					'gender' => array(
						'type' => 'integer',
						'description' => 'Gender (0=Other, 1=Male, 2=Female) — subcontractor mode only',
					),
					'subcontractorGroupIds' => array(
						'type' => 'array',
						'description' => 'Subcontractor group IDs to join',
					),
					'parse_cv' => array(
						'type' => 'string',
						'description' => 'Whether to import the uploaded CV into the applicant\'s Cinode user profile',
					),
					'customFields' => array(
						'type' => 'string',
						'description' => 'JSON object of Cinode custom field values keyed by field name',
					),

					'files' => array(),
				)
			)
		)
	);
}


function cinodeRecruitmentPost($postData)
{
	$cinode_recruitment_options = get_option('cinode_recruitment_options');
	$companyId = $cinode_recruitment_options['option_companyId'];
	$token = $cinode_recruitment_options['option_apiKey'];

	if (!cinode_recruitment_uploaded_cv_is_valid($postData)) {
		return cinode_recruitment_rest_status_response(415);
	}

	$recipient_type = sanitize_text_field($postData['recipient_type'] ?? 'candidate');

	// Validate custom fields before anything is created in Cinode, so a
	// missing required field never leaves a half-created applicant behind.
	$custom_fields = cinode_recruitment_collect_custom_field_values(
		$postData['customFields'] ?? '',
		cinode_recruitment_selected_custom_field_definitions($recipient_type)
	);
	if (!empty($custom_fields['missing']) || !empty($custom_fields['invalid'])) {
		// Name the fields so the form can mark them.
		$fields = array_merge(
			array_fill_keys($custom_fields['invalid'], 'invalid'),
			array_fill_keys($custom_fields['missing'], 'missing')
		);
		return new WP_REST_Response(array('status' => 400, 'fields' => $fields), 400);
	}
	$custom_field_values = $custom_fields['values'];

	if ($recipient_type === 'subcontractor') {
		return cinode_recruitment_create_subcontractor($postData, $companyId, $token, $cinode_recruitment_options, $custom_field_values);
	}

	// --- Candidate flow (original) ---
	$url = "https://api.cinode.app/v0.1/companies/" . $companyId . "/candidates";

	$body = array(
		'firstName'   => sanitize_text_field($postData['firstName']),
		'lastName'    => sanitize_text_field($postData['lastName']),
		'description' => sanitize_textarea_field($postData['description']),
		'email'       => sanitize_email($postData['email']),
		'phone'       => sanitize_text_field($postData['phone']),
		'linkedInUrl' => esc_url_raw($postData['linkedInUrl']),
		'state'       => intval($postData['state']),
		'currencyId'  => intval($postData['currencyId']),
	);

	// Only include optional integer fields when actually set; sending 0
	// causes the Cinode API to reject the request.
	$optional_int_fields = array(
		'pipelineId'           => 'pipelineId',
		'pipelineStageId'      => 'pipelineStageId',
		'recruitmentManagerId' => 'recruitmentManagerId',
		'teamId'               => 'teamId',
		'companyAddressId'     => 'companyAddressId',
	);
	foreach ($optional_int_fields as $post_key => $api_key) {
		$val = intval($postData[$post_key] ?? 0);
		if ($val > 0) {
			$body[$api_key] = $val;
		}
	}

	$recruitment_source_id = intval($postData['recruitmentSourceId'] ?? 0);
	if ($recruitment_source_id > 0) {
		$body['recruitmentSourceId'] = $recruitment_source_id;
	}

	$available_from = sanitize_text_field($postData['availableFrom'] ?? '');
	if ($available_from !== '') {
		$body['availableFromDate'] = $available_from;
	}

	$campaign_code = sanitize_text_field($postData['campaignCode'] ?? '');
	if ($campaign_code !== '') {
		$body['campaignCode'] = $campaign_code;
	}

	$args = array(
		'body' => wp_json_encode($body),
		'headers' => array(
			'Accept' => 'text/plain, application/json, text/json, application/xml, text/xml',
			'Content-Type' => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
	);

	$post_result = wp_remote_post($url, $args);

	if (is_wp_error($post_result)) {
		error_log('Cinode Recruitment: candidate create failed – ' . $post_result->get_error_message());
		return cinode_recruitment_rest_status_response(500);
	}

	$response_code = wp_remote_retrieve_response_code($post_result);

	if ($response_code === 201) {
		$json_response = json_decode(wp_remote_retrieve_body($post_result), true);
		$candidateId   = $json_response['id'] ?? null;

		// The candidate create model has no custom field property, so set
		// the values with a separate call once the candidate exists.
		if (!empty($candidateId) && !empty($custom_field_values)) {
			cinode_recruitment_update_candidate_custom_fields($companyId, $token, $candidateId, $custom_field_values);
		}

		// Parse CV: first create a user account for the candidate, then import the CV
		$parse_cv = $postData['parse_cv'] ?? '0';
		if (($parse_cv === '1' || $parse_cv === true) && !empty($candidateId) && !empty($postData->get_file_params())) {
			$companyUserId = cinode_recruitment_create_candidate_user($postData, $candidateId, $companyId, $token);
			if (!empty($companyUserId)) {
				cinode_recruitment_import_user_profile($postData, $companyUserId, $companyId, $token);
			}
		}

		if ($candidateId && !empty($postData->get_file_params())) {
			cinode_recruitment_upload_file($postData, $candidateId);
		}

		cinode_recruitment_send_mail(sanitize_email($postData['email']));
	}

	return cinode_recruitment_rest_status_response($response_code);
}

function cinode_recruitment_create_subcontractor($postData, $companyId, $token, $options, $custom_field_values = array())
{
	$url = "https://api.cinode.app/v0.1/companies/" . $companyId . "/subcontractors";

	$language_id = intval($options['option_subcontractor_default_language_id'] ?? 0);
	if ($language_id < 1) {
		$language_id = 714; // Default to Swedish if not configured
	}

	// Generate a secure random password; the subcontractor sets their own via the welcome email.
	$password = wp_generate_password(20, true, true);

	$body = array(
		'firstName'       => sanitize_text_field($postData['firstName']),
		'lastName'        => sanitize_text_field($postData['lastName']),
		'email'           => sanitize_email($postData['email']),
		'phone'           => sanitize_text_field($postData['phone'] ?? ''),
		'gender'          => intval($postData['gender'] ?? 0),
		'languageId'      => $language_id,
		'profileLanguageId' => $language_id,
		'password'        => $password,
		'passwordConfirm' => $password,
		'currencyId'      => intval($postData['currencyId'] ?? 1),
		'createProfile'   => true,
	);

	if (!empty($custom_field_values)) {
		$body['customFieldValues'] = $custom_field_values;
	}

	$args = array(
		'body'    => wp_json_encode($body),
		'headers' => array(
			'Accept'        => 'text/plain, application/json, text/json, application/xml, text/xml',
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
	);

	$post_result = wp_remote_post($url, $args);

	if (is_wp_error($post_result)) {
		error_log('Cinode Recruitment: subcontractor create failed – ' . $post_result->get_error_message());
		return cinode_recruitment_rest_status_response(500);
	}

	$response_code = wp_remote_retrieve_response_code($post_result);

	if ($response_code === 201) {
		$json_response  = json_decode(wp_remote_retrieve_body($post_result), true);
		// id = subcontractor entity ID (used for URL paths like /attachments, /send-welcome-email)
		// companyUserId = user account ID (used for /users/{id}/profile/import and group membership)
		$subcontractorId = $json_response['id'];
		$companyUserId   = cinode_recruitment_get_company_user_id($json_response);

		// Add to requested subcontractor groups
		$group_ids = $postData['subcontractorGroupIds'] ?? array();
		if (!is_array($group_ids)) {
			$group_ids = array_values(array_filter(array_map('intval', explode(',', (string) $group_ids))));
		}
		foreach ($group_ids as $group_id) {
			$group_id = intval($group_id);
			if ($group_id > 0) {
				cinode_recruitment_add_to_subcontractor_group($companyId, $token, $companyUserId, $group_id);
			}
		}

		// Parse CV first (reads from PHP tmp before it is moved by the attachment upload)
		$parse_cv = $postData['parse_cv'] ?? '0';
		if (($parse_cv === '1' || $parse_cv === true) && !empty($companyUserId) && !empty($postData->get_file_params())) {
			cinode_recruitment_import_user_profile($postData, $companyUserId, $companyId, $token);
		}

		// Upload file as attachment
		if (!empty($postData->get_file_params())) {
			cinode_recruitment_upload_subcontractor_file($postData, $subcontractorId, $companyId, $token);
		}

		// Send welcome email so the subcontractor can set their own password
		$welcome_url = "https://api.cinode.app/v0.1/companies/" . $companyId . "/subcontractors/" . $subcontractorId . "/send-welcome-email";
		wp_remote_post($welcome_url, array(
			'headers' => array(
				'Accept'        => 'text/plain, application/json, text/json, application/xml, text/xml',
				'Content-Type'  => 'application/json',
				'Authorization' => 'Bearer ' . $token,
			),
		));

		// Send confirmation email to applicant
		cinode_recruitment_send_mail(sanitize_email($postData['email']));
	}

	return cinode_recruitment_rest_status_response($response_code);
}

function cinode_recruitment_rest_status_response($status)
{
	return new WP_REST_Response(array('status' => $status), $status);
}

add_action('rest_api_init', 'cinode_recruitment_route');

/* ------------------------------------------------------------------
 * Custom fields
 *
 * Admins pick which Cinode custom fields appear in the form, per
 * recipient type. Only the field names are stored; type, options and
 * "required" always come from the live Cinode definitions, so a field
 * that is required in Cinode is required in the form as well.
 * ----------------------------------------------------------------*/

/** Cinode CustomFieldEntityType values. */
const CINODE_RECRUITMENT_CF_ENTITY_SUBCONTRACTOR = 3;
const CINODE_RECRUITMENT_CF_ENTITY_CANDIDATE     = 5;

/** Cinode CustomFieldType values. */
const CINODE_RECRUITMENT_CF_TYPE_TEXT     = 1;
const CINODE_RECRUITMENT_CF_TYPE_NUMBER   = 2;
const CINODE_RECRUITMENT_CF_TYPE_DROPDOWN = 3;

function cinode_recruitment_custom_field_entity_type($recipient_type)
{
	return $recipient_type === 'subcontractor'
		? CINODE_RECRUITMENT_CF_ENTITY_SUBCONTRACTOR
		: CINODE_RECRUITMENT_CF_ENTITY_CANDIDATE;
}

/**
 * The option key that holds the selected field names for a recipient type.
 */
function cinode_recruitment_custom_field_option_key($recipient_type)
{
	return $recipient_type === 'subcontractor'
		? 'option_subcontractor_custom_fields'
		: 'option_candidate_custom_fields';
}

/**
 * Fetch the active custom field definitions for an entity type.
 *
 * Good answers are cached for 5 minutes and also kept as the "last good"
 * copy. When Cinode cannot be reached, that copy is used, so the form keeps
 * its fields and required fields stay required. A failure is remembered for
 * a minute so a public form does not call Cinode on every page view.
 * Returns an empty array only when there has never been a good answer.
 */
function cinode_recruitment_fetch_custom_field_definitions($entity_type)
{
	$opts      = get_option('cinode_recruitment_options', array());
	$companyId = $opts['option_companyId'] ?? '';
	$token     = $opts['option_apiKey'] ?? '';

	if (empty($companyId) || empty($token)) {
		return array();
	}

	$key       = md5((string) $companyId . $token . '_' . intval($entity_type));
	$cache_key = 'cinode_cf_defs_' . $key;
	$fail_key  = 'cinode_cf_defs_fail_' . $key;

	$cached = get_transient($cache_key);
	if ($cached !== false) {
		return $cached;
	}

	$error = get_transient($fail_key);
	if ($error === false) {
		$result = cinode_recruitment_request_custom_field_definitions($companyId, $token, $entity_type);
		if (is_array($result)) {
			set_transient($cache_key, $result, 5 * MINUTE_IN_SECONDS);
			cinode_recruitment_remember_custom_field_definitions($entity_type, $key, $result);
			return $result;
		}
		$error = $result;
		set_transient($fail_key, $error, MINUTE_IN_SECONDS);
	}

	cinode_recruitment_custom_field_definitions_error($entity_type, (string) $error);

	$last = get_option('cinode_recruitment_cf_defs_last', array());
	$last = $last[intval($entity_type)] ?? null;

	return (is_array($last) && ($last['key'] ?? '') === $key && is_array($last['definitions'] ?? null))
		? $last['definitions']
		: array();
}

/**
 * Ask Cinode for the definitions. Returns the list, or a string that says
 * why it failed.
 */
function cinode_recruitment_request_custom_field_definitions($companyId, $token, $entity_type)
{
	$url  = 'https://api.cinode.app/v0.1/companies/' . intval($companyId) . '/custom-field-definitions/search';
	$args = array(
		'body'    => wp_json_encode(array('entityType' => intval($entity_type))),
		'headers' => array(
			'Accept'        => 'application/json',
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
		'timeout' => 10,
	);

	$response = wp_remote_post($url, $args);
	if (is_wp_error($response)) {
		return $response->get_error_message();
	}
	$response_code = wp_remote_retrieve_response_code($response);
	if ($response_code !== 200) {
		return 'HTTP ' . $response_code . ' ' . substr(wp_strip_all_tags((string) wp_remote_retrieve_body($response)), 0, 300);
	}

	$definitions = json_decode(wp_remote_retrieve_body($response), true);
	if (!is_array($definitions)) {
		return 'Cinode returned something that is not a list of custom fields.';
	}

	return array_values(array_filter($definitions, 'is_array'));
}

/**
 * Keep the last good definitions per entity type, for when Cinode is down.
 * Only written when they change.
 */
function cinode_recruitment_remember_custom_field_definitions($entity_type, $key, $definitions)
{
	$last  = get_option('cinode_recruitment_cf_defs_last', array());
	$last  = is_array($last) ? $last : array();
	$entry = array('key' => $key, 'definitions' => $definitions);

	if (($last[intval($entity_type)] ?? null) !== $entry) {
		$last[intval($entity_type)] = $entry;
		update_option('cinode_recruitment_cf_defs_last', $last, false);
	}
}

/**
 * Remember (or read) why the last definitions fetch for an entity type
 * failed, so the settings page can tell the admin what Cinode answered.
 */
function cinode_recruitment_custom_field_definitions_error($entity_type, $message = null)
{
	static $errors = array();
	if ($message !== null) {
		$errors[intval($entity_type)] = $message;
	}
	return $errors[intval($entity_type)] ?? '';
}

/**
 * Whether an applicant can fill in this field: it is active, of a known
 * type, and Cinode does not mark it read-only or hidden.
 */
function cinode_recruitment_custom_field_is_fillable($definition)
{
	if (!is_array($definition) || empty($definition['fieldName']) || empty($definition['isActive'])) {
		return false;
	}

	$type = intval($definition['fieldType'] ?? 0);
	if (!in_array($type, array(CINODE_RECRUITMENT_CF_TYPE_TEXT, CINODE_RECRUITMENT_CF_TYPE_NUMBER, CINODE_RECRUITMENT_CF_TYPE_DROPDOWN), true)) {
		return false;
	}

	$access = $definition['config']['fieldAccess'] ?? null;

	return $access === null || intval($access) === 0; // 0 = ReadWrite
}

function cinode_recruitment_custom_field_is_required($definition)
{
	return !empty($definition['config']['isRequired']);
}

/**
 * Normalise a stored or submitted list of field names. Names are kept
 * exactly as Cinode has them (they are only ever compared and escaped on
 * output), because any change would stop them matching their definition.
 */
function cinode_recruitment_sanitize_custom_field_names($names)
{
	if (!is_array($names)) {
		return array();
	}

	$clean = array();
	foreach ($names as $name) {
		if (is_string($name) && $name !== '' && !in_array($name, $clean, true)) {
			$clean[] = $name;
		}
	}

	return $clean;
}

/**
 * The selection to save from the settings page: names that exist in Cinode.
 * When the definitions cannot be loaded at all, the selection is kept.
 */
function cinode_recruitment_filter_custom_field_selection($recipient_type, $names)
{
	$names       = cinode_recruitment_sanitize_custom_field_names($names);
	$definitions = empty($names) ? array() : cinode_recruitment_fetch_custom_field_definitions(cinode_recruitment_custom_field_entity_type($recipient_type));

	if (empty($definitions)) {
		return $names;
	}

	$known = array_column($definitions, 'fieldName');

	return array_values(array_filter($names, function ($name) use ($known) {
		return in_array($name, $known, true);
	}));
}

/**
 * Whether a field is shown even though the admin did not tick it.
 *
 * Cinode rejects a new subcontractor when custom field values are sent
 * without every required field. So once a subcontractor form shows any
 * custom field, it also shows the fields Cinode requires. Candidate custom
 * fields are saved separately, and Cinode does not require them there.
 */
function cinode_recruitment_custom_field_added_by_cinode($recipient_type, $definition, $selected)
{
	return $recipient_type === 'subcontractor'
		&& !empty($selected)
		&& cinode_recruitment_custom_field_is_fillable($definition)
		&& cinode_recruitment_custom_field_is_required($definition);
}

/**
 * Names of fields Cinode requires that the form will not show, so the
 * settings page can warn about them.
 */
function cinode_recruitment_required_custom_fields_not_shown($recipient_type, $selected)
{
	$missing = array();
	foreach (cinode_recruitment_fetch_custom_field_definitions(cinode_recruitment_custom_field_entity_type($recipient_type)) as $definition) {
		if (cinode_recruitment_custom_field_is_fillable($definition)
			&& cinode_recruitment_custom_field_is_required($definition)
			&& !in_array($definition['fieldName'], $selected, true)
			&& !cinode_recruitment_custom_field_added_by_cinode($recipient_type, $definition, $selected)) {
			$missing[] = $definition['fieldName'];
		}
	}

	return $missing;
}

/**
 * The definitions to show in the form for a recipient type: the fields the
 * admin selected that exist in Cinode and can be filled in, in the
 * admin's order, then any field Cinode adds (see
 * cinode_recruitment_custom_field_added_by_cinode()).
 */
function cinode_recruitment_selected_custom_field_definitions($recipient_type)
{
	$opts     = get_option('cinode_recruitment_options', array());
	$selected = cinode_recruitment_sanitize_custom_field_names($opts[cinode_recruitment_custom_field_option_key($recipient_type)] ?? array());

	if (empty($selected)) {
		return array();
	}

	$by_name = array();
	$added   = array();
	foreach (cinode_recruitment_fetch_custom_field_definitions(cinode_recruitment_custom_field_entity_type($recipient_type)) as $definition) {
		if (!cinode_recruitment_custom_field_is_fillable($definition)) {
			continue;
		}
		$by_name[$definition['fieldName']] = $definition;
		if (!in_array($definition['fieldName'], $selected, true)
			&& cinode_recruitment_custom_field_added_by_cinode($recipient_type, $definition, $selected)) {
			$added[] = $definition;
		}
	}

	$result = array();
	foreach ($selected as $name) {
		if (isset($by_name[$name])) {
			$result[] = $by_name[$name];
		}
	}

	return array_merge($result, $added);
}

/**
 * Pick a string from a Cinode localised map ({"en": "...", "sv": "..."})
 * using the site language, then English, then the first entry.
 */
function cinode_recruitment_localized_text($map, $fallback = '')
{
	if (!is_array($map) || empty($map)) {
		return (string) $fallback;
	}

	$locale = function_exists('get_locale') ? (string) get_locale() : '';
	$lang   = strtolower(substr($locale, 0, 2));

	foreach (array($lang, 'en') as $key) {
		if ($key !== '' && isset($map[$key]) && $map[$key] !== '') {
			return (string) $map[$key];
		}
	}

	foreach ($map as $value) {
		if (is_string($value) && $value !== '') {
			return $value;
		}
	}

	return (string) $fallback;
}

function cinode_recruitment_custom_field_label($definition)
{
	return cinode_recruitment_localized_text($definition['displayName'] ?? array(), $definition['fieldName'] ?? '');
}

/**
 * Active dropdown options as [id => label].
 */
function cinode_recruitment_custom_field_options($definition)
{
	$options = array();
	foreach (($definition['config']['options'] ?? array()) as $option) {
		if (!is_array($option) || !isset($option['id']) || $option['id'] === '') {
			continue;
		}
		if (array_key_exists('isActive', $option) && !$option['isActive']) {
			continue;
		}
		$id           = (string) $option['id'];
		$options[$id] = cinode_recruitment_localized_text($option['label'] ?? array(), $id);
	}

	return $options;
}

/**
 * Cinode stores at most 256 characters in a text custom field, whatever
 * maxLength says.
 */
const CINODE_RECRUITMENT_CF_TEXT_MAX_LENGTH = 256;

function cinode_recruitment_custom_field_max_length($config)
{
	$max = isset($config['maxLength']) && intval($config['maxLength']) > 0 ? intval($config['maxLength']) : CINODE_RECRUITMENT_CF_TEXT_MAX_LENGTH;

	return min($max, CINODE_RECRUITMENT_CF_TEXT_MAX_LENGTH);
}

/**
 * The text field's validation pattern from Cinode, or '' when there is none.
 */
function cinode_recruitment_custom_field_pattern($config)
{
	$pattern = $config['validationRegex']['pattern'] ?? '';

	return is_string($pattern) ? $pattern : '';
}

/**
 * Whether a text value matches the field's pattern, checked the way Cinode
 * does: the whole value must match (^(?:pattern)$). A pattern PHP cannot
 * use is skipped, as Cinode also skips patterns it cannot run.
 */
function cinode_recruitment_custom_field_matches_pattern($config, $text)
{
	$pattern = cinode_recruitment_custom_field_pattern($config);
	if ($pattern === '') {
		return true;
	}

	// Escape every "~" that is not already escaped, so it cannot end the
	// pattern early. (*UCP) makes \d, \w etc. match Unicode as in .NET.
	$escaped = preg_replace('/(?<!\\\\)((?:\\\\\\\\)*)~/', '$1\\~', $pattern);
	$result  = @preg_match('~(*UCP)^(?:' . $escaped . ')$~u', $text);

	return $result !== 0;
}

/**
 * Parse a submitted number the way Cinode accepts it: a plain decimal
 * number (comma or point), finite, with no more decimals than the field
 * allows (Cinode treats a missing setting as 0). Returns null when invalid.
 */
function cinode_recruitment_custom_field_number($config, $input)
{
	$number = str_replace(',', '.', trim($input));
	if (!preg_match('/^[+-]?(\d+(\.(\d*))?|\.(\d+))$/', $number, $parts)) {
		return null;
	}

	$fraction = rtrim(($parts[3] ?? '') !== '' ? $parts[3] : ($parts[4] ?? ''), '0');
	$decimals = isset($config['decimals']) ? max(0, intval($config['decimals'])) : 0;
	if (strlen($fraction) > $decimals) {
		return null;
	}

	$value = (float) $number;
	if (!is_finite($value) || abs($value) >= 1e15) {
		return null;
	}
	if ((isset($config['min']) && $value < (float) $config['min'])
		|| (isset($config['max']) && $value > (float) $config['max'])) {
		return null;
	}

	return $fraction === '' ? (int) $value : $value;
}

/**
 * Validate and convert submitted custom field values against the selected
 * definitions. Values for fields that were not selected are dropped.
 *
 * @param string|array $raw         JSON object (or array) keyed by field name.
 * @param array        $definitions Selected definitions.
 * @return array{values: array, missing: string[], invalid: string[]}
 */
function cinode_recruitment_collect_custom_field_values($raw, $definitions)
{
	if (is_string($raw)) {
		$raw = $raw === '' ? array() : json_decode($raw, true);
	}
	if (!is_array($raw)) {
		$raw = array();
	}

	$values  = array();
	$missing = array();
	$invalid = array();

	foreach ($definitions as $definition) {
		$name     = $definition['fieldName'];
		$config   = is_array($definition['config'] ?? null) ? $definition['config'] : array();
		$type     = intval($definition['fieldType'] ?? 0);
		$required = cinode_recruitment_custom_field_is_required($definition);
		$input    = $raw[$name] ?? null;
		$value    = null;

		if ($type === CINODE_RECRUITMENT_CF_TYPE_TEXT) {
			if (is_scalar($input)) {
				$text = !empty($config['multiline']) ? sanitize_textarea_field((string) $input) : sanitize_text_field((string) $input);
				if ($text !== '') {
					$length = function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
					if ((isset($config['minLength']) && $length < intval($config['minLength']))
						|| $length > cinode_recruitment_custom_field_max_length($config)
						|| !cinode_recruitment_custom_field_matches_pattern($config, $text)) {
						$invalid[] = $name;
						continue;
					}
					$value = $text;
				}
			}
		} elseif ($type === CINODE_RECRUITMENT_CF_TYPE_NUMBER) {
			if (is_scalar($input) && trim((string) $input) !== '') {
				$value = cinode_recruitment_custom_field_number($config, (string) $input);
				if ($value === null) {
					$invalid[] = $name;
					continue;
				}
			}
		} elseif ($type === CINODE_RECRUITMENT_CF_TYPE_DROPDOWN) {
			$chosen  = is_array($input) ? $input : (($input === null || $input === '') ? array() : array($input));
			$allowed = cinode_recruitment_custom_field_options($definition);
			$ids     = array();
			foreach ($chosen as $id) {
				if (!is_scalar($id)) {
					continue;
				}
				$id = (string) $id;
				if ($id === '') {
					continue;
				}
				if (!array_key_exists($id, $allowed)) {
					$invalid[] = $name;
					continue 2;
				}
				if (!in_array($id, $ids, true)) {
					$ids[] = $id;
				}
			}
			if (count($ids) > 1 && empty($config['isMultiSelect'])) {
				$invalid[] = $name;
				continue;
			}
			if (!empty($ids)) {
				$value = $ids;
			}
		}

		if ($value === null) {
			if ($required) {
				$missing[] = $name;
			}
			continue;
		}

		$values[$name] = $value;
	}

	return array('values' => $values, 'missing' => $missing, 'invalid' => $invalid);
}

function cinode_recruitment_update_candidate_custom_fields($companyId, $token, $candidateId, $values)
{
	$url  = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/candidates/' . intval($candidateId) . '/custom-fields';
	$args = array(
		'method'  => 'PUT',
		'body'    => wp_json_encode($values),
		'headers' => array(
			'Accept'        => 'application/json',
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
	);

	$result = wp_remote_request($url, $args);

	if (is_wp_error($result)) {
		error_log('Cinode Recruitment: candidate custom fields update failed – ' . $result->get_error_message());
	} else {
		$response_code = wp_remote_retrieve_response_code($result);
		if ($response_code < 200 || $response_code >= 300) {
			error_log('Cinode Recruitment: candidate custom fields update returned HTTP ' . $response_code . ' – ' . wp_remote_retrieve_body($result));
		}
	}

	return $result;
}

function cinode_recruitment_custom_field_length_attrs($config)
{
	$attrs = '';
	if (isset($config['minLength']) && intval($config['minLength']) > 0) {
		$attrs .= ' minlength="' . intval($config['minLength']) . '"';
	}
	$attrs .= ' maxlength="' . cinode_recruitment_custom_field_max_length($config) . '"';
	$pattern = cinode_recruitment_custom_field_pattern($config);
	if ($pattern !== '') {
		// Checked by the form script the way Cinode checks it, for inputs
		// and textareas alike.
		$attrs .= ' data-pattern="' . esc_attr($pattern) . '"';
	}
	return $attrs;
}

/**
 * Print the selected custom fields for the public form.
 */
function cinode_recruitment_render_custom_fields($definitions, $uid, $required_msg, $invalid_msg = 'Invalid value.')
{
	foreach ($definitions as $index => $definition) {
		$name     = $definition['fieldName'];
		$config   = is_array($definition['config'] ?? null) ? $definition['config'] : array();
		$type     = intval($definition['fieldType'] ?? 0);
		$required = cinode_recruitment_custom_field_is_required($definition);
		$id       = 'cinode-cf-' . $uid . '-' . $index;
		$label    = cinode_recruitment_custom_field_label($definition);
		$help     = cinode_recruitment_localized_text($definition['description'] ?? array());
		$common   = ' id="' . esc_attr($id) . '" class="cinode-custom-field" data-field-name="' . esc_attr($name) . '" data-label="' . esc_attr($label) . '"'
			. ' data-required="' . ($required ? 'true' : 'false') . '" aria-required="' . ($required ? 'true' : 'false') . '"';
		$placeholder = isset($config['placeholder']) && $config['placeholder'] !== '' ? ' placeholder="' . esc_attr($config['placeholder']) . '"' : '';

		echo '<div class="cinode-custom-field-wrap">';
		echo '<label for="' . esc_attr($id) . '">' . esc_html($label) . ($required ? ' *' : '') . '</label><br>';

		if ($type === CINODE_RECRUITMENT_CF_TYPE_DROPDOWN) {
			$multiple = !empty($config['isMultiSelect']);
			echo '<select' . $common . ($multiple ? ' multiple="multiple"' : '') . '>';
			if (!$multiple) {
				echo '<option value="">' . esc_html($config['placeholder'] ?? '') . '</option>';
			}
			foreach (cinode_recruitment_custom_field_options($definition) as $option_id => $option_label) {
				echo '<option value="' . esc_attr($option_id) . '">' . esc_html($option_label) . '</option>';
			}
			echo '</select>';
		} elseif ($type === CINODE_RECRUITMENT_CF_TYPE_NUMBER) {
			$attrs = '';
			if (isset($config['min'])) {
				$attrs .= ' min="' . esc_attr((string) $config['min']) . '"';
			}
			if (isset($config['max'])) {
				$attrs .= ' max="' . esc_attr((string) $config['max']) . '"';
			}
			// Cinode treats a missing decimals setting as 0.
			$decimals = isset($config['decimals']) ? max(0, intval($config['decimals'])) : 0;
			$attrs   .= ' step="' . esc_attr($decimals === 0 ? '1' : '0.' . str_repeat('0', $decimals - 1) . '1') . '"';
			echo '<input type="number"' . $common . $attrs . $placeholder . ' value="">';
		} elseif (!empty($config['multiline'])) {
			$attrs = cinode_recruitment_custom_field_length_attrs($config);
			echo '<textarea' . $common . $attrs . $placeholder . ' rows="3"></textarea>';
		} else {
			$attrs = cinode_recruitment_custom_field_length_attrs($config);
			echo '<input type="text"' . $common . $attrs . $placeholder . ' value="">';
		}

		if ($help !== '') {
			echo '<br><small class="cinode-custom-field-help">' . esc_html($help) . '</small>';
		}
		if ($required) {
			echo '<span role="alert" class="alert-required cinode-custom-field-required" style="display:none">' . esc_html($required_msg) . '</span>';
		}
		echo '<span role="alert" class="alert-required cinode-custom-field-invalid" style="display:none">' . esc_html($invalid_msg) . '</span>';
		echo '</div><br>';
	}
}

function cinode_recruitment_allowed_cv_mimes()
{
	return array(
		'pdf'  => 'application/pdf',
		'doc'  => 'application/msword',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
	);
}

function cinode_recruitment_uploaded_cv_is_valid($request)
{
	$files = $request->get_file_params();

	if (empty($files['files'])) {
		return true;
	}

	if (empty($files['files']['tmp_name']) || empty($files['files']['name']) || !is_uploaded_file($files['files']['tmp_name'])) {
		return false;
	}

	$file_check = wp_check_filetype_and_ext($files['files']['tmp_name'], $files['files']['name'], cinode_recruitment_allowed_cv_mimes());

	return !empty($file_check['ext']) && !empty($file_check['type']);
}

function cinode_recruitment_get_company_user_id($response)
{
	if (!is_array($response)) {
		return null;
	}

	$companyUserId = $response['companyUserId'] ?? null;

	if ($companyUserId === null) {
		$companyUser = $response['companyUser'] ?? null;
		if (is_array($companyUser)) {
			$companyUserId = $companyUser['companyUserId'] ?? $companyUser['id'] ?? null;
		}
	}

	$companyUserId = intval($companyUserId);

	return $companyUserId > 0 ? $companyUserId : null;
}

function cinode_recruitment_create_candidate_user($postData, $candidateId, $companyId, $token)
{
	$url = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/candidates/' . intval($candidateId) . '/user';

	$password = wp_generate_password(20, true, true);

	$cinode_recruitment_options = get_option('cinode_recruitment_options');
	$language_id = intval($cinode_recruitment_options['option_subcontractor_default_language_id'] ?? 0);
	if ($language_id < 1) {
		$language_id = 714; // Default to Swedish if not configured
	}

	$body = array(
		'firstName'         => sanitize_text_field($postData['firstName']),
		'lastName'          => sanitize_text_field($postData['lastName']),
		'email'             => sanitize_email($postData['email']),
		'password'          => $password,
		'confirmPassword'   => $password,
		'languageId'        => $language_id,
		'createProfile'     => true,
	);

	$args = array(
		'body'    => wp_json_encode($body),
		'headers' => array(
			'Accept'        => 'text/plain, application/json, text/json, application/xml, text/xml',
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
	);

	$result = wp_remote_post($url, $args);

	if (is_wp_error($result)) {
		error_log('Cinode Recruitment: candidate user create failed – ' . $result->get_error_message());
		return null;
	}

	$response_code = wp_remote_retrieve_response_code($result);

	if ($response_code === 200 || $response_code === 201) {
		$json_response = json_decode(wp_remote_retrieve_body($result), true);
		return cinode_recruitment_get_company_user_id($json_response);
	}

	error_log('Cinode Recruitment: candidate user create returned HTTP ' . $response_code . ' – ' . wp_remote_retrieve_body($result));
	return null;
}

function cinode_recruitment_upload_file($request, $candidateId)
{
	$files = $request->get_file_params();

	if (empty($files['files']['tmp_name']) || !is_uploaded_file($files['files']['tmp_name'])) {
		return;
	}

	$file_check = wp_check_filetype_and_ext($files['files']['tmp_name'], $files['files']['name'], cinode_recruitment_allowed_cv_mimes());
	if (empty($file_check['ext']) || empty($file_check['type'])) {
		return;
	}

	$upload_dir  = wp_upload_dir();
	$target_dir  = $upload_dir['path'] . '/';
	$target_file = $target_dir . wp_unique_filename($target_dir, basename($files['files']['name']));

	move_uploaded_file($files['files']['tmp_name'], $target_file);

	$name = $files['files']['name'];
	$type = $file_check['type'];
	$path = $target_file;

	$file_data = file_get_contents($path);
	if ($file_data === false) {
		$file_data = '';
	}

	$cinode_recruitment_options = get_option('cinode_recruitment_options');
	$companyId = $cinode_recruitment_options['option_companyId'];
	$token = $cinode_recruitment_options['option_apiKey'];

	$url_attach = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/candidates/' . $candidateId . '/attachments';

	$result = cinode_recruitment_multipart_post($url_attach, $token, array(
		array('name' => 'files', 'filename' => basename($path), 'type' => $type, 'data' => $file_data),
		array('name' => 'title', 'data' => $name),
	));

	wp_delete_file($path);

	return $result;
}

function cinode_recruitment_upload_subcontractor_file($request, $subcontractorId, $companyId, $token)
{
	$files = $request->get_file_params();

	if (empty($files['files']['tmp_name']) || !is_uploaded_file($files['files']['tmp_name'])) {
		return;
	}

	$file_check = wp_check_filetype_and_ext($files['files']['tmp_name'], $files['files']['name'], cinode_recruitment_allowed_cv_mimes());
	if (empty($file_check['ext']) || empty($file_check['type'])) {
		return;
	}

	$upload_dir  = wp_upload_dir();
	$target_dir  = $upload_dir['path'] . '/';
	$target_file = $target_dir . wp_unique_filename($target_dir, basename($files['files']['name']));

	move_uploaded_file($files['files']['tmp_name'], $target_file);

	$name = $files['files']['name'];
	$type = $file_check['type'];
	$path = $target_file;

	$file_data = file_get_contents($path);
	if ($file_data === false) {
		$file_data = '';
	}

	$url = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/subcontractors/' . $subcontractorId . '/attachments';

	$result = cinode_recruitment_multipart_post($url, $token, array(
		array('name' => 'files', 'filename' => basename($path), 'type' => $type, 'data' => $file_data),
		array('name' => 'title', 'data' => $name),
	));

	wp_delete_file($path);

	return $result;
}

function cinode_recruitment_import_user_profile($request, $companyUserId, $companyId, $token)
{
	$files    = $request->get_file_params();
	$tmp_path = $files['files']['tmp_name'] ?? '';

	// The tmp file must still exist (called before the attachment upload moves it)
	if (empty($tmp_path) || !file_exists($tmp_path)) {
		return;
	}

	$file_check = wp_check_filetype_and_ext($tmp_path, $files['files']['name'], cinode_recruitment_allowed_cv_mimes());
	if (empty($file_check['ext']) || empty($file_check['type'])) {
		return;
	}

	$file_data = file_get_contents($tmp_path);
	if ($file_data === false) {
		return;
	}

	$file_name = $files['files']['name'];
	$file_type = $file_check['type'];

	$url = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/users/' . $companyUserId . '/profile/import';

	$result = cinode_recruitment_multipart_post($url, $token, array(
		array('name' => 'File', 'filename' => $file_name, 'type' => $file_type, 'data' => $file_data),
		array('name' => 'ImportSkills', 'data' => 'true'),
	), 30);

	if (is_wp_error($result)) {
		error_log('Cinode Recruitment: profile import failed – ' . $result->get_error_message());
	} else {
		$response_code = wp_remote_retrieve_response_code($result);
		if ($response_code < 200 || $response_code >= 300) {
			error_log('Cinode Recruitment: profile import returned HTTP ' . $response_code . ' – ' . wp_remote_retrieve_body($result));
		}
	}

	return $result;
}

function cinode_recruitment_import_subcontractor_profile($request, $companyUserId, $companyId, $token)
{
	return cinode_recruitment_import_user_profile($request, $companyUserId, $companyId, $token);
}

function cinode_recruitment_add_to_subcontractor_group($companyId, $token, $companyUserId, $groupId)
{
	$url  = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/subcontractors/groups/' . intval($groupId) . '/members';
	$body = wp_json_encode(array('companyUserSubcontractorId' => intval($companyUserId)));

	$args = array(
		'body'    => $body,
		'headers' => array(
			'Accept'        => 'text/plain, application/json, text/json, application/xml, text/xml',
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
	);

	return wp_remote_post($url, $args);
}

function cinode_recruitment_subcontractor_groups($label, $allowed_ids_string, $selection_mode)
{
	$cinode_recruitment_options = get_option('cinode_recruitment_options');
	$companyId = $cinode_recruitment_options['option_companyId'];
	$token     = $cinode_recruitment_options['option_apiKey'];
	$url       = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/subcontractors/groups';

	$args = array(
		'headers' => array(
			'Accept'        => 'text/plain, application/json, text/json, application/xml, text/xml',
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
	);

	$get_result    = wp_remote_get($url, $args);
	$response_code = wp_remote_retrieve_response_code($get_result);

	if ($response_code !== 200) {
		return;
	}

	$groups = json_decode(wp_remote_retrieve_body($get_result), true);

	if (empty($groups) || !is_array($groups)) {
		return;
	}

	// Filter to allowed IDs if configured
	$allowed_ids = array();
	if (!empty($allowed_ids_string)) {
		$allowed_ids = array_values(array_filter(array_map('intval', explode(',', $allowed_ids_string))));
	}

	if (!empty($allowed_ids)) {
		$groups = array_values(array_filter($groups, function ($group) use ($allowed_ids) {
			return in_array(intval($group['id']), $allowed_ids, true);
		}));
		// Preserve the shortcode-defined order
		usort($groups, function ($a, $b) use ($allowed_ids) {
			return array_search(intval($a['id']), $allowed_ids) - array_search(intval($b['id']), $allowed_ids);
		});
	}

	if (empty($groups)) {
		return;
	}

	echo '<label>' . esc_html($label) . '</label><br>';

	if ($selection_mode === 'multiple') {
		foreach ($groups as $group) {
			$id   = intval($group['id']);
			$name = esc_html($group['name'] ?? '');
			echo '<label><input type="checkbox" name="subcontractorGroupIds[]" value="' . $id . '"> ' . $name . '</label><br>';
		}
	} else {
		echo '<select name="subcontractorGroupIds[]" id="subcontractorGroupId">';
		foreach ($groups as $group) {
			$id   = intval($group['id']);
			$name = esc_html($group['name'] ?? '');
			echo '<option value="' . $id . '">' . $name . '</option>';
		}
		echo '</select><br>';
	}
}

/**
 * Allowed field names for multipart parts.
 * Reject anything unexpected to prevent header injection via the name param.
 */
function cinode_recruitment_allowed_multipart_names()
{
	return array('files', 'File', 'title', 'ImportSkills');
}

/**
 * Sanitize a filename for safe interpolation into a Content-Disposition header.
 * Strips path components, quotes, CR/LF, and null bytes.
 */
function cinode_recruitment_sanitize_multipart_filename($filename)
{
	// Use WP's own sanitizer first (removes path traversal, special chars, etc.)
	$filename = sanitize_file_name($filename);
	// Strip characters that can break or inject into MIME headers
	$filename = str_replace(array('"', "\r", "\n", "\0"), '', $filename);
	return $filename;
}

function cinode_recruitment_multipart_post($url, $token, $parts, $timeout = 0)
{
	$boundary       = cinode_recruitment_boundary();
	$body           = '';
	$allowed_names  = cinode_recruitment_allowed_multipart_names();

	foreach ($parts as $part) {
		$name = $part['name'] ?? '';
		if (!in_array($name, $allowed_names, true)) {
			continue; // skip unknown field names
		}

		if (!isset($part['data'])) {
			continue; // every part must carry data
		}

		$body .= '--' . $boundary . "\r\n";

		if (!empty($part['filename'])) {
			$safe_filename = cinode_recruitment_sanitize_multipart_filename($part['filename']);
			$safe_type     = preg_replace('/[\r\n]/', '', $part['type'] ?? 'application/octet-stream');
			$body .= 'Content-Disposition: form-data; name="' . $name . '"; filename="' . $safe_filename . "\"\r\n";
			$body .= 'Content-Type: ' . $safe_type . "\r\n";
		} else {
			$body .= 'Content-Disposition: form-data; name="' . $name . '"' . "\r\n";
			if (isset($part['type'])) {
				$safe_type = preg_replace('/[\r\n]/', '', $part['type']);
				$body .= 'Content-Type: ' . $safe_type . "\r\n";
			}
		}

		$body .= "\r\n";
		$body .= $part['data'] . "\r\n";
	}

	$body .= '--' . $boundary . "--\r\n";

	$args = array(
		'body'    => $body,
		'headers' => array(
			'Accept'        => 'text/plain, application/json, text/json, application/xml, text/xml',
			'Content-Type'  => 'multipart/form-data; boundary=' . $boundary,
			'Authorization' => 'Bearer ' . $token,
		),
	);

	if ($timeout > 0) {
		$args['timeout'] = $timeout;
	}

	return wp_remote_post($url, $args);
}

function cinode_recruitment_boundary()
{
	$alphabet    = 'abcdefghijklmnopqrstuwxyzABCDEFGHIJKLMNOPQRSTUWXYZ0123456789';
	$alphaLength = strlen($alphabet) - 1;
	$pass        = array();
	try {
		for ($i = 0; $i < 64; $i++) {
			$pass[] = $alphabet[random_int(0, $alphaLength)];
		}
	} catch (\Throwable $e) {
		// random_int() throws if the OS entropy source is unavailable.
		// Fall back to WordPress's own generator which has its own CSPRNG.
		return substr(wp_generate_password(64, false, false), 0, 64);
	}
	return implode($pass);
}

function cinode_recruitment_apiTokenCheck()
{
	$cinode_recruitment_options = get_option('cinode_recruitment_options');
	$companyId = $cinode_recruitment_options['option_companyId'];
	$token     = $cinode_recruitment_options['option_apiKey'];

	$cache_key = 'cinode_token_valid_' . md5((string) $companyId . (string) $token);
	$cached    = get_transient($cache_key);
	if ($cached !== false) {
		return (bool) $cached;
	}

	$url  = 'https://api.cinode.app/v0.1/companies/' . $companyId;
	$args = array(
		'headers' => array(
			'Accept'        => 'text/plain, application/json, text/json, application/xml, text/xml',
			'Content-Type'  => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
	);

	$get_result    = wp_remote_get($url, $args);
	$json_response = json_decode(wp_remote_retrieve_body($get_result), true);
	$is_valid      = !empty($json_response);

	set_transient($cache_key, $is_valid ? 1 : 0, 5 * MINUTE_IN_SECONDS);

	return $is_valid;
}

function cinode_recruitment_send_mail($email)
{
	$to = $email;
	$headers = array('Content-Type: text/html; charset=UTF-8');
	$cinode_recruitment_options_sendmail = get_option('cinode_recruitment_options_sendmail');
	$subject = $cinode_recruitment_options_sendmail['option_subject'];
	$body = $cinode_recruitment_options_sendmail['option_message'];

	wp_mail($to, $subject, $body, $headers);
}

function cinode_recruitment_availableFrom($availableFrom_label)
{
?>
	<label for="availableFrom"><?php echo esc_html($availableFrom_label); ?></label><br>
	<input type="date" id="availableFrom" name="availableFrom" />
	<br>
	<?php
}

function cinode_recruitment_companyAddresses($location_label)
{
	$cinode_recruitment_options = get_option('cinode_recruitment_options');
	$companyId = $cinode_recruitment_options['option_companyId'];
	$token = $cinode_recruitment_options['option_apiKey'];
	$url = "https://api.cinode.app/v0.1/companies/" . $companyId;

	$args = array(
		'headers' => array(
			'Accept' => 'text/plain, application/json, text/json, application/xml, text/xml',
			'Content-Type' => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
	);

		$get_result = wp_remote_get($url, $args);
	
		$response_code = wp_remote_retrieve_response_code($get_result);
	
		if ($response_code != 401) {
	
		$json_response = json_decode(wp_remote_retrieve_body($get_result), true);
	
		$addresses = isset($json_response['addresses']) && is_array($json_response['addresses']) ? $json_response['addresses'] : array();

		if (count($addresses) > 0) {

			?>
				<label for="companyAddressId"><?php echo esc_html($location_label); ?></label><br>
		
				<select name="companyAddressId" id="companyAddressId">
		
					<?php foreach ($addresses as $address) : ?>
						<option value="<?php echo esc_attr($address['id'] ?? ''); ?>"><?php echo esc_html($address['city'] ?? ''); ?></option>
					<?php endforeach; ?>
				</select>
				<br>
			<?php
			}
	
	} 
}

function cinode_recruitment_multiplepipelines($multiplepipelines_label, $pipelines_string, $stageIds)
{ 
	$pipelines_pairs = explode(',', $pipelines_string);

	$stage = explode(',', $stageIds);


	foreach ($pipelines_pairs as $pair) {
		$pipelines[] = explode(':', $pair);
	}


	echo '<label for="SelectedPipeline">' . esc_html($multiplepipelines_label) . '</label>';
	echo '<br><select id="selectedPipelineId" name="selectedPipelineId">';
	echo '<option value="">Select</option>';

	$i = 0;
	foreach ($pipelines as $pair) {
		echo '<option value="' . $pair[0] . '" stageId="' . $stage[$i] . '">' . $pair[1] . '</option>';
		$i++;
	}
	echo "</select><br>";
}

add_shortcode('cinode', 'cinode_recruitment_shortcode');

function cinode_recruitment_shortcode($atts = [])
{
	$atts = array_change_key_case((array) $atts, CASE_LOWER);
	$has_shortcode_pipeline_config = array_key_exists('pipelineid', $atts)
		|| array_key_exists('pipelinestageid', $atts)
		|| array_key_exists('multiplepipelines', $atts)
		|| array_key_exists('multiplepipeline_stageid', $atts);

	$args = shortcode_atts(array(
		'pipelineid' => 0,
		'pipelinestageid' => 0,
		'recruitmentmanagerid' => 0,
		'teamid' => 0,
		'companyaddressid' => 0,
		'recruitmentsourceid' => 0,
		'campaigncode' => '',
		'currencyid' => 1,
		'multiplepipelines' => '',
		'multiplepipeline_stageid' => 0,
		'availableFrom' => 0,
		'availablefrom_label' => '',
		// add custom labels
		'firstname_label' => 'First name',
		'lastname_label' => 'Last name',
		'email_label' => 'E-mail',
		'phone_label' => 'Phone',
		'message_label' => 'Message',
		'linkedin_label' => 'LinkedIn Url',
		'location_label' => 'Choose location:',
		'multiplepipelines_label' => '',
		'attachment_label' => 'Attachment',
		'accept_label' => 'I accept that my personal data is processed in accordance with GDPR',
		'privacy_url' => '',
		'privacy_error' => 'You must accept the terms & conditions.',
		'submitbutton_label' => 'Submit your application',
		'successful-submit-msg' => 'Thanks for your application, we\'re looking forward to have a look at your profile!',
		'unsuccessful-submit-msg' => 'Your application is not sent!',
		'requiredfield_msg' => 'Required field.',
		'invalidfield_msg' => 'Invalid value.',
		'formtitle' => '',
		// Recipient type
		'recipient_type' => 'candidate',
		// Subcontractor groups
		'show_subcontractor_groups'     => '',
		'subcontractor_group_ids'       => '',
		'subcontractor_group_selection' => '',
		'groups_label'                  => 'Apply to group:',
		// CV settings
		'cv_required' => '',
		'parse_cv'    => '',
		// Auto-join groups (no selector shown)
		'auto_subcontractor_group_ids' => '',
		// Subcontractor-specific field labels
		'gender_label'       => 'Gender',
		'gender_option_other'  => 'Other / prefer not to say',
		'gender_option_male'   => 'Male',
		'gender_option_female' => 'Female',
	), $atts, $shortcode = "cinode");

	// Resolve settings: shortcode value overrides admin default.
	$cinode_options = get_option('cinode_recruitment_options');
	$cv_required = $args['cv_required'] !== '' ? (bool) $args['cv_required'] : (bool) ($cinode_options['option_cv_required'] ?? 0);
	$parse_cv    = $args['parse_cv'] !== ''    ? (bool) $args['parse_cv']    : (bool) ($cinode_options['option_parse_cv']     ?? 0);
	$show_subcontractor_groups   = $args['show_subcontractor_groups'] !== '' ? (bool) $args['show_subcontractor_groups'] : (bool) ($cinode_options['option_show_subcontractor_groups'] ?? 0);
	$subcontractor_group_ids     = $args['subcontractor_group_ids']   !== '' ? $args['subcontractor_group_ids']   : ($cinode_options['option_subcontractor_group_ids']       ?? '');
	$subcontractor_group_sel     = $args['subcontractor_group_selection'] !== '' ? $args['subcontractor_group_selection'] : ($cinode_options['option_subcontractor_group_selection'] ?? 'single');
	$auto_group_ids              = $args['auto_subcontractor_group_ids'] !== '' ? $args['auto_subcontractor_group_ids'] : ($cinode_options['option_auto_subcontractor_group_ids'] ?? '');
	$is_subcontractor = $args['recipient_type'] === 'subcontractor';
	$effective_pipeline_id = 0;
	$effective_pipeline_stage_id = 0;

	if (!$is_subcontractor) {
		if ($has_shortcode_pipeline_config) {
			$effective_pipeline_id = intval($args['pipelineid']);
			$effective_pipeline_stage_id = intval($args['pipelinestageid']);
		} else {
			$default_pipeline_id = intval($cinode_options['option_default_candidate_pipeline_id'] ?? 0);
			$default_pipeline_stage_id = intval($cinode_options['option_default_candidate_pipeline_stage_id'] ?? 0);

			if ($default_pipeline_id > 0 && $default_pipeline_stage_id > 0) {
				$effective_pipeline_id = $default_pipeline_id;
				$effective_pipeline_stage_id = $default_pipeline_stage_id;
			}
		}
	}

	// Unique counter so multiple shortcodes on the same page each get
	// distinct element IDs and their own per-form JS configuration.
	static $cinode_form_uid = 0;
	++$cinode_form_uid;
	$uid = $cinode_form_uid;

	// Pre-compute auto-group IDs (used in the data attribute below).
	$auto_ids_arr = array_values(array_filter(array_map('intval', explode(',', $auto_group_ids))));

	ob_start();
	?>

	<div class="wrap">

		<h2><?php echo esc_html($args['formtitle']); ?></h2>
		<div role="form" class="cinode-form"
			data-pipeline-id="<?php echo intval($effective_pipeline_id); ?>"
			data-pipeline-stage-id="<?php echo intval($effective_pipeline_stage_id); ?>"
			data-recruitment-manager-id="<?php echo intval($args['recruitmentmanagerid']); ?>"
			data-team-id="<?php echo intval($args['teamid']); ?>"
			data-company-address-id="<?php echo intval($args['companyaddressid']); ?>"
			data-recruitment-source-id="<?php echo intval($args['recruitmentsourceid']); ?>"
			data-campaign-code="<?php echo esc_attr($args['campaigncode']); ?>"
			data-currency-id="<?php echo intval($args['currencyid']); ?>"
			data-recipient-type="<?php echo esc_attr($args['recipient_type']); ?>"
			data-cv-required="<?php echo $cv_required ? 'true' : 'false'; ?>"
			data-parse-cv="<?php echo $parse_cv ? 'true' : 'false'; ?>"
			data-auto-subcontractor-group-ids="<?php echo esc_attr(wp_json_encode($auto_ids_arr)); ?>"
			lang="en-US" dir="ltr">
			<form action="#" method="post" id="cinode-form-<?php echo esc_attr($uid); ?>" enctype="multipart/form-data">
				<input type="hidden" name="recipient_type" value="<?php echo esc_attr($args['recipient_type']); ?>">
				<input type="hidden" name="parse_cv" value="<?php echo $parse_cv ? '1' : '0'; ?>">
				<div>
					<label><?php echo esc_html($args['firstname_label']); ?> *<br>
						<span class=""><input type="text" id="first_name-input-<?php echo esc_attr($uid); ?>" name="first_name" value="" size="100%" class="text " aria-required="true" aria-invalid="false" placeholder=" "></span>
						<span role="alert" id="first_name-required-<?php echo esc_attr($uid); ?>" class="alert-required cinode-firstname-required" style="display: none"><?php echo esc_html($args['requiredfield_msg']); ?></span>
					</label><br>
					<label><?php echo esc_html($args['lastname_label']); ?> *<br>
						<span class=""><input type="text" id="last_name-input-<?php echo esc_attr($uid); ?>" name="last_name" value="" size="100%" class=" text " aria-required="true" aria-invalid="false" placeholder=" ">
							<span role="alert" id="last_name-required-<?php echo esc_attr($uid); ?>" class="alert-required cinode-lastname-required" style="display: none"><?php echo esc_html($args['requiredfield_msg']); ?></span></span> </label><br>
					<label><?php echo esc_html($args['email_label']); ?> *<br>
						<span class=""><input type="email" id="email-input-<?php echo esc_attr($uid); ?>" name="email" value="" size="100%" class=" text " aria-required="true" aria-invalid="false" placeholder=" ">
							<span role="alert" id="email-required-<?php echo esc_attr($uid); ?>" class="alert-required cinode-email-required" style="display: none"><?php echo esc_html($args['requiredfield_msg']); ?></span></span>
					</label><br>
					<label><?php echo esc_html($args['phone_label']); ?><br>
						<span class=""><input type="text" id="phone-input-<?php echo esc_attr($uid); ?>" placeholder=" " name="phone" value="" size="100%" class=" text" aria-required="false" aria-invalid="false"></span>
						<span role="alert" id="phone-required-<?php echo esc_attr($uid); ?>" class="alert-required cinode-phone-required" style="display: none"><?php echo esc_html($args['requiredfield_msg']); ?></span>
						</span>
					</label><br>
					<label><?php echo esc_html($args['message_label']); ?> <br>
						<textarea class="autosize" cols="20" id="description-input-<?php echo esc_attr($uid); ?>" name="Description" size="100%" rows="2" style="overflow-wrap: break-word; resize: vertical; height: 150px;"></textarea>
					</label><br>
					<label><?php echo esc_html($args['linkedin_label']); ?><br>
						<input data-val="true" size="100%" id="LinkedInUrl-<?php echo esc_attr($uid); ?>" name="LinkedInUrl" type="text" value="">
					</label> <br>

					<?php if ($is_subcontractor) : ?>
					<label><?php echo esc_html($args['gender_label']); ?> *<br>
						<select id="gender-input-<?php echo esc_attr($uid); ?>" name="gender">
							<option value="0"><?php echo esc_html($args['gender_option_other']); ?></option>
							<option value="1"><?php echo esc_html($args['gender_option_male']); ?></option>
							<option value="2"><?php echo esc_html($args['gender_option_female']); ?></option>
						</select>
						<span role="alert" id="gender-required-<?php echo esc_attr($uid); ?>" class="alert-required cinode-gender-required" style="display:none"><?php echo esc_html($args['requiredfield_msg']); ?></span>
					</label><br>
					<?php endif; ?>

					<?php
					$location_label = $args['location_label'];
					if ($location_label != '') {
						cinode_recruitment_companyAddresses($location_label);
					}

					$availableFrom_label = $args['availablefrom_label'];
					if ($availableFrom_label != '') {
						cinode_recruitment_availableFrom($availableFrom_label);
					}

					// Subcontractors cannot be placed into pipelines; only candidates can.
					if (!$is_subcontractor) {
						$multiplepipelines_label = $args['multiplepipelines_label'];
						$pipelines_string = $args['multiplepipelines'];
						$pipelines_stageId = $args['multiplepipeline_stageid'];

						if ($pipelines_string) {
							cinode_recruitment_multiplepipelines($multiplepipelines_label, $pipelines_string, $pipelines_stageId);
						}
					}

					if ($is_subcontractor && $show_subcontractor_groups) {
						cinode_recruitment_subcontractor_groups($args['groups_label'], $subcontractor_group_ids, $subcontractor_group_sel);
					}

					cinode_recruitment_render_custom_fields(
						cinode_recruitment_selected_custom_field_definitions($args['recipient_type']),
						$uid,
						$args['requiredfield_msg'],
						$args['invalidfield_msg']
					);

					?>
					<br>
					<div for="file-upload-<?php echo esc_attr($uid); ?>" class="custom-file-upload ">
						<?php echo esc_html($args['attachment_label']); ?><?php if ($cv_required) echo ' *'; ?>
						<input id="file-upload-<?php echo esc_attr($uid); ?>" class="file-upload" type="file" accept=".pdf,.doc,.docx,application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document" />
						<label class="file-name"></label>
						<?php if ($cv_required) : ?>
						<span role="alert" id="file-required-<?php echo esc_attr($uid); ?>" class="alert-required cinode-file-required" style="display:none"><?php echo esc_html($args['requiredfield_msg']); ?></span>
						<?php endif; ?>
					</div>
					<br>
					<input type="checkbox" name="terms" id="terms-<?php echo esc_attr($uid); ?>">
					<a href="<?php echo esc_url($args['privacy_url']); ?>" rel="noopener noreferrer" target="_blank">
						<?php echo esc_html($args['accept_label']); ?></a>
					<br>
					<span id="terms-validate-<?php echo esc_attr($uid); ?>" class="cinode-terms-validate" style="display:none; color:red;"> <?php echo esc_html($args['privacy_error']); ?></span>
					<input type="hidden" name="g-recaptcha-response" value="" id="g-recaptcha-response-<?php echo esc_attr($uid); ?>">
					<?php do_action('c4wp_captcha_form_field'); ?>
				</div>
				<div class="row">
					<div>
						<br>
						<p><input type="submit" id="submit-<?php echo esc_attr($uid); ?>" value="<?php echo esc_attr($args['submitbutton_label']); ?>"></p>
					</div>
				</div>
				<div class="spinner" style="display: none;">
					<div class="bounce1"></div>
					<div class="bounce2"></div>
					<div class="bounce3"></div>
				</div>

				<div class="alert cinode-success-msg" id="successful-submit-msg-<?php echo esc_attr($uid); ?>" style="display:none; background: green; color: white; text-align: center;">
					<?php echo esc_html($args['successful-submit-msg']); ?>
				</div>
				<div class="alert cinode-error-msg" id="unsuccessful-submit-msg-<?php echo esc_attr($uid); ?>" style="display: none; background: red; color: white; text-align: center;">
					<?php echo esc_html($args['unsuccessful-submit-msg']); ?>
				</div>
			</form>
		</div>
	</div>


<?php
	return ob_get_clean();
}

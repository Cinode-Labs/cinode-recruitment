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
				'methods' => 'POST',
				'callback' => 'cinodeRecruitmentPost',
				// Public application form. Abuse is limited by CAPTCHA, rate limiting and the signed form config.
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
						'type' => 'string',
						'description' => 'Phone'
					),
					'description' => array(
						'type' => 'string',
						'description' => 'Description'
					),
					'linkedInUrl' => array(
						'type' => 'string',
						'description' => 'LinkedIn address'
					),
					'companyAddressId' => array(
						'type' => 'string',
						'description' => 'Selected company address, only used when the form shows the location field'
					),
					'selectedPipelineId' => array(
						'type' => 'string',
						'description' => 'Selected pipeline, must be one of the pipelines configured in the shortcode'
					),
					'availableFrom' => array(
						'type' => 'string',
						'description' => 'availableFrom (YYYY-MM-DD)',
					),
					'captchaResponse' => array(
						'type' => 'string',
						'description' => 'CAPTCHA token',
					),
					'gender' => array(
						'type' => 'string',
						'description' => 'Gender (0=Other, 1=Male, 2=Female), subcontractor forms only',
					),
					'subcontractorGroupIds' => array(
						'description' => 'Selected subcontractor groups, only used when the form shows the group selector',
					),
					'customFields' => array(
						'type' => 'string',
						'description' => 'JSON object of Cinode custom field values keyed by field name',
					),
					'formConfig' => array(
						'required' => true,
						'type' => 'string',
						'description' => 'Signed form configuration rendered by the shortcode',
					),
				)
			)
		)
	);
}

function cinodeRecruitmentPost($request)
{
	if (cinode_recruitment_is_rate_limited()) {
		return cinode_recruitment_rest_response(429);
	}

	$config = cinode_recruitment_read_form_config($request['formConfig']);
	if ($config === null) {
		return cinode_recruitment_rest_response(400);
	}

	if (!cinode_recruitment_verify_captcha($request)) {
		return cinode_recruitment_rest_response(403);
	}

	$email = trim((string) $request['email']);

	$applicant = array(
		'firstName'   => sanitize_text_field((string) $request['firstName']),
		'lastName'    => sanitize_text_field((string) $request['lastName']),
		'phone'       => sanitize_text_field((string) $request['phone']),
		'description' => sanitize_textarea_field((string) $request['description']),
		'linkedInUrl' => esc_url_raw((string) $request['linkedInUrl'], array('http', 'https')),
	);

	// Validate before sanitizing: sanitize_email() would turn "a@b.c, x@y.z" into a different valid-looking address.
	if ($applicant['firstName'] === '' || $applicant['lastName'] === '' || !is_email($email)) {
		return cinode_recruitment_rest_response(400);
	}

	$applicant['email'] = sanitize_email($email);

	// Validate the attachment before anything is sent to Cinode.
	$file = cinode_recruitment_get_validated_file($request);
	if (is_wp_error($file)) {
		return cinode_recruitment_rest_response($file->get_error_data());
	}

	if ($file === null && !empty($config['cvRequired'])) {
		return cinode_recruitment_rest_response(400);
	}

	$is_subcontractor = ($config['recipientType'] ?? 'candidate') === 'subcontractor';

	// Validate custom fields before anything is created in Cinode, so a
	// missing required field never leaves a half-created applicant behind.
	$custom_fields = cinode_recruitment_collect_custom_field_values(
		$request['customFields'] ?? '',
		cinode_recruitment_selected_custom_field_definitions($is_subcontractor ? 'subcontractor' : 'candidate')
	);
	if (!empty($custom_fields['missing']) || !empty($custom_fields['invalid'])) {
		// Name the fields so the form can mark them.
		$fields = array_fill_keys($custom_fields['invalid'], 'invalid') + array_fill_keys($custom_fields['missing'], 'missing');
		return cinode_recruitment_rest_response(400, array('fields' => $fields));
	}
	$applicant['customFields'] = $custom_fields['values'];

	if (true !== apply_filters('cinode_recruitment_verify_submission', true, $request)) {
		return cinode_recruitment_rest_response(403);
	}

	// Routing fields come from the signed shortcode config, never directly from the request.
	$applicant['currencyId']       = intval($config['currencyId'] ?? 1);
	$applicant['companyAddressId'] = intval($config['companyAddressId'] ?? 0);
	if ($applicant['companyAddressId'] === 0 && !empty($config['locationSelect'])) {
		$applicant['companyAddressId'] = intval($request['companyAddressId']);
	}

	$options   = get_option('cinode_recruitment_options');
	$companyId = intval($options['option_companyId'] ?? 0);
	$token     = $options['option_apiKey'] ?? '';
	$parse_cv  = !empty($config['parseCv']);

	if ($is_subcontractor) {
		$applicant['gender']   = in_array((string) $request['gender'], array('1', '2'), true) ? intval($request['gender']) : 0;
		$applicant['groupIds'] = cinode_recruitment_resolve_group_ids($config, $request['subcontractorGroupIds']);

		return cinode_recruitment_create_subcontractor($applicant, $companyId, $token, $options, $file, $parse_cv);
	}

	$available_from = (string) $request['availableFrom'];
	if (!empty($config['availableFrom']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $available_from)) {
		$applicant['availableFromDate'] = $available_from;
	}

	$applicant += cinode_recruitment_resolve_candidate_routing($config, $request['selectedPipelineId']);

	return cinode_recruitment_create_candidate($applicant, $companyId, $token, $file, $parse_cv);
}

add_action('rest_api_init', 'cinode_recruitment_route');

function cinode_recruitment_resolve_candidate_routing($config, $selected_pipeline_id)
{
	$pipeline_id       = intval($config['pipelineId'] ?? 0);
	$pipeline_stage_id = intval($config['pipelineStageId'] ?? 0);
	$selected_pipeline = intval($selected_pipeline_id);
	if ($selected_pipeline > 0 && !empty($config['pipelines']) && is_array($config['pipelines'])) {
		foreach ($config['pipelines'] as $pipeline) {
			if (intval($pipeline['id'] ?? 0) === $selected_pipeline) {
				$pipeline_id       = $pipeline_id ?: $selected_pipeline;
				$pipeline_stage_id = $pipeline_stage_id ?: intval($pipeline['stageId'] ?? 0);
				break;
			}
		}
	}

	return array(
		'pipelineId'           => $pipeline_id,
		'pipelineStageId'      => $pipeline_stage_id,
		'recruitmentManagerId' => intval($config['recruitmentManagerId'] ?? 0),
		'teamId'               => intval($config['teamId'] ?? 0),
		'recruitmentSourceId'  => intval($config['recruitmentSourceId'] ?? 0),
		'campaignCode'         => sanitize_text_field((string) ($config['campaignCode'] ?? '')),
	);
}

/**
 * The groups a subcontractor joins: the configured auto-join groups, plus the
 * applicant's own choice when the form shows the selector. A choice outside
 * the configured list is dropped; an empty list means the form shows every group.
 */
function cinode_recruitment_resolve_group_ids($config, $submitted)
{
	$chosen = array();

	if (!empty($config['groupSelect'])) {
		$chosen  = cinode_recruitment_parse_ids($submitted);
		$allowed = cinode_recruitment_parse_ids($config['groupIds'] ?? array());
		if (!empty($allowed)) {
			$chosen = array_intersect($chosen, $allowed);
		}
		if (empty($config['groupMultiple'])) {
			$chosen = array_slice($chosen, 0, 1);
		}
	}

	return array_values(array_unique(array_merge($chosen, cinode_recruitment_parse_ids($config['autoGroupIds'] ?? array()))));
}

/** Positive integer IDs from an array or a comma-separated string. */
function cinode_recruitment_parse_ids($ids)
{
	if (!is_array($ids)) {
		$ids = explode(',', (string) $ids);
	}

	return array_values(array_filter(array_map('intval', array_filter($ids, 'is_scalar')), function ($id) {
		return $id > 0;
	}));
}

function cinode_recruitment_create_candidate($applicant, $companyId, $token, $file = null, $parse_cv = false)
{
	$url = "https://api.cinode.app/v0.1/companies/" . $companyId . "/candidates";

	$body = array(
		'firstName'   => $applicant['firstName'],
		'lastName'    => $applicant['lastName'],
		'description' => $applicant['description'],
		'email'       => $applicant['email'],
		'phone'       => $applicant['phone'],
		'linkedInUrl' => $applicant['linkedInUrl'],
		'state'       => 0,
		'currencyId'  => $applicant['currencyId'],
	);

	// Only include optional fields when actually set; sending 0 causes the
	// Cinode API to reject the request.
	foreach (array('pipelineId', 'pipelineStageId', 'recruitmentManagerId', 'teamId', 'companyAddressId', 'recruitmentSourceId', 'availableFromDate', 'campaignCode') as $key) {
		if (!empty($applicant[$key])) {
			$body[$key] = $applicant[$key];
		}
	}

	$args = array(
		'body' => wp_json_encode($body),
		'timeout' => 20,
		'headers' => array(
			'Accept' => 'application/json',
			'Content-Type' => 'application/json',
			'Authorization' => 'Bearer ' . $token,
		),
	);

	$post_result = wp_remote_post($url, $args);

	if (is_wp_error($post_result)) {
		error_log('Cinode Recruitment: candidate create failed: ' . $post_result->get_error_message());
		return cinode_recruitment_rest_response(502);
	}

	$response_code = wp_remote_retrieve_response_code($post_result);
	if ($response_code !== 201) {
		error_log('Cinode Recruitment: candidate create returned HTTP ' . $response_code);
		return cinode_recruitment_rest_response(502);
	}

	$json_response = json_decode(wp_remote_retrieve_body($post_result), true);
	$candidateId   = intval($json_response['id'] ?? 0);

	// The candidate create model has no custom field property, so set
	// the values with a separate call once the candidate exists.
	if ($candidateId > 0 && !empty($applicant['customFields'])) {
		cinode_recruitment_update_candidate_custom_fields($companyId, $token, $candidateId, $applicant['customFields']);
	}

	if ($file !== null && $candidateId > 0) {
		// Parse CV: first create a user account for the candidate, then import the CV
		if ($parse_cv) {
			$companyUserId = cinode_recruitment_create_candidate_user($applicant, $candidateId, $companyId, $token);
			if (!empty($companyUserId)) {
				cinode_recruitment_import_user_profile($file, $companyUserId, $companyId, $token);
			}
		}

		cinode_recruitment_upload_attachment($file, 'candidates/' . $candidateId, $companyId, $token);
	}

	cinode_recruitment_send_mail($applicant['email']);

	return cinode_recruitment_rest_response(201);
}

function cinode_recruitment_create_subcontractor($applicant, $companyId, $token, $options, $file = null, $parse_cv = false)
{
	$url = "https://api.cinode.app/v0.1/companies/" . $companyId . "/subcontractors";

	$language_id = cinode_recruitment_default_language_id($options);

	// Generate a secure random password; the subcontractor sets their own via the welcome email.
	$password = wp_generate_password(20, true, true);

	$body = array(
		'firstName'       => $applicant['firstName'],
		'lastName'        => $applicant['lastName'],
		'email'           => $applicant['email'],
		'phone'           => $applicant['phone'],
		'gender'          => $applicant['gender'] ?? 0,
		'languageId'      => $language_id,
		'profileLanguageId' => $language_id,
		'password'        => $password,
		'passwordConfirm' => $password,
		'currencyId'      => $applicant['currencyId'],
		'createProfile'   => true,
	);

	// The subcontractor API has no fields for a message or an available-from
	// date, so the form does not ask for them.
	if (!empty($applicant['linkedInUrl'])) {
		$body['linkedIn'] = $applicant['linkedInUrl'];
	}
	if (!empty($applicant['companyAddressId'])) {
		$body['companyAddressId'] = $applicant['companyAddressId'];
	}
	if (!empty($applicant['customFields'])) {
		$body['customFieldValues'] = $applicant['customFields'];
	}

	$headers = array(
		'Accept'        => 'application/json',
		'Content-Type'  => 'application/json',
		'Authorization' => 'Bearer ' . $token,
	);

	$post_result = wp_remote_post($url, array(
		'body'    => wp_json_encode($body),
		'timeout' => 20,
		'headers' => $headers,
	));

	if (is_wp_error($post_result)) {
		error_log('Cinode Recruitment: subcontractor create failed: ' . $post_result->get_error_message());
		return cinode_recruitment_rest_response(502);
	}

	$response_code = wp_remote_retrieve_response_code($post_result);
	if ($response_code !== 201) {
		error_log('Cinode Recruitment: subcontractor create returned HTTP ' . $response_code);
		return cinode_recruitment_rest_response(502);
	}

	$json_response = json_decode(wp_remote_retrieve_body($post_result), true);
	// id = subcontractor entity ID (used for URL paths like /attachments, /send-welcome-email)
	// companyUserId = user account ID (used for /users/{id}/profile/import and group membership)
	$subcontractorId = intval($json_response['id'] ?? 0);
	$companyUserId   = cinode_recruitment_get_company_user_id($json_response);

	if (!empty($companyUserId)) {
		foreach ($applicant['groupIds'] ?? array() as $group_id) {
			cinode_recruitment_add_to_subcontractor_group($companyId, $token, $companyUserId, $group_id);
		}

		if ($file !== null && $parse_cv) {
			cinode_recruitment_import_user_profile($file, $companyUserId, $companyId, $token);
		}
	}

	if ($subcontractorId > 0) {
		if ($file !== null) {
			cinode_recruitment_upload_attachment($file, 'subcontractors/' . $subcontractorId, $companyId, $token);
		}

		// Send welcome email so the subcontractor can set their own password
		wp_remote_post($url . '/' . $subcontractorId . '/send-welcome-email', array('timeout' => 20, 'headers' => $headers));
	}

	// Send confirmation email to applicant
	cinode_recruitment_send_mail($applicant['email']);

	return cinode_recruitment_rest_response(201);
}

/** Language for new Cinode accounts: the admin's choice, or Swedish (714). */
function cinode_recruitment_default_language_id($options)
{
	$language_id = intval($options['option_subcontractor_default_language_id'] ?? 0);

	return $language_id > 0 ? $language_id : 714;
}

function cinode_recruitment_rest_response($status, $extra = array())
{
	return new WP_REST_Response(array('success' => $status === 201) + $extra, $status);
}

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
		'timeout' => 20,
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

function cinode_recruitment_is_rate_limited()
{
	$limit  = (int) apply_filters('cinode_recruitment_rate_limit', 5);
	$window = (int) apply_filters('cinode_recruitment_rate_limit_window', 10 * MINUTE_IN_SECONDS);

	if ($limit < 1 || $window < 1) {
		return false;
	}

	// REMOTE_ADDR on purpose: forwarded headers can be spoofed by the client.
	$ip    = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
	$key   = 'cinode_recruitment_rl_' . md5($ip);
	$count = (int) get_transient($key);

	if ($count >= $limit) {
		return true;
	}

	set_transient($key, $count + 1, $window);
	return false;
}

function cinode_recruitment_captcha_enabled()
{
	if (!function_exists('c4wp_verify_captcha') || !class_exists('C4WP\C4WP_Functions')) {
		return false;
	}

	return trim((string) \C4WP\C4WP_Functions::c4wp_get_secret_key()) !== '';
}

function cinode_recruitment_verify_captcha($request)
{
	if (!cinode_recruitment_captcha_enabled()) {
		return true;
	}

	$token = sanitize_text_field((string) $request['captchaResponse']);

	// CAPTCHA 4WP accepts a missing token by default, so it has to be required here.
	if ($token === '') {
		return false;
	}

	return (bool) c4wp_verify_captcha($token);
}

function cinode_recruitment_render_captcha()
{
	if (class_exists('C4WP\C4WP_Functions') && method_exists('C4WP\C4WP_Functions', 'c4wp_captcha_form_field')) {
		\C4WP\C4WP_Functions::c4wp_captcha_form_field(true);
		return;
	}

	do_action('c4wp_captcha_form_field');
}

function cinode_recruitment_sign_form_config(array $config)
{
	$payload = base64_encode(wp_json_encode($config));
	return $payload . '.' . cinode_recruitment_form_config_signature($payload);
}

function cinode_recruitment_form_config_signature($payload)
{
	return hash_hmac('sha256', 'cinode-recruitment-form|' . $payload, wp_salt('auth'));
}

function cinode_recruitment_read_form_config($token)
{
	if (!is_string($token) || substr_count($token, '.') !== 1) {
		return null;
	}

	list($payload, $signature) = explode('.', $token);

	if (!hash_equals(cinode_recruitment_form_config_signature($payload), $signature)) {
		return null;
	}

	$config = json_decode((string) base64_decode($payload, true), true);

	return is_array($config) ? $config : null;
}

function cinode_recruitment_allowed_file_types()
{
	return apply_filters('cinode_recruitment_allowed_file_types', array(
		'pdf' => 'application/pdf',
		'doc' => 'application/msword',
		'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		'odt' => 'application/vnd.oasis.opendocument.text',
		'rtf' => 'application/rtf',
	));
}

function cinode_recruitment_max_file_size()
{
	return (int) apply_filters('cinode_recruitment_max_file_size', min(10 * MB_IN_BYTES, wp_max_upload_size()));
}

/**
 * Returns null when no file was sent, the validated file on success, or a WP_Error
 * whose data is the HTTP status to respond with.
 */
function cinode_recruitment_get_validated_file($request)
{
	$files = $request->get_file_params();

	if (empty($files)) {
		return null;
	}

	$file = $files['files'] ?? null;

	if (!is_array($file) || is_array($file['name'] ?? null) || count($files) !== 1) {
		return new WP_Error('cinode_invalid_file', 'Invalid upload.', 400);
	}

	$error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);

	if ($error === UPLOAD_ERR_NO_FILE) {
		return null;
	}

	if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
		return new WP_Error('cinode_file_too_large', 'File too large.', 413);
	}

	if ($error !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
		return new WP_Error('cinode_invalid_file', 'Invalid upload.', 400);
	}

	$size = (int) filesize($file['tmp_name']);

	if ($size < 1) {
		return new WP_Error('cinode_invalid_file', 'Empty file.', 400);
	}

	if ($size > cinode_recruitment_max_file_size()) {
		return new WP_Error('cinode_file_too_large', 'File too large.', 413);
	}

	// Checks both the extension and the actual file content against the allowlist.
	$check = wp_check_filetype_and_ext($file['tmp_name'], (string) $file['name'], cinode_recruitment_allowed_file_types());

	if (empty($check['ext']) || empty($check['type'])) {
		return new WP_Error('cinode_invalid_file_type', 'File type not allowed.', 415);
	}

	$filename = cinode_recruitment_safe_filename((string) $file['name'], $check['ext']);

	return array(
		'tmp_name' => $file['tmp_name'],
		'name' => $filename,
		'type' => $check['type'],
	);
}

function cinode_recruitment_safe_filename($original, $ext)
{
	$name = sanitize_file_name(pathinfo($original, PATHINFO_FILENAME));
	$name = preg_replace('/[^A-Za-z0-9._ -]/', '', $name);
	$name = trim(substr($name, 0, 100), ' .');

	if ($name === '') {
		$name = 'cv';
	}

	return $name . '.' . $ext;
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

function cinode_recruitment_create_candidate_user($applicant, $candidateId, $companyId, $token)
{
	$url = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/candidates/' . intval($candidateId) . '/user';

	$password = wp_generate_password(20, true, true);

	$language_id = cinode_recruitment_default_language_id(get_option('cinode_recruitment_options'));

	$body = array(
		'firstName'         => $applicant['firstName'],
		'lastName'          => $applicant['lastName'],
		'email'             => $applicant['email'],
		'password'          => $password,
		'confirmPassword'   => $password,
		'languageId'        => $language_id,
		'createProfile'     => true,
	);

	$args = array(
		'body'    => wp_json_encode($body),
		'timeout' => 20,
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

/**
 * Attach the validated file to a candidate or subcontractor.
 *
 * @param string $owner_path 'candidates/{id}' or 'subcontractors/{id}'.
 */
function cinode_recruitment_upload_attachment($file, $owner_path, $companyId, $token)
{
	// Read directly from PHP's temporary upload; the file is never written to wp-content/uploads.
	$file_data = file_get_contents($file['tmp_name']);

	if ($file_data === false) {
		error_log('Cinode Recruitment: could not read uploaded file');
		return null;
	}

	$url = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/' . $owner_path . '/attachments';

	$result = cinode_recruitment_multipart_post($url, $token, array(
		array('name' => 'files', 'filename' => $file['name'], 'type' => $file['type'], 'data' => $file_data),
		array('name' => 'title', 'data' => $file['name']),
	), 30);

	if (is_wp_error($result)) {
		error_log('Cinode Recruitment: attachment upload failed: ' . $result->get_error_message());
	} elseif (wp_remote_retrieve_response_code($result) >= 300) {
		error_log('Cinode Recruitment: attachment upload returned HTTP ' . wp_remote_retrieve_response_code($result));
	}

	return $result;
}

function cinode_recruitment_import_user_profile($file, $companyUserId, $companyId, $token)
{
	$file_data = file_get_contents($file['tmp_name']);
	if ($file_data === false) {
		error_log('Cinode Recruitment: could not read uploaded file');
		return null;
	}

	$url = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/users/' . $companyUserId . '/profile/import';

	$result = cinode_recruitment_multipart_post($url, $token, array(
		array('name' => 'File', 'filename' => $file['name'], 'type' => $file['type'], 'data' => $file_data),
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

function cinode_recruitment_add_to_subcontractor_group($companyId, $token, $companyUserId, $groupId)
{
	$url  = 'https://api.cinode.app/v0.1/companies/' . $companyId . '/subcontractors/groups/' . intval($groupId) . '/members';
	$body = wp_json_encode(array('companyUserSubcontractorId' => intval($companyUserId)));

	$args = array(
		'body'    => $body,
		'timeout' => 20,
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
	return 'cinode' . bin2hex(random_bytes(24));
}


add_action('admin_menu', 'cinode_recruitment_create_menu');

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

	if (wp_remote_retrieve_response_code($get_result) !== 200) {
		return;
	}

	$json_response = json_decode(wp_remote_retrieve_body($get_result), true);
	$addresses = isset($json_response['addresses']) && is_array($json_response['addresses']) ? $json_response['addresses'] : array();

	if (count($addresses) > 0) {
		?>
			<label for="companyAddressId"><?php echo esc_html($location_label); ?></label><br>

			<select name="companyAddressId" id="companyAddressId">
				<?php foreach ($addresses as $address) : ?>
					<option value="<?php echo intval($address['id'] ?? 0); ?>"><?php echo esc_html($address['city'] ?? ''); ?></option>
				<?php endforeach; ?>
			</select>
			<br>
		<?php
	}
}

/**
 * Parses multiplepipelines="id:Label,id:Label" and multiplepipeline_stageid="stage,stage".
 */
function cinode_recruitment_parse_pipelines($pipelines_string, $stageIds)
{
	$pipelines = array();

	if ((string) $pipelines_string === '') {
		return $pipelines;
	}

	$stages = explode(',', (string) $stageIds);

	foreach (explode(',', (string) $pipelines_string) as $i => $pair) {
		$parts = explode(':', $pair, 2);
		$pipelines[] = array(
			'id' => intval($parts[0]),
			'stageId' => intval($stages[$i] ?? 0),
			'label' => trim($parts[1] ?? ''),
		);
	}

	return $pipelines;
}

function cinode_recruitment_multiplepipelines($multiplepipelines_label, $pipelines)
{
	echo '<label for="selectedPipelineId">' . esc_html($multiplepipelines_label) . '</label>';
	echo '<br><select id="selectedPipelineId" name="selectedPipelineId">';
	echo '<option value="">Select</option>';

	foreach ($pipelines as $pipeline) {
		echo '<option value="' . intval($pipeline['id']) . '">' . esc_html($pipeline['label']) . '</option>';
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
		'invalidfile_msg' => 'Please attach a PDF, Word or OpenDocument file (max %s MB).',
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

	// Subcontractors cannot be placed into pipelines; only candidates can.
	$pipelines = $is_subcontractor ? array() : cinode_recruitment_parse_pipelines($args['multiplepipelines'], $args['multiplepipeline_stageid']);

	// The API has no available-from date for subcontractors.
	$show_available_from = !$is_subcontractor && $args['availablefrom_label'] !== '';

	// These values are signed so the REST endpoint can trust them without
	// taking the recipient type, groups or other IDs from the visitor.
	$form_config = cinode_recruitment_sign_form_config(array(
		'recipientType' => $is_subcontractor ? 'subcontractor' : 'candidate',
		'pipelineId' => $effective_pipeline_id,
		'pipelineStageId' => $effective_pipeline_stage_id,
		'recruitmentManagerId' => intval($args['recruitmentmanagerid']),
		'teamId' => intval($args['teamid']),
		'companyAddressId' => intval($args['companyaddressid']),
		'recruitmentSourceId' => intval($args['recruitmentsourceid']),
		'campaignCode' => sanitize_text_field($args['campaigncode']),
		'currencyId' => intval($args['currencyid']),
		'pipelines' => array_map(function ($pipeline) {
			return array('id' => $pipeline['id'], 'stageId' => $pipeline['stageId']);
		}, $pipelines),
		'locationSelect' => $args['location_label'] !== '',
		'availableFrom' => $show_available_from,
		'cvRequired' => $cv_required,
		'parseCv' => $parse_cv,
		'groupSelect' => $is_subcontractor && $show_subcontractor_groups,
		'groupMultiple' => $subcontractor_group_sel === 'multiple',
		'groupIds' => cinode_recruitment_parse_ids($subcontractor_group_ids),
		'autoGroupIds' => $is_subcontractor ? cinode_recruitment_parse_ids($auto_group_ids) : array(),
	));

	$max_file_size_mb = round(cinode_recruitment_max_file_size() / MB_IN_BYTES, 1);
	$accept = implode(',', array_map(function ($ext) {
		return '.' . $ext;
	}, array_keys(cinode_recruitment_allowed_file_types())));

	ob_start();
	?>

	<div class="wrap">

		<h2><?php echo esc_html($args['formtitle']); ?></h2>
		<div role="form" class="cinode-form"
			data-recipient-type="<?php echo $is_subcontractor ? 'subcontractor' : 'candidate'; ?>"
			data-cv-required="<?php echo $cv_required ? 'true' : 'false'; ?>"
			lang="en-US" dir="ltr">
			<form action="#" method="post" id="cinode-form-<?php echo esc_attr($uid); ?>" enctype="multipart/form-data" data-cinode-config="<?php echo esc_attr($form_config); ?>">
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
					<?php if (!$is_subcontractor) : // The API has no message field for subcontractors. ?>
					<label><?php echo esc_html($args['message_label']); ?> <br>
						<textarea class="autosize" cols="20" id="description-input-<?php echo esc_attr($uid); ?>" name="Description" size="100%" rows="2" style="overflow-wrap: break-word; resize: vertical; height: 150px;"></textarea>
					</label><br>
					<?php endif; ?>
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

					if ($show_available_from) {
						cinode_recruitment_availableFrom($args['availablefrom_label']);
					}

					if (!empty($pipelines)) {
						cinode_recruitment_multiplepipelines($args['multiplepipelines_label'], $pipelines);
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
						<input id="file-upload-<?php echo esc_attr($uid); ?>" class="file-upload" type="file" accept="<?php echo esc_attr($accept); ?>" data-max-size="<?php echo intval(cinode_recruitment_max_file_size()); ?>" />
						<label class="file-name"></label>
						<span role="alert" id="file-invalid-<?php echo esc_attr($uid); ?>" class="alert-required cinode-file-invalid" style="display:none"><?php echo esc_html(str_replace('%s', (string) $max_file_size_mb, $args['invalidfile_msg'])); ?></span>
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
					<input type="hidden" name="g-recaptcha-response" value="" id="g-recaptcha-response">
					<?php cinode_recruitment_render_captcha(); ?>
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

<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Tests for Cinode custom fields in the recruitment form: which fields are
 * shown, how they render, and how submitted values are validated and sent.
 */
class CustomFieldsTest extends TestCase
{
    /** @var list<array{url: string, args: array}> */
    private array $httpLog = [];

    private const DEFINITIONS_URL = 'https://api.cinode.app/v0.1/companies/42/custom-field-definitions/search';

    protected function setUp(): void
    {
        $this->httpLog = [];
        $GLOBALS['__wp_options'] = [
            'cinode_recruitment_options' => [
                'option_companyId' => '42',
                'option_apiKey'    => 'test-token',
                'option_subcontractor_default_language_id' => '714',
                'option_candidate_custom_fields'     => ['shoeSize', 'seniority', 'skills', 'notes'],
                'option_subcontractor_custom_fields' => ['vatNumber'],
            ],
            'cinode_recruitment_options_sendmail' => [
                'option_subject' => 'Application received',
                'option_message' => 'Thank you.',
            ],
        ];
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_mail_log']   = [];
        unset($GLOBALS['__wp_locale']);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__pre_http_request'], $GLOBALS['__wp_locale']);
    }

    /* ------------------------------------------------------------------
     * Fixtures
     * ----------------------------------------------------------------*/

    private function candidateDefinitions(): array
    {
        return [
            [
                'fieldName'   => 'shoeSize',
                'displayName' => ['en' => 'Shoe size', 'sv' => 'Skostorlek'],
                'fieldType'   => 2,
                'config'      => ['fieldType' => 2, 'isRequired' => true, 'decimals' => 0, 'min' => 30, 'max' => 50],
                'isActive'    => true,
            ],
            [
                'fieldName'   => 'seniority',
                'displayName' => ['en' => 'Seniority'],
                'fieldType'   => 3,
                'config'      => [
                    'fieldType' => 3,
                    'isRequired' => false,
                    'isMultiSelect' => false,
                    'options' => [
                        ['id' => 'jr', 'label' => ['en' => 'Junior'], 'isActive' => true],
                        ['id' => 'sr', 'label' => ['en' => 'Senior'], 'isActive' => true],
                        ['id' => 'old', 'label' => ['en' => 'Retired option'], 'isActive' => false],
                    ],
                ],
                'isActive'    => true,
            ],
            [
                'fieldName'   => 'skills',
                'displayName' => ['en' => 'Skills'],
                'fieldType'   => 3,
                'config'      => [
                    'fieldType' => 3,
                    'isRequired' => true,
                    'isMultiSelect' => true,
                    'options' => [
                        ['id' => 'php', 'label' => ['en' => 'PHP'], 'isActive' => true],
                        ['id' => 'js',  'label' => ['en' => 'JavaScript'], 'isActive' => true],
                    ],
                ],
                'isActive'    => true,
            ],
            [
                'fieldName'   => 'notes',
                'displayName' => ['en' => 'Notes'],
                'fieldType'   => 1,
                'config'      => ['fieldType' => 1, 'isRequired' => false, 'multiline' => true, 'maxLength' => 10],
                'isActive'    => true,
            ],
            // Required in Cinode but not selected by the admin: never shown, never enforced.
            [
                'fieldName'   => 'internalScore',
                'displayName' => ['en' => 'Internal score'],
                'fieldType'   => 2,
                'config'      => ['fieldType' => 2, 'isRequired' => true],
                'isActive'    => true,
            ],
        ];
    }

    private function subcontractorDefinitions(): array
    {
        return [
            [
                'fieldName'   => 'vatNumber',
                'displayName' => ['en' => 'VAT number'],
                'fieldType'   => 1,
                'config'      => ['fieldType' => 1, 'isRequired' => true],
                'isActive'    => true,
            ],
        ];
    }

    /**
     * Fake Cinode: definition searches return the fixtures; everything else
     * returns the given status and body.
     */
    private function fakeCinode(int $status = 201, array $body = ['id' => 5, 'companyUserId' => 77]): void
    {
        $log  = &$this->httpLog;
        $defs = [5 => $this->candidateDefinitions(), 3 => $this->subcontractorDefinitions()];
        $GLOBALS['__pre_http_request'] = function (string $url, array $args) use ($status, $body, $defs, &$log) {
            $log[] = ['url' => $url, 'args' => $args];
            if ($url === self::DEFINITIONS_URL) {
                $entity = json_decode($args['body'], true)['entityType'] ?? 0;
                return ['response' => ['code' => 200], 'body' => json_encode($defs[$entity] ?? [])];
            }
            return ['response' => ['code' => $status], 'body' => json_encode($body)];
        };
    }

    private function requestsTo(string $suffix): array
    {
        return array_values(array_filter($this->httpLog, fn ($r) => str_ends_with($r['url'], $suffix)));
    }

    private function makePostData(array $overrides = [], string $recipientType = 'candidate'): FakeWPRestRequest
    {
        return new FakeWPRestRequest(array_merge([
            'firstName'   => 'Jane',
            'lastName'    => 'Doe',
            'email'       => 'jane@example.com',
            'phone'       => '',
            'description' => '',
            'linkedInUrl' => '',
            'formConfig'  => cinode_recruitment_sign_form_config(['recipientType' => $recipientType, 'currencyId' => 1]),
        ], $overrides));
    }

    /* ------------------------------------------------------------------
     * Definitions and selection
     * ----------------------------------------------------------------*/

    #[Test]
    public function definitions_are_searched_by_entity_type_and_cached(): void
    {
        $this->fakeCinode();

        cinode_recruitment_fetch_custom_field_definitions(5);
        cinode_recruitment_fetch_custom_field_definitions(5);
        cinode_recruitment_fetch_custom_field_definitions(3);

        $this->assertCount(2, $this->httpLog);
        $this->assertSame(self::DEFINITIONS_URL, $this->httpLog[0]['url']);
        $this->assertSame(['entityType' => 5], json_decode($this->httpLog[0]['args']['body'], true));
        $this->assertSame(['entityType' => 3], json_decode($this->httpLog[1]['args']['body'], true));
    }

    #[Test]
    public function definitions_fetch_returns_empty_when_module_is_missing(): void
    {
        $GLOBALS['__pre_http_request'] = fn () => ['response' => ['code' => 403], 'body' => '{}'];

        $this->assertSame([], cinode_recruitment_fetch_custom_field_definitions(5));
        $this->assertSame([], array_filter(
            $GLOBALS['__wp_transients'],
            fn ($key) => !str_starts_with($key, 'cinode_cf_defs_fail_'),
            ARRAY_FILTER_USE_KEY
        ), 'a failed fetch must not be cached as definitions');
    }

    #[Test]
    public function failed_fetch_is_remembered_so_cinode_is_not_called_on_every_request(): void
    {
        $calls = 0;
        $GLOBALS['__pre_http_request'] = function () use (&$calls) {
            $calls++;
            return ['response' => ['code' => 403], 'body' => 'module missing'];
        };

        cinode_recruitment_fetch_custom_field_definitions(5);
        cinode_recruitment_fetch_custom_field_definitions(5);
        cinode_recruitment_fetch_custom_field_definitions(5);

        $this->assertSame(1, $calls);
        $this->assertStringContainsString('HTTP 403', cinode_recruitment_custom_field_definitions_error(5));
    }

    #[Test]
    public function last_good_definitions_are_used_when_cinode_fails(): void
    {
        $this->fakeCinode();
        $this->assertCount(5, cinode_recruitment_fetch_custom_field_definitions(5));

        // The 5-minute cache expires and Cinode is down.
        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__pre_http_request'] = fn () => new WP_Error('http_request_failed', 'timeout');

        $names = array_column(cinode_recruitment_fetch_custom_field_definitions(5), 'fieldName');

        $this->assertContains('shoeSize', $names);
        $this->assertStringContainsString('timeout', cinode_recruitment_custom_field_definitions_error(5));
    }

    #[Test]
    public function last_good_definitions_are_not_used_for_another_company(): void
    {
        $this->fakeCinode();
        cinode_recruitment_fetch_custom_field_definitions(5);

        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_options']['cinode_recruitment_options']['option_companyId'] = '43';
        $GLOBALS['__pre_http_request'] = fn () => new WP_Error('http_request_failed', 'timeout');

        $this->assertSame([], cinode_recruitment_fetch_custom_field_definitions(5));
    }

    #[Test]
    public function required_fields_are_still_enforced_when_cinode_fails_after_a_good_load(): void
    {
        $this->fakeCinode();
        cinode_recruitment_fetch_custom_field_definitions(5);

        $GLOBALS['__wp_transients'] = [];
        $log = &$this->httpLog;
        $GLOBALS['__pre_http_request'] = function (string $url, array $args) use (&$log) {
            $log[] = ['url' => $url, 'args' => $args];
            if ($url === self::DEFINITIONS_URL) {
                return new WP_Error('http_request_failed', 'timeout');
            }
            return ['response' => ['code' => 201], 'body' => json_encode(['id' => 5])];
        };

        $response = cinodeRecruitmentPost($this->makePostData(['customFields' => json_encode(['notes' => 'hi'])]));

        $this->assertSame(400, $response->status);
        $this->assertCount(0, $this->requestsTo('/companies/42/candidates'));
    }

    #[Test]
    public function only_selected_active_writable_fields_are_used_in_admin_order(): void
    {
        $GLOBALS['__wp_options']['cinode_recruitment_options']['option_candidate_custom_fields'] = ['notes', 'shoeSize', 'deletedField'];
        $this->fakeCinode();

        $names = array_column(cinode_recruitment_selected_custom_field_definitions('candidate'), 'fieldName');

        $this->assertSame(['notes', 'shoeSize'], $names);
    }

    #[Test]
    public function no_api_call_when_no_fields_are_selected(): void
    {
        $GLOBALS['__wp_options']['cinode_recruitment_options']['option_candidate_custom_fields'] = [];
        $this->fakeCinode();

        $this->assertSame([], cinode_recruitment_selected_custom_field_definitions('candidate'));
        $this->assertCount(0, $this->httpLog);
    }

    #[Test]
    public function read_only_hidden_and_inactive_fields_are_not_fillable(): void
    {
        $base = ['fieldName' => 'f', 'fieldType' => 1, 'isActive' => true, 'config' => []];

        $this->assertTrue(cinode_recruitment_custom_field_is_fillable($base));
        $this->assertTrue(cinode_recruitment_custom_field_is_fillable(array_merge($base, ['config' => ['fieldAccess' => 0]])));
        $this->assertFalse(cinode_recruitment_custom_field_is_fillable(array_merge($base, ['config' => ['fieldAccess' => 1]])));
        $this->assertFalse(cinode_recruitment_custom_field_is_fillable(array_merge($base, ['config' => ['fieldAccess' => 2]])));
        $this->assertFalse(cinode_recruitment_custom_field_is_fillable(array_merge($base, ['isActive' => false])));
        $this->assertFalse(cinode_recruitment_custom_field_is_fillable(array_merge($base, ['fieldType' => 9])));
    }

    #[Test]
    public function field_names_are_kept_exactly_as_cinode_has_them(): void
    {
        $this->assertSame(
            ['shoeSize', 'a  b', 'x<y', 'p%20q', ' VAT '],
            cinode_recruitment_sanitize_custom_field_names(['shoeSize', 'a  b', 'x<y', '', 'p%20q', 'shoeSize', ' VAT ', ['nested'], 7])
        );
        $this->assertSame([], cinode_recruitment_sanitize_custom_field_names('a,b'));
    }

    #[Test]
    public function field_name_with_special_characters_is_still_shown(): void
    {
        $GLOBALS['__wp_options']['cinode_recruitment_options']['option_candidate_custom_fields'] = ['a  b<c'];
        $defs = [['fieldName' => 'a  b<c', 'displayName' => ['en' => 'Odd'], 'fieldType' => 1, 'config' => [], 'isActive' => true]];
        $GLOBALS['__pre_http_request'] = fn () => ['response' => ['code' => 200], 'body' => json_encode($defs)];

        $this->assertSame(['a  b<c'], array_column(cinode_recruitment_selected_custom_field_definitions('candidate'), 'fieldName'));
    }

    #[Test]
    public function saved_selection_keeps_only_fields_that_exist_in_cinode(): void
    {
        $this->fakeCinode();

        $this->assertSame(
            ['notes', 'shoeSize'],
            cinode_recruitment_filter_custom_field_selection('candidate', ['notes', 'gone', 'shoeSize'])
        );
    }

    #[Test]
    public function saved_selection_is_kept_when_cinode_cannot_be_reached(): void
    {
        $GLOBALS['__pre_http_request'] = fn () => new WP_Error('http_request_failed', 'timeout');

        $this->assertSame(['notes', 'gone'], cinode_recruitment_filter_custom_field_selection('candidate', ['notes', 'gone']));
    }

    #[Test]
    public function subcontractor_form_adds_fields_cinode_requires_once_any_field_is_shown(): void
    {
        $GLOBALS['__wp_options']['cinode_recruitment_options']['option_subcontractor_custom_fields'] = ['website'];
        $defs = [
            ['fieldName' => 'website', 'fieldType' => 1, 'config' => [], 'isActive' => true],
            ['fieldName' => 'vatNumber', 'fieldType' => 1, 'config' => ['isRequired' => true], 'isActive' => true],
            ['fieldName' => 'locked', 'fieldType' => 1, 'config' => ['isRequired' => true, 'fieldAccess' => 1], 'isActive' => true],
        ];
        $GLOBALS['__pre_http_request'] = fn () => ['response' => ['code' => 200], 'body' => json_encode($defs)];

        $this->assertSame(['website', 'vatNumber'], array_column(cinode_recruitment_selected_custom_field_definitions('subcontractor'), 'fieldName'));
        $this->assertTrue(cinode_recruitment_custom_field_added_by_cinode('subcontractor', $defs[1], ['website']));
        $this->assertFalse(cinode_recruitment_custom_field_added_by_cinode('subcontractor', $defs[1], []));
        $this->assertFalse(cinode_recruitment_custom_field_added_by_cinode('candidate', $defs[1], ['website']));
    }

    #[Test]
    public function subcontractor_form_without_selected_fields_shows_none(): void
    {
        $GLOBALS['__wp_options']['cinode_recruitment_options']['option_subcontractor_custom_fields'] = [];
        $this->fakeCinode();

        $this->assertSame([], cinode_recruitment_selected_custom_field_definitions('subcontractor'));
        $this->assertCount(0, $this->httpLog);
    }

    #[Test]
    public function candidate_form_does_not_add_unselected_required_fields(): void
    {
        $this->fakeCinode();

        $this->assertNotContains('internalScore', array_column(cinode_recruitment_selected_custom_field_definitions('candidate'), 'fieldName'));
        $this->assertSame(['internalScore'], cinode_recruitment_required_custom_fields_not_shown('candidate', ['shoeSize', 'seniority', 'skills', 'notes']));
    }

    /* ------------------------------------------------------------------
     * Rendering
     * ----------------------------------------------------------------*/

    private function render(array $definitions): string
    {
        ob_start();
        cinode_recruitment_render_custom_fields($definitions, 1, 'Required field.');
        return (string) ob_get_clean();
    }

    #[Test]
    public function required_field_renders_with_marker_and_alert(): void
    {
        $html = $this->render([$this->candidateDefinitions()[0]]);

        $this->assertStringContainsString('Shoe size *', $html);
        $this->assertStringContainsString('data-required="true"', $html);
        $this->assertStringContainsString('cinode-custom-field-required', $html);
        $this->assertStringContainsString('type="number"', $html);
        $this->assertStringContainsString('min="30"', $html);
        $this->assertStringContainsString('max="50"', $html);
        $this->assertStringContainsString('step="1"', $html);
    }

    #[Test]
    public function optional_field_renders_without_marker(): void
    {
        $html = $this->render([$this->candidateDefinitions()[3]]);

        $this->assertStringContainsString('Notes</label>', $html);
        $this->assertStringContainsString('data-required="false"', $html);
        $this->assertStringNotContainsString('cinode-custom-field-required', $html);
        $this->assertStringContainsString('<textarea', $html);
        $this->assertStringContainsString('maxlength="10"', $html);
    }

    #[Test]
    public function dropdown_renders_only_active_options_and_multi_select(): void
    {
        $single = $this->render([$this->candidateDefinitions()[1]]);
        $this->assertStringContainsString('value="jr"', $single);
        $this->assertStringNotContainsString('value="old"', $single);
        $this->assertStringNotContainsString('multiple', $single);

        $multi = $this->render([$this->candidateDefinitions()[2]]);
        $this->assertStringContainsString('multiple="multiple"', $multi);
    }

    #[Test]
    public function label_follows_site_language(): void
    {
        $GLOBALS['__wp_locale'] = 'sv_SE';
        $this->assertSame('Skostorlek', cinode_recruitment_custom_field_label($this->candidateDefinitions()[0]));

        $GLOBALS['__wp_locale'] = 'de_DE';
        $this->assertSame('Shoe size', cinode_recruitment_custom_field_label($this->candidateDefinitions()[0]));
    }

    #[Test]
    public function field_names_and_labels_are_escaped(): void
    {
        $html = $this->render([[
            'fieldName'   => 'x"><script>',
            'displayName' => ['en' => '<b>Bold</b>'],
            'fieldType'   => 1,
            'config'      => [],
            'isActive'    => true,
        ]]);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>', $html);
    }

    /* ------------------------------------------------------------------
     * Value collection
     * ----------------------------------------------------------------*/

    #[Test]
    public function values_are_converted_to_cinode_types(): void
    {
        $result = cinode_recruitment_collect_custom_field_values(
            json_encode(['shoeSize' => '42', 'seniority' => 'sr', 'skills' => ['php', 'js'], 'notes' => ' hi ']),
            array_slice($this->candidateDefinitions(), 0, 4)
        );

        $this->assertSame([], $result['missing']);
        $this->assertSame([], $result['invalid']);
        $this->assertSame(['shoeSize' => 42, 'seniority' => ['sr'], 'skills' => ['php', 'js'], 'notes' => 'hi'], $result['values']);
    }

    #[Test]
    public function missing_required_fields_are_reported(): void
    {
        $result = cinode_recruitment_collect_custom_field_values(
            json_encode(['skills' => []]),
            array_slice($this->candidateDefinitions(), 0, 4)
        );

        $this->assertSame(['shoeSize', 'skills'], $result['missing']);
        $this->assertSame([], $result['values']);
    }

    #[Test]
    public function invalid_values_are_reported(): void
    {
        $defs = array_slice($this->candidateDefinitions(), 0, 4);

        $cases = [
            'number below min'          => ['shoeSize' => '12', 'skills' => ['php']],
            'not a number'              => ['shoeSize' => 'big', 'skills' => ['php']],
            'unknown option'            => ['shoeSize' => '42', 'skills' => ['cobol']],
            'inactive option'           => ['shoeSize' => '42', 'skills' => ['php'], 'seniority' => 'old'],
            'two values in single drop' => ['shoeSize' => '42', 'skills' => ['php'], 'seniority' => ['jr', 'sr']],
            'text too long'             => ['shoeSize' => '42', 'skills' => ['php'], 'notes' => 'abcdefghijk'],
        ];

        foreach ($cases as $label => $input) {
            $result = cinode_recruitment_collect_custom_field_values(json_encode($input), $defs);
            $this->assertNotEmpty($result['invalid'], $label);
        }
    }

    #[Test]
    public function values_for_fields_not_selected_are_dropped(): void
    {
        $result = cinode_recruitment_collect_custom_field_values(
            ['shoeSize' => '42', 'skills' => ['php'], 'internalScore' => '99', 'hacker' => 'x'],
            array_slice($this->candidateDefinitions(), 0, 4)
        );

        $this->assertSame(['shoeSize', 'skills'], array_keys($result['values']));
    }

    #[Test]
    public function malformed_json_counts_as_no_values(): void
    {
        $result = cinode_recruitment_collect_custom_field_values('{not json', array_slice($this->candidateDefinitions(), 3, 1));

        $this->assertSame(['values' => [], 'missing' => [], 'invalid' => []], $result);
    }

    /* ------------------------------------------------------------------
     * Submission
     * ----------------------------------------------------------------*/

    #[Test]
    public function candidate_values_are_put_after_create(): void
    {
        $this->fakeCinode(201, ['id' => 5]);

        $response = cinodeRecruitmentPost($this->makePostData([
            'customFields' => json_encode(['shoeSize' => '42', 'skills' => ['php'], 'internalScore' => '1']),
        ]));

        $this->assertSame(201, $response->status);

        $create = $this->requestsTo('/companies/42/candidates');
        $this->assertCount(1, $create);
        $this->assertArrayNotHasKey('customFieldValues', json_decode($create[0]['args']['body'], true));

        $put = $this->requestsTo('/companies/42/candidates/5/custom-fields');
        $this->assertCount(1, $put);
        $this->assertSame('PUT', $put[0]['args']['method']);
        $this->assertSame(['shoeSize' => 42, 'skills' => ['php']], json_decode($put[0]['args']['body'], true));
    }

    #[Test]
    public function candidate_missing_required_field_returns_400_without_creating(): void
    {
        $this->fakeCinode();

        $response = cinodeRecruitmentPost($this->makePostData([
            'customFields' => json_encode(['shoeSize' => '42']), // skills is required
        ]));

        $this->assertSame(400, $response->status);
        $this->assertCount(0, $this->requestsTo('/companies/42/candidates'));
        $this->assertSame([], $GLOBALS['__wp_mail_log']);
    }

    #[Test]
    public function candidate_without_values_skips_put(): void
    {
        $GLOBALS['__wp_options']['cinode_recruitment_options']['option_candidate_custom_fields'] = ['notes'];
        $this->fakeCinode(201, ['id' => 5]);

        $response = cinodeRecruitmentPost($this->makePostData());

        $this->assertSame(201, $response->status);
        $this->assertCount(0, $this->requestsTo('/custom-fields'));
    }

    #[Test]
    public function candidate_put_failure_is_logged_and_application_still_succeeds(): void
    {
        $log = &$this->httpLog;
        $defs = $this->candidateDefinitions();
        $GLOBALS['__pre_http_request'] = function (string $url, array $args) use ($defs, &$log) {
            $log[] = ['url' => $url, 'args' => $args];
            if ($url === self::DEFINITIONS_URL) {
                return ['response' => ['code' => 200], 'body' => json_encode($defs)];
            }
            if (str_ends_with($url, '/custom-fields')) {
                return ['response' => ['code' => 400], 'body' => '{"errors":"bad"}'];
            }
            return ['response' => ['code' => 201], 'body' => json_encode(['id' => 5])];
        };

        $tmp  = tempnam(sys_get_temp_dir(), 'phpunit_log_');
        $prev = ini_set('error_log', $tmp);
        try {
            $response = cinodeRecruitmentPost($this->makePostData([
                'customFields' => json_encode(['shoeSize' => '42', 'skills' => ['js']]),
            ]));
        } finally {
            ini_set('error_log', $prev);
        }
        $logged = (string) file_get_contents($tmp);
        unlink($tmp);

        $this->assertSame(201, $response->status);
        $this->assertStringContainsString('candidate custom fields update returned HTTP 400', $logged);
    }

    #[Test]
    public function subcontractor_values_are_sent_in_create_body(): void
    {
        $this->fakeCinode(201, ['id' => 9, 'companyUserId' => 77]);

        $response = cinodeRecruitmentPost($this->makePostData([
            'customFields'   => json_encode(['vatNumber' => 'SE123', 'shoeSize' => '42']),
        ], 'subcontractor'));

        $this->assertSame(201, $response->status);

        $create = $this->requestsTo('/companies/42/subcontractors');
        $this->assertCount(1, $create);
        $body = json_decode($create[0]['args']['body'], true);
        $this->assertSame(['vatNumber' => 'SE123'], $body['customFieldValues']);
        $this->assertCount(0, $this->requestsTo('/custom-fields'));
    }

    #[Test]
    public function subcontractor_missing_required_field_returns_400(): void
    {
        $this->fakeCinode();

        $response = cinodeRecruitmentPost($this->makePostData([], 'subcontractor'));

        $this->assertSame(400, $response->status);
        $this->assertCount(0, $this->requestsTo('/companies/42/subcontractors'));
    }

    #[Test]
    public function required_fields_are_not_enforced_when_cinode_is_unreachable(): void
    {
        // Nothing can be rendered without definitions, so nothing can be required either.
        $log = &$this->httpLog;
        $GLOBALS['__pre_http_request'] = function (string $url, array $args) use (&$log) {
            $log[] = ['url' => $url, 'args' => $args];
            if ($url === self::DEFINITIONS_URL) {
                return new WP_Error('http_request_failed', 'timeout');
            }
            return ['response' => ['code' => 201], 'body' => json_encode(['id' => 5])];
        };

        $response = cinodeRecruitmentPost($this->makePostData());

        $this->assertSame(201, $response->status);
    }

    /* ------------------------------------------------------------------
     * Review fixes: Cinode's own value rules
     * ----------------------------------------------------------------*/

    private function textDefinition(array $config): array
    {
        return ['fieldName' => 'code', 'displayName' => ['en' => 'Code'], 'fieldType' => 1, 'config' => $config, 'isActive' => true];
    }

    private function numberDefinition(array $config): array
    {
        return ['fieldName' => 'num', 'displayName' => ['en' => 'Num'], 'fieldType' => 2, 'config' => $config, 'isActive' => true];
    }

    private function collect(array $definition, $value): array
    {
        return cinode_recruitment_collect_custom_field_values([$definition['fieldName'] => $value], [$definition]);
    }

    #[Test]
    public function text_must_match_cinode_pattern_as_a_whole(): void
    {
        $def = $this->textDefinition(['validationRegex' => ['pattern' => '[A-Z]{2}\d+', 'type' => 0]]);

        $this->assertSame(['code' => 'SE123'], $this->collect($def, 'SE123')['values']);
        $this->assertSame(['code'], $this->collect($def, 'se123')['invalid']);
        $this->assertSame(['code'], $this->collect($def, 'XSE123')['invalid'], 'Cinode anchors the pattern');
        $this->assertSame(['code'], $this->collect($def, 'SE123x')['invalid'], 'Cinode anchors the pattern');
    }

    #[Test]
    public function pattern_alternatives_are_anchored_as_a_group(): void
    {
        $def = $this->textDefinition(['validationRegex' => ['pattern' => 'a|b']]);

        $this->assertSame([], $this->collect($def, 'a')['invalid']);
        $this->assertSame(['code'], $this->collect($def, 'ab')['invalid']);
    }

    #[Test]
    public function pattern_with_delimiter_like_characters_works(): void
    {
        $tilde = $this->textDefinition(['validationRegex' => ['pattern' => 'a~b\~c/d\\\\~e']]);
        $this->assertSame([], $this->collect($tilde, 'a~b~c/d\\~e')['invalid']);
        $this->assertSame(['code'], $this->collect($tilde, 'nope')['invalid']);
    }

    #[Test]
    public function pattern_php_cannot_compile_is_skipped_like_cinode_does(): void
    {
        $def = $this->textDefinition(['validationRegex' => ['pattern' => '(unclosed']]);

        $this->assertSame(['code' => 'anything'], $this->collect($def, 'anything')['values']);
    }

    #[Test]
    public function pattern_is_not_applied_to_empty_optional_value(): void
    {
        $def = $this->textDefinition(['validationRegex' => ['pattern' => '\d+']]);

        $this->assertSame(['values' => [], 'missing' => [], 'invalid' => []], $this->collect($def, ''));
    }

    #[Test]
    public function text_is_limited_to_cinode_column_length(): void
    {
        $def = $this->textDefinition([]);

        $this->assertSame([], $this->collect($def, str_repeat('a', 256))['invalid']);
        $this->assertSame(['code'], $this->collect($def, str_repeat('a', 257))['invalid']);
        $this->assertSame(['code'], $this->collect($this->textDefinition(['maxLength' => 9999]), str_repeat('a', 257))['invalid']);
        $this->assertStringContainsString('maxlength="256"', $this->render([$def]));
    }

    #[Test]
    public function pattern_is_rendered_for_the_browser(): void
    {
        $html = $this->render([$this->textDefinition(['validationRegex' => ['pattern' => '[A-Z]{2}"\d+']])]);

        $this->assertStringContainsString('data-pattern="[A-Z]{2}&quot;\d+"', $html);
    }

    #[Test]
    public function numbers_that_are_not_plain_finite_decimals_are_invalid(): void
    {
        $def = $this->numberDefinition(['decimals' => 2]);

        foreach (['1e999', '1e3', 'INF', 'NAN', '0x1A', '1' . str_repeat('0', 20)] as $input) {
            $this->assertSame(['num'], $this->collect($def, $input)['invalid'], $input);
        }
        $this->assertSame(['num' => 1.5], $this->collect($def, '1,5')['values']);
        $this->assertSame(['num' => -0.25], $this->collect($def, '-.25')['values']);
    }

    #[Test]
    public function extra_decimals_are_rejected_like_cinode_does(): void
    {
        $this->assertSame(['num'], $this->collect($this->numberDefinition(['decimals' => 1]), '4.25')['invalid']);
        $this->assertSame(['num' => 4.5], $this->collect($this->numberDefinition(['decimals' => 1]), '4.50')['values']);
        $this->assertSame(['num'], $this->collect($this->numberDefinition(['decimals' => 0]), '42.5')['invalid']);
        $this->assertSame(['num' => 42], $this->collect($this->numberDefinition(['decimals' => 0]), '42.0')['values']);
        // Cinode treats a missing decimals setting as 0.
        $this->assertSame(['num'], $this->collect($this->numberDefinition([]), '1.5')['invalid']);
        $this->assertSame(['num' => 2], $this->collect($this->numberDefinition([]), '2')['values']);
        $this->assertStringContainsString('step="1"', $this->render([$this->numberDefinition([])]));
    }

    #[Test]
    public function rejected_submit_names_the_fields_and_why(): void
    {
        $this->fakeCinode();

        $response = cinodeRecruitmentPost($this->makePostData([
            'customFields' => json_encode(['shoeSize' => '12', 'notes' => 'ok']), // too small; skills missing
        ]));

        $this->assertSame(400, $response->status);
        $this->assertSame(['shoeSize' => 'invalid', 'skills' => 'missing'], $response->data['fields']);
    }

    #[Test]
    public function fields_render_label_and_invalid_message_for_the_browser(): void
    {
        ob_start();
        cinode_recruitment_render_custom_fields([$this->candidateDefinitions()[3]], 1, 'Required field.', 'Check this <value>.');
        $html = (string) ob_get_clean();

        $this->assertStringContainsString('data-label="Notes"', $html);
        $this->assertStringContainsString('cinode-custom-field-invalid', $html);
        $this->assertStringContainsString('Check this &lt;value&gt;.', $html);
    }

    /** Attributes of the settings page checkbox for a field. */
    private function pickerCheckbox(string $fieldName, array $selected): string
    {
        $this->fakeCinode();
        $options = ['option_subcontractor_custom_fields' => $selected] + $GLOBALS['__wp_options']['cinode_recruitment_options'];
        ob_start();
        cinode_recruitment_admin_render_custom_field_picker('subcontractor', 'Subcontractor form', $options, true);
        $html = ob_get_clean();
        $this->assertSame(1, preg_match('/<input[^>]*value="' . $fieldName . '"[^>]*>/', $html, $m));
        return $m[0];
    }

    #[Test]
    public function ticked_required_field_survives_the_next_save(): void
    {
        $required = array_values(array_filter($this->subcontractorDefinitions(), 'cinode_recruitment_custom_field_is_required'))[0]['fieldName'];

        $ticked = $this->pickerCheckbox($required, [$required]);
        $this->assertStringContainsString('checked', $ticked);
        $this->assertStringNotContainsString('disabled', $ticked);

        // Not ticked, but shown because another field is: locked.
        $this->assertStringContainsString('disabled', $this->pickerCheckbox($required, ['someOther']));
    }
}

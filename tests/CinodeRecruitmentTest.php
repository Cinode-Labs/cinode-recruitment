<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Tests for cinode_recruitment_create_candidate_user(),
 * cinode_recruitment_multipart_post(), and
 * cinode_recruitment_get_company_user_id().
 *
 * WordPress HTTP calls are intercepted via a global callback
 * ($GLOBALS['__pre_http_request']) that mirrors WP's own
 * pre_http_request filter pattern.
 */
class CinodeRecruitmentTest extends TestCase
{
    /** @var list<array{url: string, args: array}> */
    private array $httpLog = [];

    protected function setUp(): void
    {
        $this->httpLog = [];

        // Sensible option defaults
        $GLOBALS['__wp_options'] = [
            'cinode_recruitment_options' => [
                'option_companyId' => '42',
                'option_apiKey'    => 'test-token',
                'option_subcontractor_default_language_id' => '714',
            ],
            'cinode_recruitment_options_sendmail' => [
                'option_subject' => 'Application received',
                'option_message' => 'Thank you for your application.',
            ],
        ];

        $GLOBALS['__wp_transients'] = [];
        $GLOBALS['__wp_mail_log'] = [];
        $GLOBALS['__wp_filters'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__pre_http_request']);
    }

    /* ------------------------------------------------------------------
     * Helper: install a fake HTTP responder and log every request.
     * ----------------------------------------------------------------*/
    private function fakeHttp(int $statusCode, array $body = []): void
    {
        $log = &$this->httpLog;
        $GLOBALS['__pre_http_request'] = function (string $url, array $args) use ($statusCode, $body, &$log) {
            $log[] = ['url' => $url, 'args' => $args];
            return [
                'response' => ['code' => $statusCode],
                'body'     => json_encode($body),
            ];
        };
    }

    /**
     * Install a responder that returns a WP_Error.
     */
    private function fakeHttpError(string $code = 'http_request_failed', string $message = 'cURL error'): void
    {
        $log = &$this->httpLog;
        $GLOBALS['__pre_http_request'] = function (string $url, array $args) use ($code, $message, &$log) {
            $log[] = ['url' => $url, 'args' => $args];
            return new WP_Error($code, $message);
        };
    }

    /**
     * Install a responder that returns successive responses from a list.
     * Each entry: [statusCode, body?]
     */
    private function fakeHttpSequence(array $responses): void
    {
        $log = &$this->httpLog;
        $index = 0;
        $GLOBALS['__pre_http_request'] = function (string $url, array $args) use (&$responses, &$log, &$index) {
            $log[] = ['url' => $url, 'args' => $args];
            $resp = $responses[$index] ?? end($responses);
            $index++;
            return [
                'response' => ['code' => $resp[0]],
                'body'     => json_encode($resp[1] ?? []),
            ];
        };
    }

    /**
     * Run a callback while capturing error_log output.
     */
    private function captureErrorLog(callable $fn): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'phpunit_log_');
        $prev = ini_set('error_log', $tmp);
        try {
            $fn();
        } finally {
            ini_set('error_log', $prev);
        }
        $contents = file_get_contents($tmp);
        unlink($tmp);
        return $contents !== false ? $contents : '';
    }

    /* ==================================================================
     * 1. cinode_recruitment_create_candidate_user()
     * ================================================================*/

    #[Test]
    public function create_candidate_user_sends_correct_url_and_json_body(): void
    {
        $this->fakeHttp(201, ['companyUserId' => 99]);

        $postData = [
            'firstName' => 'Jane',
            'lastName'  => 'Doe',
            'email'     => 'jane@example.com',
        ];

        $result = cinode_recruitment_create_candidate_user($postData, 7, '42', 'my-token');

        // Returned user ID
        $this->assertSame(99, $result);

        // Exactly one HTTP call
        $this->assertCount(1, $this->httpLog);

        $req = $this->httpLog[0];

        // URL includes company + candidate IDs
        $this->assertSame(
            'https://api.cinode.app/v0.1/companies/42/candidates/7/user',
            $req['url']
        );

        // Headers
        $this->assertSame('application/json', $req['args']['headers']['Content-Type']);
        $this->assertSame('Bearer my-token', $req['args']['headers']['Authorization']);

        // Body payload
        $body = json_decode($req['args']['body'], true);
        $this->assertSame('Jane', $body['firstName']);
        $this->assertSame('Doe', $body['lastName']);
        $this->assertSame('jane@example.com', $body['email']);
        $this->assertTrue($body['createProfile']);
        $this->assertSame(714, $body['languageId']);
        $this->assertArrayNotHasKey('profileLanguageId', $body);
        // Password pair must match
        $this->assertSame($body['password'], $body['confirmPassword']);
        $this->assertNotEmpty($body['password']);
    }

    #[Test]
    public function create_candidate_user_uses_configured_language_id(): void
    {
        $GLOBALS['__wp_options']['cinode_recruitment_options']['option_subcontractor_default_language_id'] = '123';
        $this->fakeHttp(200, ['companyUserId' => 5]);

        $result = cinode_recruitment_create_candidate_user(
            ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@b.com'],
            1, '42', 'tok'
        );

        $body = json_decode($this->httpLog[0]['args']['body'], true);
        $this->assertSame(123, $body['languageId']);
        $this->assertArrayNotHasKey('profileLanguageId', $body);
    }

    #[Test]
    public function create_candidate_user_defaults_language_to_714_when_missing(): void
    {
        unset($GLOBALS['__wp_options']['cinode_recruitment_options']['option_subcontractor_default_language_id']);
        $this->fakeHttp(200, ['companyUserId' => 5]);

        cinode_recruitment_create_candidate_user(
            ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@b.com'],
            1, '42', 'tok'
        );

        $body = json_decode($this->httpLog[0]['args']['body'], true);
        $this->assertSame(714, $body['languageId']);
    }

    #[Test]
    public function create_candidate_user_returns_null_on_non_200_response(): void
    {
        $this->fakeHttp(400, ['error' => 'bad request']);

        $result = cinode_recruitment_create_candidate_user(
            ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@b.com'],
            1, '42', 'tok'
        );

        $this->assertNull($result);
    }

    #[Test]
    public function create_candidate_user_returns_null_on_500(): void
    {
        $this->fakeHttp(500);

        $result = cinode_recruitment_create_candidate_user(
            ['firstName' => 'A', 'lastName' => 'B', 'email' => 'x@y.com'],
            1, '42', 'tok'
        );

        $this->assertNull($result);
    }

    #[Test]
    public function create_candidate_user_returns_null_and_logs_on_wp_error(): void
    {
        $this->fakeHttpError('http_request_failed', 'Connection timed out');

        $logged = $this->captureErrorLog(function () {
            $result = cinode_recruitment_create_candidate_user(
                ['firstName' => 'A', 'lastName' => 'B', 'email' => 'x@y.com'],
                1, '42', 'tok'
            );
            $this->assertNull($result);
        });

        $this->assertStringContainsString('candidate user create failed', $logged);
        $this->assertStringContainsString('Connection timed out', $logged);
    }

    #[Test]
    public function create_candidate_user_extracts_nested_company_user_id(): void
    {
        // Some API responses nest the ID under companyUser.id
        $this->fakeHttp(201, [
            'companyUser' => ['id' => 77],
        ]);

        $result = cinode_recruitment_create_candidate_user(
            ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@b.com'],
            1, '42', 'tok'
        );

        $this->assertSame(77, $result);
    }

    #[Test]
    public function create_candidate_user_accepts_200_as_success(): void
    {
        $this->fakeHttp(200, ['companyUserId' => 12]);

        $result = cinode_recruitment_create_candidate_user(
            ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@b.com'],
            1, '42', 'tok'
        );

        $this->assertSame(12, $result);
    }

    #[Test]
    public function create_candidate_user_intcasts_candidate_id_in_url(): void
    {
        $this->fakeHttp(201, ['companyUserId' => 1]);

        cinode_recruitment_create_candidate_user(
            ['firstName' => 'A', 'lastName' => 'B', 'email' => 'a@b.com'],
            '9abc', // non-numeric suffix should be stripped by intval()
            '42',
            'tok'
        );

        $this->assertStringContainsString('/candidates/9/user', $this->httpLog[0]['url']);
    }

    /* ==================================================================
     * 2. cinode_recruitment_get_company_user_id()
     * ================================================================*/

    #[Test]
    public function get_company_user_id_returns_null_for_non_array(): void
    {
        $this->assertNull(cinode_recruitment_get_company_user_id(null));
        $this->assertNull(cinode_recruitment_get_company_user_id('string'));
    }

    #[Test]
    public function get_company_user_id_from_top_level_key(): void
    {
        $this->assertSame(42, cinode_recruitment_get_company_user_id(['companyUserId' => 42]));
    }

    #[Test]
    public function get_company_user_id_from_nested_company_user(): void
    {
        $this->assertSame(7, cinode_recruitment_get_company_user_id([
            'companyUser' => ['companyUserId' => 7],
        ]));
    }

    #[Test]
    public function get_company_user_id_falls_back_to_nested_id(): void
    {
        $this->assertSame(3, cinode_recruitment_get_company_user_id([
            'companyUser' => ['id' => 3],
        ]));
    }

    #[Test]
    public function get_company_user_id_returns_null_for_zero(): void
    {
        $this->assertNull(cinode_recruitment_get_company_user_id(['companyUserId' => 0]));
    }

    /* ==================================================================
     * 3. cinode_recruitment_multipart_post()
     * ================================================================*/

    #[Test]
    public function multipart_post_body_has_closing_boundary(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [['name' => 'title', 'data' => 'hello']]
        );

        $body = $this->httpLog[0]['args']['body'];
        // RFC 2046: closing boundary is "--<boundary>--"
        $this->assertMatchesRegularExpression('/^--[A-Za-z0-9]+--\r\n$/m', substr($body, strrpos($body, "\r\n--") + 2));
    }

    #[Test]
    public function multipart_post_formats_plain_field_without_filename(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [['name' => 'ImportSkills', 'data' => 'true']]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringContainsString('Content-Disposition: form-data; name="ImportSkills"', $body);
        $this->assertStringNotContainsString('filename', $body);
        $this->assertStringContainsString("true\r\n", $body);
    }

    #[Test]
    public function multipart_post_formats_file_part_with_content_type(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [[
                'name'     => 'File',
                'filename' => 'cv.pdf',
                'type'     => 'application/pdf',
                'data'     => '%PDF-fake-content',
            ]]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringContainsString('Content-Disposition: form-data; name="File"; filename="cv.pdf"', $body);
        $this->assertStringContainsString('Content-Type: application/pdf', $body);
        $this->assertStringContainsString('%PDF-fake-content', $body);
    }

    #[Test]
    public function multipart_post_sends_bearer_token_and_correct_content_type(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'my-secret-token',
            [['name' => 'title', 'data' => 'y']]
        );

        $headers = $this->httpLog[0]['args']['headers'];
        $this->assertSame('Bearer my-secret-token', $headers['Authorization']);
        $this->assertStringStartsWith('multipart/form-data; boundary=', $headers['Content-Type']);

        // Extract boundary from Content-Type header and verify body uses it
        preg_match('/boundary=(.+)$/', $headers['Content-Type'], $m);
        $boundary = $m[1];
        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringContainsString('--' . $boundary, $body);
        $this->assertStringContainsString('--' . $boundary . '--', $body);
    }

    #[Test]
    public function multipart_post_includes_multiple_parts_in_order(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [
                ['name' => 'files', 'filename' => 'cv.pdf', 'type' => 'application/pdf', 'data' => 'pdfdata'],
                ['name' => 'title', 'data' => 'My CV'],
            ]
        );

        $body = $this->httpLog[0]['args']['body'];

        // file part must come before title part
        $filePos  = strpos($body, 'name="files"');
        $titlePos = strpos($body, 'name="title"');
        $this->assertNotFalse($filePos);
        $this->assertNotFalse($titlePos);
        $this->assertLessThan($titlePos, $filePos);
    }

    #[Test]
    public function multipart_post_sets_timeout_when_positive(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [['name' => 'title', 'data' => 'y']],
            30
        );

        $this->assertSame(30, $this->httpLog[0]['args']['timeout']);
    }

    #[Test]
    public function multipart_post_omits_timeout_when_zero(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [['name' => 'title', 'data' => 'y']],
            0
        );

        $this->assertArrayNotHasKey('timeout', $this->httpLog[0]['args']);
    }

    /* ==================================================================
     * 4. Header-injection prevention
     * ================================================================*/

    #[Test]
    public function multipart_post_strips_quotes_and_crlf_from_filename(): void
    {
        $this->fakeHttp(200);

        $malicious = "cv\".pdf\r\nX-Injected: true";

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [[
                'name'     => 'files',
                'filename' => $malicious,
                'type'     => 'application/pdf',
                'data'     => 'data',
            ]]
        );

        $body = $this->httpLog[0]['args']['body'];

        // No double-quote inside the filename value
        // The pattern captures the filename="..." value
        preg_match('/filename="([^"]*)"/', $body, $m);
        $this->assertNotEmpty($m, 'filename should be present in Content-Disposition');
        $sanitised = $m[1];
        $this->assertStringNotContainsString('"', $sanitised);
        $this->assertStringNotContainsString("\r", $sanitised);
        $this->assertStringNotContainsString("\n", $sanitised);

        // The injected text must not appear as its own header line
        // (it may be folded into the filename value, which is safe)
        $this->assertDoesNotMatchRegularExpression('/^X-Injected:/m', $body);
    }

    #[Test]
    public function multipart_post_strips_null_bytes_from_filename(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [[
                'name'     => 'files',
                'filename' => "cv\0.pdf",
                'type'     => 'application/pdf',
                'data'     => 'data',
            ]]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringNotContainsString("\0", $body);
    }

    #[Test]
    public function multipart_post_strips_crlf_from_content_type(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [[
                'name'     => 'files',
                'filename' => 'cv.pdf',
                'type'     => "application/pdf\r\nX-Injected: true",
                'data'     => 'data',
            ]]
        );

        $body = $this->httpLog[0]['args']['body'];
        // Must not appear as a separate header line (CRLF injection neutralised)
        $this->assertDoesNotMatchRegularExpression('/^X-Injected:/m', $body);
        // Verify CR/LF are gone from the Content-Type value itself
        preg_match('/^Content-Type: (.+?)\r?$/m', $body, $ct);
        $this->assertNotEmpty($ct);
        $this->assertStringNotContainsString("\r", $ct[1]);
        $this->assertStringNotContainsString("\n", $ct[1]);
    }

    #[Test]
    public function multipart_post_drops_parts_with_unknown_name(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [
                ['name' => 'files', 'filename' => 'cv.pdf', 'type' => 'application/pdf', 'data' => 'pdfdata'],
                ['name' => 'evil_field', 'data' => 'should be dropped'],
                ['name' => 'title', 'data' => 'My CV'],
            ]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringContainsString('name="files"', $body);
        $this->assertStringContainsString('name="title"', $body);
        $this->assertStringNotContainsString('evil_field', $body);
        $this->assertStringNotContainsString('should be dropped', $body);
    }

    #[Test]
    public function multipart_post_accepts_all_known_name_values(): void
    {
        $this->fakeHttp(200);

        // All four known names used across call sites
        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [
                ['name' => 'files', 'filename' => 'a.pdf', 'type' => 'application/pdf', 'data' => '1'],
                ['name' => 'File',  'filename' => 'b.pdf', 'type' => 'application/pdf', 'data' => '2'],
                ['name' => 'title', 'data' => 'T'],
                ['name' => 'ImportSkills', 'data' => 'true'],
            ]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringContainsString('name="files"', $body);
        $this->assertStringContainsString('name="File"', $body);
        $this->assertStringContainsString('name="title"', $body);
        $this->assertStringContainsString('name="ImportSkills"', $body);
    }

    #[Test]
    public function sanitize_multipart_filename_handles_path_traversal(): void
    {
        $result = cinode_recruitment_sanitize_multipart_filename('../../etc/passwd');
        $this->assertStringNotContainsString('..', $result);
        $this->assertStringNotContainsString('/', $result);
    }

    /* ==================================================================
     * 5. Part validation & optional content-type for non-file fields
     * ================================================================*/

    #[Test]
    public function multipart_post_skips_part_missing_data(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [
                ['name' => 'title'],                         // no 'data' key
                ['name' => 'ImportSkills', 'data' => 'true'], // valid
            ]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringNotContainsString('name="title"', $body);
        $this->assertStringContainsString('name="ImportSkills"', $body);
    }

    #[Test]
    public function multipart_post_skips_file_part_missing_data(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [
                ['name' => 'files', 'filename' => 'cv.pdf', 'type' => 'application/pdf'],
                ['name' => 'title', 'data' => 'My CV'],
            ]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringNotContainsString('name="files"', $body);
        $this->assertStringContainsString('name="title"', $body);
    }

    #[Test]
    public function multipart_post_file_part_defaults_type_when_missing(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [
                ['name' => 'files', 'filename' => 'cv.pdf', 'data' => 'pdfdata'],
            ]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringContainsString('Content-Type: application/octet-stream', $body);
    }

    #[Test]
    public function multipart_post_non_file_part_emits_content_type_when_set(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [
                ['name' => 'ImportSkills', 'data' => 'true', 'type' => 'text/plain'],
            ]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringContainsString('name="ImportSkills"', $body);
        $this->assertStringContainsString('Content-Type: text/plain', $body);
        // Must not have a filename
        $this->assertStringNotContainsString('filename', $body);
    }

    #[Test]
    public function multipart_post_non_file_part_omits_content_type_by_default(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [
                ['name' => 'title', 'data' => 'hello'],
            ]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringContainsString('name="title"', $body);
        $this->assertStringNotContainsString('Content-Type:', $body);
    }

    #[Test]
    public function multipart_post_skips_part_missing_name(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_multipart_post(
            'https://example.com/upload',
            'tok',
            [
                ['data' => 'orphan value'],
                ['name' => 'title', 'data' => 'ok'],
            ]
        );

        $body = $this->httpLog[0]['args']['body'];
        $this->assertStringNotContainsString('orphan value', $body);
        $this->assertStringContainsString('name="title"', $body);
    }

    /* ==================================================================
     * 6. WP_Error handling in candidate/subcontractor post flows
     * ================================================================*/

    /** A request from a form rendered with $config; $overrides are visitor-supplied values. */
    private function makePostData(array $overrides = [], array $config = [], array $files = []): FakeWPRestRequest
    {
        return new FakeWPRestRequest(array_merge([
            'firstName'   => 'Jane',
            'lastName'    => 'Doe',
            'email'       => 'jane@example.com',
            'phone'       => '555-1234',
            'description' => 'Hello',
            'linkedInUrl' => 'https://linkedin.com/in/jane',
            'formConfig'  => cinode_recruitment_sign_form_config(array_merge(['currencyId' => 1], $config)),
        ], $overrides), $files);
    }

    /** Validated applicant data, as the submit handler passes it on. */
    private function makeApplicant(array $overrides = []): array
    {
        return array_merge([
            'firstName'   => 'Jane',
            'lastName'    => 'Doe',
            'email'       => 'jane@example.com',
            'phone'       => '555-1234',
            'description' => 'Hello',
            'linkedInUrl' => 'https://linkedin.com/in/jane',
            'currencyId'  => 1,
        ], $overrides);
    }

    #[Test]
    public function candidate_post_returns_502_on_wp_error(): void
    {
        $this->fakeHttpError('http_request_failed', 'DNS resolution failed');

        $request = $this->makePostData();

        $logged = $this->captureErrorLog(function () use ($request) {
            $response = cinodeRecruitmentPost($request);
            $this->assertInstanceOf(WP_REST_Response::class, $response);
            $this->assertSame(502, $response->status);
        });

        $this->assertStringContainsString('candidate create failed', $logged);
        $this->assertStringContainsString('DNS resolution failed', $logged);
    }

    #[Test]
    public function subcontractor_post_returns_502_on_wp_error(): void
    {
        $this->fakeHttpError('http_request_failed', 'SSL handshake failed');

        $request = $this->makeApplicant();
        $options = $GLOBALS['__wp_options']['cinode_recruitment_options'];

        $logged = $this->captureErrorLog(function () use ($request, $options) {
            $response = cinode_recruitment_create_subcontractor(
                $request, '42', 'test-token', $options
            );
            $this->assertInstanceOf(WP_REST_Response::class, $response);
            $this->assertSame(502, $response->status);
        });

        $this->assertStringContainsString('subcontractor create failed', $logged);
        $this->assertStringContainsString('SSL handshake failed', $logged);
    }

    #[Test]
    public function candidate_post_does_not_send_mail_on_wp_error(): void
    {
        $this->fakeHttpError();

        $request = $this->makePostData();
        $this->captureErrorLog(function () use ($request) {
            cinodeRecruitmentPost($request);
        });

        // Only one HTTP call (the failed post); no mail-related calls follow
        $this->assertCount(1, $this->httpLog);
    }

    /* ==================================================================
     * 7. cinodeRecruitmentPost() – candidate success path
     * ================================================================*/

    #[Test]
    public function candidate_post_success_sends_correct_url_and_body(): void
    {
        $this->fakeHttp(201, ['id' => 5]);

        $request = $this->makePostData();
        $response = cinodeRecruitmentPost($request);

        $this->assertInstanceOf(WP_REST_Response::class, $response);
        $this->assertSame(201, $response->status);

        $req = $this->httpLog[0];
        $this->assertSame('https://api.cinode.app/v0.1/companies/42/candidates', $req['url']);
        $this->assertSame('Bearer test-token', $req['args']['headers']['Authorization']);

        $body = json_decode($req['args']['body'], true);
        $this->assertSame('Jane', $body['firstName']);
        $this->assertSame('Doe', $body['lastName']);
        $this->assertSame('Hello', $body['description']);
        $this->assertSame('jane@example.com', $body['email']);
        $this->assertSame('555-1234', $body['phone']);
        $this->assertSame('https://linkedin.com/in/jane', $body['linkedInUrl']);
    }

    #[Test]
    public function candidate_post_includes_optional_int_fields_only_when_positive(): void
    {
        $this->fakeHttp(201, ['id' => 5]);

        $request = $this->makePostData([], [
            'pipelineId'           => 3,
            'pipelineStageId'      => 0,
            'recruitmentManagerId' => 7,
            'teamId'               => 0,
            'companyAddressId'     => 2,
            'recruitmentSourceId'  => 9,
        ]);
        cinodeRecruitmentPost($request);

        $body = json_decode($this->httpLog[0]['args']['body'], true);
        $this->assertSame(3, $body['pipelineId']);
        $this->assertArrayNotHasKey('pipelineStageId', $body);
        $this->assertSame(7, $body['recruitmentManagerId']);
        $this->assertArrayNotHasKey('teamId', $body);
        $this->assertSame(2, $body['companyAddressId']);
        $this->assertSame(9, $body['recruitmentSourceId']);
    }

    #[Test]
    public function candidate_post_includes_optional_string_fields_when_set(): void
    {
        $this->fakeHttp(201, ['id' => 5]);

        $request = $this->makePostData(
            ['availableFrom' => '2025-06-01'],
            ['availableFrom' => true, 'campaignCode' => 'SUMMER25']
        );
        cinodeRecruitmentPost($request);

        $body = json_decode($this->httpLog[0]['args']['body'], true);
        $this->assertSame('2025-06-01', $body['availableFromDate']);
        $this->assertSame('SUMMER25', $body['campaignCode']);
    }

    #[Test]
    public function candidate_post_excludes_optional_string_fields_when_empty(): void
    {
        $this->fakeHttp(201, ['id' => 5]);

        $request = $this->makePostData();
        cinodeRecruitmentPost($request);

        $body = json_decode($this->httpLog[0]['args']['body'], true);
        $this->assertArrayNotHasKey('availableFromDate', $body);
        $this->assertArrayNotHasKey('campaignCode', $body);
    }

    #[Test]
    public function candidate_post_sends_confirmation_email_on_success(): void
    {
        $this->fakeHttp(201, ['id' => 5]);

        $request = $this->makePostData();
        cinodeRecruitmentPost($request);

        $this->assertCount(1, $GLOBALS['__wp_mail_log']);
        $this->assertSame('jane@example.com', $GLOBALS['__wp_mail_log'][0][0]);
        $this->assertSame('Application received', $GLOBALS['__wp_mail_log'][0][1]);
    }

    #[Test]
    public function candidate_post_does_not_send_email_on_non_201(): void
    {
        $this->fakeHttp(400);

        $request = $this->makePostData();
        $response = cinodeRecruitmentPost($request);

        $this->assertSame(502, $response->status);
        $this->assertEmpty($GLOBALS['__wp_mail_log']);
    }

    #[Test]
    public function candidate_post_rejects_a_file_that_was_not_uploaded(): void
    {
        $this->fakeHttp(201, ['id' => 5]);
        // is_uploaded_file() returns false in test context
        $request = $this->makePostData([], [], [
            'files' => ['tmp_name' => '/tmp/fake.pdf', 'name' => 'test.pdf', 'error' => UPLOAD_ERR_OK],
        ]);

        $response = cinodeRecruitmentPost($request);

        $this->assertSame(400, $response->status);
        $this->assertEmpty($this->httpLog);
    }

    #[Test]
    public function candidate_post_routes_subcontractor_to_correct_endpoint(): void
    {
        $this->fakeHttpSequence([
            [201, ['id' => 10, 'companyUserId' => 20]],
            [200], // welcome email
        ]);

        $request = $this->makePostData([], ['recipientType' => 'subcontractor']);
        cinodeRecruitmentPost($request);

        $this->assertStringContainsString('/subcontractors', $this->httpLog[0]['url']);
        $this->assertStringNotContainsString('/candidates', $this->httpLog[0]['url']);
    }

    /* ==================================================================
     * 8. cinode_recruitment_create_subcontractor() – success path
     * ================================================================*/

    #[Test]
    public function subcontractor_success_sends_correct_url_and_body(): void
    {
        $this->fakeHttpSequence([
            [201, ['id' => 10, 'companyUserId' => 20]],
            [200], // welcome email
        ]);

        $request = $this->makeApplicant();
        $options = $GLOBALS['__wp_options']['cinode_recruitment_options'];

        $response = cinode_recruitment_create_subcontractor($request, '42', 'test-token', $options);

        $this->assertInstanceOf(WP_REST_Response::class, $response);
        $this->assertSame(201, $response->status);

        $req = $this->httpLog[0];
        $this->assertSame('https://api.cinode.app/v0.1/companies/42/subcontractors', $req['url']);

        $body = json_decode($req['args']['body'], true);
        $this->assertSame('Jane', $body['firstName']);
        $this->assertSame('Doe', $body['lastName']);
        $this->assertSame('jane@example.com', $body['email']);
        $this->assertSame(714, $body['languageId']);
        $this->assertSame(714, $body['profileLanguageId']);
        $this->assertTrue($body['createProfile']);
        $this->assertSame($body['password'], $body['passwordConfirm']);
    }

    #[Test]
    public function subcontractor_defaults_language_to_714_when_not_configured(): void
    {
        $this->fakeHttpSequence([
            [201, ['id' => 10, 'companyUserId' => 20]],
            [200], // welcome email
        ]);

        $request = $this->makeApplicant();
        $options = $GLOBALS['__wp_options']['cinode_recruitment_options'];
        unset($options['option_subcontractor_default_language_id']);

        cinode_recruitment_create_subcontractor($request, '42', 'test-token', $options);

        $body = json_decode($this->httpLog[0]['args']['body'], true);
        $this->assertSame(714, $body['languageId']);
    }

    #[Test]
    public function subcontractor_success_sends_welcome_email_and_confirmation(): void
    {
        $this->fakeHttpSequence([
            [201, ['id' => 10, 'companyUserId' => 20]],
            [200], // welcome email
        ]);

        $request = $this->makeApplicant();
        $options = $GLOBALS['__wp_options']['cinode_recruitment_options'];

        cinode_recruitment_create_subcontractor($request, '42', 'test-token', $options);

        // Second HTTP call is the welcome email
        $this->assertCount(2, $this->httpLog);
        $this->assertSame(
            'https://api.cinode.app/v0.1/companies/42/subcontractors/10/send-welcome-email',
            $this->httpLog[1]['url']
        );

        // wp_mail confirmation
        $this->assertCount(1, $GLOBALS['__wp_mail_log']);
        $this->assertSame('jane@example.com', $GLOBALS['__wp_mail_log'][0][0]);
    }

    #[Test]
    public function subcontractor_success_adds_to_groups(): void
    {
        $this->fakeHttpSequence([
            [201, ['id' => 10, 'companyUserId' => 20]],
            [200], // group 5
            [200], // group 8
            [200], // welcome email
        ]);

        $request = $this->makeApplicant(['groupIds' => [5, 8]]);
        $options = $GLOBALS['__wp_options']['cinode_recruitment_options'];

        cinode_recruitment_create_subcontractor($request, '42', 'test-token', $options);

        // Calls: create, group 5, group 8, welcome email
        $this->assertCount(4, $this->httpLog);
        $this->assertStringContainsString('/groups/5/members', $this->httpLog[1]['url']);
        $this->assertStringContainsString('/groups/8/members', $this->httpLog[2]['url']);

        $group5Body = json_decode($this->httpLog[1]['args']['body'], true);
        $this->assertSame(20, $group5Body['companyUserSubcontractorId']);
    }

    #[Test]
    public function subcontractor_non_201_skips_emails_and_groups(): void
    {
        $this->fakeHttp(400);

        $request = $this->makeApplicant(['groupIds' => [5]]);
        $options = $GLOBALS['__wp_options']['cinode_recruitment_options'];

        $response = cinode_recruitment_create_subcontractor($request, '42', 'test-token', $options);

        $this->assertSame(502, $response->status);
        $this->assertCount(1, $this->httpLog);
        $this->assertEmpty($GLOBALS['__wp_mail_log']);
    }

    /* ==================================================================
     * 9. cinode_recruitment_add_to_subcontractor_group()
     * ================================================================*/

    #[Test]
    public function add_to_group_sends_correct_url_body_and_headers(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_add_to_subcontractor_group('42', 'my-token', 55, 7);

        $this->assertCount(1, $this->httpLog);
        $req = $this->httpLog[0];

        $this->assertSame(
            'https://api.cinode.app/v0.1/companies/42/subcontractors/groups/7/members',
            $req['url']
        );

        $body = json_decode($req['args']['body'], true);
        $this->assertSame(55, $body['companyUserSubcontractorId']);
        $this->assertSame('Bearer my-token', $req['args']['headers']['Authorization']);
    }

    #[Test]
    public function add_to_group_casts_ids_to_int(): void
    {
        $this->fakeHttp(200);

        cinode_recruitment_add_to_subcontractor_group('42', 'tok', '99', '3');

        $req = $this->httpLog[0];
        $this->assertStringContainsString('/groups/3/members', $req['url']);

        $body = json_decode($req['args']['body'], true);
        $this->assertSame(99, $body['companyUserSubcontractorId']);
    }

    /* ==================================================================
     * 10. cinode_recruitment_get_validated_file()
     * ================================================================*/

    private function validateFile(array $files)
    {
        return cinode_recruitment_get_validated_file(new FakeWPRestRequest([], $files));
    }

    #[Test]
    public function no_file_is_valid(): void
    {
        $this->assertNull($this->validateFile([]));
        $this->assertNull($this->validateFile(['files' => ['name' => '', 'error' => UPLOAD_ERR_NO_FILE]]));
    }

    #[Test]
    public function too_large_file_returns_413(): void
    {
        $result = $this->validateFile(['files' => ['name' => 'cv.pdf', 'error' => UPLOAD_ERR_INI_SIZE]]);
        $this->assertSame(413, $result->get_error_data());
    }

    #[Test]
    public function malformed_uploads_return_400(): void
    {
        foreach ([
            ['other' => ['name' => 'cv.pdf', 'error' => UPLOAD_ERR_OK]],
            ['files' => ['name' => ['a.pdf', 'b.pdf'], 'error' => [0, 0]]],
            ['files' => ['name' => 'cv.pdf', 'tmp_name' => '/tmp/fake.pdf', 'error' => UPLOAD_ERR_OK]],
        ] as $files) {
            $this->assertSame(400, $this->validateFile($files)->get_error_data());
        }
    }

    /* ==================================================================
     * 11. cinode_recruitment_apiTokenCheck()
     * ================================================================*/

    #[Test]
    public function api_token_check_returns_true_for_valid_response(): void
    {
        $this->fakeHttp(200, ['name' => 'Test Company']);

        $result = cinode_recruitment_apiTokenCheck();

        $this->assertTrue($result);
    }

    #[Test]
    public function api_token_check_returns_false_for_empty_response(): void
    {
        $this->fakeHttp(200);

        $result = cinode_recruitment_apiTokenCheck();

        $this->assertFalse($result);
    }

    #[Test]
    public function api_token_check_sends_correct_url_and_headers(): void
    {
        $this->fakeHttp(200, ['name' => 'X']);

        cinode_recruitment_apiTokenCheck();

        $this->assertCount(1, $this->httpLog);
        $req = $this->httpLog[0];
        $this->assertSame('https://api.cinode.app/v0.1/companies/42', $req['url']);
        $this->assertSame('Bearer test-token', $req['args']['headers']['Authorization']);
    }

    #[Test]
    public function api_token_check_caches_result(): void
    {
        $this->fakeHttp(200, ['name' => 'Test Company']);

        $first  = cinode_recruitment_apiTokenCheck();
        $second = cinode_recruitment_apiTokenCheck();

        $this->assertTrue($first);
        $this->assertTrue($second);
        // Only one HTTP call; second used the transient cache
        $this->assertCount(1, $this->httpLog);
    }

    /* ==================================================================
     * 12. cinode_recruitment_boundary()
     * ================================================================*/

    #[Test]
    public function boundary_is_alphanumeric_and_fits_the_mime_limit(): void
    {
        $this->assertMatchesRegularExpression('/^[a-zA-Z0-9]{32,70}$/', cinode_recruitment_boundary());
    }

    #[Test]
    public function boundary_returns_different_values_on_successive_calls(): void
    {
        $a = cinode_recruitment_boundary();
        $b = cinode_recruitment_boundary();

        $this->assertNotSame($a, $b);
    }

    /* ==================================================================
     * 13. The public request cannot choose what the form did not offer
     * ================================================================*/

    #[Test]
    public function unsigned_or_tampered_config_is_rejected(): void
    {
        $this->fakeHttp(201, ['id' => 5]);
        $valid = cinode_recruitment_sign_form_config(['recipientType' => 'candidate']);
        $forged = base64_encode('{"recipientType":"subcontractor"}') . '.' . explode('.', $valid)[1];

        foreach ([null, '', 'abc', $forged] as $config) {
            $GLOBALS['__wp_transients'] = [];
            $this->assertSame(400, cinodeRecruitmentPost($this->makePostData(['formConfig' => $config]))->status);
        }
        $this->assertEmpty($this->httpLog);
    }

    #[Test]
    public function request_values_do_not_override_the_signed_config(): void
    {
        $this->fakeHttp(201, ['id' => 5, 'companyUserId' => 9]);

        cinodeRecruitmentPost($this->makePostData([
            'recipient_type'        => 'subcontractor',
            'parse_cv'              => '1',
            'subcontractorGroupIds' => ['77'],
            'pipelineId'            => '3',
            'teamId'                => '4',
            'companyAddressId'      => '8',
            'currencyId'            => '9',
        ]));

        $this->assertCount(1, $this->httpLog);
        $this->assertStringEndsWith('/candidates', $this->httpLog[0]['url']);
        $body = json_decode($this->httpLog[0]['args']['body'], true);
        $this->assertSame(1, $body['currencyId']);
        foreach (['pipelineId', 'teamId', 'companyAddressId'] as $key) {
            $this->assertArrayNotHasKey($key, $body);
        }
    }

    #[Test]
    public function group_choice_is_limited_to_what_the_form_offers(): void
    {
        $form = ['groupSelect' => true, 'groupMultiple' => true, 'groupIds' => [5, 8], 'autoGroupIds' => [2]];

        $this->assertSame([5, 2], cinode_recruitment_resolve_group_ids($form, ['5', '77', '0', '-1']));
        $this->assertSame([5, 2], cinode_recruitment_resolve_group_ids(['groupMultiple' => false] + $form, ['5', '8']));
        $this->assertSame([77, 2], cinode_recruitment_resolve_group_ids(['groupIds' => []] + $form, ['77']));
        $this->assertSame([2], cinode_recruitment_resolve_group_ids(['groupSelect' => false] + $form, ['5']));
    }

    #[Test]
    public function selected_pipeline_must_be_configured(): void
    {
        $config = ['pipelines' => [['id' => 3, 'stageId' => 30]]];

        $this->assertSame(30, cinode_recruitment_resolve_candidate_routing($config, '3')['pipelineStageId']);
        $this->assertSame(0, cinode_recruitment_resolve_candidate_routing($config, '4')['pipelineId']);
    }

    #[Test]
    public function rate_limit_blocks_the_sixth_request(): void
    {
        $this->fakeHttp(201, ['id' => 5]);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(201, cinodeRecruitmentPost($this->makePostData())->status);
        }
        $this->assertSame(429, cinodeRecruitmentPost($this->makePostData())->status);
    }

    #[Test]
    public function invalid_applicant_or_missing_required_cv_returns_400(): void
    {
        $this->fakeHttp(201, ['id' => 5]);

        $this->assertSame(400, cinodeRecruitmentPost($this->makePostData(['email' => 'a@b.se, c@d.se']))->status);
        $this->assertSame(400, cinodeRecruitmentPost($this->makePostData(['firstName' => ' ']))->status);
        $this->assertSame(400, cinodeRecruitmentPost($this->makePostData([], ['cvRequired' => true]))->status);
        $this->assertEmpty($this->httpLog);
    }

    /* ==================================================================
     * 14. Files, subcontractor fields and the rendered form
     * ================================================================*/

    private function withTempFile(callable $fn): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cv_');
        file_put_contents($path, 'CV-CONTENT');
        try {
            $fn(['tmp_name' => $path, 'name' => 'cv.pdf', 'type' => 'application/pdf']);
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function candidate_cv_is_imported_and_attached(): void
    {
        $this->fakeHttp(201, ['id' => 5, 'companyUserId' => 9]);

        $this->withTempFile(function (array $file) {
            cinode_recruitment_create_candidate($this->makeApplicant(), 42, 'test-token', $file, true);
        });

        $base = 'https://api.cinode.app/v0.1/companies/42/';
        $this->assertSame(
            [$base . 'candidates', $base . 'candidates/5/user', $base . 'users/9/profile/import', $base . 'candidates/5/attachments'],
            array_column($this->httpLog, 'url')
        );
        $this->assertStringContainsString('CV-CONTENT', $this->httpLog[2]['args']['body']);
        $this->assertStringContainsString('CV-CONTENT', $this->httpLog[3]['args']['body']);
        foreach ($this->httpLog as $request) {
            $this->assertGreaterThanOrEqual(20, $request['args']['timeout']);
        }
    }

    #[Test]
    public function subcontractor_gets_linkedin_address_and_cv(): void
    {
        $this->fakeHttp(201, ['id' => 10, 'companyUserId' => 20]);

        $this->withTempFile(function (array $file) {
            cinode_recruitment_create_subcontractor($this->makeApplicant(['companyAddressId' => 7]), 42, 'test-token', [], $file, false);
        });

        $body = json_decode($this->httpLog[0]['args']['body'], true);
        $this->assertSame('https://linkedin.com/in/jane', $body['linkedIn']);
        $this->assertSame(7, $body['companyAddressId']);
        $this->assertStringEndsWith('/subcontractors/10/attachments', $this->httpLog[1]['url']);
    }

    #[Test]
    public function rendered_form_carries_a_config_the_handler_accepts(): void
    {
        $this->fakeHttp(200);

        $html = cinode_recruitment_shortcode([
            'recipient_type' => 'subcontractor',
            'auto_subcontractor_group_ids' => '12,34',
            'cv_required' => '1',
            'availablefrom_label' => 'From',
        ]);

        $this->assertSame(1, preg_match('/data-cinode-config="([^"]+)"/', $html, $m));
        $config = cinode_recruitment_read_form_config(html_entity_decode($m[1]));
        $this->assertSame('subcontractor', $config['recipientType']);
        $this->assertSame([12, 34], $config['autoGroupIds']);
        $this->assertTrue($config['cvRequired']);
        // The subcontractor API cannot store these, so they are not asked for.
        $this->assertStringNotContainsString('name="Description"', $html);
        $this->assertStringNotContainsString('name="availableFrom"', $html);
    }

    #[Test]
    public function pipeline_options_are_escaped(): void
    {
        $this->fakeHttp(200);

        $html = cinode_recruitment_shortcode(['multiplepipelines' => '3:<b>x</b>,"><i>:y']);

        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('<i>', $html);
    }

    /* ==================================================================
     * 15. Settings
     * ================================================================*/

    #[Test]
    public function saving_settings_keeps_the_token_and_the_default_language(): void
    {
        foreach (['', '***'] as $submitted) {
            $saved = cinode_recruitment_sanitize_options(['option_companyId' => '42', 'option_apiKey' => $submitted]);
            $this->assertSame('test-token', $saved['option_apiKey']);
            $this->assertSame(714, $saved['option_subcontractor_default_language_id']);
        }

        $saved = cinode_recruitment_sanitize_options(['option_companyId' => '42', 'option_apiKey' => 'new']);
        $this->assertSame('new', $saved['option_apiKey']);
    }
}

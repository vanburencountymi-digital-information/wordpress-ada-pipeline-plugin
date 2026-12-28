<?php

namespace AdaRemediationClient\Tests;

use AdaRemediationClient\Client;
use AdaRemediationClient\File_Replacer;
use AdaRemediationClient\Plugin;
use Mockery;
use WP_Mock;
use WP_Mock\Tools\TestCase;

class PluginTest extends TestCase
{
    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_is_configured_returns_false_when_no_constants_are_defined(): void
    {
        $this->assertFalse(Plugin::is_configured());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @dataProvider missingConstantProvider
     */
    public function test_is_configured_returns_false_when_one_constant_is_missing(string $missing): void
    {
        foreach (Plugin::REQUIRED_CONSTANTS as $constant) {
            if ($constant !== $missing) {
                define($constant, 'value');
            }
        }

        $this->assertFalse(Plugin::is_configured());
    }

    public static function missingConstantProvider(): array
    {
        return [
            'missing base URL' => ['ADA_REMEDIATION_API_BASE_URL'],
            'missing API token' => ['ADA_REMEDIATION_API_TOKEN'],
            'missing webhook secret' => ['ADA_REMEDIATION_WEBHOOK_SECRET'],
        ];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_is_configured_returns_true_when_all_constants_are_defined(): void
    {
        $this->define_valid_constants();

        $this->assertTrue(Plugin::is_configured());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     * @dataProvider emptyConstantProvider
     */
    public function test_is_configured_returns_false_when_a_constant_is_defined_but_empty(string $empty, $value): void
    {
        $this->define_valid_constants($empty);
        define($empty, $value);

        $this->assertFalse(Plugin::is_configured());
        $this->assertSame([$empty . ' is empty.'], Plugin::configuration_problems());
    }

    public static function emptyConstantProvider(): array
    {
        return [
            'empty webhook secret (anyone could sign a payload)' => ['ADA_REMEDIATION_WEBHOOK_SECRET', ''],
            'whitespace-only webhook secret' => ['ADA_REMEDIATION_WEBHOOK_SECRET', '   '],
            'empty API token' => ['ADA_REMEDIATION_API_TOKEN', ''],
            'empty base URL' => ['ADA_REMEDIATION_API_BASE_URL', ''],
            'non-string secret' => ['ADA_REMEDIATION_WEBHOOK_SECRET', false],
        ];
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_is_configured_returns_false_for_a_webhook_secret_that_is_too_short(): void
    {
        $this->define_valid_constants('ADA_REMEDIATION_WEBHOOK_SECRET');
        define('ADA_REMEDIATION_WEBHOOK_SECRET', 'short');

        $this->assertFalse(Plugin::is_configured());
        $this->assertSame(
            ['ADA_REMEDIATION_WEBHOOK_SECRET must be at least 32 characters.'],
            Plugin::configuration_problems()
        );
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_a_secret_of_exactly_the_minimum_length_is_accepted(): void
    {
        $this->define_valid_constants('ADA_REMEDIATION_WEBHOOK_SECRET');
        define('ADA_REMEDIATION_WEBHOOK_SECRET', str_repeat('x', Plugin::MIN_WEBHOOK_SECRET_LENGTH));

        $this->assertTrue(Plugin::is_configured());
        $this->assertSame([], Plugin::configuration_problems());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_configuration_problems_lists_every_missing_constant(): void
    {
        $this->assertSame(
            [
                'ADA_REMEDIATION_API_BASE_URL is not defined.',
                'ADA_REMEDIATION_API_TOKEN is not defined.',
                'ADA_REMEDIATION_WEBHOOK_SECRET is not defined.',
            ],
            Plugin::configuration_problems()
        );
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_boot_tells_admins_why_it_is_off_once_someone_has_started_configuring_it(): void
    {
        define('ADA_REMEDIATION_API_BASE_URL', 'https://pipeline.example.org');

        WP_Mock::expectActionAdded('admin_notices', [Plugin::class, 'render_configuration_notice']);

        Plugin::boot();

        $this->assertHooksAdded();
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_the_configuration_notice_is_for_administrators_only(): void
    {
        WP_Mock::userFunction('current_user_can')->with('manage_options')->andReturn(false);

        ob_start();
        Plugin::render_configuration_notice();

        $this->assertSame('', ob_get_clean());
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_the_configuration_notice_names_the_problem(): void
    {
        $this->define_valid_constants('ADA_REMEDIATION_WEBHOOK_SECRET');
        define('ADA_REMEDIATION_WEBHOOK_SECRET', '');
        WP_Mock::userFunction('current_user_can')->with('manage_options')->andReturn(true);
        WP_Mock::userFunction('esc_html__', ['return' => static function (string $v): string {
            return $v;
        }]);
        WP_Mock::userFunction('esc_html', ['return' => static function (string $v): string {
            return $v;
        }]);

        ob_start();
        Plugin::render_configuration_notice();
        $html = ob_get_clean();

        $this->assertStringContainsString('notice-error', $html);
        $this->assertStringContainsString('ADA_REMEDIATION_WEBHOOK_SECRET is empty.', $html);
    }

    /**
     * Defines every required constant with a usable value, except the one named (which the test
     * defines itself).
     */
    private function define_valid_constants(string $except = ''): void
    {
        $values = [
            'ADA_REMEDIATION_API_BASE_URL' => 'https://pipeline.example.org',
            'ADA_REMEDIATION_API_TOKEN' => 'test-token',
            'ADA_REMEDIATION_WEBHOOK_SECRET' => 'a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4a1b2c3d4',
        ];

        foreach ($values as $constant => $value) {
            if ($constant !== $except) {
                define($constant, $value);
            }
        }
    }

    /**
     * No WP_Mock expectations are set up here — if boot() called any WordPress
     * function while unconfigured, WP_Mock would fail this test on that call.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_boot_is_inert_and_touches_no_wordpress_functions_when_unconfigured(): void
    {
        Plugin::boot();

        $this->assertFalse(Plugin::is_configured());
    }

    public function test_client_namespace_is_loadable_for_adapters(): void
    {
        $this->assertTrue(class_exists('AdaRemediationClient\\Client'));
    }

    /**
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_boot_registers_add_attachment_trigger_when_configured(): void
    {
        $this->define_valid_constants();

        // Short-circuits Remediation_Log::maybe_install() before its install() branch,
        // which needs a real ABSPATH/wp-admin/includes/upgrade.php — see RemediationLogTest
        // for that method's own coverage.
        WP_Mock::userFunction('get_option', [
            'args' => ['ada_remediation_log_db_version', ''],
            'return' => \AdaRemediationClient\Remediation_Log::DB_VERSION,
        ]);

        WP_Mock::expectActionAdded('add_attachment', [Plugin::class, 'maybe_submit_on_upload']);
        WP_Mock::expectActionAdded('ada_remediation_submit_attachment', [Client::class, 'submit_scheduled'], 10, Client::SCHEDULED_SUBMIT_ARGS);
        WP_Mock::expectActionAdded('rest_api_init', [\AdaRemediationClient\Webhook::class, 'register_routes']);
        WP_Mock::expectActionAdded(\AdaRemediationClient\Webhook::APPLY_RESULT_HOOK, [\AdaRemediationClient\Webhook::class, 'run_result_hooks'], 10, 2);
        WP_Mock::expectFilterAdded('manage_media_columns', [\AdaRemediationClient\Media_Library_Badge_Column::class, 'register_column']);
        WP_Mock::expectActionAdded('manage_media_custom_column', [\AdaRemediationClient\Media_Library_Badge_Column::class, 'render_column'], 10, 2);
        WP_Mock::expectActionAdded('ada_remediation_result', [File_Replacer::class, 'maybe_replace'], File_Replacer::HOOK_PRIORITY, 2);

        Plugin::boot();

        $this->assertHooksAdded();
    }

    /**
     * @dataProvider scheduleOnceProvider
     */
    public function test_schedule_once_reports_whether_the_event_will_run(bool $scheduled, $already_waiting, bool $expected): void
    {
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 1, 'return' => $scheduled])
            ->with(Mockery::type('int'), 'some_hook', [7, 'x']);
        WP_Mock::userFunction('wp_next_scheduled', ['return' => $already_waiting])
            ->with('some_hook', [7, 'x']);

        $this->assertSame($expected, Plugin::schedule_once('some_hook', [7, 'x']));
        $this->assertConditionsMet();
    }

    public function test_schedule_once_runs_the_event_at_the_given_time(): void
    {
        $when = time() + 1200;
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 1, 'return' => true])
            ->with($when, 'some_hook', [7, [], 1]);
        WP_Mock::userFunction('wp_next_scheduled', ['return' => false]);

        $this->assertTrue(Plugin::schedule_once('some_hook', [7, [], 1], $when));
        $this->assertConditionsMet();
    }

    public static function scheduleOnceProvider(): array
    {
        return [
            'newly scheduled' => [true, false, true],
            'identical event already waiting' => [false, 1700000000, true],
            'could not be scheduled' => [false, false, false],
        ];
    }

    /**
     * @dataProvider mime_types
     */
    public function test_is_pdf_trusts_the_recorded_mime_type(?string $mime, bool $expected): void
    {
        WP_Mock::userFunction('get_post_mime_type', [
            'args' => [42],
            'return' => $mime,
        ]);

        $this->assertSame($expected, Plugin::is_pdf(42));
    }

    public function mime_types(): array
    {
        return [
            'pdf'       => ['application/pdf', true],
            'image'     => ['image/jpeg', false],
            'empty'     => ['', false],
            'not found' => [null, false],
        ];
    }

    /**
     * @dataProvider non_positive_ids
     */
    public function test_is_pdf_is_false_for_a_non_positive_id_without_looking_it_up(int $attachment_id): void
    {
        WP_Mock::userFunction('get_post_mime_type', ['times' => 0]);

        $this->assertFalse(Plugin::is_pdf($attachment_id));
        $this->assertConditionsMet();
    }

    public function non_positive_ids(): array
    {
        return [
            'zero'     => [0],
            'negative' => [-1],
        ];
    }

    public function test_should_auto_submit_is_true_for_a_pdf_when_filter_allows_it(): void
    {
        WP_Mock::userFunction('get_post_mime_type', [
            'args' => [42],
            'return' => 'application/pdf',
        ]);
        WP_Mock::onFilter('ada_remediation_auto_trigger_on_upload')
            ->with(true, 42)
            ->reply(true);

        $this->assertTrue(Plugin::should_auto_submit(42));
    }

    public function test_should_auto_submit_is_false_when_filter_suppresses_it(): void
    {
        WP_Mock::userFunction('get_post_mime_type', [
            'args' => [42],
            'return' => 'application/pdf',
        ]);
        WP_Mock::onFilter('ada_remediation_auto_trigger_on_upload')
            ->with(true, 42)
            ->reply(false);

        $this->assertFalse(Plugin::should_auto_submit(42));
    }

    public function test_should_auto_submit_is_false_for_non_pdf_attachments_without_consulting_the_filter(): void
    {
        WP_Mock::userFunction('get_post_mime_type', [
            'args' => [42],
            'return' => 'image/jpeg',
        ]);
        // No onFilter() expectation set up: if should_auto_submit() called
        // apply_filters() anyway for a non-PDF attachment, WP_Mock would fail here.

        $this->assertFalse(Plugin::should_auto_submit(42));
    }

    /**
     * Scheduling (rather than calling Client::submit_attachment() directly) keeps the
     * pipeline's HTTP round-trip — including a possible API cold start — off of the
     * upload request itself.
     */
    public function test_maybe_submit_on_upload_schedules_submission_for_a_pdf_when_filter_allows_it(): void
    {
        WP_Mock::userFunction('get_post_mime_type', [
            'args' => [42],
            'return' => 'application/pdf',
        ]);
        WP_Mock::onFilter('ada_remediation_auto_trigger_on_upload')
            ->with(true, 42)
            ->reply(true);

        WP_Mock::userFunction('get_post_meta', ['return' => '']);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 1, 'return' => true])
            ->with(Mockery::type('integer'), 'ada_remediation_submit_attachment', [42]);
        WP_Mock::userFunction('update_post_meta', ['times' => 1])
            ->with(42, '_ada_remediation_badge', 'queued');
        WP_Mock::userFunction('update_post_meta', ['times' => 1])
            ->with(42, '_ada_remediation_submitted_at', Mockery::type('integer'));

        Plugin::maybe_submit_on_upload(42);
        $this->assertConditionsMet();
    }

    public function test_maybe_submit_on_upload_marks_the_file_failed_when_scheduling_fails(): void
    {
        WP_Mock::userFunction('get_post_mime_type', ['return' => 'application/pdf']);
        WP_Mock::onFilter('ada_remediation_auto_trigger_on_upload')
            ->with(true, 42)
            ->reply(true);
        WP_Mock::userFunction('get_post_meta', ['return' => '']);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 1, 'return' => false]);
        WP_Mock::userFunction('wp_next_scheduled', ['return' => false]);
        WP_Mock::userFunction('current_time', ['return' => '2026-10-21 12:00:00']);

        $badges = [];
        WP_Mock::userFunction('update_post_meta', [
            'return' => static function ($id, $key, $value) use (&$badges): bool {
                if ('_ada_remediation_badge' === $key) {
                    $badges[] = $value;
                }

                return true;
            },
        ]);

        $wpdb = Mockery::mock('wpdb');
        $wpdb->prefix = 'wp_';
        $wpdb->shouldReceive('insert')->once()->with(
            'wp_ada_remediation_log',
            Mockery::on(static function (array $row): bool {
                return 42 === $row['attachment_id'] && 'error' === $row['badge']
                    && 'Could not schedule the upload to be sent.' === $row['warning_message'];
            }),
            Mockery::type('array')
        );
        $GLOBALS['wpdb'] = $wpdb;

        Plugin::maybe_submit_on_upload(42);
        unset($GLOBALS['wpdb']);

        $this->assertSame(['queued', 'error'], $badges);
        $this->assertConditionsMet();
    }

    /**
     * WP-Cron returns false for an identical event already scheduled; that event will run, so the
     * file is not failed.
     */
    public function test_maybe_submit_on_upload_keeps_the_file_queued_when_an_identical_event_is_already_scheduled(): void
    {
        WP_Mock::userFunction('get_post_mime_type', ['return' => 'application/pdf']);
        WP_Mock::onFilter('ada_remediation_auto_trigger_on_upload')
            ->with(true, 42)
            ->reply(true);
        WP_Mock::userFunction('get_post_meta', ['return' => '']);
        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 1, 'return' => false]);
        WP_Mock::userFunction('wp_next_scheduled', ['times' => 1, 'return' => 1700000000])
            ->with('ada_remediation_submit_attachment', [42]);

        $badges = [];
        WP_Mock::userFunction('update_post_meta', [
            'return' => static function ($id, $key, $value) use (&$badges): bool {
                if ('_ada_remediation_badge' === $key) {
                    $badges[] = $value;
                }

                return true;
            },
        ]);

        Plugin::maybe_submit_on_upload(42);

        $this->assertSame(['queued'], $badges);
        $this->assertConditionsMet();
    }

    public function test_maybe_submit_on_upload_does_not_schedule_when_a_pending_job_blocks_queueing(): void
    {
        WP_Mock::userFunction('get_post_mime_type', ['return' => 'application/pdf']);
        WP_Mock::onFilter('ada_remediation_auto_trigger_on_upload')
            ->with(true, 42)
            ->reply(true);
        $recent = time() - 5;
        WP_Mock::userFunction('get_post_meta', [
            'return' => static function ($id, $key) use ($recent) {
                return [
                    '_ada_remediation_badge' => 'pending',
                    '_ada_remediation_submitted_at' => $recent,
                ][$key] ?? '';
            },
        ]);
        $previous = ini_set('error_log', '/dev/null');

        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 0]);
        WP_Mock::userFunction('update_post_meta', ['times' => 0]);

        Plugin::maybe_submit_on_upload(42);
        ini_set('error_log', (string) $previous);
        $this->assertConditionsMet();
    }

    public function test_maybe_submit_on_upload_does_not_schedule_when_filter_suppresses_it(): void
    {
        WP_Mock::userFunction('get_post_mime_type', [
            'args' => [42],
            'return' => 'application/pdf',
        ]);
        WP_Mock::onFilter('ada_remediation_auto_trigger_on_upload')
            ->with(true, 42)
            ->reply(false);

        WP_Mock::userFunction('wp_schedule_single_event', ['times' => 0]);
        WP_Mock::userFunction('update_post_meta', ['times' => 0]);

        Plugin::maybe_submit_on_upload(42);
        $this->assertConditionsMet();
    }
}

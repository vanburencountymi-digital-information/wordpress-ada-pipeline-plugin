<?php

namespace AdaRemediationClient\Tests;

use AdaRemediationClient\Batch_Report;
use AdaRemediationClient\Reconciler;
use AdaRemediationClient\Status_Result;
use AdaRemediationClient\Webhook;
use Mockery;
use WP_Mock;
use WP_Mock\Tools\TestCase;

class ReconcilerTest extends TestCase
{
    private const ID = 12;

    /** Postmeta, kept in memory so the real state and apply code can run. */
    private array $meta = array();

    /** What this process has cached of $meta, as WordPress does until told to forget. */
    private array $cached = array();

    private array $looked_up = array();

    private array $applied = array();

    private array $slept = array();

    private string $claim = '';

    private array $logged = array();

    private string $mime = 'application/pdf';

    private string $post_status = 'inherit';

    private ?string $cached_status = null;

    public function setUp(): void
    {
        parent::setUp();

        WP_Mock::userFunction('get_post_meta', array('return' => function (int $id, string $key) {
            $this->cached[$id] ??= $this->meta[$id] ?? array();

            return $this->cached[$id][$key] ?? '';
        }));
        WP_Mock::userFunction('update_post_meta', array('return' => function (int $id, string $key, $value) {
            $this->meta[$id][$key] = $value;
            unset($this->cached[$id]);

            return true;
        }));
        WP_Mock::userFunction('get_post_mime_type', array('return' => fn () => $this->mime));
        WP_Mock::userFunction('get_post_status', array('return' => function () {
            $this->cached_status ??= $this->post_status;

            return $this->cached_status;
        }));
        WP_Mock::userFunction('clean_post_cache', array('return' => function (int $id): void {
            unset($this->cached[$id]);
            $this->cached_status = null;
        }));
        WP_Mock::userFunction('is_wp_error', array('return' => fn ($thing) => $thing instanceof \WP_Error));
        WP_Mock::userFunction('wp_remote_retrieve_response_code', array('return' => fn (array $response) => $response['code']));
        WP_Mock::userFunction('wp_remote_retrieve_body', array('return' => fn (array $response) => $response['body']));
        WP_Mock::userFunction('current_time', array('return' => '2026-12-28 12:00:00'));
        WP_Mock::userFunction('wp_json_encode', array('return' => fn ($value) => json_encode($value)));

        global $wpdb;
        $wpdb          = Mockery::mock();
        $wpdb->options = 'wp_options';
        $wpdb->prefix  = 'wp_';
        $wpdb->shouldReceive('prepare')->andReturn('sql');
        $wpdb->shouldReceive('get_var')->andReturnUsing(fn () => $this->claim);
        $wpdb->shouldReceive('insert')->andReturnUsing(function (string $table, array $row): int {
            // Noted with the row, to see which was written first.
            $this->logged[] = $row + array('badge_then' => $this->meta[self::ID]['_ada_remediation_badge'] ?? '');

            return 1;
        });
    }

    private function waiting(string $badge, array $extra = array()): void
    {
        $this->meta[self::ID] = array('_ada_remediation_badge' => $badge) + $extra;
    }

    private static function answer(array $body, int $code = 200): array
    {
        return array('code' => $code, 'body' => json_encode($body));
    }

    private static function finished(string $id = 'job-1'): array
    {
        return self::answer(array(
            'id' => $id,
            'status' => 'compliant',
            'pipeline_version' => '5.20.0',
            'verification_results' => array(),
            'download_url' => 'https://pipeline.test/api/document-download/abc/',
        ));
    }

    /** @param mixed $response What every lookup returns. */
    private function reconciler($response, ?callable $during_lookup = null, ?callable $hash_of = null): Reconciler
    {
        return new Reconciler(
            function (string $hash) use ($response, $during_lookup) {
                $this->looked_up[] = $hash;
                if (null !== $during_lookup) {
                    $during_lookup();
                }

                return Status_Result::from_response($response);
            },
            $hash_of ?? fn (int $id) => 'hash-of-file',
            function (int $seconds): void {
                $this->slept[] = $seconds;
            },
            function (int $id, array $result): void {
                $this->applied[] = array($id, $result);
            }
        );
    }

    private function outcome($response, ?callable $during_lookup = null): string
    {
        return $this->reconciler($response, $during_lookup)->run(array(self::ID))->outcomes()[self::ID];
    }

    public function test_a_pending_file_with_a_finished_job_gets_the_result(): void
    {
        $this->waiting('pending', array('_ada_remediation_id' => 'job-1', '_ada_remediation_content_hash' => 'stored'));

        $this->assertSame(Batch_Report::APPLIED, $this->outcome(self::finished()));
        $this->assertSame(array('stored'), $this->looked_up);
        $this->assertSame('dark-green', $this->meta[self::ID]['_ada_remediation_badge']);
        $this->assertSame('job-1', $this->meta[self::ID]['_ada_remediation_applied_id']);
        $this->assertSame(self::ID, $this->applied[0][0]);
        $this->assertSame('https://pipeline.test/api/document-download/abc/', $this->applied[0][1]['download_url']);
    }

    public function test_a_failed_submit_adopts_the_job_it_never_heard_about(): void
    {
        $this->waiting('error', array('_ada_remediation_content_hash' => 'old'));

        $this->assertSame(Batch_Report::APPLIED, $this->outcome(self::finished()));
        $this->assertSame(array('hash-of-file'), $this->looked_up);
        $this->assertSame('job-1', $this->meta[self::ID]['_ada_remediation_id']);
        $this->assertSame('hash-of-file', $this->meta[self::ID]['_ada_remediation_content_hash']);
    }

    public function test_a_pending_file_with_no_stored_hash_is_hashed(): void
    {
        $this->waiting('pending');

        $this->outcome(self::finished());

        $this->assertSame(array('hash-of-file'), $this->looked_up);
    }

    public function test_the_webhook_arriving_afterwards_is_a_duplicate(): void
    {
        $this->waiting('pending', array('_ada_remediation_id' => 'job-1'));
        $this->outcome(self::finished());

        $this->assertNull(Webhook::apply_result(self::ID, array('remediation_id' => 'job-1', 'status' => 'compliant')));
    }

    public function test_a_job_already_applied_is_not_applied_again(): void
    {
        $this->waiting('error', array('_ada_remediation_applied_id' => 'job-1'));
        $errored = self::answer(array('id' => 'job-1', 'status' => 'error'));

        $this->assertSame(Batch_Report::ALREADY_APPLIED, $this->outcome($errored));
        $this->assertSame(array(), $this->applied);
        $this->assertArrayNotHasKey('_ada_remediation_id', $this->meta[self::ID]);
    }

    /**
     * @dataProvider answers_that_change_nothing
     */
    public function test_answers_that_change_nothing($response, string $expected): void
    {
        $this->waiting('pending', array('_ada_remediation_id' => 'job-1'));
        $before = $this->meta;

        $this->assertSame($expected, $this->outcome($response));
        $this->assertSame($before, $this->meta);
        $this->assertSame(array(), $this->applied);
    }

    public function answers_that_change_nothing(): array
    {
        return array(
            'queued' => array(self::answer(array('id' => 'job-1', 'status' => 'queued')), Batch_Report::STILL_WORKING),
            'running' => array(self::answer(array('id' => 'job-1', 'status' => 'running')), Batch_Report::STILL_WORKING),
            'no record' => array(self::answer(array('detail' => 'Not found.'), 404), Batch_Report::NOT_FOUND),
            'rate limit' => array(self::answer(array(), 429), Batch_Report::RATE_LIMITED),
            'server error' => array(self::answer(array(), 500), Batch_Report::FAILED),
            'no id' => array(self::answer(array('status' => 'compliant')), Batch_Report::FAILED),
            'unknown status' => array(self::answer(array('id' => 'job-1', 'status' => 'paused')), Batch_Report::FAILED),
            'no answer' => array(new \WP_Error('http', 'timed out'), Batch_Report::FAILED),
        );
    }

    /**
     * @dataProvider files_not_looked_up
     */
    public function test_files_not_looked_up(string $badge, array $extra, string $mime, bool $claimed, string $expected): void
    {
        $this->mime  = $mime;
        $this->claim = $claimed ? time() . '|x' : '';
        $this->waiting($badge, $extra);

        $this->assertSame($expected, $this->outcome(self::finished()));
        $this->assertSame(array(), $this->looked_up);
    }

    public function files_not_looked_up(): array
    {
        $now = array('_ada_remediation_submitted_at' => time());

        return array(
            'not a PDF' => array('pending', array(), 'image/png', false, Batch_Report::SKIPPED),
            'never sent' => array('', array(), 'application/pdf', false, Batch_Report::NEVER_SENT),
            'an adapter badge' => array('on-hold', array(), 'application/pdf', false, Batch_Report::SKIPPED),
            'has a result' => array('red', array(), 'application/pdf', false, Batch_Report::ALREADY_APPLIED),
            'being submitted' => array('pending', array(), 'application/pdf', true, Batch_Report::IN_PROGRESS),
            'still to be sent' => array('queued', $now, 'application/pdf', false, Batch_Report::IN_PROGRESS),
            'still to be retried' => array('retrying', $now, 'application/pdf', false, Batch_Report::IN_PROGRESS),
        );
    }

    public function test_a_stuck_queued_file_is_looked_up_by_its_current_contents(): void
    {
        $this->waiting('queued', array('_ada_remediation_submitted_at' => time() - 3600));

        $this->assertSame(Batch_Report::APPLIED, $this->outcome(self::finished()));
        $this->assertSame(array('hash-of-file'), $this->looked_up);
    }

    public function test_a_submit_that_starts_during_the_lookup_keeps_the_file(): void
    {
        $this->waiting('pending', array('_ada_remediation_id' => 'job-1'));

        $outcome = $this->outcome(self::finished(), function (): void {
            $this->meta[self::ID]['_ada_remediation_id'] = 'job-2';
        });

        $this->assertSame(Batch_Report::IN_PROGRESS, $outcome);
        $this->assertSame(array(), $this->applied);
    }

    public function test_a_webhook_during_the_lookup_is_seen(): void
    {
        $this->waiting('pending', array('_ada_remediation_id' => 'job-1'));

        $outcome = $this->outcome(self::finished(), function (): void {
            $this->meta[self::ID]['_ada_remediation_badge'] = 'dark-green';
            $this->meta[self::ID]['_ada_remediation_applied_id'] = 'job-1';
        });

        $this->assertSame(Batch_Report::ALREADY_APPLIED, $outcome);
        $this->assertSame(array(), $this->applied);
    }

    public function test_a_file_that_starts_waiting_to_retry_during_the_lookup_keeps_its_retry(): void
    {
        $this->waiting('error', array('_ada_remediation_id' => 'job-0'));

        $outcome = $this->outcome(self::finished(), function (): void {
            $this->meta[self::ID]['_ada_remediation_badge'] = 'retrying';
            $this->meta[self::ID]['_ada_remediation_submitted_at'] = time() + 3600;
        });

        $this->assertSame(Batch_Report::IN_PROGRESS, $outcome);
        $this->assertSame('retrying', $this->meta[self::ID]['_ada_remediation_badge']);
        $this->assertSame(array(), $this->applied);
    }

    public function test_a_submit_that_finishes_while_the_file_is_hashed_keeps_the_file(): void
    {
        $this->waiting('error', array('_ada_remediation_id' => 'job-0'));
        // Another process, with a shared object cache, so the change shows at once.
        $hash_of = function (): string {
            $this->meta[self::ID]['_ada_remediation_badge'] = 'pending';
            $this->meta[self::ID]['_ada_remediation_id'] = 'job-2';
            $this->cached = array();

            return 'hash-of-old-file';
        };

        $report = $this->reconciler(self::finished(), null, $hash_of)->run(array(self::ID));

        $this->assertSame(1, $report->count(Batch_Report::IN_PROGRESS));
        $this->assertSame('job-2', $this->meta[self::ID]['_ada_remediation_id']);
        $this->assertSame(array(), $this->applied);
    }

    public function test_an_applied_result_left_pending_gets_its_badge_back(): void
    {
        $this->waiting('pending', array('_ada_remediation_id' => 'job-1', '_ada_remediation_applied_id' => 'job-1'));

        $this->assertSame(Batch_Report::BADGE_RESTORED, $this->outcome(self::finished()));
        $this->assertSame('dark-green', $this->meta[self::ID]['_ada_remediation_badge']);
        $this->assertSame(array(), $this->applied);
    }

    /**
     * The error badge is explained by the newest error row, so restoring it writes a row with no
     * reason, before the badge: otherwise an older submit's reason would be shown for this job.
     *
     * @dataProvider restored_badges
     */
    public function test_a_restored_error_badge_is_logged_with_no_reason(string $status, string $badge, array $logged): void
    {
        $this->waiting('pending', array('_ada_remediation_id' => 'job-1', '_ada_remediation_applied_id' => 'job-1'));
        $job = self::answer(array('id' => 'job-1', 'status' => $status, 'pipeline_version' => '5.20.0', 'verification_results' => array()));

        $this->assertSame(Batch_Report::BADGE_RESTORED, $this->outcome($job));
        $this->assertSame($badge, $this->meta[self::ID]['_ada_remediation_badge']);
        $this->assertSame($logged, array_map(
            static fn (array $row): array => array($row['remediation_id'], $row['content_hash'], $row['badge'], $row['warning_message'], $row['badge_then']),
            $this->logged
        ));
    }

    public function restored_badges(): array
    {
        return array(
            'a job that errored' => array('error', 'error', array(array('job-1', 'hash-of-file', 'error', null, 'pending'))),
            'a job that passed' => array('compliant', 'dark-green', array()),
        );
    }

    public function test_a_trashed_file_is_not_looked_up(): void
    {
        $this->post_status = 'trash';
        $this->waiting('error');

        $this->assertSame(Batch_Report::SKIPPED, $this->outcome(self::finished()));
        $this->assertSame(array(), $this->looked_up);
    }

    public function test_a_file_trashed_during_the_lookup_is_left_alone(): void
    {
        $this->waiting('pending', array('_ada_remediation_id' => 'job-1'));

        $outcome = $this->outcome(self::finished(), function (): void {
            $this->post_status = 'trash';
        });

        $this->assertSame(Batch_Report::SKIPPED, $outcome);
        $this->assertSame(array(), $this->applied);
    }

    /**
     * Its submit may only be late: writing the old badge back would cancel it.
     *
     * @dataProvider overdue_badges
     */
    public function test_an_overdue_resubmit_keeps_its_badge(string $badge): void
    {
        $this->waiting($badge, array('_ada_remediation_submitted_at' => time() - 3600, '_ada_remediation_applied_id' => 'job-1'));

        $this->assertSame(Batch_Report::ALREADY_APPLIED, $this->outcome(self::finished()));
        $this->assertSame($badge, $this->meta[self::ID]['_ada_remediation_badge']);
    }

    public function overdue_badges(): array
    {
        return array(array('queued'), array('retrying'));
    }

    public function test_an_unreadable_file_fails_without_a_lookup(): void
    {
        $this->waiting('error');
        $reconciler = new Reconciler(
            fn () => $this->fail('looked up'),
            fn () => null
        );

        $this->assertSame(1, $reconciler->run(array(self::ID))->count(Batch_Report::FAILED));
    }

    public function test_a_dry_run_looks_nothing_up(): void
    {
        $this->waiting('pending');

        $report = $this->reconciler(self::finished())->run(array(self::ID), true);

        $this->assertSame(1, $report->count(Batch_Report::WOULD_CHECK));
        $this->assertSame(array(), $this->looked_up);
    }

    public function test_it_waits_between_lookups_and_stops_at_a_rate_limit(): void
    {
        foreach (array(1, 2, 3) as $id) {
            $this->meta[$id] = array('_ada_remediation_badge' => 'pending');
        }
        $answers = array(self::answer(array(), 404), self::answer(array(), 429));
        $reconciler = new Reconciler(
            function () use (&$answers) {
                return Status_Result::from_response(array_shift($answers));
            },
            fn () => 'hash',
            function (int $seconds): void {
                $this->slept[] = $seconds;
            }
        );

        $report = $reconciler->run(array(1, 2, 3), false, 7);

        $this->assertSame(array(7), $this->slept);
        $this->assertSame(2, $report->total());
        $this->assertSame(Batch_Report::STOP_RATE_LIMITED, $report->stopped_because());
        $this->assertSame(1, $report->resume_after_id());
    }

    public function test_it_stops_after_too_many_failures_in_a_row(): void
    {
        foreach (array(1, 2, 3) as $id) {
            $this->meta[$id] = array('_ada_remediation_badge' => 'pending');
        }

        $report = $this->reconciler(self::answer(array(), 500))->run(array(1, 2, 3), false, 0, 2);

        $this->assertSame(2, $report->total());
        $this->assertSame(Batch_Report::STOP_TOO_MANY_FAILURES, $report->stopped_because());
        $this->assertSame(1, $report->exit_code());
    }
}

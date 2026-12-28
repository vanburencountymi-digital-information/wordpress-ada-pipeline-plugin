<?php

namespace AdaRemediationClient\Tests;

use AdaRemediationClient\Bulk_Loop;
use AdaRemediationClient\Batch_Report;
use AdaRemediationClient\Batch_Runner;
use AdaRemediationClient\Submission_State_Service;
use AdaRemediationClient\Submit_Result;
use PHPUnit\Framework\TestCase;

class Batch_RunnerTest extends TestCase
{
    /** @var int[] Files the fake pipeline was asked about, in order. */
    private array $submitted = array();

    /** @var int[] Seconds the runner slept for. */
    private array $slept = array();

    /**
     * @param array<int, Submit_Result> $results   Per file; any file not listed is submitted.
     * @param array<int, string>        $badges    Per file; any file not listed has no badge.
     * @param int[]                     $in_flight Files another submit is already working on.
     * @param int[]                     $not_pdfs  Files that are not PDFs.
     */
    private function runner(array $results = array(), array $badges = array(), array $in_flight = array(), array $not_pdfs = array()): Batch_Runner
    {
        return new Batch_Runner(
            function (int $id, callable $still_wanted) use ($results): Submit_Result {
                // Like the real claim: ask once it is held, and send nothing if the answer is no.
                if (!$still_wanted()) {
                    return Submit_Result::refused();
                }

                $this->submitted[] = $id;
                return $results[$id] ?? Submit_Result::submitted();
            },
            static fn (int $id): string => $badges[$id] ?? '',
            function (int $seconds): void {
                $this->slept[] = $seconds;
            },
            static fn (int $id): bool => in_array($id, $in_flight, true),
            static fn (int $id): bool => !in_array($id, $not_pdfs, true)
        );
    }

    public function test_it_submits_each_file_in_order_and_counts_them(): void
    {
        $report = $this->runner()->run(array(3, 5, 8));

        $this->assertSame(array(3, 5, 8), $this->submitted);
        $this->assertSame(3, $report->count(Batch_Report::IMPORTED));
        $this->assertSame(0, $report->exit_code());
    }

    public function test_an_empty_list_does_nothing(): void
    {
        $report = $this->runner()->run(array());

        $this->assertSame(array(), $this->submitted);
        $this->assertSame(0, $report->total());
    }

    /**
     * @dataProvider dry_and_real_runs
     */
    public function test_a_file_that_is_not_a_pdf_is_skipped_and_not_sent(bool $dry_run, string $others): void
    {
        $report = $this->runner(array(), array(), array(), array(5))->run(array(3, 5), $dry_run);

        $this->assertSame(array(3 => $others, 5 => Batch_Report::SKIPPED), $report->outcomes());
        $this->assertNotContains(5, $this->submitted);
    }

    public function dry_and_real_runs(): array
    {
        return array(
            'dry run' => array(true, Batch_Report::WOULD_IMPORT),
            'real run' => array(false, Batch_Report::IMPORTED),
        );
    }

    /**
     * @dataProvider result_badges
     */
    public function test_a_file_that_already_has_a_result_is_counted_and_not_sent_again(string $badge): void
    {
        $report = $this->runner(array(), array(5 => $badge))->run(array(3, 5, 8));

        $this->assertSame(array(3, 8), $this->submitted);
        $this->assertSame(Batch_Report::ALREADY_IMPORTED, $report->outcomes()[5]);
    }

    public function result_badges(): array
    {
        return [
            'dark green' => [Submission_State_Service::BADGE_DARK_GREEN],
            'light green' => [Submission_State_Service::BADGE_LIGHT_GREEN],
            'yellow' => [Submission_State_Service::BADGE_YELLOW],
            'red' => [Submission_State_Service::BADGE_RED],
        ];
    }

    public function test_a_file_another_submit_is_working_on_is_counted_and_not_sent_again(): void
    {
        $report = $this->runner(array(), array(), array(5))->run(array(3, 5, 8));

        $this->assertSame(array(3, 8), $this->submitted);
        $this->assertSame(Batch_Report::IN_PROGRESS, $report->outcomes()[5]);
    }

    public function test_a_file_that_gets_a_result_after_it_was_checked_is_not_sent(): void
    {
        // The badge is empty when the runner looks, and a result by the time the claim is held.
        $reads = array();
        $runner = new Batch_Runner(
            function (int $id, callable $still_wanted): Submit_Result {
                if (!$still_wanted()) {
                    return Submit_Result::refused();
                }

                $this->submitted[] = $id;
                return Submit_Result::submitted();
            },
            static function (int $id) use (&$reads): string {
                $reads[$id] = ($reads[$id] ?? 0) + 1;
                return 1 === $reads[$id] ? '' : Submission_State_Service::BADGE_DARK_GREEN;
            },
            function (int $seconds): void {
            },
            static fn (int $id): bool => false,
            static fn (int $id): bool => true
        );

        $report = $runner->run(array(5));

        $this->assertSame(array(), $this->submitted);
        $this->assertSame(Batch_Report::SKIPPED, $report->outcomes()[5]);
    }

    public function test_the_check_inside_the_claim_does_not_mistake_the_claim_itself_for_work_in_progress(): void
    {
        // is_in_flight() is true while the caller's own claim is held, so asking it there would
        // block every send. The check inside the claim looks at the result badge only.
        $in_flight_calls = 0;
        $runner = new Batch_Runner(
            function (int $id, callable $still_wanted): Submit_Result {
                $this->submitted[] = $id;
                $this->assertTrue($still_wanted());
                return Submit_Result::submitted();
            },
            static fn (int $id): string => '',
            function (int $seconds): void {
            },
            static function (int $id) use (&$in_flight_calls): bool {
                $in_flight_calls++;
                return false;
            },
            static fn (int $id): bool => true
        );

        $runner->run(array(5));

        $this->assertSame(1, $in_flight_calls, 'Asked once, before the claim, and not again inside it.');
    }

    /**
     * @dataProvider sendable_badges
     */
    public function test_a_file_with_no_badge_or_an_error_badge_is_sent(string $badge): void
    {
        $this->runner(array(), array(5 => $badge))->run(array(5));

        $this->assertSame(array(5), $this->submitted);
    }

    public function sendable_badges(): array
    {
        return [
            'none' => [''],
            'error' => [Submission_State_Service::BADGE_ERROR],
        ];
    }

    public function test_a_file_with_no_finished_result_is_not_a_failure_and_the_run_goes_on(): void
    {
        $report = $this->runner(array(5 => Submit_Result::not_imported()))->run(array(3, 5, 8));

        $this->assertSame(array(3, 5, 8), $this->submitted);
        $this->assertSame(Batch_Report::NOT_IMPORTED, $report->outcomes()[5]);
        $this->assertSame(0, $report->exit_code());
    }

    public function test_a_refused_file_is_skipped_and_the_run_goes_on(): void
    {
        $report = $this->runner(array(5 => Submit_Result::refused()))->run(array(3, 5, 8));

        $this->assertSame(Batch_Report::SKIPPED, $report->outcomes()[5]);
        $this->assertSame(array(3, 5, 8), $this->submitted);
    }

    public function test_a_failure_is_counted_and_the_run_goes_on(): void
    {
        $report = $this->runner(array(5 => Submit_Result::failed()))->run(array(3, 5, 8));

        $this->assertSame(Batch_Report::FAILED, $report->outcomes()[5]);
        $this->assertSame(array(3, 5, 8), $this->submitted);
        $this->assertNull($report->stopped_because());
        $this->assertSame(1, $report->exit_code());
    }

    public function test_it_stops_after_too_many_failures_in_a_row(): void
    {
        $failed = Submit_Result::failed();
        $report = $this->runner(array(1 => $failed, 2 => $failed, 3 => $failed))->run(array(1, 2, 3, 4, 5), false, 0, 3);

        $this->assertSame(array(1, 2, 3), $this->submitted);
        $this->assertSame(Batch_Report::STOP_TOO_MANY_FAILURES, $report->stopped_because());
        $this->assertSame(3, $report->resume_after_id());
    }

    public function test_a_success_starts_the_count_of_failures_in_a_row_again(): void
    {
        $failed = Submit_Result::failed();
        $report = $this->runner(array(1 => $failed, 2 => $failed, 4 => $failed, 5 => $failed))->run(array(1, 2, 3, 4, 5), false, 0, 3);

        $this->assertSame(array(1, 2, 3, 4, 5), $this->submitted);
        $this->assertNull($report->stopped_because());
    }

    public function test_a_file_that_was_not_sent_does_not_break_the_run_of_failures(): void
    {
        $failed = Submit_Result::failed();
        $report = $this->runner(array(1 => $failed, 3 => $failed), array(2 => Submission_State_Service::BADGE_DARK_GREEN))->run(array(1, 2, 3), false, 0, 2);

        $this->assertSame(Batch_Report::STOP_TOO_MANY_FAILURES, $report->stopped_because());
    }

    public function test_it_stops_at_once_on_a_rate_limit_and_leaves_the_rest_alone(): void
    {
        $limited = Submit_Result::rate_limited(Submit_Result::LIMIT_RATE, 60);
        $report = $this->runner(array(5 => $limited))->run(array(3, 5, 8, 9));

        $this->assertSame(array(3, 5), $this->submitted);
        $this->assertSame(Batch_Report::RATE_LIMITED, $report->outcomes()[5]);
        $this->assertSame(Batch_Report::STOP_RATE_LIMITED, $report->stopped_because());
        $this->assertSame(3, $report->resume_after_id());
        $this->assertArrayNotHasKey(8, $report->outcomes());
    }

    public function test_a_dry_run_sends_nothing_and_says_what_it_would_do(): void
    {
        $report = $this->runner(array(), array(5 => Submission_State_Service::BADGE_DARK_GREEN), array(8))->run(array(3, 5, 8), true, 5);

        $this->assertSame(array(), $this->submitted);
        $this->assertSame(array(), $this->slept);
        $this->assertSame(
            array(
                3 => Batch_Report::WOULD_IMPORT,
                5 => Batch_Report::ALREADY_IMPORTED,
                8 => Batch_Report::IN_PROGRESS,
            ),
            $report->outcomes()
        );
    }

    public function test_it_waits_between_files_it_sends_but_not_before_the_first_or_after_the_last(): void
    {
        $this->runner()->run(array(3, 5, 8), false, 7);

        $this->assertSame(array(7, 7), $this->slept);
    }

    public function test_it_does_not_wait_for_files_it_did_not_send(): void
    {
        $this->runner(array(), array(5 => Submission_State_Service::BADGE_DARK_GREEN))->run(array(3, 5, 8), false, 7);

        $this->assertSame(array(7), $this->slept);
    }

    public function test_it_does_not_wait_when_no_wait_was_asked_for(): void
    {
        $this->runner()->run(array(3, 5, 8));

        $this->assertSame(array(), $this->slept);
    }

    public function test_it_tells_the_progress_callback_about_each_file_as_it_goes(): void
    {
        $seen = array();
        $this->runner(array(5 => Submit_Result::not_imported()))->run(
            array(3, 5),
            false,
            0,
            5,
            static function (int $id, string $outcome) use (&$seen): void {
                $seen[] = array($id, $outcome);
            }
        );

        $this->assertSame(array(array(3, Batch_Report::IMPORTED), array(5, Batch_Report::NOT_IMPORTED)), $seen);
    }

    public function test_by_default_it_stops_after_the_default_number_of_failures_in_a_row(): void
    {
        $failed = Submit_Result::failed();
        $ids = range(1, Bulk_Loop::DEFAULT_MAX_FAILURES + 2);
        $report = $this->runner(array_fill_keys($ids, $failed))->run($ids);

        $this->assertSame(Bulk_Loop::DEFAULT_MAX_FAILURES, count($this->submitted));
        $this->assertSame(Batch_Report::STOP_TOO_MANY_FAILURES, $report->stopped_because());
    }

    public function test_by_default_it_does_not_wait(): void
    {
        $this->assertSame(0, Batch_Runner::DEFAULT_SLEEP_SECONDS);

        $this->runner()->run(array(3, 5));

        $this->assertSame(array(), $this->slept);
    }

    /**
     * @dataProvider every_result
     */
    public function test_each_kind_of_result_is_counted_as_what_it_is(Submit_Result $result, string $expected): void
    {
        $report = $this->runner(array(5 => $result))->run(array(5));

        $this->assertSame($expected, $report->outcomes()[5]);
    }

    public function every_result(): array
    {
        return [
            'submitted' => [Submit_Result::submitted(), Batch_Report::IMPORTED],
            'not imported' => [Submit_Result::not_imported(), Batch_Report::NOT_IMPORTED],
            'refused' => [Submit_Result::refused(), Batch_Report::SKIPPED],
            'failed' => [Submit_Result::failed(), Batch_Report::FAILED],
            'rate limited' => [Submit_Result::rate_limited(Submit_Result::LIMIT_RATE, 60), Batch_Report::RATE_LIMITED],
        ];
    }

    public function test_every_kind_of_result_there_is_has_a_case_above(): void
    {
        // Fails when Submit_Result gains an outcome, so the runner can't quietly call it a failure.
        $outcomes = array();
        foreach ((new \ReflectionClass(Submit_Result::class))->getConstants() as $name => $value) {
            if (0 !== strpos($name, 'LIMIT_') && 0 !== strpos($name, 'QUOTA_') && 0 !== strpos($name, 'MAX_')) {
                $outcomes[] = $value;
            }
        }
        $covered = array_map(static fn (array $case): string => $case[0]->outcome(), $this->every_result());

        sort($outcomes);
        sort($covered);
        $this->assertSame($outcomes, $covered);
    }
}

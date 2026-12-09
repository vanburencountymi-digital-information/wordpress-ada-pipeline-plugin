<?php

namespace AdaRemediationClient\Tests;

use AdaRemediationClient\Batch_Report;
use PHPUnit\Framework\TestCase;

class Batch_ReportTest extends TestCase
{
    public function test_an_empty_report_has_nothing_in_it_and_exits_clean(): void
    {
        $report = new Batch_Report();

        $this->assertSame(0, $report->total());
        $this->assertNull($report->resume_after_id());
        $this->assertNull($report->stopped_because());
        $this->assertSame(0, $report->exit_code());
    }

    public function test_it_counts_each_outcome_and_keeps_the_files_in_order(): void
    {
        $report = new Batch_Report();
        $report->add(3, Batch_Report::IMPORTED);
        $report->add(5, Batch_Report::NOT_IMPORTED);
        $report->add(8, Batch_Report::IMPORTED);

        $this->assertSame(2, $report->count(Batch_Report::IMPORTED));
        $this->assertSame(1, $report->count(Batch_Report::NOT_IMPORTED));
        $this->assertSame(0, $report->count(Batch_Report::FAILED));
        $this->assertSame(3, $report->total());
        $this->assertSame(array(3 => Batch_Report::IMPORTED, 5 => Batch_Report::NOT_IMPORTED, 8 => Batch_Report::IMPORTED), $report->outcomes());
    }

    public function test_a_failure_makes_the_exit_code_non_zero(): void
    {
        $report = new Batch_Report();
        $report->add(3, Batch_Report::FAILED);

        $this->assertSame(1, $report->exit_code());
    }

    public function test_stopping_early_makes_the_exit_code_non_zero_and_names_the_reason(): void
    {
        $report = new Batch_Report();
        $report->add(3, Batch_Report::IMPORTED);
        $report->stop(Batch_Report::STOP_RATE_LIMITED);

        $this->assertSame(Batch_Report::STOP_RATE_LIMITED, $report->stopped_because());
        $this->assertSame(1, $report->exit_code());
    }

    /**
     * @dataProvider clean_outcomes
     */
    public function test_these_outcomes_are_not_a_problem(string $outcome): void
    {
        $report = new Batch_Report();
        $report->add(3, $outcome);

        $this->assertSame(0, $report->exit_code());
    }

    public function clean_outcomes(): array
    {
        return [
            'imported' => [Batch_Report::IMPORTED],
            'not imported' => [Batch_Report::NOT_IMPORTED],
            'already imported' => [Batch_Report::ALREADY_IMPORTED],
            'in progress' => [Batch_Report::IN_PROGRESS],
            'skipped' => [Batch_Report::SKIPPED],
            'would import' => [Batch_Report::WOULD_IMPORT],
        ];
    }

    public function test_resume_is_after_the_last_file_that_was_dealt_with(): void
    {
        $report = new Batch_Report();
        $report->add(3, Batch_Report::IMPORTED);
        $report->add(5, Batch_Report::FAILED);

        $this->assertSame(5, $report->resume_after_id());
    }

    public function test_a_rate_limited_file_was_not_dealt_with_so_resume_is_before_it(): void
    {
        $report = new Batch_Report();
        $report->add(3, Batch_Report::IMPORTED);
        $report->add(5, Batch_Report::RATE_LIMITED);

        $this->assertSame(3, $report->resume_after_id());
    }

    public function test_when_the_first_file_is_rate_limited_there_is_nowhere_to_resume_from(): void
    {
        $report = new Batch_Report();
        $report->add(5, Batch_Report::RATE_LIMITED);

        $this->assertNull($report->resume_after_id());
    }

    public function test_the_summary_lists_only_what_happened(): void
    {
        $report = new Batch_Report();
        $report->add(3, Batch_Report::IMPORTED);
        $report->add(5, Batch_Report::ALREADY_IMPORTED);
        $report->add(8, Batch_Report::ALREADY_IMPORTED);

        $text = implode("\n", $report->summary_lines());

        $this->assertStringContainsString('3 files', $text);
        $this->assertStringContainsString('Imported (result found): 1', $text);
        $this->assertStringContainsString('Already imported: 2', $text);
        $this->assertStringNotContainsString('Failed', $text);
    }

    public function test_the_summary_says_why_it_stopped_and_where_to_pick_up(): void
    {
        $report = new Batch_Report();
        $report->add(3, Batch_Report::IMPORTED);
        $report->add(5, Batch_Report::RATE_LIMITED);
        $report->stop(Batch_Report::STOP_RATE_LIMITED);

        $text = implode("\n", $report->summary_lines());

        $this->assertStringContainsString('rate limit', $text);
        $this->assertStringContainsString('--after-id=3', $text);
    }

    public function test_a_stop_reason_it_has_no_message_for_is_named_not_mistaken_for_another(): void
    {
        $report = new Batch_Report();
        $report->add(3, Batch_Report::IMPORTED);
        $report->stop('something_new');

        $text = implode("\n", $report->summary_lines());

        $this->assertStringContainsString('something_new', $text);
        $this->assertStringNotContainsString('failed in a row', $text);
        $this->assertStringNotContainsString('rate limit', $text);
    }

    public function test_the_stop_reason_for_too_many_failures_says_so(): void
    {
        $report = new Batch_Report();
        $report->add(3, Batch_Report::FAILED);
        $report->stop(Batch_Report::STOP_TOO_MANY_FAILURES);

        $this->assertStringContainsString('failed in a row', implode("\n", $report->summary_lines()));
    }

    public function test_the_summary_never_says_submitted_because_nothing_is_submitted(): void
    {
        $report = new Batch_Report();
        foreach (array(Batch_Report::IMPORTED, Batch_Report::WOULD_IMPORT, Batch_Report::NOT_IMPORTED) as $id => $outcome) {
            $report->add($id + 1, $outcome);
        }

        $this->assertStringNotContainsStringIgnoringCase('submit', implode("\n", $report->summary_lines()));
    }
}

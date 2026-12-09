<?php

namespace AdaRemediationClient\Tests;

use AdaRemediationClient\Batch_Command;
use AdaRemediationClient\Batch_Runner;
use AdaRemediationClient\Bulk_Sources;
use WP_Mock;
use WP_Mock\Tools\TestCase;

class Batch_CommandTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        WP_Mock::userFunction('esc_html', array('return_arg' => 0));
    }

    public function test_a_source_with_a_limit_is_a_small_batch(): void
    {
        $options = Batch_Command::parse_options(array('documents'), array('limit' => '10'));

        $this->assertSame('documents', $options['source']);
        $this->assertSame(10, $options['limit']);
        $this->assertNull($options['ids']);
        $this->assertNull($options['after_id']);
        $this->assertFalse($options['dry_run']);
        $this->assertSame(Batch_Runner::DEFAULT_SLEEP_SECONDS, $options['sleep']);
        $this->assertSame(Batch_Runner::DEFAULT_MAX_FAILURES, $options['max_failures']);
    }

    public function test_every_option_is_read(): void
    {
        $options = Batch_Command::parse_options(
            array('documents'),
            array('limit' => '10', 'after-id' => '40', 'dry-run' => true, 'sleep' => '3', 'max-failures' => '2')
        );

        $this->assertSame(40, $options['after_id']);
        $this->assertTrue($options['dry_run']);
        $this->assertSame(3, $options['sleep']);
        $this->assertSame(2, $options['max_failures']);
    }

    public function test_the_whole_list_needs_all_to_be_said_so(): void
    {
        $options = Batch_Command::parse_options(array('documents'), array('all' => true));

        $this->assertNull($options['limit']);
    }

    public function test_ids_are_read_in_the_order_given_without_repeats(): void
    {
        $options = Batch_Command::parse_options(array(), array('ids' => '15, 12,15,40'));

        $this->assertSame(array(15, 12, 40), $options['ids']);
        $this->assertNull($options['source']);
    }

    /**
     * @dataProvider bad_arguments
     */
    public function test_arguments_that_make_no_sense_are_refused_with_a_reason(array $args, array $assoc, string $reason): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($reason);

        Batch_Command::parse_options($args, $assoc);
    }

    public function bad_arguments(): array
    {
        return [
            'nothing to work on' => [array(), array(), 'source or --ids'],
            'a source and ids' => [array('documents'), array('ids' => '1', 'limit' => '2'), 'not both'],
            'a source with no limit and no all' => [array('documents'), array(), '--limit'],
            'a limit and all' => [array('documents'), array('limit' => '5', 'all' => true), '--limit or --all'],
            'a limit of zero' => [array('documents'), array('limit' => '0'), '--limit'],
            'a limit of text' => [array('documents'), array('limit' => 'ten'), '--limit'],
            'a negative after-id' => [array('documents'), array('limit' => '5', 'after-id' => '-1'), '--after-id'],
            'text after-id' => [array('documents'), array('limit' => '5', 'after-id' => 'x'), '--after-id'],
            'a negative sleep' => [array('documents'), array('limit' => '5', 'sleep' => '-1'), '--sleep'],
            'max-failures of zero' => [array('documents'), array('limit' => '5', 'max-failures' => '0'), '--max-failures'],
            'ids with a limit' => [array(), array('ids' => '1,2', 'limit' => '1'), '--ids'],
            'ids with after-id' => [array(), array('ids' => '1,2', 'after-id' => '1'), '--ids'],
            'ids with all' => [array(), array('ids' => '1,2', 'all' => true), '--ids'],
            'an empty ids list' => [array(), array('ids' => ''), '--ids'],
            'ids with junk' => [array(), array('ids' => '1,abc'), '--ids'],
            'ids with zero' => [array(), array('ids' => '1,0'), '--ids'],
        ];
    }

    /**
     * @dataProvider number_messages
     */
    public function test_a_bad_number_says_what_the_flag_needs(array $assoc, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        Batch_Command::parse_options(array('documents'), $assoc + array('limit' => '5'));
    }

    public function number_messages(): array
    {
        return [
            '--limit needs 1 or more' => [array('limit' => '0'), '--limit must be a whole number of 1 or more.'],
            '--max-failures needs 1 or more' => [array('max-failures' => '0'), '--max-failures must be a whole number of 1 or more.'],
            '--after-id allows 0, so it needs 0 or more' => [array('after-id' => '-1'), '--after-id must be a whole number of 0 or more.'],
            '--sleep allows 0, so it needs 0 or more' => [array('sleep' => 'x'), '--sleep must be a whole number of 0 or more.'],
        ];
    }

    public function test_zero_is_fine_for_after_id_and_sleep_but_not_for_limit_or_max_failures(): void
    {
        $options = Batch_Command::parse_options(array('documents'), array('limit' => '1', 'after-id' => '0', 'sleep' => '0', 'max-failures' => '1'));

        $this->assertSame(0, $options['after_id']);
        $this->assertSame(0, $options['sleep']);
    }

    public function test_selecting_by_source_passes_the_limit_and_after_id_to_it(): void
    {
        $seen = null;
        WP_Mock::onFilter(Bulk_Sources::FILTER)->with(array())->reply(array(
            'documents' => static function (array $args) use (&$seen): array {
                $seen = $args;
                return array(41, 42);
            },
        ));

        $ids = Batch_Command::selected_ids(Batch_Command::parse_options(array('documents'), array('limit' => '2', 'after-id' => '40')));

        $this->assertSame(array(41, 42), $ids);
        $this->assertSame(array(Bulk_Sources::ARG_LIMIT => 2, Bulk_Sources::ARG_AFTER_ID => 40), $seen);
    }

    public function test_selecting_the_whole_list_passes_no_limit(): void
    {
        $seen = null;
        WP_Mock::onFilter(Bulk_Sources::FILTER)->with(array())->reply(array(
            'documents' => static function (array $args) use (&$seen): array {
                $seen = $args;
                return array();
            },
        ));

        Batch_Command::selected_ids(Batch_Command::parse_options(array('documents'), array('all' => true)));

        $this->assertSame(array(), $seen);
    }

    public function test_selecting_by_ids_does_not_ask_a_source(): void
    {
        WP_Mock::onFilter(Bulk_Sources::FILTER)->with(array())->reply(array());

        $ids = Batch_Command::selected_ids(Batch_Command::parse_options(array(), array('ids' => '9,4')));

        $this->assertSame(array(9, 4), $ids);
    }
}

<?php

namespace AdaRemediationClient\Tests;

use AdaRemediationClient\Bulk_Loop;
use AdaRemediationClient\Reconcile_Command;
use AdaRemediationClient\Reconciler;
use AdaRemediationClient\Batch_Runner;
use WP_Mock;
use WP_Mock\Tools\TestCase;

class Reconcile_CommandTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        WP_Mock::userFunction('esc_html', array('return_arg' => 0));
    }

    public function test_no_arguments_means_every_waiting_file(): void
    {
        $this->assertSame(
            array(
                'ids' => null,
                'limit' => null,
                'after_id' => 0,
                'dry_run' => false,
                'sleep' => Reconciler::DEFAULT_SLEEP_SECONDS,
                'max_failures' => Bulk_Loop::DEFAULT_MAX_FAILURES,
            ),
            Reconcile_Command::parse_options(array(), array())
        );
    }

    public function test_every_option_is_read(): void
    {
        $options = Reconcile_Command::parse_options(array(), array('limit' => '5', 'after-id' => '9', 'dry-run' => true, 'sleep' => '0', 'max-failures' => '2'));

        $this->assertSame(array(null, 5, 9, true, 0, 2), array_values($options));
    }

    public function test_ids_are_read(): void
    {
        $this->assertSame(array(12, 15), Reconcile_Command::parse_options(array(), array('ids' => '12,15'))['ids']);
    }

    /**
     * @dataProvider bad_arguments
     */
    public function test_bad_arguments_are_refused(array $args, array $assoc): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Reconcile_Command::parse_options($args, $assoc);
    }

    public function bad_arguments(): array
    {
        return array(
            'a source' => array(array('documents'), array()),
            'ids and limit' => array(array(), array('ids' => '1', 'limit' => '2')),
            'ids and after-id' => array(array(), array('ids' => '1', 'after-id' => '2')),
            'a limit of zero' => array(array(), array('limit' => '0')),
        );
    }
}

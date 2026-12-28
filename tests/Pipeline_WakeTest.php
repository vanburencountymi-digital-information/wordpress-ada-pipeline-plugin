<?php

namespace AdaRemediationClient\Tests;

use AdaRemediationClient\Pipeline_Wake;
use WP_Mock;
use WP_Mock\Tools\TestCase;

class Pipeline_WakeTest extends TestCase
{
    private int $now = 1000;

    private int $pings = 0;

    public function setUp(): void
    {
        parent::setUp();

        WP_Mock::userFunction('is_wp_error', array('return' => fn ($thing) => $thing instanceof \WP_Error));
        WP_Mock::userFunction('wp_remote_retrieve_body', array('return' => fn (array $response) => $response['body']));
    }

    /** @param array $answers Returned in turn; the last one repeats. */
    private function wake(array $answers): Pipeline_Wake
    {
        return new Pipeline_Wake(
            function () use ($answers) {
                return $answers[min($this->pings++, count($answers) - 1)];
            },
            function (int $seconds): void {
                $this->now += $seconds;
            },
            fn () => $this->now
        );
    }

    public function test_it_keeps_pinging_until_the_pipeline_answers(): void
    {
        $answers = array(new \WP_Error('http', 'timed out'), array('body' => 'Service Unavailable'), array('body' => 'pong!'));

        $this->assertTrue($this->wake($answers)->wake());
        $this->assertSame(3, $this->pings);
    }

    public function test_it_gives_up_after_two_minutes(): void
    {
        $this->assertFalse($this->wake(array(array('body' => '<html>not the pipeline</html>')))->wake());
        $this->assertSame(1120, $this->now);
    }
}

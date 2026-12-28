<?php

/**
 * Stands in for WP-CLI, which the test image does not have. Only load it in a test that runs in its
 * own process, and alias it to WP_CLI there.
 */

namespace AdaRemediationClient\Tests;

class WpCliStub
{
    public static function error(string $message): void
    {
        throw new \DomainException($message);
    }
}

<?php

namespace AdaRemediationClient\Tests;

use AdaRemediationClient\Bulk_Sources;
use WP_Mock;
use WP_Mock\Tools\TestCase;

class Bulk_SourcesTest extends TestCase
{
    public function setUp(): void
    {
        parent::setUp();

        WP_Mock::userFunction('esc_html', array('return_arg' => 0));
    }

    /**
     * @param mixed $sources What the filter returns.
     */
    private function register($sources): void
    {
        WP_Mock::onFilter(Bulk_Sources::FILTER)->with(array())->reply($sources);
    }

    public function test_the_limit_argument_is_called_limit(): void
    {
        // The README documents this key for source authors, so it must not change by accident.
        $this->assertSame('limit', Bulk_Sources::ARG_LIMIT);
    }

    public function test_with_no_source_registered_nothing_is_available(): void
    {
        $this->register(array());

        $this->assertSame(array(), Bulk_Sources::names());
    }

    public function test_names_lists_every_registered_source(): void
    {
        $this->register(array(
            'documents' => static fn (array $args): array => array(),
            'media' => static fn (array $args): array => array(),
        ));

        $this->assertSame(array('documents', 'media'), Bulk_Sources::names());
    }

    /**
     * @dataProvider bad_registrations
     */
    public function test_a_badly_registered_source_is_refused_loudly($sources): void
    {
        $this->register($sources);

        $this->expectException(\InvalidArgumentException::class);

        Bulk_Sources::names();
    }

    public function bad_registrations(): array
    {
        return [
            'the filter returns a string' => ['documents'],
            'a source that is not callable' => [array('documents' => 'no_such_function_anywhere')],
            'a source with a numeric name' => [array(0 => static fn (array $args): array => array())],
            'a source with an empty name' => [array('' => static fn (array $args): array => array())],
        ];
    }

    public function test_attachment_ids_asks_the_named_source_with_the_arguments_given(): void
    {
        $seen = null;
        $this->register(array(
            'documents' => static function (array $args) use (&$seen): array {
                $seen = $args;
                return array(7, 9);
            },
        ));

        $ids = Bulk_Sources::attachment_ids('documents', array(Bulk_Sources::ARG_LIMIT => 5));

        $this->assertSame(array(7, 9), $ids);
        $this->assertSame(array(Bulk_Sources::ARG_LIMIT => 5), $seen);
    }

    public function test_attachment_ids_for_an_unknown_source_throws_and_names_the_ones_there_are(): void
    {
        $this->register(array('documents' => static fn (array $args): array => array()));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('documents');

        Bulk_Sources::attachment_ids('media');
    }

    public function test_attachment_ids_for_an_unknown_source_with_none_registered_says_so(): void
    {
        $this->register(array());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('No bulk source is registered');

        Bulk_Sources::attachment_ids('documents');
    }

    /**
     * @dataProvider returned_ids
     */
    public function test_attachment_ids_are_whole_positive_numbers_without_repeats(array $returned, array $expected): void
    {
        $this->register(array('documents' => static fn (array $args): array => $returned));

        $this->assertSame($expected, Bulk_Sources::attachment_ids('documents'));
    }

    public function returned_ids(): array
    {
        return [
            'none' => [array(), array()],
            'ints kept in order' => [array(9, 3, 7), array(9, 3, 7)],
            'strings from the database become ints' => [array('12', '5'), array(12, 5)],
            'a repeat is dropped, the first one kept' => [array(4, 8, 4, '8'), array(4, 8)],
        ];
    }

    public function test_a_limit_is_passed_to_the_source_and_enforced_even_if_the_source_ignores_it(): void
    {
        $seen = null;
        $this->register(array(
            'documents' => static function (array $args) use (&$seen): array {
                $seen = $args;
                return array(1, 2, 3, 4, 5);
            },
        ));

        $ids = Bulk_Sources::attachment_ids('documents', array(Bulk_Sources::ARG_LIMIT => 2));

        $this->assertSame(array(1, 2), $ids);
        $this->assertSame(2, $seen[Bulk_Sources::ARG_LIMIT]);
    }

    public function test_the_source_gets_the_limit_as_a_whole_number_even_if_it_was_given_as_text(): void
    {
        $seen = null;
        $this->register(array(
            'documents' => static function (array $args) use (&$seen): array {
                $seen = $args;
                return array();
            },
        ));

        Bulk_Sources::attachment_ids('documents', array(Bulk_Sources::ARG_LIMIT => '5', 'status' => 'pending'));

        $this->assertSame(5, $seen[Bulk_Sources::ARG_LIMIT]);
        $this->assertSame('pending', $seen['status'], 'Other arguments pass through untouched.');
    }

    public function test_the_limit_counts_ids_kept_not_ids_returned(): void
    {
        $this->register(array('documents' => static fn (array $args): array => array(1, '1', 2, 2, 3)));

        $this->assertSame(array(1, 2), Bulk_Sources::attachment_ids('documents', array(Bulk_Sources::ARG_LIMIT => 2)));
    }

    public function test_without_a_limit_every_id_comes_back(): void
    {
        $this->register(array('documents' => static fn (array $args): array => array(1, 2, 3)));

        $this->assertSame(array(1, 2, 3), Bulk_Sources::attachment_ids('documents'));
    }

    /**
     * @dataProvider bad_limits
     */
    public function test_a_limit_that_is_not_a_positive_whole_number_is_refused_before_the_source_runs($limit): void
    {
        $called = false;
        $this->register(array(
            'documents' => static function (array $args) use (&$called): array {
                $called = true;
                return array();
            },
        ));

        try {
            Bulk_Sources::attachment_ids('documents', array(Bulk_Sources::ARG_LIMIT => $limit));
            $this->fail('A bad limit should throw.');
        } catch (\InvalidArgumentException $e) {
            $this->assertFalse($called);
        }
    }

    public function bad_limits(): array
    {
        return [
            'zero' => [0],
            'negative' => [-1],
            'text' => ['many'],
            'a fraction' => [2.5],
            'null' => [null],
        ];
    }

    /**
     * @dataProvider junk_ids
     */
    public function test_an_id_that_is_not_a_positive_whole_number_is_refused_loudly($junk): void
    {
        $this->register(array('documents' => static fn (array $args): array => array(3, $junk)));

        $this->expectException(\UnexpectedValueException::class);

        Bulk_Sources::attachment_ids('documents');
    }

    public function junk_ids(): array
    {
        return [
            'zero' => [0],
            'negative' => [-4],
            'a fraction' => [1.5],
            'text' => ['abc'],
            'null' => [null],
            'a list' => [array(1)],
        ];
    }

    public function test_a_source_that_does_not_return_a_list_is_refused_loudly(): void
    {
        $this->register(array('documents' => static fn (array $args) => 'oops'));

        $this->expectException(\UnexpectedValueException::class);

        Bulk_Sources::attachment_ids('documents');
    }
}

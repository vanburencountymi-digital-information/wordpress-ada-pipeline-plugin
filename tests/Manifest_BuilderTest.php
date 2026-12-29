<?php

namespace AdaRemediationClient\Tests;

use AdaRemediationClient\Manifest_Builder;
use PHPUnit\Framework\TestCase;

class Manifest_BuilderTest extends TestCase
{
    /**
     * A builder over made-up files: ID => what is known about it. Anything not said is a readable
     * PDF stored under "docs/<id>.pdf".
     *
     * @param array<int, array<string, mixed>> $files
     */
    private function builder(array $files = []): Manifest_Builder
    {
        $file = static fn (int $id): array => ($files[$id] ?? []) + [
            'is_pdf' => true,
            'key' => "docs/{$id}.pdf",
            'hash' => hash('sha256', "file {$id}"),
        ];

        return new Manifest_Builder(
            static fn (int $id): ?string => $file($id)['key'],
            static fn (int $id): ?string => $file($id)['hash'],
            static fn (int $id): bool => $file($id)['is_pdf']
        );
    }

    public function test_rows_are_numbered_from_the_lowest_attachment_id(): void
    {
        $manifest = $this->builder()->build([40, 7, 12]);

        $this->assertSame(
            [
                [1, 'docs/7.pdf', 7, hash('sha256', 'file 7')],
                [2, 'docs/12.pdf', 12, hash('sha256', 'file 12')],
                [3, 'docs/40.pdf', 40, hash('sha256', 'file 40')],
            ],
            $manifest['rows']
        );
        $this->assertSame([], $manifest['left_out']);
    }

    /**
     * @dataProvider unlistable_files
     */
    public function test_a_file_that_cannot_be_listed_is_left_out_with_the_reason(array $file, string $reason): void
    {
        $manifest = $this->builder([2 => $file])->build([1, 2, 3]);

        $this->assertSame([2 => $reason], $manifest['left_out']);
        // The numbering has no gap.
        $this->assertSame([[1, 1], [2, 3]], array_map(static fn (array $row): array => [$row[0], $row[2]], $manifest['rows']));
    }

    public static function unlistable_files(): array
    {
        $unusable = 'its bucket key is one remediate_manifest_pdfs_local would refuse';

        return [
            'not a PDF' => [['is_pdf' => false], 'not a PDF'],
            'not in a bucket' => [['key' => null], 'not in a bucket'],
            'not named .pdf' => [['key' => 'docs/report.doc'], $unusable],
            'a parent folder' => [['key' => 'docs/../report.pdf'], $unusable],
            'an empty part' => [['key' => 'docs//report.pdf'], $unusable],
            'a backslash' => [['key' => 'docs\\report.pdf'], $unusable],
            'a control character' => [['key' => "docs/re\nport.pdf"], $unusable],
            'a line separator' => [['key' => "docs/re\u{2028}port.pdf"], $unusable],
            'a paragraph separator' => [['key' => "docs/re\u{2029}port.pdf"], $unusable],
            'a key over 500 characters' => [['key' => str_repeat('a/', 248) . 'a.pdf'], $unusable],
            'not UTF-8' => [['key' => "docs/\xff.pdf"], $unusable],
            'a file name over 255 characters' => [['key' => 'docs/' . str_repeat('a', 252) . '.pdf'], $unusable],
            'the same key as an earlier file' => [['key' => 'docs/1.pdf'], 'same bucket key as attachment 1'],
            'unreadable' => [['hash' => null], 'could not be read'],
            'empty' => [['hash' => hash('sha256', '')], 'the file is empty'],
        ];
    }

    public function test_a_key_of_500_characters_is_fine(): void
    {
        $manifest = $this->builder([1 => ['key' => str_repeat('a/', 248) . '.pdf']])->build([1]);

        $this->assertSame([], $manifest['left_out']);
    }

    public function test_a_row_that_is_only_partly_written_is_reported(): void
    {
        stream_wrapper_register('filling-disk', Filling_Disk_Stream::class);

        try {
            // Room for the whole first row and part of the second.
            Filling_Disk_Stream::$room = 25;
            $stream = fopen('filling-disk://manifest', 'w');

            $written = Manifest_Builder::write_csv($stream, [[1, 'docs/a.pdf', 7, 'abc'], [2, 'docs/b.pdf', 9, 'def']]);
        } finally {
            stream_wrapper_unregister('filling-disk');
        }

        $this->assertFalse($written);
    }

    public function test_invisible_characters_the_pipeline_allows_are_listed(): void
    {
        // A soft hyphen and a zero-width joiner.
        $manifest = $this->builder([1 => ['key' => "docs/re\u{00AD}po\u{200D}rt.pdf"]])->build([1]);

        $this->assertSame([], $manifest['left_out']);
    }

    public function test_a_failed_write_is_reported(): void
    {
        $this->assertFalse(Manifest_Builder::write_csv(fopen('php://memory', 'r'), [[1, 'docs/a.pdf', 7, 'abc']]));
    }

    public function test_a_later_batch_carries_on_from_the_keys_already_listed(): void
    {
        $manifest = $this->builder([4 => ['key' => 'docs/a.pdf']])->build([3, 4], null, ['docs/a.pdf' => 1, 'docs/b.pdf' => 2]);

        $this->assertCount(1, $manifest['rows']);
        $this->assertSame([3, 'docs/3.pdf', 3], array_slice($manifest['rows'][0], 0, 3));
        $this->assertSame([4 => 'same bucket key as attachment 1'], $manifest['left_out']);
    }

    public function test_rows_can_be_had_as_named_entries_with_their_lines(): void
    {
        $this->assertSame(
            [['key' => 'docs/a, b.pdf', 'id' => 7, 'line' => "1,\"docs/a, b.pdf\",7,abc\n"]],
            Manifest_Builder::entries([[1, 'docs/a, b.pdf', 7, 'abc']])
        );
    }

    public function test_an_uppercase_extension_is_fine(): void
    {
        $manifest = $this->builder([1 => ['key' => 'docs/REPORT.PDF']])->build([1]);

        $this->assertSame([], $manifest['left_out']);
    }

    public function test_progress_is_told_about_each_file(): void
    {
        $seen = [];

        $this->builder([2 => ['key' => null]])->build([1, 2], static function (int $id, ?string $reason) use (&$seen): void {
            $seen[$id] = $reason;
        });

        $this->assertSame([1 => null, 2 => 'not in a bucket'], $seen);
    }

    public function test_the_csv_has_no_header_and_reads_back_as_written(): void
    {
        $stream = fopen('php://memory', 'w+');

        $written = Manifest_Builder::write_csv($stream, [[1, 'docs/a.pdf', 7, 'abc'], [2, 'docs/b, "final"\\.pdf', 9, 'def']]);
        $this->assertTrue($written);
        rewind($stream);

        $this->assertSame(
            "1,docs/a.pdf,7,abc\n2,\"docs/b, \"\"final\"\"\\.pdf\",9,def\n",
            stream_get_contents($stream)
        );
    }
}

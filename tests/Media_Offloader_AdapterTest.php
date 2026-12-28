<?php

namespace AdaRemediationClient\Tests;

use AdaRemediationClient\Media_Offloader_Adapter;
use WP_Mock;
use WP_Mock\Tools\TestCase;

class Media_Offloader_AdapterTest extends TestCase
{
    /**
     * @dataProvider attachments
     */
    public function test_bucket_key(array $meta, ?string $expected): void
    {
        WP_Mock::userFunction('get_post_meta', [
            'return' => static fn (int $id, string $key, bool $single) => $meta[$key] ?? '',
        ]);
        WP_Mock::userFunction('wp_basename', ['return' => static fn (string $path): string => basename($path)]);

        $this->assertSame($expected, Media_Offloader_Adapter::bucket_key(42));
    }

    public static function attachments(): array
    {
        $offloaded = ['advmo_offloaded' => '1', '_wp_attached_file' => '2026/10/Minutes.pdf'];

        return [
            'the folder the offloader recorded, and the file name as it is' => [
                $offloaded + ['advmo_path' => 'wp-content/uploads/2026/10/'],
                'wp-content/uploads/2026/10/Minutes.pdf',
            ],
            'a versioned folder' => [
                $offloaded + ['advmo_path' => 'wp-content/uploads/2026/10/1790000000/'],
                'wp-content/uploads/2026/10/1790000000/Minutes.pdf',
            ],
            'no folder: the top of the bucket' => [$offloaded + ['advmo_path' => ''], 'Minutes.pdf'],
            'a key never starts with a slash' => [$offloaded + ['advmo_path' => '/docs/'], 'docs/Minutes.pdf'],
            'not offloaded' => [['_wp_attached_file' => '2026/10/Minutes.pdf'], null],
            'no file recorded' => [['advmo_offloaded' => '1', 'advmo_path' => 'docs/'], null],
        ];
    }
}

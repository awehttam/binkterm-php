<?php

declare(strict_types=1);

use BinktermPHP\BbsDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BbsDirectoryWebsiteUrlTest extends TestCase
{
    public static function websiteProvider(): array
    {
        return [
            'null'              => [null, null],
            'blank'             => ['   ', ''],
            'bare hostname'     => ['bbs.example.com', 'http://bbs.example.com'],
            'host and port'     => ['bbs.example.com:8080', 'http://bbs.example.com:8080'],
            'path'              => ['example.com/bbs', 'http://example.com/bbs'],
            'surrounding space' => [' example.com ', 'http://example.com'],
            'protocol relative' => ['//example.com', 'http://example.com'],
            'http'              => ['http://example.com', 'http://example.com'],
            'https upper case'  => ['HTTPS://example.com', 'HTTPS://example.com'],
            'gemini'            => ['gemini://example.com', 'gemini://example.com'],
            'mailto'            => ['mailto:sysop@example.com', 'mailto:sysop@example.com'],
            'script scheme'     => ['javascript:alert(1)', 'http://javascript:alert(1)'],
        ];
    }

    #[DataProvider('websiteProvider')]
    public function testNormalizeWebsiteUrl(?string $input, ?string $expected): void
    {
        self::assertSame($expected, BbsDirectory::normalizeWebsiteUrl($input));
    }
}

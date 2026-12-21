<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use WordPress\Reprint\Server\DatabaseRowsReader;
use WordPress\Reprint\Server\Utils;

final class ExporterCompatibilityUtilitiesTest extends TestCase
{
    public function testRandomByteFallbackContract(): void
    {
        $bytes = Utils::generate_random_bytes(32);

        $this->assertSame(32, strlen($bytes));
    }

    public function testConnectionDsnKeepsEscapedSemicolonsAndEqualsInValues(): void
    {
        $this->assertSame(
            ['path' => '/tmp/local;site=one.sqlite', 'dbname' => 'local'],
            Utils::parse_pdo_dsn('mysql-on-sqlite:path=/tmp/local;;site=one.sqlite;dbname=local')
        );
        $this->assertSame(
            ['host' => '127.0.0.1', 'port' => '3307', 'dbname' => 'local'],
            Utils::parse_pdo_dsn('mysql:host=127.0.0.1; port=3307;dbname=local')
        );
    }

    public function testIntegerDivisionRoundsTowardZero(): void
    {
        $this->assertSame(2, Utils::integer_divide(7, 3));
        $this->assertSame(-2, Utils::integer_divide(-7, 3));
    }

    /**
     * @dataProvider source_versions
     * @param string $version Source SELECT VERSION() result.
     * @param bool   $expected Whether source queries may use FROM_BASE64().
     */
    public function testFromBase64SupportFollowsTheRealServerVersion(string $version, bool $expected): void
    {
        $this->assertSame($expected, DatabaseRowsReader::version_supports_from_base64($version));
    }

    /** @return array<string,array{string,bool}> Server version and expected support. */
    public static function source_versions(): array
    {
        return [
            'CentOS 7 MariaDB 5.5' => ['5.5.68-MariaDB', false],
            'MariaDB 10.6 behind the 5.5.5 prefix' => ['5.5.5-10.6.12-MariaDB', true],
            'MariaDB 10.0.4' => ['10.0.4-MariaDB', false],
            'MariaDB 10.0.5' => ['10.0.5-MariaDB', true],
            'MySQL 5.5' => ['5.5.62', false],
            'MySQL 8' => ['8.0.36', true],
        ];
    }
}

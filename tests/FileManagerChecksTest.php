<?php

declare(strict_types=1);

namespace Simflex\FileManager\Tests;

use PHPUnit\Framework\TestCase;
use Simflex\FileManager\Manager;
use Simflex\FileManager\Request;

class FileManagerChecksTest extends TestCase
{
    public function testHasCodeDetectsMarkupAcrossReadBoundary(): void
    {
        $sample = tempnam(sys_get_temp_dir(), 'simflex-fm-');
        self::assertIsString($sample);
        try {
            file_put_contents($sample, str_repeat('0', (1 << 20) + 8));
            self::assertFalse(Manager::hasCode($sample));

            file_put_contents($sample, str_repeat('0', (1 << 20) - 3) . '<html>Test</html>');
            self::assertTrue(Manager::hasCode($sample));
        } finally {
            unlink($sample);
        }
    }

    public function testAcceptsSameHostOriginOrReferer(): void
    {
        $root = sys_get_temp_dir() . '/simflex-fm-' . bin2hex(random_bytes(8));
        mkdir($root);
        try {
            $request = static function (string $name, array $headers) use ($root): array {
                $request = new Request(['method' => 'createDir'], ['name' => $name], [], [
                    'REQUEST_METHOD' => 'POST',
                    'HTTP_HOST' => 'files.example.test:8080',
                ] + $headers);
                return (new Manager($root, fn() => true, fn() => true, $request))->process();
            };

            self::assertSame(200, $request('origin', ['HTTP_ORIGIN' => 'http://files.example.test:8080'])[0]);
            self::assertSame(200, $request('referer', ['HTTP_REFERER' => 'http://files.example.test:8080/page'])[0]);
            [$status, $body] = $request('other', [
                'HTTP_ORIGIN' => 'http://other.example.test:8080',
                'HTTP_REFERER' => 'http://files.example.test:8080/page',
            ]);
            self::assertSame([403, 403], [$status, $body['error']['code']]);
            self::assertSame(403, $request('port', ['HTTP_ORIGIN' => 'http://files.example.test'])[0]);
            self::assertSame(403, $request('missing', [])[0]);
            self::assertSame(['.', '..', 'origin', 'referer'], scandir($root));
        } finally {
            foreach (new \FilesystemIterator($root) as $file) {
                rmdir($file->getPathname());
            }
            rmdir($root);
        }
    }
}

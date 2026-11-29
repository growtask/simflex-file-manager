<?php

declare(strict_types=1);

namespace Simflex\FileManager\Tests;

use PHPUnit\Framework\TestCase;

class FileManagerHttpTest extends TestCase
{
    private string $root;
    private string $baseUrl;
    /** @var resource|null */
    private $server = null;
    /** @var array<int, resource> */
    private array $pipes = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/simflex-fm-' . bin2hex(random_bytes(8));
        mkdir($this->root);
        $this->server = proc_open(
            [PHP_BINARY, '-d', 'post_max_size=1K', '-d', 'display_errors=0', '-S', '127.0.0.1:0', __DIR__ . '/fixtures/router.php'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $this->pipes,
            null,
            array_merge(getenv(), ['SIMFLEX_FM_TEST_ROOT' => $this->root]),
        );
        self::assertIsResource($this->server);
        $ready = [$this->pipes[2]];
        $write = $except = null;
        self::assertSame(1, stream_select($ready, $write, $except, 5));
        $notice = fgets($this->pipes[2]);
        self::assertIsString($notice);
        self::assertMatchesRegularExpression('~http://127\.0\.0\.1:\d+~', $notice);
        preg_match('~http://127\.0\.0\.1:\d+~', $notice, $match);
        $this->baseUrl = $match[0];
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            foreach ($this->pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($this->server);
        }
        foreach (new \FilesystemIterator($this->root) as $file) {
            unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testDownloadSendsExactBytesAndFilename(): void
    {
        $name = 'Отчёт 1.txt';
        $content = "Отчёт\r\n\x00";
        file_put_contents($this->root . '/' . $name, $content);
        [$headers, $body] = $this->request('download', ['path' => '/' . $name]);

        self::assertStringContainsString(' 200 ', $headers[0]);
        self::assertContains('Content-Type: application/octet-stream', $headers);
        self::assertContains('Content-Length: ' . strlen($content), $headers);
        self::assertContains('X-Content-Type-Options: nosniff', $headers);
        self::assertContains(
            "Content-Disposition: attachment; filename=\"_1.txt\"; filename*=UTF-8''" . rawurlencode($name),
            $headers,
        );
        self::assertSame($content, $body);

        [$headers, $body] = $this->request('download', ['path' => '/missing.txt']);
        self::assertStringContainsString(' 404 ', $headers[0]);
        self::assertSame(404, json_decode($body, true, flags: JSON_THROW_ON_ERROR)['error']['code']);
    }

    public function testUploadRejectsDisallowedNames(): void
    {
        $boundary = 'file-manager-tests';
        $body = '';
        foreach (['report.php', 'report.php.jpg', '.htaccess', 'report.bin', 'report.txt'] as $name) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"file[]\"; filename=\"$name\"\r\n"
                . "Content-Type: text/plain\r\n\r\nExample report\r\n";
        }
        $body .= "--$boundary--\r\n";

        [$headers, $response] = $this->request('upload', body: $body, contentType: 'multipart/form-data; boundary=' . $boundary);

        self::assertStringContainsString(' 200 ', $headers[0]);
        self::assertSame(['forbidden', 'forbidden', 'forbidden', 'forbidden', '/report.txt'], json_decode($response, true, flags: JSON_THROW_ON_ERROR)['items']);
        self::assertSame(['report.txt'], array_values(array_diff(scandir($this->root), ['.', '..'])));
    }

    public function testUploadReturns413WhenPhpDiscardsTheBody(): void
    {
        [$headers, $body] = $this->request('upload', body: str_repeat('a', 1025));

        self::assertStringContainsString(' 413 ', $headers[0]);
        self::assertSame(413, json_decode($body, true, flags: JSON_THROW_ON_ERROR)['error']['code']);
        self::assertSame(['.', '..'], scandir($this->root));
    }

    /** @return array{list<string>, string} */
    private function request(
        string $method,
        array $query = [],
        ?string $body = null,
        string $contentType = 'application/x-www-form-urlencoded',
    ): array {
        $options = ['ignore_errors' => true, 'timeout' => 5];
        if ($body !== null) {
            $options += [
                'method' => 'POST',
                'content' => $body,
                'header' => ['Sec-Fetch-Site: same-origin', 'Content-Type: ' . $contentType],
            ];
        }
        $context = stream_context_create(['http' => $options]);
        $stream = fopen($this->baseUrl . '/?' . http_build_query(['method' => $method] + $query), 'rb', false, $context);
        self::assertIsResource($stream);

        try {
            return [stream_get_meta_data($stream)['wrapper_data'], stream_get_contents($stream)];
        } finally {
            fclose($stream);
        }
    }
}

<?php

declare(strict_types=1);

namespace Webrium\Mcp\Tests\Unit\Http;

use Mcp\Server\Transport\CallbackStream;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Webrium\Mcp\Http\ResponseEmitter;

#[CoversClass(ResponseEmitter::class)]
final class ResponseEmitterTest extends TestCase
{
    /** @var list<array{string, bool, int}> */
    private array $headers = [];

    private function emitter(): ResponseEmitter
    {
        $this->headers = [];

        return new ResponseEmitter(
            function (string $line, bool $replace, int $status): void {
                $this->headers[] = [$line, $replace, $status];
            },
            chunkSize: 4,
            closeOutputBuffers: false,
        );
    }

    /**
     * @return list<string>
     */
    private function headerLines(): array
    {
        return array_column($this->headers, 0);
    }

    public function testStatusHeadersAndBodyAreSent(): void
    {
        $response = new Response(201, ['content-type' => 'application/json', 'X-Multi' => ['a', 'b']], '{"ok":true}');

        ob_start();
        $this->emitter()->emit($response);
        $output = ob_get_clean();

        $this->assertSame('{"ok":true}', $output);
        $this->assertSame(['HTTP/1.1 201 Created', true, 201], $this->headers[0]);
        $this->assertContains('Content-Type: application/json', $this->headerLines());
        $this->assertContains(['X-Multi: a', true, 201], $this->headers);
        $this->assertContains(['X-Multi: b', false, 201], $this->headers);
    }

    public function testNoBodyIsSentForNoContent(): void
    {
        ob_start();
        $this->emitter()->emit(new Response(204, [], 'ignored'));
        $output = ob_get_clean();

        $this->assertSame('', $output);
        $this->assertSame('HTTP/1.1 204 No Content', $this->headers[0][0]);
    }

    public function testEventStreamIsStreamedWithoutProxyBuffering(): void
    {
        $stream = new CallbackStream(static function (): void {
            echo "event: message\ndata: {\"id\":1}\n\n";
        });
        $response = new Response(200, ['Content-Type' => 'text/event-stream', 'Content-Length' => '99'], $stream);

        ob_start();
        $this->emitter()->emit($response);
        $output = ob_get_clean();

        $this->assertSame("event: message\ndata: {\"id\":1}\n\n", $output);
        $this->assertContains('X-Accel-Buffering: no', $this->headerLines());
        $this->assertContains('Cache-Control: no-cache', $this->headerLines());
        $this->assertNotContains('Content-Length: 99', $this->headerLines());
        $this->assertTrue(ResponseEmitter::isEventStream($response));
    }

    public function testInvalidChunkSizeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ResponseEmitter(static function (): void {
        }, 0);
    }
}

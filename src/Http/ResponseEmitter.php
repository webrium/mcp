<?php

declare(strict_types=1);

namespace Webrium\Mcp\Http;

use Psr\Http\Message\ResponseInterface;
use Webrium\Mcp\Exception\EmitterException;

/**
 * Sends a PSR-7 response to the client through PHP's SAPI.
 *
 * Server-Sent Events responses (text/event-stream) are streamed: output
 * buffers are flushed and closed first, proxy buffering is disabled with
 * "X-Accel-Buffering: no", and every chunk is flushed as soon as it is written.
 */
final class ResponseEmitter
{
    /** @var \Closure(string, bool, int): void */
    private readonly \Closure $headerWriter;

    private readonly bool $usesNativeHeaders;

    /**
     * @param (callable(string, bool, int): void)|null $headerWriter Sends one header line; defaults to header().
     *                                                               Replacing it also skips the headers_sent() check.
     * @param int  $chunkSize           Bytes read from the body per write
     * @param bool $closeOutputBuffers  Close open output buffers before streaming an event stream
     */
    public function __construct(
        ?callable $headerWriter = null,
        private readonly int $chunkSize = 8192,
        private readonly bool $closeOutputBuffers = true,
    ) {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size must be at least one byte.');
        }

        $this->usesNativeHeaders = $headerWriter === null;
        $this->headerWriter = $headerWriter === null
            ? static function (string $line, bool $replace, int $status): void {
                header($line, $replace, $status);
            }
            : \Closure::fromCallable($headerWriter);
    }

    /**
     * Send the status line, headers and body.
     *
     * @throws EmitterException If headers were already sent
     */
    public function emit(ResponseInterface $response): void
    {
        if ($this->usesNativeHeaders && headers_sent($file, $line)) {
            throw new EmitterException(sprintf(
                'Cannot send the MCP response: output already started at %s:%d.',
                $file,
                $line,
            ));
        }

        $streaming = self::isEventStream($response);

        if ($streaming) {
            $response = $response
                ->withHeader('Cache-Control', $response->getHeaderLine('Cache-Control') ?: 'no-cache')
                ->withHeader('X-Accel-Buffering', 'no')
                ->withoutHeader('Content-Length');
        }

        $this->emitStatusLine($response);
        $this->emitHeaders($response);

        if (!self::hasBody($response)) {
            return;
        }

        if ($streaming && $this->closeOutputBuffers) {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
        }

        $this->emitBody($response, $streaming);
    }

    /**
     * Whether the response is a Server-Sent Events stream.
     */
    public static function isEventStream(ResponseInterface $response): bool
    {
        return str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/event-stream');
    }

    private function emitStatusLine(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();
        $reason = $response->getReasonPhrase();

        ($this->headerWriter)(
            rtrim(sprintf('HTTP/%s %d %s', $response->getProtocolVersion(), $status, $reason)),
            true,
            $status,
        );
    }

    private function emitHeaders(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();

        foreach ($response->getHeaders() as $name => $values) {
            $name = self::normalizeHeaderName((string) $name);
            $replace = true;

            foreach ($values as $value) {
                ($this->headerWriter)(sprintf('%s: %s', $name, $value), $replace, $status);
                $replace = false;
            }
        }
    }

    private function emitBody(ResponseInterface $response, bool $streaming): void
    {
        $body = $response->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        // A callback stream (the SDK's SSE body) writes to the output itself
        // when read and returns an empty string, so reading it is enough.
        while (!$body->eof()) {
            $chunk = $body->read($this->chunkSize);

            if ($chunk !== '') {
                echo $chunk;
            }

            if ($streaming) {
                flush();
            }
        }
    }

    private static function hasBody(ResponseInterface $response): bool
    {
        $status = $response->getStatusCode();

        return !($status < 200 || $status === 204 || $status === 304);
    }

    private static function normalizeHeaderName(string $name): string
    {
        return str_replace(' ', '-', ucwords(str_replace('-', ' ', strtolower($name))));
    }
}

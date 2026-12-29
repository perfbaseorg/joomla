<?php

namespace Perfbase\Plugin\System\Perfbase\Buffer;

use Joomla\Http\Http;

/**
 * Sends what is waiting, oldest first, in bulk requests.
 */
class Sender
{
    private const RUN_SECONDS = 50;

    /** A request holds up to 16 MB. With the run above it stays within the claim. */
    private const UPLOAD_SECONDS = 60;

    /** The ingest will never take such a trace, so it is not kept. */
    private const REFUSED = [400, 413, 415, 422];

    private TraceBuffer $buffer;

    /** @var array{url: string, key: string, timeout: int, proxy: string} */
    private array $ingest;

    /** @var callable(array<string, mixed>): Http */
    private $http;

    /** @var callable(string): void */
    private $log;

    /** Why the last run failed. */
    private string $failure = '';

    /**
     * @param array{url: string, key: string, timeout: int, proxy: string} $ingest
     * @param callable(array<string, mixed>): Http $http Builds Joomla's HTTP client from its options
     * @param callable(string): void $log
     */
    public function __construct(TraceBuffer $buffer, array $ingest, callable $http, callable $log)
    {
        $this->buffer = $buffer;
        $this->ingest = $ingest;
        $this->http = $http;
        $this->log = $log;
    }

    /**
     * @return array{bool, string} Whether it worked, and one line that says what happened
     */
    public function send(int $maxAgeSeconds): array
    {
        try {
            $sent = $this->run($maxAgeSeconds);
        } catch (\Throwable $e) {
            // The class only: a database error can quote a whole trace.
            $sent = $this->failed(sprintf('sending failed (%s), the traces are kept.', BufferException::describe($e)));
        }

        return $sent === null ? [false, $this->failure] : [true, sprintf('Sent %d traces.', $sent)];
    }

    /** @return int|null Accepted traces, or null when sending failed */
    private function run(int $maxAgeSeconds): ?int
    {
        $started = time();
        $token = bin2hex(random_bytes(16));
        $sent = 0;

        $expired = $this->buffer->expire(time() - $maxAgeSeconds);
        if ($expired > 0) {
            ($this->log)(sprintf('deleted %d traces that were too old to send.', $expired));
        }

        try {
            while (time() - $started < self::RUN_SECONDS && ($batch = $this->buffer->claim($token)) !== null) {
                if ($batch['damaged'] > 0) {
                    ($this->log)(sprintf('removed %d damaged traces.', $batch['damaged']));
                }

                // Move, do not copy: sendBatch() frees each payload as it goes.
                $traces = $batch['traces'];
                unset($batch);

                if ($traces === []) {
                    continue;
                }

                $done = $this->sendBatch($traces);
                if ($done === null) {
                    return null;
                }
                $sent += $done;
            }
        } finally {
            // What was not accepted waits for the next run.
            $this->buffer->release($token);
            $this->buffer->renewCachedBytes();
        }

        return $sent;
    }

    /**
     * @param array<int, array<string, mixed>> $traces
     * @return int|null Accepted traces, or null when the run has to stop
     */
    private function sendBatch(array &$traces): ?int
    {
        $body = $this->body($traces);

        try {
            [$status, $answer] = $this->post($body);
        } catch (\Throwable $e) {
            return $this->failed('no answer from the ingest, the traces are kept.');
        } finally {
            fclose($body);
        }

        $results = $status === 200 ? (json_decode($answer, true)['results'] ?? null) : null;

        // A trace too large even on its own can never be sent, and would block the rest.
        if ($status === 413 && count($traces) === 1) {
            $results = [['id' => array_values($traces)[0]['id'], 'status' => 413]];
        }

        if (!is_array($results)) {
            return $this->failed(sprintf('the ingest answered %d, the traces are kept.', $status));
        }

        $statuses = array_column($results, 'status', 'id');
        $accepted = [];
        $refused = [];

        foreach ($traces as $trace) {
            $code = $statuses[$trace['id']] ?? null;

            if ($code === 202) {
                $accepted[] = $trace['key'];
            } elseif (in_array($code, self::REFUSED, true)) {
                $refused[] = $trace['key'];
                ($this->log)(sprintf('the ingest refused trace %s (%d), it is deleted.', $trace['id'], $code));
            }
        }

        $this->buffer->delete(array_merge($accepted, $refused));

        // Nothing got through: more requests would only get the same answer.
        if ($accepted === [] && $refused === []) {
            return $this->failed('the ingest took no trace, they are kept.');
        }

        return count($accepted);
    }

    /**
     * @param resource $body
     * @return array{int, string} Status and body of the answer
     */
    private function post($body): array
    {
        fseek($body, 0, SEEK_END);
        $size = (int) ftell($body);
        rewind($body);
        $curl = [
            // Joomla takes a body as a string only. So cURL reads the stream itself.
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_INFILE => $body,
            CURLOPT_INFILESIZE => $size,
            // The configured timeout is made for one trace: here it bounds the connecting only.
            CURLOPT_CONNECTTIMEOUT => $this->ingest['timeout'],
        ];

        if ($this->ingest['proxy'] !== '') {
            $curl[CURLOPT_PROXY] = $this->ingest['proxy'];
        }

        $client = ($this->http)(['follow_location' => false, 'transport.curl' => $curl]);
        $response = $client->post(
            rtrim($this->ingest['url'], '/') . '/v1/submit',
            null,
            [
                'Authorization' => 'Bearer ' . $this->ingest['key'],
                'Content-Type' => 'application/vnd.perfbase.batch',
            ],
            self::UPLOAD_SECONDS
        );

        return [$response->getStatusCode(), (string) $response->getBody()];
    }

    /**
     * The request body, in a stream that goes to disk beyond 2 MB. Each payload
     * is let go once written, so it is never held twice.
     *
     * @param array<int, array<string, mixed>> $traces
     * @return resource
     */
    private function body(array &$traces)
    {
        $body = fopen('php://temp', 'w+b');
        if ($body === false) {
            throw new \RuntimeException('No room to build the request');
        }

        $write = static function (string $bytes) use ($body): void {
            if (@fwrite($body, $bytes) !== strlen($bytes)) {
                throw new \RuntimeException('No room to build the request');
            }
        };

        $write('PBB1');
        foreach ($traces as $i => $trace) {
            $header = (string) json_encode([
                'id' => $trace['id'],
                'w' => $trace['w'],
                'v' => $trace['v'],
                't' => $trace['t'],
            ]);
            $write(pack('N', strlen($header)) . $header . pack('N', strlen($trace['payload'])));
            $write($trace['payload']);
            unset($traces[$i]['payload'], $trace);
        }
        rewind($body);

        return $body;
    }

    /** @return null */
    private function failed(string $message)
    {
        $this->failure = $message;
        ($this->log)($message);

        return null;
    }
}

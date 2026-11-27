<?php

namespace Bramato\VoiceAgent\Drivers;

use Amp\CancelledException;
use Amp\TimeoutCancellation;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketHandshake;
use Bramato\VoiceAgent\Contracts\SidebandConnection;
use Bramato\VoiceAgent\Contracts\SidebandTransport;
use Bramato\VoiceAgent\Support\Data;

use function Amp\Websocket\Client\connect;

final class AmpSideband implements SidebandTransport
{
    public function connect(string $url, array $headers): SidebandConnection
    {
        $socket = connect((new WebsocketHandshake($url))->withHeaders($headers), new TimeoutCancellation(3));

        return new class($socket) implements SidebandConnection
        {
            public function __construct(private readonly WebsocketConnection $socket) {}

            public function receive(float $timeout): ?array
            {
                try {
                    $cancellation = new TimeoutCancellation($timeout);
                    $message = $this->socket->receive($cancellation);
                    if ($message === null) {
                        return null;
                    }

                    $decoded = json_decode($message->buffer($cancellation, 2 * 1024 * 1024), true);

                    return is_array($decoded) ? $decoded : [];
                } catch (CancelledException) {
                    return [];
                }
            }

            public function send(array $event): void
            {
                $this->socket->sendText(Data::json($event));
            }

            public function close(): void
            {
                $this->socket->close();
            }
        };
    }
}

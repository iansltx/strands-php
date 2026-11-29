<?php

declare(strict_types=1);

namespace Strands\Bidi\Models;

use Amp\Cancellation;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketConnector;
use Amp\Websocket\Client\WebsocketHandshake;
use Psr\Http\Message\RequestInterface;
use Strands\Support\Json;

use function Amp\Websocket\Client\websocketConnector;

final class WebSocketTransport implements JsonTransport
{
    private ?WebsocketConnection $connection = null;

    public function __construct(private readonly ?WebsocketConnector $connector = null)
    {
    }

    public function connect(RequestInterface $request, ?Cancellation $cancellation = null): void
    {
        if ($this->connection !== null) {
            throw new \LogicException('The WebSocket transport is already connected.');
        }

        $this->connection = ($this->connector ?? websocketConnector())->connect(
            new WebsocketHandshake($request->getUri(), $request->getHeaders()),
            $cancellation,
        );
    }

    /** @param array<string, mixed> $event */
    public function send(array $event): void
    {
        $connection = $this->connection ?? throw new \LogicException('Connect the WebSocket before sending events.');
        $connection->sendText(Json::encode($event));
    }

    /** @return array<string, mixed>|null */
    public function receive(?Cancellation $cancellation = null): ?array
    {
        $message = $this->connection?->receive($cancellation);

        return $message === null ? null : Json::decodeObject($message->buffer($cancellation, 8 * 1024 * 1024));
    }

    public function close(): void
    {
        $connection = $this->connection;
        $this->connection = null;
        $connection?->close();
    }
}

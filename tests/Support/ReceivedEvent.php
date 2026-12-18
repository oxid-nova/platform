<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Support;

use DateTimeImmutable;
use RuntimeException;

/**
 * One request that the merchant application of the container tests received.
 */
final readonly class ReceivedEvent
{
    /**
     * @param string $body the request body: the event envelope as JSON
     * @param float $receivedAt the time of the receiver, in seconds
     */
    private function __construct(public string $signature, public string $body, public float $receivedAt)
    {
    }

    /**
     * @param array<array-key, mixed> $request a line of the log of the receiver
     */
    public static function of(array $request): self
    {
        [$signature, $body, $at] = [$request['signature'] ?? null, $request['body'] ?? null, $request['at'] ?? null];
        if (!is_string($signature) || !is_string($body) || !is_float($at)) {
            throw new RuntimeException('The log of the receiver has a line that is not a request.');
        }

        return new self($signature, $body, $at);
    }

    /**
     * @return array<array-key, mixed> the event envelope
     */
    public function envelope(): array
    {
        $envelope = json_decode($this->body, true);

        return is_array($envelope) ? $envelope : [];
    }

    /**
     * @return string the ID of the plugin, for the event "plugin.state_changed"
     */
    public function pluginId(): string
    {
        return self::text($this->payload(), 'plugin_id');
    }

    /**
     * @return string the new state of the plugin, for the event "plugin.state_changed"
     */
    public function newState(): string
    {
        return self::text($this->payload(), 'state');
    }

    /**
     * @return float the seconds from the moment of the event to the moment when the receiver had it
     */
    public function lag(): float
    {
        $occurredAt = new DateTimeImmutable(self::text($this->envelope(), 'occurred_at'));

        return $this->receivedAt - (float) $occurredAt->format('U.u');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function payload(): array
    {
        $payload = $this->envelope()['payload'] ?? null;

        return is_array($payload) ? $payload : [];
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function text(array $fields, string $name): string
    {
        $value = $fields[$name] ?? null;

        return is_string($value) ? $value : '';
    }
}

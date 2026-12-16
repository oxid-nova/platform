<?php

declare(strict_types=1);

namespace OxidNova\Platform\Tests\Support;

use RuntimeException;

final readonly class RuntimeResponse
{
    /**
     * @param array<string, string> $headers header name in lower case => value
     */
    public function __construct(
        public int $status,
        public array $headers,
        public string $body,
        public float $milliseconds,
    ) {
    }

    /**
     * @return array<array-key, mixed>
     */
    public function json(): array
    {
        $data = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);

        return is_array($data) ? $data : [];
    }

    /**
     * The body with objects for JSON objects, for a check against a schema: as an array, an empty JSON
     * object is the same as an empty list.
     */
    public function document(): mixed
    {
        return json_decode($this->body, false, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return string a text member of the JSON body
     */
    public function text(string $member): string
    {
        $value = $this->json()[$member] ?? null;

        return is_string($value) ? $value : throw new RuntimeException('The response has no text "' . $member . '".');
    }
}

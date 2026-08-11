<?php
declare(strict_types=1);

namespace TinyAgent;

use RuntimeException;

final class Json
{
    /** @return array<string,mixed> */
    public static function decode(string $json): array
    {
        try {
            $value = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException('Invalid JSON: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($value)) {
            throw new RuntimeException('Expected a JSON object.');
        }
        return $value;
    }

    public static function encode(mixed $value, bool $pretty = false): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | ($pretty ? JSON_PRETTY_PRINT : 0));
    }
}

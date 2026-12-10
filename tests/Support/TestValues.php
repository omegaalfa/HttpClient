<?php

declare(strict_types=1);

namespace Tests\Omegaalfa\HttpClient\Support;

use LogicException;
use Omegaalfa\HttpClient\Http\Response;
use Omegaalfa\HttpClient\Http\RequestOptions;
use Omegaalfa\HttpClient\Http\SseEvent;

final class TestValues
{
    /** @return array<string, mixed> */
    public static function jsonObject(Response $response): array
    {
        $value = $response->json();
        if (!is_array($value)) {
            throw new LogicException('The fixture response must contain a JSON object');
        }
        $object = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new LogicException('The fixture JSON value must be an object');
            }
            $object[$key] = $item;
        }
        return $object;
    }

    /**
     * @param array<array-key, mixed> $object
     * @return array<array-key, mixed>
     */
    public static function arrayField(array $object, string $field): array
    {
        $value = $object[$field] ?? null;
        if (!is_array($value)) {
            throw new LogicException('The fixture field must be an array: ' . $field);
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new LogicException('The fixture field must be an object: ' . $field);
            }
            $result[$key] = $item;
        }
        return $result;
    }

    /** @param array<array-key, mixed> $object */
    public static function stringField(array $object, string $field): string
    {
        $value = $object[$field] ?? null;
        if (!is_string($value)) {
            throw new LogicException('The fixture field must be a string: ' . $field);
        }
        return $value;
    }

    /** @return array<string, mixed> */
    public static function sseJsonObject(SseEvent $event): array
    {
        $value = $event->json();
        if (!is_array($value)) {
            throw new LogicException('The SSE fixture must contain a JSON object');
        }
        $object = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new LogicException('The SSE fixture must contain an object');
            }
            $object[$key] = $item;
        }
        return $object;
    }

    public static function requestOptions(mixed $value): RequestOptions
    {
        if (!$value instanceof RequestOptions) {
            throw new LogicException('The reflected value must be RequestOptions');
        }
        return $value;
    }
}

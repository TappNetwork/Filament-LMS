<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Support;

use stdClass;

/**
 * Reads the course percent Articulate Rise stores in SCORM suspend_data.
 *
 * Rise writes {"v":3,"d":[...lzw...]} and keeps the sidebar percent at progress.p.
 * SCORM 1.2 has no progress field, so the course card and top bar read it from here.
 */
final class RiseSuspendData
{
    public static function progressPercent(?string $suspendData): ?float
    {
        $payload = self::payload($suspendData);

        if (! is_array($payload)) {
            return null;
        }

        $progress = $payload['progress'] ?? null;
        $percent = is_array($progress) ? ($progress['p'] ?? null) : null;

        if (! is_numeric($percent)) {
            return null;
        }

        return max(0, min(100, (float) $percent));
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function payload(?string $suspendData): ?array
    {
        if ($suspendData === null || $suspendData === '') {
            return null;
        }

        $decoded = json_decode($suspendData);

        if (! $decoded instanceof stdClass || ! isset($decoded->d) || ! is_array($decoded->d)) {
            return null;
        }

        $inflated = self::lzwUnpack($decoded->d);

        if (! is_string($inflated) || $inflated === '') {
            return null;
        }

        $payload = json_decode($inflated);

        if ($payload instanceof stdClass && isset($payload->__k, $payload->__v) && is_array($payload->__k)) {
            $payload = self::restoreKeys($payload->__v, $payload->__k);
        }

        if ($payload instanceof stdClass) {
            $encoded = json_encode($payload);

            $payload = is_string($encoded) ? json_decode($encoded, true) : null;
        }

        return is_array($payload) ? $payload : null;
    }

    /**
     * JSON arrays are not guaranteed to be ints, so each code is checked below.
     *
     * Rise's lzwcompress dictionary is JavaScript characters (String.fromCharCode),
     * and the next symbol is the first character (charAt). Codes 128–255 stored
     * with chr() are not valid UTF-8, so json_decode drops the course percent.
     *
     * @param  list<mixed>  $codes
     */
    private static function lzwUnpack(array $codes): ?string
    {
        if ($codes === []) {
            return null;
        }

        $dictionary = [];

        for ($index = 0; $index < 256; $index++) {
            $dictionary[$index] = mb_chr($index, 'UTF-8');
        }

        $first = $codes[0] ?? null;

        if (! is_numeric($first) || ! isset($dictionary[(int) $first])) {
            return null;
        }

        $previous = $dictionary[(int) $first];
        $output = $previous;
        $nextCode = 256;
        $count = count($codes);

        for ($index = 1; $index < $count; $index++) {
            $code = $codes[$index] ?? null;

            if (! is_numeric($code)) {
                return null;
            }

            $code = (int) $code;

            if (isset($dictionary[$code])) {
                $entry = $dictionary[$code];
            } elseif ($code === $nextCode) {
                $entry = $previous.self::firstCharacter($previous);
            } else {
                return null;
            }

            $output .= $entry;
            $dictionary[$nextCode] = $previous.self::firstCharacter($entry);
            $nextCode++;
            $previous = $entry;
        }

        return $output;
    }

    /**
     * First JavaScript character of an unpacked phrase. Byte offsets split
     * code points above 127 and corrupt every later phrase that reuses them.
     */
    private static function firstCharacter(string $value): string
    {
        return mb_substr($value, 0, 1, 'UTF-8');
    }

    /**
     * @param  list<mixed>  $keys
     */
    private static function restoreKeys(mixed $node, array $keys): mixed
    {
        if (is_array($node)) {
            return array_map(fn (mixed $item): mixed => self::restoreKeys($item, $keys), $node);
        }

        if (! $node instanceof stdClass) {
            return $node;
        }

        $restored = [];

        foreach (get_object_vars($node) as $key => $value) {
            $name = is_numeric($key) && array_key_exists((int) $key, $keys)
                ? (string) $keys[(int) $key]
                : (string) $key;
            $restored[$name] = self::restoreKeys($value, $keys);
        }

        return $restored;
    }
}

<?php

declare(strict_types=1);

namespace Tapp\FilamentLms\Support;

use stdClass;

/**
 * Reads the course percent Articulate Rise stores in SCORM suspend_data.
 *
 * Older Rise packages write {"v":3,"d":[...lzw...]} and keep the sidebar percent at progress.p.
 * Current packages write {"v":4,"d":"<lz-string>"}. Some keep progress.percentComplete.
 * Others store each lesson's percent at progress.lessons[index].p and leave the course
 * percent at 0 until a whole lesson is finished. SCORM 1.2 has no progress field, so the
 * course card and top bar read it from here.
 */
final class RiseSuspendData
{
    private const LZ_URI_KEY = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+-$';

    /**
     * @param  int|null  $lessonCount  Block, slide, and quiz lessons in the package. Visited-lesson percents are divided by this so an in-progress first lesson does not count as the whole course.
     */
    public static function progressPercent(?string $suspendData, ?int $lessonCount = null): ?float
    {
        $payload = self::payload($suspendData);

        if (! is_array($payload)) {
            return null;
        }

        $progress = $payload['progress'] ?? null;
        $coursePercent = is_array($progress)
            ? ($progress['percentComplete'] ?? $progress['p'] ?? null)
            : null;
        $coursePercent = is_numeric($coursePercent)
            ? max(0, min(100, (float) $coursePercent))
            : null;

        $partialPercent = is_array($progress)
            ? self::partialLessonPercent($progress['lessons'] ?? null, $lessonCount)
            : null;

        if ($coursePercent === null) {
            $coursePercent = $partialPercent ?? (is_array($progress)
                ? self::completedLessonPercent($progress['lessons'] ?? null)
                : null);
        } elseif ($partialPercent !== null) {
            $coursePercent = max($coursePercent, $partialPercent);
        }

        if ($coursePercent === null) {
            return null;
        }

        return max(0, min(100, $coursePercent));
    }

    /**
     * Lessons Rise counts toward the sidebar percent: blocks, slides, and quizzes.
     * Section headings are not lessons.
     */
    public static function trackedLessonCountFromRuntimeData(string $runtimeDataJs): ?int
    {
        $prefix = '__jsonp("runtime-data.js","';
        $start = strpos($runtimeDataJs, $prefix);

        if ($start === false) {
            return null;
        }

        $start += strlen($prefix);
        $end = strpos($runtimeDataJs, '"', $start);

        if ($end === false || $end <= $start) {
            return null;
        }

        $json = base64_decode(substr($runtimeDataJs, $start, $end - $start), true);

        if (! is_string($json)) {
            return null;
        }

        $data = json_decode($json, true);
        $lessons = is_array($data) ? ($data['course']['lessons'] ?? null) : null;

        if (! is_array($lessons)) {
            return null;
        }

        $count = 0;

        foreach ($lessons as $lesson) {
            if (! is_array($lesson)) {
                continue;
            }

            if (in_array($lesson['type'] ?? null, ['blocks', 'slide', 'quiz'], true)) {
                $count++;
            }
        }

        return $count > 0 ? $count : null;
    }

    /**
     * Lessons the bookmark marks finished. Incomplete lessons stay in the
     * bookmark, so this can be lower than the number of lessons stored.
     */
    public static function completedLessonCount(?string $suspendData): ?int
    {
        $payload = self::payload($suspendData);
        $lessons = is_array($payload) ? ($payload['progress']['lessons'] ?? null) : null;

        if (! is_array($lessons) || $lessons === []) {
            return null;
        }

        $completed = 0;

        foreach ($lessons as $lesson) {
            if (! is_array($lesson)) {
                continue;
            }

            $isComplete = $lesson['isComplete'] ?? $lesson['c'] ?? null;

            if ($isComplete === true || $isComplete === 1 || $isComplete === '1') {
                $completed++;
            }
        }

        return $completed;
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

        if (! $decoded instanceof stdClass || ! isset($decoded->d)) {
            return null;
        }

        $inflated = null;

        if ((int) ($decoded->v ?? 0) === 4 && is_string($decoded->d)) {
            $inflated = self::lzStringDecompressFromEncodedUriComponent($decoded->d);
        } elseif (is_array($decoded->d)) {
            $inflated = self::lzwUnpack($decoded->d);
        }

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

    /**
     * Sum of per-lesson percents divided by the package lesson count.
     * Lessons that have not been opened are absent from the bookmark and count as zero.
     */
    private static function partialLessonPercent(mixed $lessons, ?int $lessonCount): ?float
    {
        if (! is_array($lessons) || $lessons === []) {
            return null;
        }

        $sum = 0.0;
        $found = 0;

        foreach ($lessons as $lesson) {
            if (! is_array($lesson)) {
                continue;
            }

            $value = $lesson['percentComplete'] ?? $lesson['p'] ?? null;

            if (! is_numeric($value)) {
                continue;
            }

            $sum += max(0, min(100, (float) $value));
            $found++;
        }

        if ($found === 0) {
            return null;
        }

        $denominator = $lessonCount !== null && $lessonCount >= $found ? $lessonCount : $found;

        return round($sum / $denominator, 1);
    }

    private static function completedLessonPercent(mixed $lessons): ?float
    {
        if (! is_array($lessons) || $lessons === []) {
            return null;
        }

        $completed = 0;

        foreach ($lessons as $lesson) {
            if (! is_array($lesson)) {
                continue;
            }

            $isComplete = $lesson['isComplete'] ?? $lesson['c'] ?? null;

            if ($isComplete === true || $isComplete === 1 || $isComplete === '1') {
                $completed++;
            }
        }

        return round($completed / count($lessons) * 100, 1);
    }

    private static function lzStringDecompressFromEncodedUriComponent(string $input): ?string
    {
        if ($input === '') {
            return null;
        }

        $input = str_replace(' ', '+', $input);
        $length = strlen($input);

        return self::lzStringDecompress(
            $length,
            32,
            function (int $index) use ($input, $length): int {
                if ($index < 0 || $index >= $length) {
                    return 0;
                }

                $position = strpos(self::LZ_URI_KEY, $input[$index]);

                return $position === false ? 0 : $position;
            },
        );
    }

    /**
     * @param  callable(int): int  $getNextValue
     */
    private static function lzStringDecompress(int $length, int $resetValue, callable $getNextValue): ?string
    {
        /** @var array<int, int|string> $dictionary */
        $dictionary = [0, 1, 2];
        $enlargeIn = 4;
        $dictSize = 4;
        $numBits = 3;
        $result = [];

        /** @var array{val: int, position: int, index: int} $data */
        $data = [
            'val' => $getNextValue(0),
            'position' => $resetValue,
            'index' => 1,
        ];

        $next = self::lzReadBits($data, $resetValue, $getNextValue, 2);

        $character = match ($next) {
            0 => self::characterFromCode(self::lzReadBits($data, $resetValue, $getNextValue, 8)),
            1 => self::characterFromCode(self::lzReadBits($data, $resetValue, $getNextValue, 16)),
            default => null,
        };

        if ($character === null) {
            return '';
        }

        $dictionary[3] = $character;
        $w = $character;
        $result[] = $character;

        while (true) {
            if ($data['index'] > $length) {
                return '';
            }

            $code = self::lzReadBits($data, $resetValue, $getNextValue, $numBits);

            if ($code === 0) {
                $dictionary[$dictSize] = self::characterFromCode(self::lzReadBits($data, $resetValue, $getNextValue, 8)) ?? '';
                $dictSize++;
                $code = $dictSize - 1;
                $enlargeIn--;
            } elseif ($code === 1) {
                $dictionary[$dictSize] = self::characterFromCode(self::lzReadBits($data, $resetValue, $getNextValue, 16)) ?? '';
                $dictSize++;
                $code = $dictSize - 1;
                $enlargeIn--;
            } elseif ($code === 2) {
                return implode('', $result);
            }

            if ($enlargeIn === 0) {
                $enlargeIn = 2 ** $numBits;
                $numBits++;
            }

            if (isset($dictionary[$code]) && is_string($dictionary[$code])) {
                $entry = $dictionary[$code];
            } elseif ($code === $dictSize) {
                $entry = $w.self::firstCharacter($w);
            } else {
                return null;
            }

            $result[] = $entry;
            $dictionary[$dictSize] = $w.self::firstCharacter($entry);
            $dictSize++;
            $enlargeIn--;
            $w = $entry;

            if ($enlargeIn === 0) {
                $enlargeIn = 2 ** $numBits;
                $numBits++;
            }
        }
    }

    /**
     * @param  array{val: int, position: int, index: int}  $data
     * @param  callable(int): int  $getNextValue
     */
    private static function lzReadBits(array &$data, int $resetValue, callable $getNextValue, int $bitCount): int
    {
        $bits = 0;
        $maxPower = 2 ** $bitCount;
        $power = 1;

        while ($power !== $maxPower) {
            $residue = $data['val'] & $data['position'];
            $data['position'] >>= 1;

            if ($data['position'] === 0) {
                $data['position'] = $resetValue;
                $data['val'] = $getNextValue($data['index']);
                $data['index']++;
            }

            $bits |= ($residue > 0 ? 1 : 0) * $power;
            $power <<= 1;
        }

        return $bits;
    }

    private static function characterFromCode(int $code): ?string
    {
        $character = mb_chr($code, 'UTF-8');

        return is_string($character) && $character !== '' ? $character : null;
    }
}

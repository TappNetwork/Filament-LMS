<?php

declare(strict_types=1);

use Tapp\FilamentLms\Support\RiseSuspendData;

test('rise suspend data reads an ascii course percent', function () {
    // lzwcompress.pack('{"progress":{"p":16}}')
    $suspendData = '{"v":3,"d":[123,34,112,114,111,103,114,101,115,115,34,58,256,112,266,49,54,125,125]}';

    expect(RiseSuspendData::progressPercent($suspendData))->toEqual(16.0);
});

test('rise suspend data reads the course percent when a character is above 127', function () {
    // lzwcompress.pack('{"progress":{"p":42},"t":"café"}')
    $suspendData = '{"v":3,"d":[123,34,112,114,111,103,114,101,115,115,34,58,256,112,266,52,50,125,44,34,116,266,34,99,97,102,233,34,125]}';

    expect(RiseSuspendData::progressPercent($suspendData))->toEqual(42.0);
});

test('rise suspend data reads the course percent when a character above 127 repeats', function () {
    // lzwcompress.pack('{"progress":{"p":75},"t":"ééé"}')
    // The repeated character is emitted before it is stored, so the first symbol is copied from the previous phrase.
    $suspendData = '{"v":3,"d":[123,34,112,114,111,103,114,101,115,115,34,58,256,112,266,55,53,125,44,34,116,266,34,233,279,34,125]}';

    expect(RiseSuspendData::progressPercent($suspendData))->toEqual(75.0);
});

test('rise suspend data reads the course percent from a current v4 bookmark', function () {
    // lz-string compressToEncodedURIComponent of
    // {"cpv":"liRnswx4","progress":{"percentComplete":37,"lessons":{"abc":{"id":"abc","isComplete":true},"def":{"id":"def","isComplete":false}}}}
    $suspendData = '{"v":4,"d":"N4IgxgDgbiBcIBsCWAlAdgZwO4A8AsIANCBAE4D2A5qQKYYZygQ2lg1oAuAwuQLYQIaHGnADMAdmKD65TIxABDAEZh5SACZxFKoiCQYe-QcLgdSAVxoBfYupoAzNZvh3HxfYYFCRsewoQY1lbBQA"}';

    expect(RiseSuspendData::progressPercent($suspendData))->toEqual(37.0);
});

test('rise suspend data spreads an in progress lesson across the package lesson count', function () {
    // Lesson index 0 is 78% through. The other 16 lessons have not been opened.
    $suspendData = '{"v":4,"d":"N4IgxgDgbiBcIBsCWAlAdgZwO4A8AsIANCBAE4D2A5qQKYYZygJ0bmaMgAMHEcA7AA5iSDt1igwcAIwBfYlI6TYU4aMXSZm4gCZ1y1eK57Z843JC7DSkyADMZ4gSsbiAVgcgAbB74eBZrTtjA1AxCQ1Ap3D9EBFDMPAI83dnGLjQgPNvVJVYtRzNc19DdMD-EsZCqqA"}';

    expect(RiseSuspendData::progressPercent($suspendData, 17))->toEqual(4.6)
        ->and(RiseSuspendData::progressPercent($suspendData))->toEqual(78.0);
});

test('rise runtime data counts block slide and quiz lessons', function () {
    $lessons = [
        ['id' => 'cover', 'type' => 'blocks'],
        ['id' => 'module', 'type' => 'section'],
        ['id' => 'quiz', 'type' => 'quiz'],
    ];
    $runtimeData = '__jsonp("runtime-data.js","'.base64_encode((string) json_encode(['course' => ['lessons' => $lessons]])).'");';

    expect(RiseSuspendData::trackedLessonCountFromRuntimeData($runtimeData))->toBe(2);
});

test('rise suspend data counts finished lessons separately from lessons still in progress', function () {
    $json = '{"progress":{"lessons":{"0":{"c":1},"1":{"c":0,"p":40}}}}';
    $codes = array_values(unpack('C*', $json) ?: []);
    $suspendData = json_encode(['v' => 3, 'd' => $codes], JSON_THROW_ON_ERROR);

    expect(RiseSuspendData::completedLessonCount($suspendData))->toBe(1);
});

test('rise suspend data reads the course percent from completed lessons when the percent field is missing', function () {
    // lz-string compressToEncodedURIComponent of
    // {"progress":{"lessons":{"one":{"isComplete":true},"two":{"isComplete":false},"three":{"isComplete":true},"four":{"isComplete":true}}}}
    $suspendData = '{"v":4,"d":"N4IgDgTg9g5hCmBnRIBcoA2TFQHYvRD3jVAEtEBhKAWzCwBcTUGIBXeAXwBoQGB3KKRAVqdRswBmAQwyIuvBgAsEzclVr14TNKw48QkqGwjDRmibvZdOtoA"}';

    expect(RiseSuspendData::progressPercent($suspendData))->toEqual(75.0);
});

test('rise suspend data reads the course percent when a phrase starts with a character above 127', function () {
    // lzwcompress.pack('{"progress":{"p":8},"t":"aéaé"}')
    // The second "aé" is a dictionary phrase built from the first character of "é".
    $suspendData = '{"v":3,"d":[123,34,112,114,111,103,114,101,115,115,34,58,256,112,266,56,125,44,34,116,266,34,97,233,278,34,125]}';

    expect(RiseSuspendData::progressPercent($suspendData))->toEqual(8.0);
});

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

test('rise suspend data reads the course percent when a phrase starts with a character above 127', function () {
    // lzwcompress.pack('{"progress":{"p":8},"t":"aéaé"}')
    // The second "aé" is a dictionary phrase built from the first character of "é".
    $suspendData = '{"v":3,"d":[123,34,112,114,111,103,114,101,115,115,34,58,256,112,266,56,125,44,34,116,266,34,97,233,278,34,125]}';

    expect(RiseSuspendData::progressPercent($suspendData))->toEqual(8.0);
});

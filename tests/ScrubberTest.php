<?php

use Webimpian\LogCentral\Support\Scrubber;

it('scrubs sensitive keys recursively and case-insensitively', function () {
    $scrubbed = Scrubber::scrub([
        'order_id' => 42,
        'Password' => 'hunter2',
        'card_number' => '4111111111111111',
        'nested' => [
            'api_key' => 'abc',
            'safe' => 'ok',
        ],
    ]);

    expect($scrubbed)->toBe([
        'order_id' => 42,
        'Password' => '[scrubbed]',
        'card_number' => '[scrubbed]',
        'nested' => [
            'api_key' => '[scrubbed]',
            'safe' => 'ok',
        ],
    ]);
});

it('scrubs sensitive keys inside JSON strings such as a Livewire snapshot', function () {
    $snapshot = json_encode(['data' => ['data' => [['name' => 'Ali', 'password' => 'hunter22'], ['s' => 'arr']]]]);

    $scrubbed = Scrubber::scrub(['components' => [['snapshot' => $snapshot, 'updates' => ['data.password' => 'hunter22']]]]);

    expect(json_encode($scrubbed))->not->toContain('hunter22')
        ->and(json_decode($scrubbed['components'][0]['snapshot'], true)['data']['data'][0])
        ->toBe(['name' => 'Ali', 'password' => '[scrubbed]']);
});

it('scrubs JSON nested inside a JSON string', function () {
    $inner = json_encode(['password' => 'hunter22']);

    expect(json_encode(Scrubber::scrub(['outer' => json_encode(['inner' => $inner])])))->not->toContain('hunter22');
});

it('leaves strings with nothing to scrub exactly as they were', function (string $value) {
    expect(Scrubber::scrub(['body' => $value]))->toBe(['body' => $value]);
})->with(['{"a": {}, "b": 1.0}', '[broken json', '{"cut": "off', 'plain text', '']);

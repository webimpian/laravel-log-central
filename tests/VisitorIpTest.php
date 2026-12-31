<?php

use Illuminate\Http\Request;
use Webimpian\LogCentral\Support\VisitorIp;

function visitFrom(string $ip, array $headers = []): string
{
    $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
    $request->headers->add($headers);

    return VisitorIp::of($request);
}

it('finds the visitor behind Cloudflare', function () {
    expect(visitFrom('141.101.76.19', ['CF-Connecting-IP' => '203.0.113.7']))->toBe('203.0.113.7')
        ->and(visitFrom('2606:4700::1', ['CF-Connecting-IP' => '2001:db8::7']))->toBe('2001:db8::7');
});

it('keeps the address it sees when the header cannot be trusted', function (string $ip, array $headers) {
    expect(visitFrom($ip, $headers))->toBe($ip);
})->with([
    'not from Cloudflare' => ['198.51.100.9', ['CF-Connecting-IP' => '203.0.113.7']],
    'from a Worker' => ['141.101.76.19', ['CF-Connecting-IP' => '203.0.113.7', 'CF-Worker' => 'attacker.example']],
    'no header' => ['141.101.76.19', []],
    'not an address' => ['141.101.76.19', ['CF-Connecting-IP' => 'localhost']],
]);

it('is empty without a request', function () {
    expect(VisitorIp::of(null))->toBe('');
});

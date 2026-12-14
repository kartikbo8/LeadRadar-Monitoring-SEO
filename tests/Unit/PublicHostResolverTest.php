<?php

use App\Services\PublicHostResolver;

it('rejects addresses that are not reachable on the public internet', function (string $address) {
    expect((new PublicHostResolver)->isPublicAddress($address))->toBeFalse();
})->with([
    'private' => '10.0.0.1',
    'loopback' => '127.0.0.1',
    'cloud metadata' => '169.254.169.254',
    'carrier-grade NAT, also Alibaba metadata' => '100.100.100.200',
    'benchmark range' => '198.18.0.1',
    'IETF protocol range' => '192.0.0.170',
    'IPv6 loopback' => '::1',
    'IPv6 unique local' => 'fd00::1',
    'NAT64 wrapping metadata' => '64:ff9b::a9fe:a9fe',
    'local NAT64' => '64:ff9b:1::a9fe:a9fe',
    'IPv4-mapped private' => '::ffff:10.0.0.1',
]);

it('accepts public addresses', function (string $address) {
    expect((new PublicHostResolver)->isPublicAddress($address))->toBeTrue();
})->with(['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']);

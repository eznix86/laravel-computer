<?php

declare(strict_types=1);

use Eznix86\Computer\Support\NameNormalizer;

it('keeps names that are already safe', function (): void {
    expect(NameNormalizer::normalize('team-42'))->toBe('team-42');
});

it('hashes names it had to change so they cannot collide with safe names', function (): void {
    $normalized = NameNormalizer::normalize('Acme Corp');

    expect($normalized)->toStartWith('acme-corp-')
        ->and($normalized)->not->toBe(NameNormalizer::normalize('acme-corp'))
        ->and($normalized)->toBe('acme-corp-'.substr(sha1('Acme Corp'), 0, 8));
});

it('produces names safe for folders, machines and pods', function (string $name): void {
    $normalized = NameNormalizer::normalize($name);

    expect($normalized)->toMatch('/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/')
        ->and(strlen($normalized))->toBeLessThanOrEqual(49);
})->with(['', '---', 'Ünïcødé', str_repeat('a', 80), 'user@example.com', '-lead', 'UPPER']);

it('distinguishes long names that share a prefix', function (): void {
    expect(NameNormalizer::normalize(str_repeat('a', 60).'1'))
        ->not->toBe(NameNormalizer::normalize(str_repeat('a', 60).'2'));
});

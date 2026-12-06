<?php

declare(strict_types=1);

use Eznix86\Computer\Support\OutputTruncator;

it('keeps short output untouched', function (): void {
    expect(OutputTruncator::truncate('hello', 10))->toBe('hello');
});

it('keeps the first 40 percent and last 60 percent of the budget', function (): void {
    $output = str_repeat('a', 50).str_repeat('b', 50);

    expect(OutputTruncator::truncate($output, 10))
        ->toBe("aaaa\n… [truncated 90 characters] …\nbbbbbb");
});

it('counts characters, not bytes', function (): void {
    expect(OutputTruncator::truncate(str_repeat('é', 10), 10))->toBe(str_repeat('é', 10));
});

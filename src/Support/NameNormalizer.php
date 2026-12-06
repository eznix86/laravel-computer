<?php

namespace Eznix86\Computer\Support;

final class NameNormalizer
{
    private const int MAX_SLUG = 40;

    private const int MAX_LENGTH = 49;

    public static function normalize(string $name): string
    {
        $lower = strtolower($name);
        $slug = trim((string) preg_replace('/[^a-z0-9-]+/', '-', $lower), '-');

        if ($slug !== '' && strlen($slug) <= self::MAX_SLUG && $slug === $lower) {
            return $slug;
        }

        $hash = substr(sha1($name), 0, 8);
        $slug = rtrim(substr($slug, 0, self::MAX_LENGTH - 9), '-');

        return $slug === '' ? $hash : "{$slug}-{$hash}";
    }
}

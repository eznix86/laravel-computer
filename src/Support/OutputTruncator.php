<?php

declare(strict_types=1);

namespace Eznix86\Computer\Support;

final class OutputTruncator
{
    public static function truncate(string $output, int $max): string
    {
        $output = mb_scrub($output, 'UTF-8');
        $length = mb_strlen($output);

        if ($max <= 0 || $length <= $max) {
            return $output;
        }

        $head = (int) floor($max * 0.4);
        $tail = $max - $head;
        $removed = $length - $head - $tail;

        return mb_substr($output, 0, $head)
            ."\n… [truncated {$removed} characters] …\n"
            .mb_substr($output, -$tail);
    }
}

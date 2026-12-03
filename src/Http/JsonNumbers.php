<?php

declare(strict_types=1);

namespace ArtisanToolbox\Dapter\Http;

/** @internal */
final class JsonNumbers
{
    public static function validate(string $json): void
    {
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|(-?(?:0|[1-9][0-9]*)(?:\\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)/s', $json, $tokens, PREG_SET_ORDER);
        foreach ($tokens as $token) {
            if (! isset($token[1])) {
                continue;
            }
            $value = (float) $token[1];
            $significand = explode('e', strtolower($token[1]))[0];

            if (! is_finite($value) || abs($value) > 9007199254740991 || ($value == 0.0 && preg_match('/[1-9]/', $significand))) {
                throw DapterException::validation();
            }
        }
    }
}

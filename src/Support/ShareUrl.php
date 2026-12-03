<?php

declare(strict_types=1);

namespace ArtisanToolbox\Dapter\Support;

use ArtisanToolbox\Dapter\Http\InvalidShareInput;
use Uri\WhatWg\Url;

/** @internal */
final class ShareUrl
{
    public static function destination(string $destination): Url
    {
        $origin = new Url(request()->getSchemeAndHttpHost());

        throw_if(preg_match('/[\x00-\x20\x7F\\\\]/', $destination) || (! preg_match('~\Ahttps?://~i', $destination) && (! str_starts_with($destination, '/') || str_starts_with($destination, '//'))), InvalidShareInput::class, 'Provide an HTTP(S) application URL or a root-relative path.');

        $url = Url::parse($destination, $origin);

        throw_if($url === null || $url->getScheme() !== $origin->getScheme() || $url->getAsciiHost() !== $origin->getAsciiHost() || $url->getPort() !== $origin->getPort() || $url->getUsername() !== null || $url->getPassword() !== null, InvalidShareInput::class, 'The share destination must belong to the current application origin.');

        return $url;
    }

    /** @param list<string> $remove */
    public static function withState(Url $url, string $key, ?string $token, array $remove): string
    {
        $remove[] = $key;
        $pairs = [];
        $signed = false;
        foreach (explode('&', $url->getQuery() ?? '') as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $name = self::decode($name);

            if ($name === 'signature') {
                $signed = true;
            }

            if (! in_array($name, $remove, true)) {
                $pairs[] = self::encode($name).'='.self::encode(self::decode($value));
            }
        }

        if ($token !== null) {
            $pairs[] = self::encode($key).'='.$token;
        }

        $query = $pairs === [] ? null : implode('&', $pairs);

        throw_if($signed && $url->getQuery() !== $query, InvalidShareInput::class, 'Changing a signed URL would invalidate its signature.');

        return $url->withQuery($query)->toAsciiString();
    }

    private static function decode(string $value): string
    {
        $decoded = urldecode($value);

        if (mb_check_encoding($decoded, 'UTF-8')) {
            return $decoded;
        }

        // URLSearchParams uses U+FFFD for each maximal subpart of malformed UTF-8.
        $previous = mb_substitute_character();

        try {
            mb_substitute_character(0xFFFD);

            return mb_scrub($decoded, 'UTF-8');
        } finally {
            mb_substitute_character($previous);
        }
    }

    private static function encode(string $value): string
    {
        return str_replace('%2A', '*', urlencode($value));
    }
}

<?php

declare(strict_types=1);

namespace ArtisanToolbox\Dapter\Support;

use stdClass;

/** @internal */
final class ShareToken
{
    /** @param array<string,mixed> $requested */
    public static function encode(string $source, string $version, array $requested): string
    {
        // Global filters run in request order. Only field maps have independent keys.
        $requested['fields'] = self::orderedFields($requested['fields']);
        $json = json_encode(['source' => $source, 'version' => $version, 'state' => $requested], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return 's1.'.rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    private static function orderedFields(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);

            return (object) array_map(self::orderedFields(...), $properties);
        }

        if (is_array($value)) {
            return array_map(self::orderedFields(...), $value);
        }

        return $value === 0.0 ? 0 : $value;
    }
}

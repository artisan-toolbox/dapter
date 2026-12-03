<?php

declare(strict_types=1);

namespace ArtisanToolbox\Dapter\Http;

use ArtisanToolbox\Dapter\DataShare;
use ArtisanToolbox\Dapter\Enums\ErrorCode;
use ArtisanToolbox\Dapter\Enums\ErrorKind;
use ArtisanToolbox\Dapter\Enums\MatchType;
use ArtisanToolbox\Dapter\Enums\SearchMatch;
use ArtisanToolbox\Dapter\Enums\SortDirection;
use ArtisanToolbox\Dapter\Enums\SortType;
use ArtisanToolbox\Dapter\Support\SourceResolver;
use JsonException;
use LogicException;
use stdClass;
use TypeError;
use ValueError;

/** @internal */
final class ShareInput
{
    public static function fromJson(string $source, string $json): DataShare
    {
        try {
            $input = json_decode($json, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            if (in_array($exception->getCode(), [JSON_ERROR_DEPTH, JSON_ERROR_INVALID_PROPERTY_NAME], true)) {
                throw DapterException::validation();
            }

            throw new DapterException(ErrorKind::Validation, ErrorCode::MalformedJson, 400);
        }

        if (! $input instanceof stdClass || ($input->version ?? null) !== 1 || ! is_string($input->route ?? null) || trim($input->route) === '' || ! is_array($input->operations ?? null) || array_diff(array_keys(get_object_vars($input)), ['version', 'route', 'parameters', 'operations']) !== []) {
            throw DapterException::validation();
        }
        JsonNumbers::validate($json);

        $class = (new SourceResolver)->className($source);

        if (! class_exists($class)) {
            throw DapterException::missing();
        }

        try {
            $share = (new DataShare($class, $input->route, property_exists($input, 'parameters') ? self::routeParameters($input->parameters) : []))->sourceAlias($source);
        } catch (LogicException) {
            throw DapterException::missing();
        }

        foreach ($input->operations as $operation) {
            if (! is_array($operation) || ! array_is_list($operation) || ! is_string($operation[0] ?? null)) {
                throw DapterException::validation();
            }

            $method = array_shift($operation);

            try {
                self::apply($share, $method, $operation);
            } catch (TypeError|ValueError|LogicException) {
                throw DapterException::validation();
            }
        }

        return $share;
    }

    private static function routeParameters(mixed $value): mixed
    {
        if ($value instanceof stdClass || is_array($value)) {
            return array_map(self::routeParameters(...), (array) $value);
        }

        return $value;
    }

    /** @param list<mixed> $arguments */
    private static function apply(DataShare $share, string $method, array $arguments): void
    {
        $count = count($arguments);
        match (true) {
            $method === 'search' && $count === 1 => $share->search($arguments[0]),
            $method === 'searchField' && $count === 3 => $share->searchField($arguments[0], self::value($arguments[1]), MatchType::from($arguments[2])),
            $method === 'filter' && $count === 3 => $share->filter($arguments[0], $arguments[1], self::value($arguments[2])),
            $method === 'globalFilter' && $count === 2 => $share->globalFilter($arguments[0], self::value($arguments[1])),
            $method === 'searchMatch' && $count === 1 => $share->searchMatch(SearchMatch::from($arguments[0])),
            in_array($method, ['orderBy', 'thenBy'], true) && $count >= 1 && $count <= 3 => $share->{$method}($arguments[0], $count >= 2 ? SortDirection::from($arguments[1]) : SortDirection::Asc, $count === 3 ? SortType::from($arguments[2]) : SortType::Native),
            $method === 'orderPreset' && $count === 1 => $share->orderPreset($arguments[0]),
            $method === 'perPage' && $count === 1 => $share->perPage($arguments[0]),
            $method === 'page' && $count === 1 => $share->page($arguments[0]),
            $method === 'cursor' && $count === 1 => $share->cursor($arguments[0]),
            $method === 'sourceAlias' && $count === 1 => $share->sourceAlias($arguments[0]),
            $method === 'adapterId' && $count === 1 => $share->adapterId($arguments[0]),
            $method === 'withoutStateKeys' => $share->withoutStateKeys(...$arguments),
            $method === 'asUrl' && $count === 0 => $share->asUrl(),
            default => throw DapterException::validation(),
        };
    }

    private static function value(mixed $value): mixed
    {
        if ($value instanceof stdClass || is_array($value) && ! array_all($value, static fn (mixed $item): bool => $item === null || is_scalar($item))) {
            throw DapterException::validation();
        }

        return $value;
    }
}

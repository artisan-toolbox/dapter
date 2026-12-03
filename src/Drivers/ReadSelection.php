<?php

declare(strict_types=1);

namespace ArtisanToolbox\Dapter\Drivers;

use ArtisanToolbox\Dapter\Enums\SearchMatch;
use ArtisanToolbox\Dapter\Http\CursorRequest;
use ArtisanToolbox\Dapter\Http\OffsetRequest;
use ArtisanToolbox\Dapter\Http\SimpleRequest;
use ArtisanToolbox\Dapter\Options\ResolvedStoreOptions;
use stdClass;

final readonly class ReadSelection
{
    /**
     * @param  list<SearchClause>  $searches
     * @param  list<FilterClause>  $filters
     * @param  list<OrderTerm>  $order
     * @param  list<SearchClause>  $globalSearches
     * @param  array<string, list<string|int|float|bool|null>>  $globalFilters
     */
    public function __construct(public array $searches = [], public array $filters = [], public array $order = [], public stdClass $fields = new stdClass, public array $globalSearches = [], public ?string $globalSearch = null, public array $globalFilters = [], public ?string $preset = null, public SearchMatch $searchMatch = SearchMatch::All) {}

    /**
     * @internal
     *
     * @return array{version:int,fields:stdClass,global:stdClass,searchMatch:string,order:array{kind:string,terms?:list<array<string,string>>,id?:string},paging:array<string,mixed>}
     */
    public function requested(ResolvedStoreOptions $options, OffsetRequest|SimpleRequest|CursorRequest $paging, int $version): array
    {
        $terms = array_map(static fn (OrderTerm $term): array => $term->toArray(), $this->order);
        $order = $this->preset !== null ? ['kind' => 'preset', 'id' => $this->preset] : ($terms === [] ? ['kind' => 'default'] : ['kind' => 'fields', 'terms' => $terms]);

        return ['version' => $version, 'fields' => $this->fields, 'global' => $this->requestedGlobal($options), 'searchMatch' => $this->searchMatch->value, 'order' => $order, 'paging' => $paging->toArray()];
    }

    public function requestedGlobal(ResolvedStoreOptions $options): stdClass
    {
        $global = new stdClass;

        if ($this->globalSearch !== null) {
            $global->search = ['value' => $this->globalSearch];
        }

        if ($this->globalFilters !== []) {
            $global->filters = new stdClass;
            foreach ($this->globalFilters as $id => $values) {
                $global->filters->{$id} = ['value' => $options->global->filters[$id]->multiple ? $values : $values[0]];
            }
        }

        return $global;
    }
}

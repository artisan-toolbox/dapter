<?php

declare(strict_types=1);

namespace ArtisanToolbox\Dapter;

use ArtisanToolbox\Dapter\Contracts\DataSource;
use ArtisanToolbox\Dapter\Enums\MatchType;
use ArtisanToolbox\Dapter\Enums\PagingMode;
use ArtisanToolbox\Dapter\Enums\SearchMatch;
use ArtisanToolbox\Dapter\Enums\SortDirection;
use ArtisanToolbox\Dapter\Enums\SortType;
use ArtisanToolbox\Dapter\Http\DapterException;
use ArtisanToolbox\Dapter\Http\InvalidShareInput;
use ArtisanToolbox\Dapter\Http\ReadContext;
use ArtisanToolbox\Dapter\Http\ReadIntent;
use ArtisanToolbox\Dapter\Options\ResolvedStoreOptions;
use ArtisanToolbox\Dapter\Support\ShareToken;
use ArtisanToolbox\Dapter\Support\ShareUrl;
use ArtisanToolbox\Dapter\Support\SourceRegistry;
use ArtisanToolbox\Dapter\Support\SourceResolver;
use ArtisanToolbox\Dapter\Support\SourceVersion;
use BackedEnum;
use ErrorException;
use Illuminate\Http\RedirectResponse;
use LogicException;
use ReflectionClass;
use TypeError;

final class DataShare
{
    /** @var class-string<DataSource> */
    private readonly string $source;

    private bool $literal = false;

    private ?string $alias = null;

    private ?string $id = null;

    /** @var list<string> */
    private array $remove = [];

    /** @var array<string,array{search?:array<string,mixed>,filters?:array<string,array{value:mixed}>}> */
    private array $fields = [];

    /** @var array{search?:array{value:string},filters?:array<string,array{value:mixed}>} */
    private array $global = [];

    private ?SearchMatch $match = null;

    /** @var array{kind:string,id?:string,terms?:list<array<string,string>>} */
    private array $order = ['kind' => 'default'];

    private ?int $size = null;

    /** @var array{current:int}|array{cursor:?string}|null */
    private ?array $position = null;

    /**
     * @internal Use the concrete data source's share() method.
     *
     * @param  class-string  $source
     */
    public function __construct(string $source, private readonly BackedEnum|string $route, private readonly mixed $parameters = [])
    {
        throw_if(! is_subclass_of($source, DataSource::class) || ! in_array(SharesDataSource::class, class_uses($source), true) || (new ReflectionClass($source))->isAbstract(), LogicException::class, 'The concrete data source must use SharesDataSource directly.');
        $this->source = $source;
    }

    public function search(string $text): self
    {
        $this->global['search'] = ['value' => $text];

        return $this;
    }

    public function searchField(string $field, mixed $value, MatchType $matchType): self
    {
        $this->fields[$field]['search'] = ['value' => $value, 'matchType' => $matchType->value];

        return $this;
    }

    public function filter(string $field, string $id, mixed $value): self
    {
        $this->fields[$field]['filters'][$id] = ['value' => $value];

        return $this;
    }

    public function globalFilter(string $id, mixed $value): self
    {
        $this->global['filters'][$id] = ['value' => $value];

        return $this;
    }

    public function searchMatch(SearchMatch $match): self
    {
        $this->match = $match;

        return $this;
    }

    public function orderBy(string $field, SortDirection $direction = SortDirection::Asc, SortType $sortType = SortType::Native): self
    {
        $this->order = ['kind' => 'fields', 'terms' => []];

        return $this->thenBy($field, $direction, $sortType);
    }

    public function thenBy(string $field, SortDirection $direction = SortDirection::Asc, SortType $sortType = SortType::Native): self
    {
        throw_if($this->order['kind'] !== 'fields', LogicException::class, 'Call orderBy() before adding a secondary order.');
        $this->order['terms'][] = ['field' => $field, 'direction' => $direction->value, 'sortType' => $sortType->value];

        return $this;
    }

    public function orderPreset(string $id): self
    {
        $this->order = ['kind' => 'preset', 'id' => $id];

        return $this;
    }

    public function perPage(int $size): self
    {
        $this->size = $size;

        return $this;
    }

    public function page(int $page): self
    {
        $this->position = ['current' => $page];

        return $this;
    }

    public function cursor(?string $cursor): self
    {
        $this->position = ['cursor' => $cursor];

        return $this;
    }

    public function adapterId(string $id): self
    {
        throw_if(trim($id) === '', InvalidShareInput::class, 'An adapter id must contain a non-whitespace character.');
        $this->id = $id;

        return $this;
    }

    public function sourceAlias(string $alias): self
    {
        $this->alias = $alias;

        return $this;
    }

    public function withoutStateKeys(string ...$keys): self
    {
        $this->remove = [...$this->remove, ...array_values($keys)];

        return $this;
    }

    public function asUrl(): self
    {
        throw_if(! is_string($this->route) || $this->parameters !== [], InvalidShareInput::class, 'Put literal URL query parameters in the URL.');
        $this->literal = true;

        return $this;
    }

    public function toRedirect(): RedirectResponse
    {
        return redirect()->to($this->toString());
    }

    public function toString(): string
    {
        $alias = $this->resolveAlias();
        $request = request();
        $resolver = $request->getUserResolver();

        try {
            $context = ReadContext::authorize($alias, $request);

            try {
                $destination = $this->literal && is_string($this->route) ? $this->route : route($this->route, $this->parameters);
            } catch (ErrorException|TypeError $error) {
                throw new InvalidShareInput('The route parameters cannot be used for this destination.', previous: $error);
            }
            $url = ShareUrl::destination($destination);
            $options = $context->options;
            $defaults = ReadIntent::fromJson('{"version":2}');
            $defaultState = $defaults->selection($options)->requested($options, $defaults->paging($options), 2);
            $intent = $this->intent($options);
            [$read, $selection] = $context->negotiate($intent);
            $page = $read->execute();
            $accepted = $selection->requested($options, $page->paging, 2);
            $version = (new SourceVersion)->forSource($context->source);
            $key = $options->browserState->toArray($alias, $version)['key'];

            if ($this->id !== null && $this->id !== $alias) {
                $key .= '.'.$this->id;
            }

            return ShareUrl::withState($url, $key, $accepted == $defaultState ? null : ShareToken::encode($alias, $version, $accepted), $this->remove);
        } finally {
            $request->setUserResolver($resolver);
        }
    }

    private function resolveAlias(): string
    {
        $resolver = new SourceResolver;

        if ($this->alias !== null) {
            throw_if($resolver->className($this->alias) !== $this->source, InvalidShareInput::class, 'The source alias must resolve to this data source.');

            return $this->alias;
        }

        $aliases = resolve(SourceRegistry::class)->aliasesFor($this->source);
        $prefix = app()->getNamespace().'DataSources\\';

        if (str_starts_with($this->source, $prefix)) {
            $name = str_replace('\\', '.', substr($this->source, strlen($prefix)));

            if (SourceResolver::validName($name) && $resolver->className($name) === $this->source) {
                $aliases[] = $name;
            }
        }
        $aliases = array_unique($aliases);

        throw_if(count($aliases) !== 1, LogicException::class, 'Select the registered source with sourceAlias() when the source has no unique alias.');

        return reset($aliases);
    }

    private function intent(ResolvedStoreOptions $options): ReadIntent
    {
        $position = $this->position ?? ($options->mode === PagingMode::Cursor ? ['cursor' => null] : ['current' => 1]);

        if (($options->mode === PagingMode::Cursor) !== array_key_exists('cursor', $position)) {
            throw DapterException::unsupported();
        }
        $fields = $this->fields;
        foreach ($fields as &$field) {
            if (isset($field['filters'])) {
                $field['filters'] = (object) $field['filters'];
            }
        }
        unset($field);
        $global = $this->global;

        if (isset($global['filters'])) {
            $global['filters'] = (object) $global['filters'];
        }

        $state = ['version' => 2, 'fields' => (object) $fields, 'global' => (object) $global, 'searchMatch' => ($this->match ?? $options->searchMatch)->value, 'order' => $this->order, 'paging' => ['mode' => $options->mode->value, ...$position, 'per_page' => $this->size ?? $options->size]];

        return ReadIntent::fromJson(json_encode(['version' => 2, 'state' => $state], JSON_THROW_ON_ERROR));
    }
}

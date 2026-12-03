<?php

declare(strict_types=1);

use App\DataSources\OptionRecords;
use App\DataSources\SharedRecords;
use ArtisanToolbox\Dapter\Enums\MatchType;
use ArtisanToolbox\Dapter\Enums\PagingMode;
use ArtisanToolbox\Dapter\Enums\SearchMatch;
use ArtisanToolbox\Dapter\Enums\SortDirection;
use ArtisanToolbox\Dapter\Enums\ValueType;
use ArtisanToolbox\Dapter\Options\IdentityColumn;
use ArtisanToolbox\Dapter\Options\QueryOptions;
use ArtisanToolbox\Dapter\Options\ResultIdentity;
use ArtisanToolbox\Dapter\Options\SearchTarget;
use ArtisanToolbox\Dapter\StoreOptions;
use ArtisanToolbox\Dapter\Support\SourceRegistry;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

require_once __DIR__.'/../Fixtures/SharedSources.php';

beforeEach(function (): void {
    OptionRecords::$settings = StoreOptions::make()->publicAccess()->pageSize(1)->pageSizeOptions([1, 2]);
    OptionRecords::$rows = [['id' => 1], ['id' => 2], ['id' => 3]];
    OptionRecords::$reads = 0;
});

it('returns exactly the direct PHP URL through the session-backed share route', function (): void {
    Route::get('/catalog/{team}', static fn (): never => throw new RuntimeException('A share must never visit its destination.'))->name('catalog.team');
    Route::getRoutes()->refreshNameLookups();
    $expected = SharedRecords::share('catalog.team', ['team' => 7, 'tags' => ['one', 'two']])->adapterId('sidebar')->perPage(2)->page(50)->toString();
    $this->postJson(route('dapter.share', 'SharedRecords'), ['version' => 1, 'route' => 'catalog.team', 'parameters' => ['team' => 7, 'tags' => ['one', 'two']], 'operations' => [['adapterId', 'sidebar'], ['perPage', 2], ['page', 50]]])
        ->assertOk()->assertExactJson(['version' => 1, 'url' => $expected]);
    expect(OptionRecords::$reads)->toBe(2);
});

it('binds the incoming alias and checks an explicit alternate against the same concrete source', function (): void {
    $registry = resolve(SourceRegistry::class);
    $registry->register('Lists.Weekly', SharedRecords::class);
    $registry->register('Lists.Monthly', SharedRecords::class);
    $body = ['version' => 1, 'route' => '/list?old=123&x=a&x=b#rows', 'operations' => [['asUrl'], ['withoutStateKeys', 'old'], ['page', 2]]];
    foreach (['Lists.Weekly', 'Lists.Monthly'] as $alias) {
        $operations = $alias === 'Lists.Monthly' ? [...$body['operations'], ['sourceAlias', $alias]] : $body['operations'];
        $direct = SharedRecords::share($body['route'])->sourceAlias($alias)->asUrl()->withoutStateKeys('old')->page(2)->toString();
        $this->postJson('/dapter/share/Lists.Weekly', [...$body, 'operations' => $operations])->assertOk()->assertJsonPath('url', $direct);
    }

    $this->postJson('/dapter/share/Lists.Weekly', [...$body, 'operations' => [...$body['operations'], ['sourceAlias', 'OptionRecords']]])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_request');
});

it('translates all selection tuples and enum values to the direct PHP builder', function (): void {
    OptionRecords::$settings = OptionRecords::$settings
        ->searchableField('name')->filterableField('status', 'choices', ['active', 'paused'], multiple: true)
        ->globalSearchable(['name' => new SearchTarget('name', ValueType::String, MatchType::Contains)])
        ->globalFilterable('bucket', ['active'], static fn (Collection $rows, string $status): Collection => $rows->where('status', $status))
        ->orderableField('id')->orderableField('name')->multiOrder(true, 2)->searchMatch(SearchMatch::All, [SearchMatch::All, SearchMatch::Any])
        ->globalOrderable('last', 'Last first', static fn (Collection $rows): Collection => $rows->sortByDesc('id')->values());
    OptionRecords::$rows = [['id' => 1, 'name' => 'June', 'status' => 'active']];
    $direct = SharedRecords::share('/campaigns')->asUrl()->search('June')->searchField('name', 'Jun', MatchType::Contains)->filter('status', 'choices', ['active'])->globalFilter('bucket', 'active')->searchMatch(SearchMatch::Any)->orderBy('id', SortDirection::Desc)->thenBy('name')->adapterId('right');
    $ops = [['asUrl'], ['search', 'June'], ['searchField', 'name', 'Jun', 'contains'], ['filter', 'status', 'choices', ['active']], ['globalFilter', 'bucket', 'active'], ['searchMatch', 'any'], ['orderBy', 'id', 'desc', 'native'], ['thenBy', 'name'], ['adapterId', 'right']];
    $body = ['version' => 1, 'route' => '/campaigns', 'operations' => $ops];
    $this->postJson('/dapter/share/SharedRecords', $body)->assertOk()->assertJsonPath('url', $direct->toString());
    $this->postJson('/dapter/share/SharedRecords', [...$body, 'operations' => [...$ops, ['orderPreset', 'last']]])->assertOk()->assertJsonPath('url', $direct->orderPreset('last')->toString());
});

it('shares cursor continuations using existing scope and expiry validation', function (): void {
    OptionRecords::$settings = OptionRecords::$settings->pagingMode(PagingMode::Cursor)->query(new QueryOptions(new ResultIdentity([new IdentityColumn('id', 'id', ValueType::Integer)])));
    $cursor = $this->postJson('/dapter/data/SharedRecords', ['version' => 2])->assertOk()->json('paging.next_cursor');
    $body = ['version' => 1, 'route' => '/campaigns', 'operations' => [['asUrl'], ['cursor', $cursor]]];
    $this->postJson('/dapter/share/SharedRecords', $body)->assertOk()->assertJsonPath('url', SharedRecords::share('/campaigns')->asUrl()->cursor($cursor)->toString());
    $this->travel(16)->minutes();
    $this->postJson('/dapter/share/SharedRecords', $body)->assertStatus(409)->assertJsonPath('error.code', 'cursor_expired')->assertJsonMissingPath('url');
});

it('requires a direct concrete source opt-in and keeps unrelated endpoints untouched', function (): void {
    foreach (['OptionRecords', 'InheritedShare', 'NotADataSource', 'UnregisteredSource', 'bad-name'] as $source) {
        $this->postJson('/dapter/share/'.$source, ['version' => 1, 'route' => '/rows', 'operations' => [['asUrl']]])->assertNotFound()->assertJsonPath('error.code', 'source_not_found')->assertJsonMissingPath('url');
    }
    $this->get('/dapter/share/SharedRecords')->assertStatus(405);
    expect(OptionRecords::$reads)->toBe(0);
});

it('uses the source guard, denies before destination resolution, and leaves the default guard intact', function (): void {
    config()->set('auth.guards.alternate', ['driver' => 'session', 'provider' => 'users']);
    OptionRecords::$settings = StoreOptions::make()->guard('alternate')->authorize('can-share');
    Gate::define('can-share', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 42);
    $missingRoute = ['version' => 1, 'route' => 'missing.route', 'operations' => []];
    $this->postJson('/dapter/share/SharedRecords', $missingRoute)->assertUnauthorized()->assertJsonPath('error.code', 'authentication_required');
    $this->actingAs(new GenericUser(['id' => 1]), 'alternate');
    auth()->shouldUse('web');
    $this->postJson('/dapter/share/SharedRecords', $missingRoute)->assertForbidden()->assertJsonPath('error.code', 'access_denied');
    $this->actingAs(new GenericUser(['id' => 42]), 'alternate');
    auth()->shouldUse('web');
    $this->postJson('/dapter/share/SharedRecords', $missingRoute)->assertUnprocessable()->assertJsonPath('error.code', 'invalid_request');
    expect(OptionRecords::$reads)->toBe(0)->and(auth()->getDefaultDriver())->toBe('web');
    $this->postJson('/dapter/share/SharedRecords', ['version' => 1, 'route' => '/rows', 'operations' => [['asUrl']]])->assertOk()->assertJsonPath('url', 'http://localhost/rows');
});

it('enforces native web CSRF middleware before sharing', function (): void {
    app()->instance('env', 'production');
    $this->postJson('/dapter/share/SharedRecords', ['version' => 1, 'route' => '/rows', 'operations' => [['asUrl']]])->assertStatus(419);
    expect(OptionRecords::$reads)->toBe(0);
});

it('rejects operation names, argument shapes and arity outside the transport contract', function (mixed $op): void {
    $this->postJson('/dapter/share/SharedRecords', ['version' => 1, 'route' => '/rows', 'operations' => [['asUrl'], $op]])->assertUnprocessable()->assertExactJson(['version' => 1, 'error' => ['kind' => 'validation', 'code' => 'invalid_request', 'message' => 'The data request could not be completed.']]);
    expect(OptionRecords::$reads)->toBe(0);
})->with([
    'empty tuple' => [[]], 'plain name' => ['search'], 'method map' => [['method' => 'search']], 'unknown method' => [['get']], 'terminal' => [['toString']], 'redirect' => [['toRedirect']], 'constructor' => [['__construct']],
    'extra argument' => [['page', 2, 3]], 'missing argument' => [['cursor']], 'unexpected null' => [['page', null]], 'string as page' => [['page', '2']], 'scalar as search' => [['search', true]],
    'unknown match' => [['searchField', 'name', 'x', 'wildcard']], 'unknown grouping' => [['searchMatch', 'none']], 'unknown sort type' => [['orderBy', 'rank', 'asc', 'magic']], 'null direction' => [['orderBy', 'id', null]],
    'missing initial order' => [['thenBy', 'id']], 'object criterion' => [['filter', 'x', 'id', (object) []]], 'nested list criterion' => [['globalFilter', 'id', [[1]]]], 'invalid sibling' => [['withoutStateKeys', 'a', false]], 'empty id' => [['adapterId', '']],
]);

it('requires a JSON envelope with strict version, destination and operations', function (string $json, int $status, string $code): void {
    $this->call('POST', '/dapter/share/SharedRecords', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: $json)
        ->assertStatus($status)->assertJsonPath('version', 1)->assertJsonPath('error.code', $code)->assertJsonMissingPath('url');
    expect(OptionRecords::$reads)->toBe(0);
})->with([
    ['{', 400, 'malformed_json'], ['[]', 422, 'invalid_request'], ['{"version":1,"route":"a"}', 422, 'invalid_request'], ['{"version":2,"route":"a","operations":[]}', 422, 'invalid_request'],
    ['{"version":1,"route":2,"operations":[]}', 422, 'invalid_request'], ['{"version":1,"route":" ","operations":[]}', 422, 'invalid_request'], ['{"version":1,"route":"a","operations":{}}', 422, 'invalid_request'], ['{"version":1,"route":"a","operations":[],"other":true}', 422, 'invalid_request'],
    ['{"version":1,"route":"a","operations":[["page",1e-999]]}', 422, 'invalid_request'],
]);

it('handles destination failures and resource errors without leaking internal details', function (): void {
    Route::get('/records/{id}', static fn (): string => 'ok')->name('share.required');
    Route::getRoutes()->refreshNameLookups();
    $body = ['version' => 1, 'route' => 'share.required', 'operations' => []];
    $this->postJson('/dapter/share/SharedRecords', $body)->assertUnprocessable()->assertJsonPath('error.code', 'invalid_request');
    $this->postJson('/dapter/share/SharedRecords', [...$body, 'parameters' => ['id' => ['nested' => 1]]])->assertUnprocessable()->assertJsonPath('error.code', 'invalid_request');
    $this->postJson('/dapter/share/SharedRecords', [...$body, 'route' => 'https://external.test', 'operations' => [['asUrl']]])->assertUnprocessable()->assertJsonMissingPath('url');
    $this->postJson('/dapter/share/SharedRecords', [...$body, 'route' => '/rows', 'parameters' => ['extra' => 1], 'operations' => [['asUrl']]])->assertUnprocessable();
    $this->post('/dapter/share/SharedRecords', $body)->assertUnprocessable();
    expect(OptionRecords::$reads)->toBe(0);

    $this->postJson('/dapter/share/BrokenShareRecords', [...$body, 'route' => '/rows', 'operations' => [['asUrl']]])->assertInternalServerError()->assertJsonPath('error.code', 'invalid_source')->assertDontSee('Private connection details.');
});

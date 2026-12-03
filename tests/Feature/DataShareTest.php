<?php

declare(strict_types=1);

use App\DataSources\InheritedShare;
use App\DataSources\NotADataSource;
use App\DataSources\OptionRecords;
use App\DataSources\SharedRecords;
use App\DataSources\ShareRoute;
use ArtisanToolbox\Dapter\CollectionDataSource;
use ArtisanToolbox\Dapter\DataShare;
use ArtisanToolbox\Dapter\EloquentDataSource;
use ArtisanToolbox\Dapter\Enums\MatchType;
use ArtisanToolbox\Dapter\Enums\PagingMode;
use ArtisanToolbox\Dapter\Enums\SearchMatch;
use ArtisanToolbox\Dapter\Enums\SortDirection;
use ArtisanToolbox\Dapter\Enums\ValueType;
use ArtisanToolbox\Dapter\Http\DapterException;
use ArtisanToolbox\Dapter\Options\IdentityColumn;
use ArtisanToolbox\Dapter\Options\QueryOptions;
use ArtisanToolbox\Dapter\Options\ResultIdentity;
use ArtisanToolbox\Dapter\Options\SearchTarget;
use ArtisanToolbox\Dapter\StoreOptions;
use ArtisanToolbox\Dapter\Support\SourceRegistry;
use Illuminate\Auth\GenericUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Assert;

require_once __DIR__.'/../Fixtures/SharedSources.php';

beforeEach(function (): void {
    OptionRecords::$settings = StoreOptions::make()->publicAccess()->pageSize(1)->pageSizeOptions([1, 2]);
    OptionRecords::$reads = 0;
    OptionRecords::$rows = [['id' => 1], ['id' => 2], ['id' => 3]];
});

it('shares the exact accepted page from the authorized read and keeps unrelated query pairs', function (): void {
    $headers = ['X-Dapter-Browser-State' => '1', 'X-Dapter-Share-Token' => '1'];
    $state = ['version' => 2, 'fields' => (object) [], 'global' => (object) [], 'searchMatch' => 'all', 'order' => ['kind' => 'default'], 'paging' => ['mode' => 'offset', 'current' => 99, 'per_page' => 2]];
    $read = $this->postJson('/dapter/data/SharedRecords', ['version' => 2, 'state' => $state], $headers)->assertOk()->assertJsonPath('requested.paging.current', 2);
    $token = $read->json('shareToken');
    expect($token)->toMatch('/^s1\.[A-Za-z0-9_-]+$/');
    $url = SharedRecords::share('/rows?x=a%20b&shared_records=old&x=~*&old=1#records')->asUrl()->page(99)->perPage(2)->withoutStateKeys('old')->toString();
    expect($url)->toBe('http://localhost/rows?x=a+b&x=%7E*&shared_records='.$token.'#records');
});

it('issues tokens only for both explicit version two negotiations, including normalized defaults', function (): void {
    $browser = ['X-Dapter-Browser-State' => '1'];
    $share = ['X-Dapter-Share-Token' => '1'];
    foreach ([[1, $browser + $share], [2, $browser], [2, $share], [2, $browser + ['X-Dapter-Share-Token' => 'true']], [2, []]] as [$version, $headers]) {
        $this->postJson('/dapter/data/SharedRecords', ['version' => $version], $headers)->assertOk()->assertJsonMissingPath('shareToken');
    }
    $read = $this->postJson('/dapter/data/SharedRecords', ['version' => 2], $browser + $share)->assertOk();
    $decoded = json_decode(base64_decode(strtr(substr($read->json('shareToken'), 3), '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
    expect($decoded)->toBe(['source' => 'SharedRecords', 'version' => $read->json('browserState.version'), 'state' => $read->json('requested')]);

    OptionRecords::$rows = [];
    $url = SharedRecords::share('/rows?shared_records=1&keep&shared_records=2#rows')->asUrl()->page(9)->toString();
    expect($url)->toBe('http://localhost/rows?keep=#rows');
});

it('resolves named routes, scalar parameters, aliases, and adapter ownership with Laravel redirects', function (): void {
    Route::get('/records/{team}', static fn (): string => 'ok')->name(ShareRoute::Listing->value);
    Route::getRoutes()->refreshNameLookups();
    resolve(SourceRegistry::class)->register('Reports.Queue', SharedRecords::class);
    OptionRecords::$settings = OptionRecords::$settings->stateKey('shared:reports');
    $url = SharedRecords::share(ShareRoute::Listing, 27)->sourceAlias('Reports.Queue')->adapterId('mobile')->page(2)->toString();
    expect($url)->toStartWith('http://localhost/records/27?shared%3Areports.mobile=s1.');
    $share = SharedRecords::share(ShareRoute::Listing, ['team' => 27])->sourceAlias('Reports.Queue')->adapterId('mobile')->page(2);
    expect($share->toRedirect()->getTargetUrl())->toBe($url)
        ->and($share->toRedirect()->getStatusCode())->toBe(302);
    expect(SharedRecords::share('/records?shared%3Areports=old')->asUrl()->sourceAlias('Reports.Queue')->adapterId('Reports.Queue')->toString())->toBe('http://localhost/records');
    expect(fn (): string => SharedRecords::share('/rows')->asUrl()->toString())->toThrow(LogicException::class)
        ->and(fn (): string => SharedRecords::share('/rows')->asUrl()->sourceAlias('OptionRecords')->toString())->toThrow(InvalidArgumentException::class);
});

it('limits the share factory to directly opted in concrete data sources', function (): void {
    expect(method_exists(CollectionDataSource::class, 'share'))->toBeFalse()
        ->and(method_exists(EloquentDataSource::class, 'share'))->toBeFalse()
        ->and(fn (): DataShare => InheritedShare::share('listing'))->toThrow(LogicException::class)
        ->and(fn (): DataShare => NotADataSource::share('listing'))->toThrow(LogicException::class);
});

it('preserves independent keys and normalizes query and path components like the browser', function (): void {
    $url = SharedRecords::share('http://LOCALHOST:80/a/../rows?shared_records=keep&shared_records.mobile=old&foreign=1&x=1&foreign=2&x=2&space=a%20b&k%5B%5D=*&blank=&%66lag#page')
        ->asUrl()->adapterId('mobile')->withoutStateKeys('foreign')->toString();
    expect($url)->toBe('http://localhost/rows?shared_records=keep&x=1&x=2&space=a+b&k%5B%5D=*&blank=&flag=#page');
});

it('rejects unsafe or ambiguous literal destinations before reading the source', function (string $target): void {
    expect(fn (): RedirectResponse => SharedRecords::share($target)->asUrl()->toRedirect())->toThrow(InvalidArgumentException::class)
        ->and(OptionRecords::$reads)->toBe(0);
})->with(['https://external.test/rows', '//external.test/rows', 'http://user@localhost', 'https://localhost', 'http://localhost:8000', 'http://', 'javascript:alert(1)', '/\\external.test', ' /rows', "/rows\r\nLocation: x", 'relative']);

it('prevents literal route parameters and mutation of existing Laravel signatures', function (): void {
    expect(fn (): DataShare => SharedRecords::share('/users/9', ['user' => 9])->asUrl())->toThrow(InvalidArgumentException::class);
    Route::get('/records/{team}', static fn (): string => 'ok')->name(ShareRoute::Listing->value);
    Route::getRoutes()->refreshNameLookups();
    $signed = URL::signedRoute(ShareRoute::Listing->value, ['team' => 9]);
    expect(SharedRecords::share($signed)->asUrl()->toString())->toBe($signed)
        ->and(fn (): RedirectResponse => SharedRecords::share($signed)->asUrl()->page(2)->toRedirect())->toThrow(InvalidArgumentException::class);
});

it('shares composed criteria, retains term priority and normalizes multiple filters and repeated setters', function (): void {
    OptionRecords::$settings = OptionRecords::$settings
        ->searchableField('name')->filterableField('status', 'state', ['active', 'paused'], multiple: true)
        ->globalSearchable(['name' => new SearchTarget('name', ValueType::String, MatchType::Contains)])
        ->globalFilterable('chosen', ['active', 'paused'], static fn (Collection $rows, string $status): Collection => $rows->where('status', $status))
        ->orderableField('name')->orderableField('id')->multiOrder(true, 2)->searchMatch(SearchMatch::All, [SearchMatch::All, SearchMatch::Any]);
    OptionRecords::$rows = [['id' => 1, 'name' => 'Crème/🦦', 'status' => 'active'], ['id' => 2, 'name' => 'Crème/🦦', 'status' => 'active']];
    $url = SharedRecords::share('/rows')->asUrl()->page(2)->search('unused')->search('Crème/🦦')->searchField('name', 'Crème', MatchType::Contains)->filter('status', 'state', ['active', 'active'])->globalFilter('chosen', 'active')->searchMatch(SearchMatch::Any)->orderBy('id')->orderBy('name')->thenBy('id', SortDirection::Desc)->toString();
    $state = ['version' => 2, 'fields' => ['status' => ['filters' => ['state' => ['value' => ['active']]]], 'name' => ['search' => ['value' => 'Crème', 'matchType' => 'contains']]], 'global' => ['search' => ['value' => 'Crème/🦦'], 'filters' => ['chosen' => ['value' => 'active']]], 'searchMatch' => 'any', 'order' => ['kind' => 'fields', 'terms' => [['field' => 'name', 'direction' => 'asc', 'sortType' => 'native'], ['field' => 'id', 'direction' => 'desc', 'sortType' => 'native']]], 'paging' => ['mode' => 'offset', 'current' => 2, 'per_page' => 1]];
    $read = $this->postJson('/dapter/data/SharedRecords', ['version' => 2, 'state' => $state], ['X-Dapter-Browser-State' => '1', 'X-Dapter-Share-Token' => '1'])->assertOk()->assertJsonPath('data.0.id', 1);
    expect($url)->toBe('http://localhost/rows?shared_records='.$read->json('shareToken'));
});

it('shares a preset and rejects unsupported operations and page sizes', function (): void {
    OptionRecords::$settings = OptionRecords::$settings->globalOrderable('reverse', 'Reverse', static fn (Collection $rows): Collection => $rows->sortByDesc('id')->values());
    $url = SharedRecords::share('/rows')->asUrl()->orderBy('ignored')->orderPreset('reverse')->toString();
    $state = ['version' => 2, 'fields' => (object) [], 'global' => (object) [], 'searchMatch' => 'all', 'order' => ['kind' => 'preset', 'id' => 'reverse'], 'paging' => ['mode' => 'offset', 'current' => 1, 'per_page' => 1]];
    $read = $this->postJson('/dapter/data/SharedRecords', ['version' => 2, 'state' => $state], ['X-Dapter-Browser-State' => '1', 'X-Dapter-Share-Token' => '1'])->assertOk()->assertJsonPath('data.0.id', 3);
    expect($url)->toEndWith('='.$read->json('shareToken'));
    expect(fn (): string => SharedRecords::share('/rows')->asUrl()->orderPreset('missing')->toString())->toThrow(DapterException::class)
        ->and(fn (): string => SharedRecords::share('/rows')->asUrl()->perPage(999)->toString())->toThrow(DapterException::class)
        ->and(fn (): string => SharedRecords::share('/rows')->asUrl()->cursor(null)->toString())->toThrow(DapterException::class);
});

it('applies the listing guard and gate before reading or exposing state and restores the request user', function (): void {
    OptionRecords::$settings = StoreOptions::make()->authorize('share-private-list');
    Gate::define('share-private-list', static fn (GenericUser $user): bool => $user->getAuthIdentifier() === 7);
    $headers = ['X-Dapter-Browser-State' => '1', 'X-Dapter-Share-Token' => '1'];
    $this->postJson('/dapter/data/SharedRecords', ['version' => 2], $headers)->assertUnauthorized()->assertJsonMissingPath('shareToken');
    $data = SharedRecords::share('/rows')->asUrl();
    expect(fn (): string => $data->toString())->toThrow(DapterException::class);
    $this->actingAs(new GenericUser(['id' => 5]));
    $this->postJson('/dapter/data/SharedRecords', ['version' => 2], $headers)->assertForbidden()->assertJsonMissingPath('shareToken');
    $originalResolver = request()->getUserResolver();
    expect(fn (): string => $data->toString())->toThrow(DapterException::class)
        ->and(request()->getUserResolver())->toBe($originalResolver)
        ->and(OptionRecords::$reads)->toBe(0);
    $this->actingAs(new GenericUser(['id' => 7]));
    expect($data->toString())->toBe('http://localhost/rows')->and(OptionRecords::$reads)->toBe(1);
});

it('reuses actual cursor scope, principal, and expiration while sharing the accepted boundary', function (): void {
    $headers = ['X-Dapter-Browser-State' => '1', 'X-Dapter-Share-Token' => '1'];
    OptionRecords::$settings = OptionRecords::$settings->pagingMode(PagingMode::Cursor)->query(new QueryOptions(new ResultIdentity([new IdentityColumn('id', 'id', ValueType::Integer)])));
    $cursor = $this->postJson('/dapter/data/SharedRecords', ['version' => 2], $headers)->assertOk()->json('paging.next_cursor');
    $state = ['version' => 2, 'fields' => (object) [], 'global' => (object) [], 'searchMatch' => 'all', 'order' => ['kind' => 'default'], 'paging' => ['mode' => 'cursor', 'cursor' => $cursor, 'per_page' => 1]];
    $read = $this->postJson('/dapter/data/SharedRecords', ['version' => 2, 'state' => $state], $headers)->assertOk()->assertJsonPath('data.0.id', 2);
    $share = SharedRecords::share('/rows')->asUrl()->cursor($cursor);
    expect($share->toString())->toBe('http://localhost/rows?shared_records='.$read->json('shareToken'))
        ->and(fn (): string => SharedRecords::share('/rows')->asUrl()->page(2)->toString())->toThrow(DapterException::class);
    $this->actingAs(new GenericUser(['id' => 7]));
    expect(fn (): string => $share->toString())->toThrow(DapterException::class);
    auth()->forgetGuards();
    $this->travel(16)->minutes();

    try {
        $share->toString();
        Assert::fail('An expired cursor must reject the share.');
    } catch (DapterException $exception) {
        expect($exception->status)->toBe(409);
    }
});

it('retains the order of global filter handlers when a token is restored', function (): void {
    OptionRecords::$settings = OptionRecords::$settings
        ->globalFilterable('take', [1], static fn (Collection $rows, int $count): Collection => $rows->take($count))
        ->globalFilterable('after', [1], static fn (Collection $rows, int $id): Collection => $rows->where('id', '>', $id));
    $url = SharedRecords::share('/rows')->asUrl()->globalFilter('take', 1)->globalFilter('after', 1)->toString();
    $payload = json_decode(base64_decode(strtr(explode('s1.', $url, 2)[1], '-_', '+/')), flags: JSON_THROW_ON_ERROR);
    expect(array_keys(get_object_vars($payload->state->global->filters)))->toBe(['take', 'after']);
    $this->postJson('/dapter/data/SharedRecords', ['version' => 2, 'state' => $payload->state])->assertOk()->assertJsonCount(0, 'data');
});

it('preserves a simple page and the actual rows returned by that position', function (): void {
    OptionRecords::$settings = OptionRecords::$settings->pagingMode(PagingMode::Simple);
    $url = SharedRecords::share('/rows')->asUrl()->page(2)->toString();
    $payload = json_decode(base64_decode(strtr(explode('s1.', $url, 2)[1], '-_', '+/')), flags: JSON_THROW_ON_ERROR);
    $read = $this->postJson('/dapter/data/SharedRecords', ['version' => 2, 'state' => $payload->state], ['X-Dapter-Browser-State' => '1', 'X-Dapter-Share-Token' => '1'])->assertOk()->assertJsonPath('paging.mode', 'simple')->assertJsonPath('data.0.id', 2);
    expect($url)->toEndWith('='.$read->json('shareToken'));
});

it('replaces malformed query UTF-8 while preserving the configured substitution character', function (): void {
    $before = mb_substitute_character();
    $url = SharedRecords::share('/rows?x=%E1%80%C0')->asUrl()->toString();
    expect($url)->toBe('http://localhost/rows?x=%EF%BF%BD%EF%BF%BD')->and(mb_substitute_character())->toBe($before);
});

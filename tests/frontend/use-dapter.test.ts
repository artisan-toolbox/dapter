import { http, type HttpRequestConfig, type HttpResponse } from '@inertiajs/core';
import { useDapter } from '@artisan-toolbox/dapter';
import { afterEach, beforeEach, expect, it, vi } from 'vite-plus/test';

const original = http.getClient();
const request = vi.fn<(config: HttpRequestConfig) => Promise<HttpResponse>>();
const url = 'https://example.test/campaigns?campaigns=s1.cust0m#results';

function respond(data: unknown, status = 200): HttpResponse {
    return { data: JSON.stringify(data), status, headers: {} };
}

beforeEach(() => {
    request.mockReset();
    request.mockResolvedValue(respond({ version: 1, url }));
    http.setClient({ request });
    vi.stubGlobal('Ziggy', {
        url: 'https://example.test',
        port: null,
        defaults: {},
        routes: { 'dapter.share': { uri: 'dapter/share/{source}', methods: ['POST'] } },
    });
});

afterEach(() => {
    http.setClient(original);
    vi.unstubAllGlobals();
});

it('sends only the requested fluent operations to Laravel and returns its URL', async () => {
    const { share } = useDapter('Marketing.Campaigns');
    const link = share('campaigns.index', { team: 7 })
        .page(2)
        .perPage(25)
        .search('summer')
        .searchField('name', 'summer', 'starts_with')
        .filter('active', 'selected', false)
        .globalFilter('labels', ['planning', 'review'])
        .searchMatch('any')
        .orderBy('name')
        .thenBy('priority', 'desc', 'numeric')
        .adapterId('campaigns')
        .sourceAlias('Campaigns')
        .withoutStateKeys('other.one', 'other.two');

    expect(request).not.toHaveBeenCalled();
    expect(await link.toString()).toBe(url);
    expect(request).toHaveBeenCalledTimes(1);
    const submitted = request.mock.calls[0]?.[0];
    expect(submitted).toMatchObject({
        url: 'https://example.test/dapter/share/Marketing.Campaigns',
        method: 'post',
    });
    expect(JSON.parse(String(submitted?.data))).toEqual({
        version: 1,
        route: 'campaigns.index',
        parameters: { team: 7 },
        operations: [
            ['page', 2],
            ['perPage', 25],
            ['search', 'summer'],
            ['searchField', 'name', 'summer', 'starts_with'],
            ['filter', 'active', 'selected', false],
            ['globalFilter', 'labels', ['planning', 'review']],
            ['searchMatch', 'any'],
            ['orderBy', 'name', 'asc', 'native'],
            ['thenBy', 'priority', 'desc', 'numeric'],
            ['adapterId', 'campaigns'],
            ['sourceAlias', 'Campaigns'],
            ['withoutStateKeys', 'other.one', 'other.two'],
        ],
    });
});

it('navigates after Laravel creates the requested literal link', async () => {
    const assign = vi.fn();
    vi.stubGlobal('window', { location: { origin: 'https://example.test', assign } });
    const pending = useDapter('Campaigns')
        .share('/campaigns#results')
        .asUrl()
        .cursor(null)
        .toRedirect();
    expect(assign).not.toHaveBeenCalled();
    await pending;
    expect(assign).toHaveBeenCalledExactlyOnceWith(url);
    expect(JSON.parse(String(request.mock.calls[0]?.[0].data))).toMatchObject({
        route: '/campaigns#results',
        parameters: [],
        operations: [['asUrl'], ['cursor', null]],
    });
});

it('rejects failed and foreign redirect responses without navigating', async () => {
    const assign = vi.fn();
    vi.stubGlobal('window', { location: { origin: 'https://example.test', assign } });
    request.mockResolvedValueOnce(respond({ version: 1, error: { kind: 'access' } }, 403));
    request.mockResolvedValueOnce(respond({ version: 1, url: 'https://other.test/' }));
    request.mockResolvedValueOnce(respond({ version: 2, url }));
    const link = useDapter('Campaigns').share('campaigns.index');
    await expect(link.toRedirect()).rejects.toThrow();
    await expect(link.toRedirect()).rejects.toThrow('different origin');
    await expect(link.toString()).rejects.toThrow('Invalid Dapter share response');
    expect(assign).not.toHaveBeenCalled();
});

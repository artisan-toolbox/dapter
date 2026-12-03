import { useHttp } from '@inertiajs/vue3';
import { route as routeUrl } from 'ziggy-js';
import { freeze, object, validateJson } from './protocol.js';
import {
    exact,
    type MatchType,
    type Scalar,
    type SearchMatch,
    type SortType,
} from './protocol-v2.js';

type JsonValue = Scalar | readonly JsonValue[] | { readonly [key: string]: JsonValue };
type FilterValue = Scalar | readonly Scalar[];
type Direction = 'asc' | 'desc';

type ShareCommands = {
    search: [text: string];
    searchField:
        | [field: string, value: string | number, matchType: Exclude<MatchType, 'vector'>]
        | [field: string, value: readonly number[], matchType: 'vector'];
    filter: [field: string, id: string, value: FilterValue];
    globalFilter: [id: string, value: FilterValue];
    searchMatch: [match: SearchMatch];
    orderBy: [field: string, direction?: Direction, sortType?: SortType];
    thenBy: [field: string, direction?: Direction, sortType?: SortType];
    orderPreset: [id: string];
    perPage: [size: number];
    page: [page: number];
    cursor: [cursor: string | null];
    adapterId: [id: string];
    sourceAlias: [alias: string];
    withoutStateKeys: [...keys: string[]];
    asUrl: [];
};
type ShareOperation = {
    [Command in keyof ShareCommands]: [Command, ...ShareCommands[Command]];
}[keyof ShareCommands];

export type DataShareBuilder = {
    [Command in keyof ShareCommands]: (...args: ShareCommands[Command]) => DataShareBuilder;
} & {
    toString: () => Promise<string>;
    toRedirect: () => Promise<void>;
};

function shareBuilder(source: string, target: string, parameters: JsonValue): DataShareBuilder {
    const operations: ShareOperation[] = [];

    function add(...operation: ShareOperation): DataShareBuilder {
        operations.push(operation);
        return builder;
    }

    async function toString(): Promise<string> {
        const request = { version: 1, route: target, parameters, operations };
        validateJson(request);
        const payload = freeze(request);
        const response = object(
            await useHttp<Record<string, never>, unknown>({})
                .transform(() => payload)
                .post(routeUrl('dapter.share', { source }), {
                    onHttpException: () => false,
                    onNetworkError: () => false,
                }),
        );
        exact(response, ['version', 'url']);
        if (response.version !== 1 || typeof response.url !== 'string')
            throw new Error('Invalid Dapter share response.');
        const url = new URL(response.url);
        if (!['https:', 'http:'].includes(url.protocol) || url.username || url.password)
            throw new Error('Invalid Dapter share destination.');
        return response.url;
    }

    const builder: DataShareBuilder = {
        search: (text) => add('search', text),
        searchField: (...search) => add('searchField', ...search),
        filter: (field, id, value) => add('filter', field, id, value),
        globalFilter: (id, value) => add('globalFilter', id, value),
        searchMatch: (match) => add('searchMatch', match),
        orderBy: (field, direction = 'asc', sortType = 'native') =>
            add('orderBy', field, direction, sortType),
        thenBy: (field, direction = 'asc', sortType = 'native') =>
            add('thenBy', field, direction, sortType),
        orderPreset: (id) => add('orderPreset', id),
        perPage: (size) => add('perPage', size),
        page: (page) => add('page', page),
        cursor: (cursor) => add('cursor', cursor),
        adapterId: (id) => add('adapterId', id),
        sourceAlias: (alias) => add('sourceAlias', alias),
        withoutStateKeys: (...keys) => add('withoutStateKeys', ...keys),
        asUrl: () => add('asUrl'),
        toString,
        async toRedirect() {
            const url = await toString();
            if (new URL(url).origin !== window.location.origin)
                throw new Error('The Dapter share destination belongs to a different origin.');
            window.location.assign(url);
        },
    };
    return builder;
}

export function useDapter(source: string): {
    share: (route: string, parameters?: JsonValue) => DataShareBuilder;
} {
    return { share: (route, parameters = []) => shareBuilder(source, route, parameters) };
}

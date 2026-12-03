<?php

declare(strict_types=1);

namespace ArtisanToolbox\Dapter\Http;

use ArtisanToolbox\Dapter\Actions\ActionRegistry;
use ArtisanToolbox\Dapter\Drivers\CursorPage;
use ArtisanToolbox\Dapter\Drivers\RawPage;
use ArtisanToolbox\Dapter\Drivers\SimplePage;
use ArtisanToolbox\Dapter\Enums\ErrorCode;
use ArtisanToolbox\Dapter\Enums\ErrorKind;
use ArtisanToolbox\Dapter\Enums\OrderKind;
use ArtisanToolbox\Dapter\Support\ShareToken;
use ArtisanToolbox\Dapter\Support\SourceVersion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

final class DataController
{
    public function __invoke(Request $request, string $source): JsonResponse
    {
        $resolver = $request->getUserResolver();
        $version = 1;

        try {
            $intent = ReadIntent::fromJson($request->getContent());
            $version = $intent->version();
            $context = ReadContext::authorize($source, $request);
            $options = $context->options;
            $browserVersion = $version === 2 && $request->header('X-Dapter-Browser-State') === '1'
                ? (new SourceVersion)->forSource($context->source)
                : null;

            if ($browserVersion !== null && $request->hasHeader('X-Dapter-State-Version') && ! hash_equals($browserVersion, (string) $request->header('X-Dapter-State-Version'))) {
                $intent = ReadIntent::fromJson('{"version":2}');
            }
            [$read, $selection] = $context->negotiate($intent);
            $page = $read->execute();
            $actions = (new ActionRegistry)->metadata($context->source, $options, $page->rows, $context->user);
            $position = $page->paging->toArray();
            $prepared = (new RowSerializer)->prepare($page->rows, $options, $context->live?->restored->request ?? clone $request, $context->live?->projection);

            $requested = $selection->requested($options, $page->paging, $version);
            $terms = $requested['order']['terms'] ?? [];
            $response = [
                'version' => $version,
                'data' => $prepared->data,
                'requested' => $requested,
                'state' => ['order' => ($version === 2 ? $page->effectiveOrder : null) ?? ($selection->order === [] ? ['kind' => OrderKind::Source->value] : ['kind' => 'terms', 'terms' => $terms]), 'paging' => $position],
                'paging' => $this->paging($page),
                'capabilities' => $read->wireCapabilities(),
            ];

            if ($version === 2) {
                $response['metadata'] = ['records' => $prepared->records, 'channel' => $context->live?->channel];

                if ($browserVersion !== null) {
                    $response['browserState'] = $options->browserState->toArray($source, $browserVersion);

                    if ($request->header('X-Dapter-Share-Token') === '1') {
                        $response['shareToken'] = ShareToken::encode($source, $browserVersion, $requested);
                    }
                }
            }

            if ($actions !== []) {
                $response['actions'] = $actions;
            }

            return new JsonResponse($response);
        } catch (Throwable $exception) {
            $envelope = json_decode($request->getContent());

            if (is_object($envelope) && ($envelope->version ?? null) === 2) {
                $version = 2;
            }
            $error = $exception instanceof DapterException ? $exception : DapterException::configuration();
            $body = ['version' => $version, 'error' => ['kind' => $error->kind->value, 'code' => $error->errorCode, 'message' => $error->getMessage()]];

            if ($error->kind === ErrorKind::CursorExpired) {
                $body['error']['message'] = 'The cursor has expired. Restart pagination to continue.';
                $body['error']['recovery'] = 'restart';
            }

            if ($error->status === 422) {
                $body['errors'] = ['_dapter_kind' => [$error->kind->value]];

                if ($version === 2 && $error->errorCode === ErrorCode::InvalidCursor->value) {
                    $body['errors']['_dapter_code'] = [$error->errorCode];
                }
            }

            return new JsonResponse($body, $error->status);
        } finally {
            $request->setUserResolver($resolver);
        }
    }

    /** @return array<string,mixed> */
    private function paging(RawPage|SimplePage|CursorPage $page): array
    {
        $position = $page->paging->toArray();

        if ($page instanceof RawPage) {
            return [...$position, 'pages' => $page->pages, 'total' => $page->total, 'filtered' => $page->filtered ?? $page->total, 'has_previous' => $page->paging->current > 1, 'has_next' => $page->paging->current < $page->pages];
        }

        return [...$position, ...($page instanceof CursorPage ? ['current' => null] : []), 'pages' => null, 'total' => $page->counts?->total, 'filtered' => $page->counts?->filtered, 'previous_cursor' => $page instanceof CursorPage ? $page->previousCursor : null, 'next_cursor' => $page instanceof CursorPage ? $page->nextCursor : null, 'has_previous' => $page instanceof CursorPage ? $page->previousCursor !== null : $page->hasPrevious, 'has_next' => $page instanceof CursorPage ? $page->nextCursor !== null : $page->hasNext];
    }
}

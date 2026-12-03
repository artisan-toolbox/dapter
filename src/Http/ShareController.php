<?php

declare(strict_types=1);

namespace ArtisanToolbox\Dapter\Http;

use ArtisanToolbox\Dapter\Enums\ErrorKind;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Throwable;

final class ShareController
{
    public function __invoke(Request $request, string $source): JsonResponse
    {
        try {
            if (! $request->isJson()) {
                throw DapterException::validation();
            }

            $share = ShareInput::fromJson($source, $request->getContent());

            return new JsonResponse(['version' => 1, 'url' => $share->toString()]);
        } catch (Throwable $exception) {
            $error = match (true) {
                $exception instanceof DapterException => $exception,
                $exception instanceof InvalidShareInput, $exception instanceof RouteNotFoundException, $exception instanceof UrlGenerationException => DapterException::validation(),
                default => DapterException::configuration(),
            };
            $message = $error->kind === ErrorKind::CursorExpired ? 'The cursor has expired. Restart pagination to continue.' : $error->getMessage();

            return new JsonResponse(['version' => 1, 'error' => ['kind' => $error->kind->value, 'code' => $error->errorCode, 'message' => $message]], $error->status);
        }
    }
}

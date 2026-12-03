<?php

declare(strict_types=1);

namespace ArtisanToolbox\Dapter\Http;

use ArtisanToolbox\Dapter\Broadcasting\LiveRead;
use ArtisanToolbox\Dapter\Broadcasting\RecipientContexts;
use ArtisanToolbox\Dapter\Contracts\DataSource;
use ArtisanToolbox\Dapter\Contracts\IdentityLookupDriver;
use ArtisanToolbox\Dapter\Drivers\DriverFactory;
use ArtisanToolbox\Dapter\Drivers\NegotiatedRead;
use ArtisanToolbox\Dapter\Drivers\ReadSelection;
use ArtisanToolbox\Dapter\Enums\AccessMode;
use ArtisanToolbox\Dapter\Enums\ErrorCode;
use ArtisanToolbox\Dapter\Enums\ErrorKind;
use ArtisanToolbox\Dapter\Options\OptionsResolver;
use ArtisanToolbox\Dapter\Options\ResolvedStoreOptions;
use ArtisanToolbox\Dapter\Paging\CursorAccess;
use ArtisanToolbox\Dapter\Support\SourceRegistry;
use ArtisanToolbox\Dapter\Support\SourceResolver;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory;
use Illuminate\Http\Request;

/** @internal */
final readonly class ReadContext
{
    private function __construct(public string $alias, public DataSource $source, public ResolvedStoreOptions $options, public ?Authenticatable $user, public ?LiveRead $live) {}

    public static function authorize(string $source, Request $request): self
    {
        $live = resolve(SourceRegistry::class)->live($source) === null ? null : resolve(RecipientContexts::class)->listing($source, $request);
        $instance = $live?->restored->source ?? (new SourceResolver)->resolve($source);
        $options = $live === null ? (new OptionsResolver)->resolve($instance) : $live->options;
        $user = $live === null ? resolve(Factory::class)->guard($options->guard)->user() : $live->restored->request->user();

        throw_if($options->access === AccessMode::Required && $user === null, DapterException::class, ErrorKind::Access, ErrorCode::AuthenticationRequired, 401);
        $request->setUserResolver(static fn (?string $guard = null) => $user);

        if ($live === null && $options->authorization !== null) {
            try {
                resolve(Gate::class)->forUser($user)->authorize($options->authorization->ability, $options->authorization->arguments);
            } catch (AuthorizationException $exception) {
                $status = $exception->status();
                $status = is_int($status) && $status >= 400 && $status <= 599 ? $status : 403;

                throw new DapterException(ErrorKind::Access, $status === 404 ? ErrorCode::SourceNotFound : ErrorCode::AccessDenied, $status);
            }
        }

        if ($options->broadcasting !== null && $live === null) {
            throw DapterException::configuration();
        }

        return new self($source, $instance, $options, $user, $live);
    }

    /** @return array{NegotiatedRead, ReadSelection} */
    public function negotiate(ReadIntent $intent): array
    {
        $paging = $intent->paging($this->options);
        $selection = $intent->selection($this->options);
        $cursorAccess = $paging instanceof CursorRequest ? CursorAccess::forSource($this->alias, $this->source, $this->options, $selection, $paging, $this->user) : null;
        $profiled = (new DriverFactory)->profiled($this->source, $this->options);

        if ($this->options->broadcasting !== null && ! $profiled->driver instanceof IdentityLookupDriver) {
            throw DapterException::configuration();
        }
        $read = NegotiatedRead::fromDriver($profiled->driver, $this->options, $paging, $selection, $intent->version(), $cursorAccess, $profiled->profile);

        return [$read, $selection];
    }
}

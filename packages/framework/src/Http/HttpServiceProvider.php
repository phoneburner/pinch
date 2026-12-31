<?php

declare(strict_types=1);

namespace PhoneBurner\Pinch\Framework\Http;

use Crell\AttributeUtils\ClassAnalyzer;
use Laminas\HttpHandlerRunner\Emitter\EmitterInterface;
use PhoneBurner\ApiHandler\HandlerFactory as HandlerFactoryContract;
use PhoneBurner\ApiHandler\TransformableResponseFactory;
use PhoneBurner\Pinch\Attribute\Usage\Internal;
use PhoneBurner\Pinch\Component\App\App;
use PhoneBurner\Pinch\Component\App\DeferrableServiceProvider;
use PhoneBurner\Pinch\Component\App\ServiceFactory\NewInstanceServiceFactory;
use PhoneBurner\Pinch\Component\Cryptography\KeyManagement\KeyChain;
use PhoneBurner\Pinch\Component\Cryptography\Natrium;
use PhoneBurner\Pinch\Component\Http\Cookie\CookieJar;
use PhoneBurner\Pinch\Component\Http\Message\RequestSerializer;
use PhoneBurner\Pinch\Component\Http\Message\ResponseSerializer;
use PhoneBurner\Pinch\Component\Http\MessageSignature\HttpMessageSignatureFactory as HttpMessageSignatureFactoryContract;
use PhoneBurner\Pinch\Component\Http\Middleware\LazyMiddlewareRequestHandlerFactory;
use PhoneBurner\Pinch\Component\Http\Middleware\MiddlewareRequestHandlerFactory;
use PhoneBurner\Pinch\Component\Http\Middleware\NullThrottleRequests;
use PhoneBurner\Pinch\Component\Http\Middleware\ThrottleRequests;
use PhoneBurner\Pinch\Component\Http\RateLimiter\NullRateLimiter;
use PhoneBurner\Pinch\Component\Http\RateLimiter\RateLimiter;
use PhoneBurner\Pinch\Component\Http\Request\RequestFactory as RequestFactoryContract;
use PhoneBurner\Pinch\Component\Http\Request\RequestHandlerFactory;
use PhoneBurner\Pinch\Component\Http\Response\Exceptional\TransformerStrategies\HtmlResponseTransformerStrategy;
use PhoneBurner\Pinch\Component\Http\Response\Exceptional\TransformerStrategies\JsonResponseTransformerStrategy;
use PhoneBurner\Pinch\Component\Http\Response\Exceptional\TransformerStrategies\TextResponseTransformerStrategy;
use PhoneBurner\Pinch\Component\Http\Routing\Definition\DefinitionList;
use PhoneBurner\Pinch\Component\Http\Routing\Definition\LazyConfigDefinitionList;
use PhoneBurner\Pinch\Component\Http\Routing\RequestHandler\NotFoundRequestHandler;
use PhoneBurner\Pinch\Component\Http\Routing\RequestHandler\StaticFileRequestHandler;
use PhoneBurner\Pinch\Component\Http\Routing\RouteProvider;
use PhoneBurner\Pinch\Component\Http\Routing\Router;
use PhoneBurner\Pinch\Component\Http\Session\SessionHandler;
use PhoneBurner\Pinch\Component\Http\Session\SessionManager as SessionManagerContract;
use PhoneBurner\Pinch\Component\Http\Stream\StreamFactory;
use PhoneBurner\Pinch\Component\Logging\LogTrace;
use PhoneBurner\Pinch\Framework\Http\Api\Hal\HalMiddleware;
use PhoneBurner\Pinch\Framework\Http\Api\Hal\NullEmbedder;
use PhoneBurner\Pinch\Framework\Http\Api\Hal\RouteDefinitionSelfLinker;
use PhoneBurner\Pinch\Framework\Http\Api\Handler\ApiResponseFactory;
use PhoneBurner\Pinch\Framework\Http\Api\Handler\GenericResolver;
use PhoneBurner\Pinch\Framework\Http\Api\Handler\HandlerFactory;
use PhoneBurner\Pinch\Framework\Http\Config\HttpConfigStruct;
use PhoneBurner\Pinch\Framework\Http\Cookie\CookieEncrypter;
use PhoneBurner\Pinch\Framework\Http\Cookie\Middleware\ManageCookies;
use PhoneBurner\Pinch\Framework\Http\Emitter\MappingEmitter;
use PhoneBurner\Pinch\Framework\Http\EventListener\WriteSerializedRequestToFile;
use PhoneBurner\Pinch\Framework\Http\EventListener\WriteSerializedResponseToFile;
use PhoneBurner\Pinch\Framework\Http\MessageSignature\Rfc9421\HttpMessageSignatureFactory;
use PhoneBurner\Pinch\Framework\Http\Middleware\AddCorrelationIdHeaderToResponse;
use PhoneBurner\Pinch\Framework\Http\Middleware\CatchExceptionalResponses;
use PhoneBurner\Pinch\Framework\Http\Middleware\RestrictToNonProductionEnvironments;
use PhoneBurner\Pinch\Framework\Http\Middleware\TransformHttpExceptionResponses;
use PhoneBurner\Pinch\Framework\Http\RateLimiter\RedisRateLimiter;
use PhoneBurner\Pinch\Framework\Http\Request\RequestFactory;
use PhoneBurner\Pinch\Framework\Http\RequestHandler\CspViolationReportRequestHandler;
use PhoneBurner\Pinch\Framework\Http\RequestHandler\ErrorRequestHandler;
use PhoneBurner\Pinch\Framework\Http\RequestHandler\LogoutRequestHandler;
use PhoneBurner\Pinch\Framework\Http\RequestHandler\LoopbackRequestHandler;
use PhoneBurner\Pinch\Framework\Http\RequestHandler\OpenApiRequestHandler;
use PhoneBurner\Pinch\Framework\Http\RequestHandler\PhpInfoRequestHandler;
use PhoneBurner\Pinch\Framework\Http\Routing\Command\CacheRoutesCommand;
use PhoneBurner\Pinch\Framework\Http\Routing\Command\ListRoutesCommand;
use PhoneBurner\Pinch\Framework\Http\Routing\FastRoute\FastRouteDispatcherFactory;
use PhoneBurner\Pinch\Framework\Http\Routing\FastRoute\FastRouteResultFactory;
use PhoneBurner\Pinch\Framework\Http\Routing\FastRouter;
use PhoneBurner\Pinch\Framework\Http\Routing\Middleware\AttachRouteToRequest;
use PhoneBurner\Pinch\Framework\Http\Routing\Middleware\DispatchRouteMiddleware;
use PhoneBurner\Pinch\Framework\Http\Routing\Middleware\DispatchRouteRequestHandler;
use PhoneBurner\Pinch\Framework\Http\Session\Middleware\EnableHttpSession;
use PhoneBurner\Pinch\Framework\Http\Session\SessionHandlerServiceFactory;
use PhoneBurner\Pinch\Framework\Http\Session\SessionManager;
use PhoneBurner\Pinch\Time\Clock\Clock;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use Redis;

use function PhoneBurner\Pinch\Framework\path;
use function PhoneBurner\Pinch\ghost;
use function PhoneBurner\Pinch\Type\narrow;

/**
 * @codeCoverageIgnore
 */
#[Internal('Override Definitions in Application Service Providers')]
final class HttpServiceProvider implements DeferrableServiceProvider
{
    public static function provides(): array
    {
        return [
            AttachRouteToRequest::class,
            CacheRoutesCommand::class,
            CatchExceptionalResponses::class,
            CookieEncrypter::class,
            CookieJar::class,
            CspViolationReportRequestHandler::class,
            DefinitionList::class,
            DispatchRouteMiddleware::class,
            DispatchRouteRequestHandler::class,
            EmitterInterface::class,
            EnableHttpSession::class,
            ErrorRequestHandler::class,
            FastRouteDispatcherFactory::class,
            FastRouteResultFactory::class,
            FastRouter::class,
            GenericResolver::class,
            HalMiddleware::class,
            HandlerFactory::class,
            HandlerFactoryContract::class,
            HtmlResponseTransformerStrategy::class,
            HttpKernel::class,
            JsonResponseTransformerStrategy::class,
            ListRoutesCommand::class,
            LogoutRequestHandler::class,
            LoopbackRequestHandler::class,
            ManageCookies::class,
            MiddlewareRequestHandlerFactory::class,
            NotFoundRequestHandler::class,
            NullEmbedder::class,
            OpenApiRequestHandler::class,
            PhpInfoRequestHandler::class,
            RateLimiter::class,
            RequestFactory::class,
            RequestFactoryContract::class,
            RequestFactoryInterface::class,
            RequestHandlerFactory::class,
            RequestHandlerInterface::class,
            RequestSerializer::class,
            ResponseSerializer::class,
            RestrictToNonProductionEnvironments::class,
            Router::class,
            RouteDefinitionSelfLinker::class,
            ServerRequestFactoryInterface::class,
            SessionHandler::class,
            SessionManager::class,
            SessionManagerContract::class,
            StaticFileRequestHandler::class,
            StreamFactory::class,
            StreamFactoryInterface::class,
            TextResponseTransformerStrategy::class,
            ThrottleRequests::class,
            TransformHttpExceptionResponses::class,
            WriteSerializedRequestToFile::class,
            WriteSerializedResponseToFile::class,
        ];
    }

    public static function bind(): array
    {
        return [
            Router::class => FastRouter::class,
            SessionManagerContract::class => SessionManager::class,
            RateLimiter::class => RedisRateLimiter::class,
            RequestFactoryContract::class => RequestFactory::class,
            RequestFactoryInterface::class => RequestFactory::class,
            StreamFactoryInterface::class => StreamFactory::class,
            ServerRequestFactoryInterface::class => RequestFactory::class,
            HttpMessageSignatureFactoryContract::class => HttpMessageSignatureFactory::class,
            HandlerFactoryContract::class => HandlerFactory::class,
        ];
    }

    #[\Override]
    public static function register(App $app): void
    {
        $app->set(RequestSerializer::class, NewInstanceServiceFactory::singleton());
        $app->set(ResponseSerializer::class, NewInstanceServiceFactory::singleton());
        $app->set(JsonResponseTransformerStrategy::class, NewInstanceServiceFactory::singleton());
        $app->set(HtmlResponseTransformerStrategy::class, NewInstanceServiceFactory::singleton());
        $app->set(TextResponseTransformerStrategy::class, NewInstanceServiceFactory::singleton());
        $app->set(ErrorRequestHandler::class, NewInstanceServiceFactory::singleton());
        $app->set(FastRouteResultFactory::class, NewInstanceServiceFactory::singleton());
        $app->set(StaticFileRequestHandler::class, NewInstanceServiceFactory::singleton());
        $app->set(
            RequestFactory::class,
            static fn(App $app): RequestFactory => new RequestFactory(
                $app->get(HttpConfigStruct::class)->trusted_proxies,
            ),
        );
        $app->set(StreamFactory::class, NewInstanceServiceFactory::singleton());

        $app->set(
            HttpKernel::class,
            static fn(App $app): HttpKernel => new HttpKernel(
                $app->get(RequestFactory::class),
                $app->get(RequestHandlerInterface::class),
                $app->get(EmitterInterface::class),
                $app->environment->stage,
                $app->get(EventDispatcherInterface::class),
            ),
        );

        $app->set(
            RequestHandlerFactory::class,
            static fn(App $app): RequestHandlerFactory => new RequestHandlerFactory($app),
        );

        $app->set(
            EmitterInterface::class,
            static fn(App $app): EmitterInterface => new MappingEmitter(),
        );

        $app->set(
            MiddlewareRequestHandlerFactory::class,
            static fn(App $app): MiddlewareRequestHandlerFactory => new LazyMiddlewareRequestHandlerFactory(
                $app->services,
                $app->get(EventDispatcherInterface::class),
            ),
        );

        $app->set(
            RequestHandlerInterface::class,
            static fn(App $app): RequestHandlerInterface => $app->get(MiddlewareRequestHandlerFactory::class)->queue(
                narrow(RequestHandlerInterface::class, $app->get(
                    $app->get(HttpConfigStruct::class)->routing->fallback_handler ?: NotFoundRequestHandler::class,
                )),
                $app->get(HttpConfigStruct::class)->middleware,
            ),
        );

        $app->set(
            AddCorrelationIdHeaderToResponse::class,
            static fn(App $app): AddCorrelationIdHeaderToResponse => new AddCorrelationIdHeaderToResponse(
                $app->get(LogTrace::class),
            ),
        );

        $app->set(
            TransformHttpExceptionResponses::class,
            static fn(App $app): TransformHttpExceptionResponses => new TransformHttpExceptionResponses(
                $app->get(LogTrace::class),
                $app->get(HttpConfigStruct::class)->exceptional_response_default_transformer ?: TextResponseTransformerStrategy::class,
            ),
        );

        $app->set(
            CatchExceptionalResponses::class,
            static fn(App $app): CatchExceptionalResponses => new CatchExceptionalResponses(
                $app->get(LoggerInterface::class),
                $app->environment->stage,
                $app->environment->context,
            ),
        );

        $app->set(
            NotFoundRequestHandler::class,
            static fn(App $app): NotFoundRequestHandler => new NotFoundRequestHandler(
                $app->get(LoggerInterface::class),
            ),
        );

        $app->set(
            CspViolationReportRequestHandler::class,
            static fn(App $app): CspViolationReportRequestHandler => new CspViolationReportRequestHandler(
                $app->get(LoggerInterface::class),
            ),
        );

        $app->set(
            FastRouter::class,
            static fn(App $app): FastRouter => new FastRouter(
                $app->get(DefinitionList::class),
                $app->get(FastRouteDispatcherFactory::class),
                $app->get(FastRouteResultFactory::class),
            ),
        );

        $app->set(
            FastRouteDispatcherFactory::class,
            static fn(App $app): FastRouteDispatcherFactory => new FastRouteDispatcherFactory(
                $app->get(LoggerInterface::class),
                $app->get(HttpConfigStruct::class)->routing,
            ),
        );

        $app->set(
            DefinitionList::class,
            static fn(App $app): DefinitionList => LazyConfigDefinitionList::makeFromCallable(...\array_map(
                static fn(string $provider): RouteProvider => narrow(RouteProvider::class, new $provider()),
                $app->get(HttpConfigStruct::class)->routing->route_providers ?? [],
            )),
        );

        $app->set(
            ListRoutesCommand::class,
            static fn(App $app): ListRoutesCommand => new ListRoutesCommand(
                $app->get(DefinitionList::class),
            ),
        );

        $app->ghost(CacheRoutesCommand::class, static fn(CacheRoutesCommand $ghost): null => $ghost->__construct(
            $app->config,
            $app->get(FastRouter::class),
        ));

        $app->ghost(CookieEncrypter::class, static fn(CookieEncrypter $ghost): null => $ghost->__construct(
            $app->get(Natrium::class),
            $app->get(HttpConfigStruct::class)->unencrypted_cookie_names,
        ));

        $app->set(CookieJar::class, NewInstanceServiceFactory::singleton());

        $app->set(
            ManageCookies::class,
            static fn(App $app): ManageCookies => new ManageCookies(
                $app->get(CookieJar::class),
                $app->get(CookieEncrypter::class),
                $app->get(Clock::class),
            ),
        );

        $app->set(
            AttachRouteToRequest::class,
            static fn(App $app): AttachRouteToRequest => new AttachRouteToRequest(
                $app->get(Router::class),
            ),
        );

        $app->set(
            DispatchRouteMiddleware::class,
            static fn(App $app): DispatchRouteMiddleware => new DispatchRouteMiddleware(
                $app->get(MiddlewareRequestHandlerFactory::class),
            ),
        );

        $app->set(
            DispatchRouteRequestHandler::class,
            static fn(App $app): DispatchRouteRequestHandler => new DispatchRouteRequestHandler(
                $app->get(RequestHandlerFactory::class),
            ),
        );

        $app->set(
            LogoutRequestHandler::class,
            static fn(App $app): LogoutRequestHandler => new LogoutRequestHandler(
                $app->get(SessionManager::class),
                $app->get(EventDispatcherInterface::class),
                $app->get(HttpConfigStruct::class)->logout_redirect_url ?: LogoutRequestHandler::DEFAULT_REDIRECT,
            ),
        );

        $app->set(SessionHandler::class, new SessionHandlerServiceFactory());

        $app->ghost(SessionManager::class, static fn(SessionManager $ghost): null => $ghost->__construct(
            $app->get(SessionHandler::class),
            $app->get(HttpConfigStruct::class)->session,
            $app->get(Natrium::class),
            $app->get(LoggerInterface::class),
        ));

        $app->set(
            RateLimiter::class,
            static function (App $app): RateLimiter {
                $config = $app->get(HttpConfigStruct::class)->global_rate_limiting;
                $rate_limiter_class = $config?->enabled ? $config->rate_limiter_class : NullRateLimiter::class;

                return match ($rate_limiter_class) {
                    NullRateLimiter::class => ghost(static fn(NullRateLimiter $ghost): null => $ghost->__construct(
                        $app->get(Clock::class),
                        $app->get(EventDispatcherInterface::class),
                    )),
                    RedisRateLimiter::class => ghost(static fn(RedisRateLimiter $ghost): null => $ghost->__construct(
                        $app->get(Redis::class),
                        $app->get(Clock::class),
                        $app->get(EventDispatcherInterface::class),
                    )),
                    default => $app->get($rate_limiter_class),
                };
            },
        );

        $app->set(
            ThrottleRequests::class,
            static function (App $app): ThrottleRequests {
                $config = $app->get(HttpConfigStruct::class)->global_rate_limiting;
                if ($config === null || $config->enabled === false) {
                    return new NullThrottleRequests();
                }

                return new ThrottleRequests(
                    $app->get(RateLimiter::class),
                    $config->default_per_second_max,
                    $config->default_per_minute_max,
                );
            },
        );

        $app->ghost(WriteSerializedRequestToFile::class, static fn(WriteSerializedRequestToFile $ghost): null => $ghost->__construct(
            $app->get(RequestSerializer::class),
            $app->get(LogTrace::class),
            $app->get(LoggerInterface::class),
        ));

        $app->ghost(WriteSerializedResponseToFile::class, static fn(WriteSerializedResponseToFile $ghost): null => $ghost->__construct(
            $app->get(ResponseSerializer::class),
            $app->get(LogTrace::class),
            $app->get(LoggerInterface::class),
        ));

        $app->ghost(HttpMessageSignatureFactory::class, static fn(HttpMessageSignatureFactory $ghost): null => $ghost->__construct(
            $app->get(Natrium::class),
            $app->get(KeyChain::class),
            $app->get(Clock::class),
        ));

        $app->set(
            LoopbackRequestHandler::class,
            static fn(App $app): LoopbackRequestHandler => new LoopbackRequestHandler(
                $app->get(EventDispatcherInterface::class),
            ),
        );

        $app->set(PhpInfoRequestHandler::class, NewInstanceServiceFactory::singleton());

        $app->set(
            EnableHttpSession::class,
            static fn(App $app): EnableHttpSession => new EnableHttpSession(
                $app->get(SessionManager::class),
                $app->get(CookieJar::class),
            ),
        );

        $app->set(
            RestrictToNonProductionEnvironments::class,
            static fn(App $app): RestrictToNonProductionEnvironments => new RestrictToNonProductionEnvironments(
                $app->environment->stage,
            ),
        );

        $app->set(
            OpenApiRequestHandler::class,
            static fn(App $app): OpenApiRequestHandler => new OpenApiRequestHandler(
                path('/resources/views/openapi.json'),
                path('/resources/views/openapi.html'), // do not enable YAML by default
            ),
        );

        $app->set(
            GenericResolver::class,
            static fn(App $app): GenericResolver => new GenericResolver(
                $app,
                $app->get(Router::class),
            ),
        );

        $app->set(
            HalMiddleware::class,
            static fn(App $app): HalMiddleware => new HalMiddleware($app),
        );

        $app->set(
            HandlerFactory::class,
            static fn(App $app): HandlerFactory => new HandlerFactory(
                $app->services,
                new TransformableResponseFactory(
                    new ApiResponseFactory(),
                ),
            ),
        );

        $app->set(NullEmbedder::class, NewInstanceServiceFactory::singleton());

        $app->set(
            RouteDefinitionSelfLinker::class,
            static fn(App $app): RouteDefinitionSelfLinker => new RouteDefinitionSelfLinker(
                $app->get(DefinitionList::class),
                $app->get(ClassAnalyzer::class),
            ),
        );
    }
}

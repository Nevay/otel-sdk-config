<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Configuration\Internal;

use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Logs\LoggerProviderInterface;
use OpenTelemetry\API\Metrics\MeterProviderInterface;
use OpenTelemetry\API\Trace\TracerProviderInterface;
use Psr\Log\LoggerInterface;
use ReflectionProperty;

/**
 * Builds the Context of the configured SDK out of the entry context. The
 * configuration plugins build the providers and then replace the context
 * they were handed - the replacement carries the SDK's providers, while the
 * entry context carries the SPI-loaded ConfigurationExtensions and the
 * Customization/FileMetadata extensions the components resolve from the
 * context. The replacement must keep those extensions: the OTLP exporters
 * fetch their SharedHttpClient through Context::getExtension(), and a
 * context without the extension resolves nothing.
 *
 * The Context API exposes no way to enumerate its extensions, so the copy
 * reads the private extensions property of the incoming context and grafts
 * each entry into the new one under its original key. The reflection
 * covers the provider-swap path only: the sites that swap only the logger
 * use the public Context::withLogger() instead, which preserves the
 * extensions, so no logger-only site depends on the reflection. Every
 * other element of the Context API - the three providers and the logger -
 * is public and is replaced by the parameters here; a null parameter keeps
 * the incoming context's element.
 *
 * @internal
 */
final class ContextBuilder {

    /**
     * @param Context $context the context whose extensions (and unset elements) the result carries
     * @param TracerProviderInterface|null $tracerProvider replacement tracer provider, null keeps the incoming one
     * @param MeterProviderInterface|null $meterProvider replacement meter provider, null keeps the incoming one
     * @param LoggerProviderInterface|null $loggerProvider replacement logger provider, null keeps the incoming one
     * @param LoggerInterface|null $logger replacement logger, null keeps the incoming one
     */
    public static function build(
        Context $context,
        ?TracerProviderInterface $tracerProvider = null,
        ?MeterProviderInterface $meterProvider = null,
        ?LoggerProviderInterface $loggerProvider = null,
        ?LoggerInterface $logger = null,
    ): Context {
        /** @var array<class-string, object> $extensions */
        $extensions = (new ReflectionProperty(Context::class, 'extensions'))->getValue($context);

        $context = new Context(
            $tracerProvider ?? $context->tracerProvider,
            $meterProvider ?? $context->meterProvider,
            $loggerProvider ?? $context->loggerProvider,
            $logger ?? $context->logger,
        );
        foreach ($extensions as $type => $extension) {
            $context = $context->withExtension($extension, $type);
        }

        return $context;
    }
}

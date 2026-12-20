<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Configuration\ConfigEnv;

use InvalidArgumentException;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Logger;
use Nevay\OTelSDK\Common\Configurator\RuleConfiguratorBuilder;
use Nevay\OTelSDK\Common\Resource;
use Nevay\OTelSDK\Common\ResourceDetector;
use Nevay\OTelSDK\Common\Schema\StaticResourceTransformer;
use Nevay\OTelSDK\Common\Schema\TransformationException;
use Nevay\OTelSDK\Configuration\ConfigEnv\Attributes\AssociateWithPullMetricReader;
use Nevay\OTelSDK\Configuration\ConfigEnv\Attributes\AssociateWithSimpleLogRecordProcessor;
use Nevay\OTelSDK\Configuration\ConfigEnv\Attributes\AssociateWithSimpleSpanProcessor;
use Nevay\OTelSDK\Configuration\ConfigurationResult;
use Nevay\OTelSDK\Configuration\Customization;
use Nevay\OTelSDK\Configuration\Distribution\DistributionConfiguration;
use Nevay\OTelSDK\Configuration\Distribution\DistributionProperties;
use Nevay\OTelSDK\Configuration\Distribution\OTelSDKConfiguration;
use Nevay\OTelSDK\Configuration\Env\EnvReader;
use Nevay\OTelSDK\Configuration\Internal\ConfigEnv\DebugEnvReader;
use Nevay\OTelSDK\Configuration\Internal\ConfigEnv\EnvComponentLoaderRegistry;
use Nevay\OTelSDK\Configuration\Internal\ConfigEnv\EnvResolver;
use Nevay\OTelSDK\Configuration\Internal\ContextBuilder;
use Nevay\OTelSDK\Configuration\Internal\DistributionRegistry;
use Nevay\OTelSDK\Configuration\Internal\Util;
use Nevay\OTelSDK\Configuration\SelfDiagnostics;
use Nevay\OTelSDK\Configuration\SelfDiagnostics\Diagnostics;
use Nevay\OTelSDK\Logs\LogRecordExporter;
use Nevay\OTelSDK\Logs\LogRecordProcessor\BatchLogRecordProcessor;
use Nevay\OTelSDK\Logs\LogRecordProcessor\SimpleLogRecordProcessor;
use Nevay\OTelSDK\Logs\LoggerConfig;
use Nevay\OTelSDK\Logs\LoggerProvider;
use Nevay\OTelSDK\Logs\LoggerProviderBuilder;
use Nevay\OTelSDK\Logs\NoopLoggerProvider;
use Nevay\OTelSDK\Metrics\ExemplarFilter;
use Nevay\OTelSDK\Metrics\MeterConfig;
use Nevay\OTelSDK\Metrics\MeterProvider;
use Nevay\OTelSDK\Metrics\MeterProviderBuilder;
use Nevay\OTelSDK\Metrics\MetricExporter;
use Nevay\OTelSDK\Metrics\MetricReader\PeriodicExportingMetricReader;
use Nevay\OTelSDK\Metrics\MetricReader\PullMetricReader;
use Nevay\OTelSDK\Metrics\NoopMeterProvider;
use Nevay\OTelSDK\Trace\NoopTracerProvider;
use Nevay\OTelSDK\Trace\Sampler;
use Nevay\OTelSDK\Trace\SpanExporter;
use Nevay\OTelSDK\Trace\SpanProcessor\BatchSpanProcessor;
use Nevay\OTelSDK\Trace\SpanProcessor\SimpleSpanProcessor;
use Nevay\OTelSDK\Trace\TracerConfig;
use Nevay\OTelSDK\Trace\TracerProvider;
use Nevay\OTelSDK\Trace\TracerProviderBuilder;
use Nevay\SPI\ServiceLoader;
use OpenTelemetry\API\Configuration\Config\ComponentPlugin;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoader;
use OpenTelemetry\API\Configuration\ConfigProperties;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\ConfigurationRegistry;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\GeneralInstrumentationConfiguration;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\Context\Propagation\MultiResponsePropagator;
use OpenTelemetry\Context\Propagation\MultiTextMapPropagator;
use OpenTelemetry\Context\Propagation\ResponsePropagatorInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use function array_values;
use function strcasecmp;
use function strtolower;

/**
 * @internal
 *
 * @implements ComponentPlugin<ConfigurationResult>
 */
final class EnvConfiguration implements ComponentPlugin {

    private readonly EnvComponentLoaderRegistry $registry;
    private readonly EnvReader $envReader;

    /**
     * @param iterable<EnvComponentLoader> $envComponentLoaders
     */
    public function __construct(iterable $envComponentLoaders, EnvReader $envReader) {
        $this->registry = new EnvComponentLoaderRegistry();
        foreach ($envComponentLoaders as $envComponentLoader) {
            $this->registry->register($envComponentLoader);
        }
        $this->envReader = $envReader;
    }

    public function create(Context $context): ConfigurationResult {
        $registry = $this->registry;
        $envReader = $this->envReader;

        $logLevel = Util::severityByName((new EnvResolver($envReader))->enum('OTEL_LOG_LEVEL', Util::severityValues()) ?? 'info');

        $logger = new Logger('otel');
        $logger->pushHandler(new ErrorLogHandler(level: Util::severityToLogLevel($logLevel)));
        $logger->debug('Initializing OTelSDK from env');

        $customization = $context->getExtension(Customization::class);

        $env = new EnvResolver(new DebugEnvReader($envReader, $logger), $logger);
        $context = $context->withLogger($logger);

        $propagator = self::propagator($env, $registry, $context);
        $responsePropagator = self::responsePropagator($env, $registry, $context);
        $configProperties = self::configProperties($env, $registry, $context);
        $distributionProperties = self::distributionProperties($env, $registry, $context);

        if ($env->bool('OTEL_SDK_DISABLED') ?? false) {
            $config = new ConfigurationResult(
                propagator: $propagator,
                responsePropagator: $responsePropagator,
                tracerProvider: new NoopTracerProvider(),
                meterProvider: new NoopMeterProvider(),
                loggerProvider: new NoopLoggerProvider(),
                configProperties: $configProperties,
                distributionProperties: $distributionProperties,
            );
            $customization?->onApiAvailable($config, $context);

            $logger->debug('Initialized OTelSDK from env', ['disabled' => true]);

            return $config;
        }

        $tracerProvider = new TracerProvider();
        $meterProvider = new MeterProvider();
        $loggerProvider = new LoggerProvider();

        $context = ContextBuilder::build(
            $context,
            tracerProvider: new SelfDiagnostics\TracerProvider($tracerProvider),
            meterProvider: new SelfDiagnostics\MeterProvider($meterProvider),
            loggerProvider: new SelfDiagnostics\LoggerProvider($loggerProvider),
            logger: $logger,
        );

        $config = new ConfigurationResult(
            propagator: $propagator,
            responsePropagator: $responsePropagator,
            tracerProvider: $tracerProvider,
            meterProvider: $meterProvider,
            loggerProvider: $loggerProvider,
            configProperties: $configProperties,
            distributionProperties: $distributionProperties,
        );

        $customization?->onApiAvailable($config, $context);

        $tracerProviderBuilder = new TracerProviderBuilder();
        $meterProviderBuilder = new MeterProviderBuilder();
        $loggerProviderBuilder = new LoggerProviderBuilder();

        // <editor-fold desc="resource and attribute_limits">

        $attributes = $env->map('OTEL_RESOURCE_ATTRIBUTES') ?? [];
        if (($serviceName = $env->string('OTEL_SERVICE_NAME')) !== null) {
            $attributes['service.name'] = $serviceName;
        }
        $resources = [];
        $resources[] = Resource::create($attributes);
        foreach (ServiceLoader::load(ResourceDetector::class) as $detector) {
            $resources[] = $detector->getResource();
        }
        $resources[] = Resource::default();

        $transformer = StaticResourceTransformer::opentelemetrySchema();
        foreach ($resources as $key => $resource) {
            if ($resource->schemaUrl !== null) {
                $schemaUrl ??= $resource->schemaUrl;
                try {
                    $resources[$key] = $transformer->transformResource($resource, $schemaUrl);
                } catch (TransformationException) {}
            }
        }
        $resource = Resource::mergeAll(...$resources);
        $tracerProviderBuilder->setResource($resource);
        $meterProviderBuilder->setResource($resource);
        $loggerProviderBuilder->setResource($resource);
        $context = $context->withExtension($resource, Resource::class);

        $attributeCountLimit = $env->int('OTEL_ATTRIBUTE_COUNT_LIMIT');
        $attributeValueLengthLimit = $env->int('OTEL_ATTRIBUTE_VALUE_LENGTH_LIMIT');
        $tracerProviderBuilder->setAttributeLimits($attributeCountLimit, $attributeValueLengthLimit);
        $loggerProviderBuilder->setAttributeLimits($attributeCountLimit, $attributeValueLengthLimit);

        // </editor-fold>

        $tracerProviderBuilder->setTracerConfigurator((new RuleConfiguratorBuilder())
            ->withRule(static fn(TracerConfig $config) => $config->enabled = false, filter: Diagnostics::isSelfDiagnostics(...))
            ->toConfigurator());
        $meterProviderBuilder->setMeterConfigurator((new RuleConfiguratorBuilder())
            ->withRule(static fn(MeterConfig $config) => $config->enabled = false, filter: Diagnostics::isSelfDiagnostics(...))
            ->toConfigurator());
        $loggerProviderBuilder->setLoggerConfigurator((new RuleConfiguratorBuilder())
            ->withRule(static fn(LoggerConfig $config) => $config->enabled = false, filter: Diagnostics::isSelfDiagnostics(...))
            ->withRule(static fn(LoggerConfig $config) => $config->minimumSeverity = $logLevel->value, filter: Diagnostics::isSelfDiagnostics(...))
            ->toConfigurator());

        self::tracerProvider($tracerProviderBuilder, $env, $registry, $context);
        self::meterProvider($meterProviderBuilder, $env, $registry, $context);
        self::loggerProvider($loggerProviderBuilder, $env, $registry, $context);

        // <editor-fold desc="distribution">

        $distributionConfiguration = $distributionProperties->getDistributionConfiguration(OTelSDKConfiguration::class) ?? new OTelSDKConfiguration();
        $tracerProviderBuilder->setSuppressionStrategy($distributionConfiguration->spanSuppressionStrategy);

        // </editor-fold>

        $customization?->customizeTracerProvider($tracerProviderBuilder, $context);
        $customization?->customizeMeterProvider($meterProviderBuilder, $context);
        $customization?->customizeLoggerProvider($loggerProviderBuilder, $context);

        $tracerProviderBuilder->build($context, $tracerProvider);
        $meterProviderBuilder->build($context, $meterProvider);
        $loggerProviderBuilder->build($context, $loggerProvider);

        $customization?->onSdkAvailable($config, $context);
        $logger->debug('Initialized OTelSDK from env');

        return $config;
    }

    private static function propagator(EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): TextMapPropagatorInterface {
        $propagators = [];
        foreach ($env->list('OTEL_PROPAGATORS') ?? ['tracecontext', 'baggage'] as $name) {
            if (!strcasecmp($name, 'none')) {
                continue;
            }

            try {
                $propagators[strtolower($name)] ??= $registry->load(TextMapPropagatorInterface::class, $name, $env, $context);
            } catch (InvalidArgumentException $e) {
                $context->logger->warning('Failed loading propagator: {exception}', ['propagator' => $name, 'exception' => $e]);
            }
        }

        return new MultiTextMapPropagator(array_values($propagators));
    }

    private static function responsePropagator(EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): ResponsePropagatorInterface {
        $propagators = [];
        foreach ($env->list('OTEL_EXPERIMENTAL_RESPONSE_PROPAGATORS') ?? [] as $name) {
            if (!strcasecmp($name, 'none')) {
                continue;
            }

            try {
                $propagators[strtolower($name)] ??= $registry->load(ResponsePropagatorInterface::class, $name, $env, $context);
            } catch (InvalidArgumentException $e) {
                $context->logger->warning('Failed loading response propagator: {exception}', ['propagator' => $name, 'exception' => $e]);
            }
        }

        return new MultiResponsePropagator(array_values($propagators));
    }

    private static function configProperties(EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): ConfigProperties {
        $configProperties = new ConfigurationRegistry();
        foreach ($registry->listLoaders(GeneralInstrumentationConfiguration::class) as $name) {
            $configProperties->add($registry->load(GeneralInstrumentationConfiguration::class, $name, $env, $context));
        }
        foreach ($registry->listLoaders(InstrumentationConfiguration::class) as $name) {
            $configProperties->add($registry->load(InstrumentationConfiguration::class, $name, $env, $context));
        }

        return $configProperties;
    }

    private static function distributionProperties(EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): DistributionProperties {
        $distributionProperties = new DistributionRegistry();
        foreach ($registry->listLoaders(DistributionConfiguration::class) as $name) {
            $distributionProperties->add($registry->load(DistributionConfiguration::class, $name, $env, $context));
        }

        return $distributionProperties;
    }

    private static function tracerProvider(TracerProviderBuilder $tracerProviderBuilder, EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): void {
        $tracerProviderBuilder->setSpanAttributeLimits($env->int('OTEL_SPAN_ATTRIBUTE_COUNT_LIMIT'), $env->int('OTEL_SPAN_ATTRIBUTE_VALUE_LENGTH_LIMIT'));
        $tracerProviderBuilder->setEventCountLimit($env->int('OTEL_SPAN_EVENT_COUNT_LIMIT'));
        $tracerProviderBuilder->setLinkCountLimit($env->int('OTEL_SPAN_LINK_COUNT_LIMIT'));
        $tracerProviderBuilder->setEventAttributeLimits($env->int('OTEL_EVENT_ATTRIBUTE_COUNT_LIMIT'));
        $tracerProviderBuilder->setLinkAttributeLimits($env->int('OTEL_LINK_ATTRIBUTE_COUNT_LIMIT'));

        $samplerName = $env->string('OTEL_TRACES_SAMPLER') ?? 'parentbased_always_on';
        try {
            $tracerProviderBuilder->setSampler($registry->load(Sampler::class, $samplerName, $env, $context));
        } catch (InvalidArgumentException $e) {
            $context->logger->warning('Failed loading sampler: {exception}', ['sampler' => $samplerName, 'exception' => $e]);
        }

        foreach ($env->list('OTEL_TRACES_EXPORTER') ?? ['otlp'] as $exporterName) {
            if (!strcasecmp($exporterName, 'none')) {
                continue;
            }

            try {
                $exporter = $registry->load(SpanExporter::class, $exporterName, $env, $context);
            } catch (InvalidArgumentException $e) {
                $context->logger->warning('Failed loading span exporter: {exception}', ['exporter' => $exporterName, 'exception' => $e]);
                continue;
            }

            $tracerProviderBuilder->addSpanProcessor($registry->loaderHasAttribute(SpanExporter::class, $exporterName, AssociateWithSimpleSpanProcessor::class)
                ? new SimpleSpanProcessor(
                    spanExporter: $exporter,
                    tracerProvider: $context->tracerProvider,
                    meterProvider: $context->meterProvider,
                    logger: $context->logger,
                )
                : new BatchSpanProcessor(
                    spanExporter: $exporter,
                    maxQueueSize: $env->int('OTEL_BSP_MAX_QUEUE_SIZE') ?? 2048,
                    scheduledDelayMillis: $env->int('OTEL_BSP_SCHEDULE_DELAY') ?? 5000,
                    exportTimeoutMillis: $env->int('OTEL_BSP_EXPORT_TIMEOUT') ?? 30000,
                    maxExportBatchSize: $env->int('OTEL_BSP_MAX_EXPORT_BATCH_SIZE') ?? 512,
                    tracerProvider: $context->tracerProvider,
                    meterProvider: $context->meterProvider,
                    logger: $context->logger,
                )
            );
        }
    }

    private static function meterProvider(MeterProviderBuilder $meterProviderBuilder, EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): void {
        $meterProviderBuilder->setExemplarFilter(match ($env->enum('OTEL_METRICS_EXEMPLAR_FILTER', ['trace_based', 'always_on', 'always_off']) ?? 'trace_based') {
            'trace_based' => ExemplarFilter::TraceBased,
            'always_on' => ExemplarFilter::AlwaysOn,
            'always_off' => ExemplarFilter::AlwaysOff,
        });

        foreach ($env->list('OTEL_METRICS_EXPORTER') ?? ['otlp'] as $exporterName) {
            if (!strcasecmp($exporterName, 'none')) {
                continue;
            }

            try {
                $exporter = $registry->load(MetricExporter::class, $exporterName, $env, $context);
            } catch (InvalidArgumentException $e) {
                $context->logger->warning('Failed loading metric exporter: {exception}', ['exporter' => $exporterName, 'exception' => $e]);
                continue;
            }

            $meterProviderBuilder->addMetricReader($registry->loaderHasAttribute(MetricExporter::class, $exporterName, AssociateWithPullMetricReader::class)
                ? new PullMetricReader(
                    metricExporter: $exporter,
                    exportTimeoutMillis: $env->int('OTEL_METRIC_EXPORT_TIMEOUT') ?? 30000,
                    tracerProvider: $context->tracerProvider,
                    meterProvider: $context->meterProvider,
                    logger: $context->logger,
                )
                : new PeriodicExportingMetricReader(
                    metricExporter: $exporter,
                    exportIntervalMillis: $env->int('OTEL_METRIC_EXPORT_INTERVAL') ?? 60000,
                    exportTimeoutMillis: $env->int('OTEL_METRIC_EXPORT_TIMEOUT') ?? 30000,
                    maxExportBatchSize: $env->int('OTEL_METRIC_EXPORT_MAX_BATCH_SIZE', min: 1),
                    tracerProvider: $context->tracerProvider,
                    meterProvider: $context->meterProvider,
                    logger: $context->logger,
                )
            );
        }
    }

    private static function loggerProvider(LoggerProviderBuilder $loggerProviderBuilder, EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): void {
        $loggerProviderBuilder->setLogRecordAttributeLimits($env->int('OTEL_LOGRECORD_ATTRIBUTE_COUNT_LIMIT'), $env->int('OTEL_LOGRECORD_ATTRIBUTE_VALUE_LENGTH_LIMIT'));

        foreach ($env->list('OTEL_LOGS_EXPORTER') ?? ['otlp'] as $exporterName) {
            if (!strcasecmp($exporterName, 'none')) {
                continue;
            }

            try {
                $exporter = $registry->load(LogRecordExporter::class, $exporterName, $env, $context);
            } catch (InvalidArgumentException $e) {
                $context->logger->warning('Failed loading logrecord exporter: {exception}', ['exporter' => $exporterName, 'exception' => $e]);
                continue;
            }

            $loggerProviderBuilder->addLogRecordProcessor($registry->loaderHasAttribute(LogRecordExporter::class, $exporterName, AssociateWithSimpleLogRecordProcessor::class)
                ? new SimpleLogRecordProcessor(
                    logRecordExporter: $exporter,
                    tracerProvider: $context->tracerProvider,
                    meterProvider: $context->meterProvider,
                    logger: $context->logger,
                )
                : new BatchLogRecordProcessor(
                    logRecordExporter: $exporter,
                    maxQueueSize: $env->int('OTEL_BLRP_MAX_QUEUE_SIZE') ?? 2048,
                    scheduledDelayMillis: $env->int('OTEL_BLRP_SCHEDULE_DELAY') ?? 1000,
                    exportTimeoutMillis: $env->int('OTEL_BLRP_EXPORT_TIMEOUT') ?? 30000,
                    maxExportBatchSize: $env->int('OTEL_BLRP_MAX_EXPORT_BATCH_SIZE') ?? 512,
                    tracerProvider: $context->tracerProvider,
                    meterProvider: $context->meterProvider,
                    logger: $context->logger,
                )
            );
        }
    }
}

<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Configuration\Config;

use Amp\Sync\LocalSemaphore;
use Closure;
use Composer\Semver\Semver;
use InvalidArgumentException;
use Monolog\Handler\ErrorLogHandler;
use Monolog\Logger;
use Nevay\OTelSDK\Common\Attributes;
use Nevay\OTelSDK\Common\Configurator\RuleConfiguratorBuilder;
use Nevay\OTelSDK\Common\Internal\Export\Cancellations;
use Nevay\OTelSDK\Common\Resource;
use Nevay\OTelSDK\Common\ResourceDetector;
use Nevay\OTelSDK\Common\Schema\StaticResourceTransformer;
use Nevay\OTelSDK\Common\Schema\TransformationException;
use Nevay\OTelSDK\Configuration\ConfigurationResult;
use Nevay\OTelSDK\Configuration\Customization;
use Nevay\OTelSDK\Configuration\Distribution\DistributionConfiguration;
use Nevay\OTelSDK\Configuration\Distribution\DistributionProperties;
use Nevay\OTelSDK\Configuration\Distribution\OTelSDKConfiguration;
use Nevay\OTelSDK\Configuration\Internal\Config\ArrayInstrumentationConfiguration;
use Nevay\OTelSDK\Configuration\Internal\Config\PersistentState;
use Nevay\OTelSDK\Configuration\Internal\ConfigurationRegistry;
use Nevay\OTelSDK\Configuration\Internal\ContextBuilder;
use Nevay\OTelSDK\Configuration\Internal\DistributionRegistry;
use Nevay\OTelSDK\Configuration\Internal\File\FileMetadata;
use Nevay\OTelSDK\Configuration\Internal\ProxyResponsePropagator;
use Nevay\OTelSDK\Configuration\Internal\ProxyTextMapPropagator;
use Nevay\OTelSDK\Configuration\Internal\Util;
use Nevay\OTelSDK\Configuration\SelfDiagnostics;
use Nevay\OTelSDK\Configuration\SelfDiagnostics\Diagnostics;
use Nevay\OTelSDK\Logs\LogRecordProcessor;
use Nevay\OTelSDK\Logs\LoggerConfig;
use Nevay\OTelSDK\Logs\LoggerProvider;
use Nevay\OTelSDK\Logs\LoggerProviderBuilder;
use Nevay\OTelSDK\Logs\NoopLoggerProvider;
use Nevay\OTelSDK\Metrics\Aggregation;
use Nevay\OTelSDK\Metrics\ExemplarFilter;
use Nevay\OTelSDK\Metrics\InstrumentType;
use Nevay\OTelSDK\Metrics\MeterConfig;
use Nevay\OTelSDK\Metrics\MeterProvider;
use Nevay\OTelSDK\Metrics\MeterProviderBuilder;
use Nevay\OTelSDK\Metrics\MetricReader;
use Nevay\OTelSDK\Metrics\NoopMeterProvider;
use Nevay\OTelSDK\Metrics\View;
use Nevay\OTelSDK\Metrics\ViewMatchingMode;
use Nevay\OTelSDK\Trace\IdGenerator;
use Nevay\OTelSDK\Trace\NoopTracerProvider;
use Nevay\OTelSDK\Trace\Sampler;
use Nevay\OTelSDK\Trace\SpanProcessor;
use Nevay\OTelSDK\Trace\TracerConfig;
use Nevay\OTelSDK\Trace\TracerProvider;
use Nevay\OTelSDK\Trace\TracerProviderBuilder;
use OpenTelemetry\API\Configuration\Config\ComponentPlugin;
use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use OpenTelemetry\API\Configuration\Config\ComponentProviderRegistry;
use OpenTelemetry\API\Configuration\Context;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\GeneralInstrumentationConfiguration;
use OpenTelemetry\API\Instrumentation\AutoInstrumentation\InstrumentationConfiguration;
use OpenTelemetry\API\Logs\Severity;
use OpenTelemetry\Context\Propagation\MultiResponsePropagator;
use OpenTelemetry\Context\Propagation\MultiTextMapPropagator;
use OpenTelemetry\Context\Propagation\NoopResponsePropagator;
use OpenTelemetry\Context\Propagation\NoopTextMapPropagator;
use OpenTelemetry\Context\Propagation\ResponsePropagatorInterface;
use OpenTelemetry\Context\Propagation\TextMapPropagatorInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Exception\FileLocatorFileNotFoundException;
use Throwable;
use function Amp\Sync\synchronized;
use function array_key_exists;
use function bin2hex;
use function explode;
use function hash;
use function is_array;
use function is_string;
use function rawurldecode;
use function serialize;
use function sprintf;
use function strcasecmp;
use function strstr;
use function trim;

final class OpenTelemetryConfiguration implements ComponentProvider {

    /**
     * @param array{
     *     file_format: string,
     *     disabled: bool,
     *     log_level: Severity,
     *     resource?: array{
     *         attributes?: non-empty-list<array{
     *             name: string,
     *             value: mixed,
     *         }>,
     *         attributes_list?: ?string,
     *         schema_url?: ?string,
     *         "detection/development"?: array{
     *             attributes: array{
     *                 included: ?non-empty-list<string>,
     *                 excluded: ?non-empty-list<string>,
     *             },
     *             detectors?: non-empty-list<ComponentPlugin<ResourceDetector>>,
     *         },
     *     },
     *     attribute_limits: array{
     *         attribute_value_length_limit: ?int<0, max>,
     *         attribute_value_depth_limit: ?int<1, max>,
     *         attribute_count_limit: ?int<0, max>,
     *     },
     *     propagator?: array{
     *         composite?: non-empty-list<ComponentPlugin<TextMapPropagatorInterface>>,
     *     },
     *     "response_propagator/development"?: array{
     *         composite?: non-empty-list<ComponentPlugin<ResponsePropagatorInterface>>,
     *     },
     *     tracer_provider: array{
     *         limits: array{
     *             attribute_value_length_limit: ?int<0, max>,
     *             attribute_value_depth_limit: ?int<1, max>,
     *             attribute_count_limit: ?int<0, max>,
     *             event_count_limit: int<0, max>,
     *             link_count_limit: int<0, max>,
     *             event_attribute_count_limit: ?int<0, max>,
     *             link_attribute_count_limit: ?int<0, max>,
     *         },
     *         sampler: ?ComponentPlugin<Sampler>,
     *         processors: list<ComponentPlugin<SpanProcessor>>,
     *         id_generator: ?ComponentPlugin<IdGenerator>,
     *         "tracer_configurator/development": array{
     *             default_config?: array{
     *                 disabled?: bool,
     *             },
     *             tracers: list<array{
     *                 name: string,
     *                 config: array{
     *                     disabled?: ?bool,
     *                 },
     *             }>,
     *         },
     *     },
     *     meter_provider: array{
     *         "view_matching_mode/development": 'independent'|'composable',
     *         views: list<array{
     *             stream: array{
     *                 name: ?string,
     *                 description: ?string,
     *                 attribute_keys: array{
     *                     included: ?non-empty-list<string>,
     *                     excluded: ?non-empty-list<string>,
     *                 },
     *                 aggregation: ?ComponentPlugin<Aggregation>,
     *                 aggregation_cardinality_limit: ?int<1,max>,
     *                 "enabled/development": ?bool,
     *             },
     *             selector: array{
     *                 instrument_type: 'counter'|'gauge'|'histogram'|'observable_counter'|'observable_gauge'|'observable_up_down_counter'|'up_down_counter'|null,
     *                 instrument_name: ?string,
     *                 unit: ?string,
     *                 meter_name: ?string,
     *                 meter_version: ?string,
     *                 meter_schema_url: ?string,
     *             },
     *         }>,
     *         readers: list<ComponentPlugin<MetricReader>>,
     *         exemplar_filter: 'trace_based'|'always_on'|'always_off',
     *         "meter_configurator/development": array{
     *             default_config?: array{
     *                 disabled?: bool,
     *             },
     *             meters: list<array{
     *                 name: string,
     *                 config: array{
     *                     disabled?: ?bool,
     *                 },
     *             }>,
     *         },
     *     },
     *     logger_provider: array{
     *         limits: array{
     *             attribute_value_length_limit: ?int<0, max>,
     *             attribute_value_depth_limit: ?int<1, max>,
     *             attribute_count_limit: int<0, max>,
     *         },
     *         processors: list<ComponentPlugin<LogRecordProcessor>>,
     *         "logger_configurator/development": array{
     *             default_config?: array{
     *                 disabled?: bool,
     *                 minimum_severity?: Severity,
     *                 trace_based?: bool,
     *             },
     *             loggers: list<array{
     *                 name: string,
     *                 config: array{
     *                     disabled?: ?bool,
     *                     minimum_severity?: ?int,
     *                     trace_based?: ?bool,
     *                 },
     *             }>,
     *         },
     *     },
     *     "instrumentation/development": array{
     *         general: list<ComponentPlugin<GeneralInstrumentationConfiguration>>,
     *         php: list<ComponentPlugin<InstrumentationConfiguration>>,
     *         ...
     *     },
     *     distribution: list<ComponentPlugin<DistributionConfiguration>>,
     * } $properties
     *
     * @see https://github.com/open-telemetry/opentelemetry-configuration/blob/v1.2.0/opentelemetry_configuration.json
     */
    public function createPlugin(array $properties, Context $context): ConfigurationResult {
        $logLevel = $properties['log_level'];

        $errorHandler = new ErrorLogHandler(level: Util::severityToLogLevel($logLevel));

        $logger = new Logger('otel');
        $logger->pushHandler($errorHandler);
        $logger->debug('Initializing OTelSDK from declarative config');

        self::verifyFileFormatVersion($properties, $logger);

        $configFile = $context->getExtension(FileMetadata::class);
        $customization = $context->getExtension(Customization::class);

        $context = $context->withLogger($logger);

        $propagator = new ProxyTextMapPropagator();
        $responsePropagator = new ProxyResponsePropagator();
        $configurationProperties = new ConfigurationRegistry();
        $distributionProperties = new DistributionRegistry();

        $this->updateApi(
            $propagator,
            $responsePropagator,
            $configurationProperties,
            $distributionProperties,
            $properties,
            $context,
        );

        $watcher = $distributionProperties->getDistributionConfiguration(OTelSDKConfiguration::class)?->watcher;

        if (!($watcher && $configFile)) {
            $propagator = $propagator->propagator;
            $responsePropagator = $responsePropagator->propagator;

            if ($properties['disabled']) {
                $config = new ConfigurationResult(
                    propagator: $propagator,
                    responsePropagator: $responsePropagator,
                    tracerProvider: new NoopTracerProvider(),
                    meterProvider: new NoopMeterProvider(),
                    loggerProvider: new NoopLoggerProvider(),
                    configProperties: $configurationProperties,
                    distributionProperties: $distributionProperties,
                );
                $customization?->onApiAvailable($config, $context);

                $logger->debug('Initialized OTelSDK from declarative config', ['disabled' => true]);

                return $config;
            }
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

        $tracerProvider->initSelfDiagnostics($context);
        $meterProvider->initSelfDiagnostics($context);
        $loggerProvider->initSelfDiagnostics($context);

        $config = new ConfigurationResult(
            propagator: $propagator,
            responsePropagator: $responsePropagator,
            tracerProvider: $tracerProvider,
            meterProvider: $meterProvider,
            loggerProvider: $loggerProvider,
            configProperties: $configurationProperties,
            distributionProperties: $distributionProperties,
        );

        $customization?->onApiAvailable($config, $context);

        $persistent = PersistentState::load([], []);
        if ($watcher && $configFile) {
            $hash = hash('xxh128', serialize($properties), true);

            $persistent->updatePath($properties, 'tracer_provider', 'sampler');
            $persistent->updatePath($properties, 'tracer_provider', 'processors');
            $persistent->updatePath($properties, 'tracer_provider', 'id_generator');
            $persistent->updatePath($properties, 'meter_provider', 'readers');
            $persistent->updatePath($properties, 'logger_provider', 'processors');
        }

        $context = $this->updateSdk(
            $tracerProvider,
            $meterProvider,
            $loggerProvider,
            $logger,
            $properties,
            $context,
            $customization,
            $distributionProperties,
        );

        $customization?->onSdkAvailable($config, $context);
        $logger->debug('Initialized OTelSDK from declarative config');

        if ($watcher && $configFile) {
            [$hashes, $instances] = $persistent->export();
            $callback = function() use (&$hashes, &$instances, &$hash, $configFile, $configurationProperties, $distributionProperties, $propagator, $responsePropagator, $tracerProvider, $meterProvider, $loggerProvider, $errorHandler, $logger, $context, $customization): void {
                try {
                    $properties = $configFile->parse();
                } catch (FileLocatorFileNotFoundException | InvalidConfigurationException $e) {
                    $logger->error('Exception when reloading OTelSDK declarative config', ['exception' => $e]);
                    return;
                }
                $_hash = hash('xxh128', serialize($properties), true);

                if ($hash === $_hash) {
                    return;
                }

                $distributionConfiguration = $distributionProperties->getDistributionConfiguration(OTelSDKConfiguration::class) ?? new OTelSDKConfiguration();

                $logLevel = $properties['log_level'];
                $errorHandler->setLevel(Util::severityToLogLevel($logLevel));

                $logger->info('Reloading OTelSDK declarative config', ['path' => $configFile->configFile, 'hash' => bin2hex($hash)]);
                self::verifyFileFormatVersion($properties, $logger);

                $hash = $_hash;

                $persistent = PersistentState::load($hashes, $instances);
                $persistent->updatePath($properties, 'tracer_provider', 'sampler');
                $persistent->updatePath($properties, 'tracer_provider', 'processors');
                $persistent->updatePath($properties, 'tracer_provider', 'id_generator');
                $persistent->updatePath($properties, 'meter_provider', 'readers');
                $persistent->updatePath($properties, 'logger_provider', 'processors');
                $persistent->shutdown(Cancellations::withTimeout($distributionConfiguration->shutdownTimeout), static fn(object $o): bool => $o instanceof MetricReader\PullMetricReader);

                try {
                    $this->updateApi(
                        $propagator,
                        $responsePropagator,
                        $configurationProperties,
                        $distributionProperties,
                        $properties,
                        $context,
                    );
                    $this->updateSdk(
                        $tracerProvider,
                        $meterProvider,
                        $loggerProvider,
                        $logger,
                        $properties,
                        $context,
                        $customization,
                        $distributionProperties,
                    );
                } catch (Throwable $e) {
                    $logger->error('Exception when reloading OTelSDK declarative config, components may be partially shutdown', ['exception' => $e]);
                    return;
                }

                $persistent->shutdown(Cancellations::withTimeout($distributionConfiguration->shutdownTimeout));
                [$hashes, $instances] = $persistent->export();
            };

            $logger->info('Watching OTelSDK declarative config', ['path' => $configFile->configFile, 'hash' => bin2hex($hash)]);
            $semaphore = new LocalSemaphore(1);
            foreach ((array) $configFile->configFile as $path) {
                $config->keepAliveHandles[] = $watcher->watch($path, synchronized(...), $semaphore, $callback);
            }

            synchronized($semaphore, $callback); // ensure that we capture changes that occurred before we started watching the config file
        }

        return $config;
    }

    private static function verifyFileFormatVersion(array $properties, LoggerInterface $logger): void {
        if (!Semver::satisfies($properties['file_format'], '^1.0 <=1.2')) {
            $logger->warning('OTelSDK config file_format specifies a higher version than implemented; newly added features may not be supported', [
                'file_format' => $properties['file_format'],
                'supported' => '1.2',
            ]);
        }
    }

    private function updateApi(
        ProxyTextMapPropagator $propagator,
        ProxyResponsePropagator $responsePropagator,
        ConfigurationRegistry $configurationProperties,
        DistributionRegistry $distributionProperties,
        array $properties,
        Context $context,
    ): void {
        $propagator->propagator = $this->createPropagator($properties['propagator'] ?? [], $context);
        $responsePropagator->propagator = $this->createResponsePropagator($properties['response_propagator/development'] ?? [], $context);

        $configurationProperties->configurations = $this->createConfigProperties($properties['instrumentation/development'], $context)->configurations;
        $distributionProperties->distributionConfigurations = $this->createDistributionProperties($properties['distribution'], $context)->distributionConfigurations;
    }

    private function updateSdk(
        TracerProvider $tracerProvider,
        MeterProvider $meterProvider,
        LoggerProvider $loggerProvider,
        LoggerInterface $logger,
        array $properties,
        Context $context,
        ?Customization $customization,
        DistributionProperties $distributionProperties,
    ): Context {
        $logLevel = $properties['log_level'];

        $tracerProviderBuilder = new TracerProviderBuilder();
        $meterProviderBuilder = new MeterProviderBuilder();
        $loggerProviderBuilder = new LoggerProviderBuilder();

        if ($properties['disabled']) {
            $configurator = (new RuleConfiguratorBuilder())
                ->withRule(static fn(TracerConfig|MeterConfig|LoggerConfig $config) => $config->enabled = false)
                ->toConfigurator();

            $tracerProviderBuilder->setTracerConfigurator($configurator);
            $meterProviderBuilder->setMeterConfigurator($configurator);
            $loggerProviderBuilder->setLoggerConfigurator($configurator);

            $tracerProviderBuilder->build(null, $tracerProvider);
            $meterProviderBuilder->build(null, $meterProvider);
            $loggerProviderBuilder->build(null, $loggerProvider);

            return $context;
        }

        // <editor-fold desc="resource and attribute_limits">

        $resources = [];
        $resources[] = Resource::create(
            Util::parseMapList($properties['resource']['attributes'] ?? [], $properties['resource']['attributes_list'] ?? null),
            $properties['resource']['schema_url'] ?? null,
        );

        $detectionFilter = Attributes::filterKeys(
            include: $properties['resource']['detection/development']['attributes']['included'] ?? '*',
            exclude: $properties['resource']['detection/development']['attributes']['excluded'] ?? [],
        );
        foreach ($properties['resource']['detection/development']['detectors'] ?? [] as $detector) {
            try {
                $detector = $detector->create(new Context(logger: $logger));
            } catch (InvalidArgumentException $e) {
                $logger->warning('Failed loading resource detector: {exception}', ['exception' => $e]);
                continue;
            }
            $resource = $detector->getResource();
            $resource = $resource->filterAttributes($detectionFilter);

            $resources[] = $resource;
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

        $attributeCountLimit = $properties['attribute_limits']['attribute_count_limit'];
        $attributeValueLengthLimit = $properties['attribute_limits']['attribute_value_length_limit'];
        $attributeValueDepthLimit = $properties['attribute_limits']['attribute_value_depth_limit'];

        // </editor-fold>

        // <editor-fold desc="tracer_provider">

        $tracerProviderBuilder->setAttributeLimits($attributeCountLimit, $attributeValueLengthLimit, $attributeValueDepthLimit);
        $tracerProviderBuilder->setSpanAttributeLimits(
            $properties['tracer_provider']['limits']['attribute_count_limit'],
            $properties['tracer_provider']['limits']['attribute_value_length_limit'],
            $properties['tracer_provider']['limits']['attribute_value_depth_limit'],
        );
        $tracerProviderBuilder->setEventCountLimit($properties['tracer_provider']['limits']['event_count_limit']);
        $tracerProviderBuilder->setLinkCountLimit($properties['tracer_provider']['limits']['link_count_limit']);
        $tracerProviderBuilder->setEventAttributeLimits($properties['tracer_provider']['limits']['event_attribute_count_limit']);
        $tracerProviderBuilder->setLinkAttributeLimits($properties['tracer_provider']['limits']['link_attribute_count_limit']);

        $tracerProviderBuilder->setIdGenerator($properties['tracer_provider']['id_generator']?->create($context));
        $tracerProviderBuilder->setSampler($properties['tracer_provider']['sampler']?->create($context));
        foreach ($properties['tracer_provider']['processors'] as $processor) {
            $tracerProviderBuilder->addSpanProcessor($processor->create($context));
        }

        $builder = (new RuleConfiguratorBuilder())
            ->withRule($this->createTracerConfigurator($properties['tracer_provider']['tracer_configurator/development']['default_config'] ?? []))
            ->withRule(static fn(TracerConfig $config) => $config->enabled = false, filter: Diagnostics::isSelfDiagnostics(...));
        foreach ($properties['tracer_provider']['tracer_configurator/development']['tracers'] as $tracerConfigurator) {
            $builder->withRule($this->createTracerConfigurator($tracerConfigurator['config'] ?? []), name: $tracerConfigurator['name']);
        }
        $tracerProviderBuilder->setTracerConfigurator($builder->toConfigurator($logger));

        // </editor-fold>

        // <editor-fold desc="meter_provider">

        $meterProviderBuilder->setViewMatchingMode(match ($properties['meter_provider']['view_matching_mode/development']) {
            'independent' => ViewMatchingMode::Independent,
            'composable' => ViewMatchingMode::Composable,
        });
        foreach ($properties['meter_provider']['views'] as $view) {
            $meterProviderBuilder->addView(
                view: new View(
                    name: $view['stream']['name'],
                    description: $view['stream']['description'],
                    attributeKeys: !isset($view['stream']['attribute_keys']) ? null : Attributes::filterKeys(
                        include: $view['stream']['attribute_keys']['included'] ?? '*',
                        exclude: $view['stream']['attribute_keys']['excluded'] ?? [],
                    ),
                    aggregation: $view['stream']['aggregation']?->create($context),
                    cardinalityLimit: $view['stream']['aggregation_cardinality_limit'],
                    enabled: $view['stream']['enabled/development'],
                ),
                type: match ($view['selector']['instrument_type']) {
                    'counter' => InstrumentType::Counter,
                    'gauge' => InstrumentType::Gauge,
                    'histogram' => InstrumentType::Histogram,
                    'observable_counter' => InstrumentType::AsynchronousCounter,
                    'observable_gauge' => InstrumentType::AsynchronousGauge,
                    'observable_up_down_counter' => InstrumentType::AsynchronousUpDownCounter,
                    'up_down_counter' => InstrumentType::UpDownCounter,
                    null => null,
                },
                name: $view['selector']['instrument_name'],
                unit: $view['selector']['unit'],
                meterName: $view['selector']['meter_name'],
                meterVersion: $view['selector']['meter_version'],
                meterSchemaUrl: $view['selector']['meter_schema_url'],
            );
        }
        foreach ($properties['meter_provider']['readers'] as $reader) {
            $meterProviderBuilder->addMetricReader($reader->create($context));
        }

        $meterProviderBuilder->setExemplarFilter(match ($properties['meter_provider']['exemplar_filter']) {
            'trace_based' => ExemplarFilter::TraceBased,
            'always_on' => ExemplarFilter::AlwaysOn,
            'always_off' => ExemplarFilter::AlwaysOff,
        });

        $builder = (new RuleConfiguratorBuilder())
            ->withRule($this->createMeterConfigurator($properties['meter_provider']['meter_configurator/development']['default_config'] ?? []))
            ->withRule(static fn(MeterConfig $config) => $config->enabled = false, filter: Diagnostics::isSelfDiagnostics(...));
        foreach ($properties['meter_provider']['meter_configurator/development']['meters'] as $meterConfigurator) {
            $builder->withRule($this->createMeterConfigurator($meterConfigurator['config'] ?? []), name: $meterConfigurator['name']);
        }
        $meterProviderBuilder->setMeterConfigurator($builder->toConfigurator($logger));

        // </editor-fold>

        // <editor-fold desc="logger_provider">

        $loggerProviderBuilder->setAttributeLimits($attributeCountLimit, $attributeValueLengthLimit, $attributeValueDepthLimit);
        $loggerProviderBuilder->setLogRecordAttributeLimits(
            $properties['logger_provider']['limits']['attribute_count_limit'],
            $properties['logger_provider']['limits']['attribute_value_length_limit'],
            $properties['logger_provider']['limits']['attribute_value_depth_limit'],
        );
        foreach ($properties['logger_provider']['processors'] as $processor) {
            $loggerProviderBuilder->addLogRecordProcessor($processor->create($context));
        }

        $builder = (new RuleConfiguratorBuilder())
            ->withRule($this->createLoggerConfigurator($properties['logger_provider']['logger_configurator/development']['default_config'] ?? []))
            ->withRule(static fn(LoggerConfig $config) => $config->enabled = false, filter: Diagnostics::isSelfDiagnostics(...))
            ->withRule(static fn(LoggerConfig $config) => $config->minimumSeverity = $logLevel->value, filter: Diagnostics::isSelfDiagnostics(...));
        foreach ($properties['logger_provider']['logger_configurator/development']['loggers'] as $loggerConfigurator) {
            $builder->withRule($this->createLoggerConfigurator($loggerConfigurator['config'] ?? []), name: $loggerConfigurator['name']);
        }
        $loggerProviderBuilder->setLoggerConfigurator($builder->toConfigurator($logger));

        // </editor-fold>

        // <editor-fold desc="distribution">

        $distributionConfiguration = $distributionProperties->getDistributionConfiguration(OTelSDKConfiguration::class) ?? new OTelSDKConfiguration();
        $tracerProviderBuilder->setSuppressionStrategy($distributionConfiguration->spanSuppressionStrategy);

        // </editor-fold>

        $customization?->customizeTracerProvider($tracerProviderBuilder, $context);
        $customization?->customizeMeterProvider($meterProviderBuilder, $context);
        $customization?->customizeLoggerProvider($loggerProviderBuilder, $context);

        $tracerProviderBuilder->build(null, $tracerProvider);
        $meterProviderBuilder->build(null, $meterProvider);
        $loggerProviderBuilder->build(null, $loggerProvider);

        return $context;
    }

    /**
     * @param array{
     *     composite?: list<ComponentPlugin<TextMapPropagatorInterface>>,
     * } $properties
     */
    private function createPropagator(array $properties, Context $context): TextMapPropagatorInterface {
        if (!isset($properties['composite'])) {
            return NoopTextMapPropagator::getInstance();
        }

        $propagators = [];
        foreach ($properties['composite'] as $propagator) {
            $propagators[] = $propagator->create($context);
        }

        return new MultiTextMapPropagator($propagators);
    }

    /**
     * @param array{
     *     composite?: list<ComponentPlugin<ResponsePropagatorInterface>>,
     * } $properties
     */
    private function createResponsePropagator(array $properties, Context $context): ResponsePropagatorInterface {
        if (!isset($properties['composite'])) {
            return NoopResponsePropagator::getInstance();
        }

        $propagators = [];
        foreach ($properties['composite'] as $propagator) {
            $propagators[] = $propagator->create($context);
        }

        return new MultiResponsePropagator($propagators);
    }

    /**
     * @param array{
     *     general: list<ComponentPlugin<GeneralInstrumentationConfiguration>>,
     *     php: list<ComponentPlugin<InstrumentationConfiguration>>,
     *     ...
     * } $properties
     */
    private function createConfigProperties(array $properties, Context $context): ConfigurationRegistry {
        $configProperties = new ConfigurationRegistry();
        foreach ($properties['general'] ?? [] as $instrumentation) {
            $instrumentation = $instrumentation->create($context);
            $instrumentation instanceof ArrayInstrumentationConfiguration
                ? $configProperties->add($instrumentation, $instrumentation->name)
                : $configProperties->add($instrumentation);
        }
        foreach ($properties['php'] ?? [] as $instrumentation) {
            $configProperties->add($instrumentation->create($context));
        }

        return $configProperties;
    }

    /**
     * @param list<ComponentPlugin<DistributionConfiguration>> $properties
     */
    private function createDistributionProperties(array $properties, Context $context): DistributionRegistry {
        $distributionProperties = new DistributionRegistry();
        foreach ($properties as $distribution) {
            $distributionProperties->add($distribution->create($context));
        }

        return $distributionProperties;
    }

    /**
     * @param array{
     *     enabled?: bool,
     * } $properties
     * @return Closure(TracerConfig): void
     */
    private function createTracerConfigurator(array $properties): Closure {
        $enabled = $properties['enabled'] ?? null;

        return static function(TracerConfig $config) use ($enabled): void {
            if ($enabled !== null) {
                $config->enabled = $enabled;
            }
        };
    }

    /**
     * @param array{
     *     enabled?: bool,
     * } $properties
     * @return Closure(MeterConfig): void
     */
    private function createMeterConfigurator(array $properties): Closure {
        $enabled = $properties['enabled'] ?? null;

        return static function(MeterConfig $config) use ($enabled): void {
            if ($enabled !== null) {
                $config->enabled = $enabled;
            }
        };
    }

    /**
     * @param array{
     *     enabled?: bool,
     *     minimum_severity?: Severity,
     *     trace_based?: bool
     * } $properties
     * @return Closure(LoggerConfig): void
     */
    private function createLoggerConfigurator(array $properties): Closure {
        $enabled = $properties['enabled'] ?? null;
        $minimumSeverity = $properties['minimum_severity'] ?? null;
        $traceBased = $properties['trace_based'] ?? null;

        return static function(LoggerConfig $config) use ($enabled, $minimumSeverity, $traceBased): void {
            if ($enabled !== null) {
                $config->enabled = $enabled;
            }
            if ($minimumSeverity !== null) {
                $config->minimumSeverity = $minimumSeverity->value;
            }
            if ($traceBased !== null) {
                $config->traceBased = $traceBased;
            }
        };
    }

    public function getConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition {
        $node = $builder->arrayNode('open_telemetry');
        $node
            ->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->children()
                ->scalarNode('file_format')
                    ->isRequired()
                    ->example('1.1')
                    ->validate()->always(Util::ensureString())->end()
                    ->validate()
                        ->ifTrue(static fn(string $version): bool => !Semver::satisfies($version, '^1.0'))
                        ->thenInvalid('unsupported version %s')
                    ->end()
                ->end()
                ->booleanNode('disabled')->defaultFalse()->end()
                ->enumNode('log_level')->defaultValue(Severity::INFO)->values(Util::severityValues())->validate()->always(Util::severityByName(...))->end()->end()
                ->append($this->getResourceConfig($registry, $builder))
                ->append($this->getAttributeLimitsConfig($builder))
                ->append($this->getPropagatorConfig($registry, $builder, 'propagator', TextMapPropagatorInterface::class))
                ->append($this->getPropagatorConfig($registry, $builder, 'response_propagator/development', ResponsePropagatorInterface::class))
                ->append($this->getTracerProviderConfig($registry, $builder))
                ->append($this->getMeterProviderConfig($registry, $builder))
                ->append($this->getLoggerProviderConfig($registry, $builder))
                ->append($this->getInstrumentationConfig($registry, $builder))
                ->append($registry->componentMap('distribution', DistributionConfiguration::class)->defaultValue([]))
            ->end();

        return $node;
    }

    private function getResourceConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition {
        $node = $builder->arrayNode('resource');
        $node
            ->children()
                ->arrayNode('attributes')
                    ->requiresAtLeastOneElement()
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('name')->isRequired()->validate()->always(Util::ensureString())->end()->end()
                            ->variableNode('value')->isRequired()->end()
                            ->enumNode('type')->defaultNull()->values(['string', 'bool', 'int', 'double', 'string_array', 'bool_array', 'int_array', 'double_array'])->end()
                        ->end()
                    ->end()
                ->end()
                ->scalarNode('attributes_list')->validate()->always(Util::ensureString())->end()->end()
                ->arrayNode('detection/development')
                    ->children()
                        ->arrayNode('attributes')
                            ->children()
                                ->arrayNode('included')->defaultNull()->requiresAtLeastOneElement()->scalarPrototype()->validate()->always(Util::ensureString())->end()->end()->end()
                                ->arrayNode('excluded')->defaultNull()->requiresAtLeastOneElement()->scalarPrototype()->validate()->always(Util::ensureString())->end()->end()->end()
                            ->end()
                        ->end()
                        ->append($registry->componentList('detectors', ResourceDetector::class, graceful: true)->requiresAtLeastOneElement())
                    ->end()
                ->end()
                ->scalarNode('schema_url')->validate()->always(Util::ensureString())->end()->end()
            ->end();

        return $node;
    }

    private function getAttributeLimitsConfig(NodeBuilder $builder): ArrayNodeDefinition {
        $node = $builder->arrayNode('attribute_limits');
        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->integerNode('attribute_value_length_limit')->min(0)->defaultNull()->end()
                ->integerNode('attribute_value_depth_limit')->min(1)->defaultNull()->end()
                ->integerNode('attribute_count_limit')->min(0)->defaultValue(128)->end()
            ->end();

        return $node;
    }

    private function getPropagatorConfig(ComponentProviderRegistry $registry, NodeBuilder $builder, string $name, string $type): ArrayNodeDefinition {
        $node = $builder->arrayNode($name);
        $node
            ->beforeNormalization()
                ->ifArray()
                ->then(static function(array $value): array {
                    if (!isset($value['composite_list']) || !is_string($value['composite_list']) || trim($value['composite_list'], " \t") === '') {
                        return $value;
                    }
                    if (isset($value['composite']) && !is_array($value['composite'])) {
                        return $value;
                    }

                    // Entries are appended to .composite with duplicates filtered out.
                    foreach (explode(',', $value['composite_list']) as $entry) {
                        $name = rawurldecode(trim($entry, " \t"));
                        if (!strcasecmp($name, 'none')) {
                            continue;
                        }

                        foreach ($value['composite'] ?? [] as $propagator) {
                            if (is_array($propagator) && array_key_exists($name, $propagator)) {
                                continue 2;
                            }
                        }

                        $value['composite'][][$name] = null;
                    }

                    unset($value['composite_list']);

                    return $value;
                })
            ->end();

        $node
            ->children()
                ->append($registry->componentList('composite', $type)->requiresAtLeastOneElement())
                ->scalarNode('composite_list')->validate()->always(Util::ensureString())->end()->end()
            ->end()
        ;

        return $node;
    }

    private function getTracerProviderConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition {
        $node = $builder->arrayNode('tracer_provider');
        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->arrayNode('limits')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('attribute_value_length_limit')->min(0)->defaultNull()->end()
                        ->integerNode('attribute_value_depth_limit')->min(1)->defaultNull()->end()
                        ->integerNode('attribute_count_limit')->min(0)->defaultNull()->end()
                        ->integerNode('event_count_limit')->min(0)->defaultValue(128)->end()
                        ->integerNode('link_count_limit')->min(0)->defaultValue(128)->end()
                        ->integerNode('event_attribute_count_limit')->min(0)->defaultNull()->end()
                        ->integerNode('link_attribute_count_limit')->min(0)->defaultNull()->end()
                    ->end()
                ->end()
                ->append($registry->component('sampler', Sampler::class))
                ->append($registry->componentList('processors', SpanProcessor::class)->isRequired()->requiresAtLeastOneElement())
                ->append($registry->component('id_generator', IdGenerator::class))
                ->arrayNode('tracer_configurator/development')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append($this->getTracerConfiguratorConfig($builder, 'default_config'))
                        ->arrayNode('tracers')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('name')->isRequired()->cannotBeEmpty()->validate()->always(Util::ensureString())->end()->end()
                                    ->append($this->getTracerConfiguratorConfig($builder, 'config')->isRequired())
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function getTracerConfiguratorConfig(NodeBuilder $builder, string $name): ArrayNodeDefinition {
        $node = $builder->arrayNode($name);
        $node
            ->children()
                ->booleanNode('enabled')->end()
            ->end()
        ;

        return $node;
    }

    private function getMeterProviderConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition {
        $node = $builder->arrayNode('meter_provider');
        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->enumNode('view_matching_mode/development')->values(['independent', 'composable'])->defaultValue('independent')->end()
                ->arrayNode('views')
                    ->requiresAtLeastOneElement()
                    ->arrayPrototype()
                        ->children()
                            ->arrayNode('stream')
                                ->isRequired()
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->scalarNode('name')->defaultNull()->validate()->always(Util::ensureString())->end()->end()
                                    ->scalarNode('description')->defaultNull()->validate()->always(Util::ensureString())->end()->end()
                                    ->arrayNode('attribute_keys')
                                        ->children()
                                            ->arrayNode('included')->defaultNull()->requiresAtLeastOneElement()->scalarPrototype()->validate()->always(Util::ensureString())->end()->end()->end()
                                            ->arrayNode('excluded')->defaultNull()->requiresAtLeastOneElement()->scalarPrototype()->validate()->always(Util::ensureString())->end()->end()->end()
                                        ->end()
                                    ->end()
                                    ->append($registry->component('aggregation', Aggregation::class))
                                    ->integerNode('aggregation_cardinality_limit')->min(1)->defaultNull()->end()
                                    ->booleanNode('enabled/development')->defaultNull()->end()
                                ->end()
                            ->end()
                            ->arrayNode('selector')
                                ->isRequired()
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->enumNode('instrument_type')
                                        ->values([
                                            'counter',
                                            'gauge',
                                            'histogram',
                                            'observable_counter',
                                            'observable_gauge',
                                            'observable_up_down_counter',
                                            'up_down_counter',
                                        ])
                                        ->defaultNull()
                                    ->end()
                                    ->scalarNode('instrument_name')->defaultNull()->validate()->always(Util::ensureString())->end()->end()
                                    ->scalarNode('unit')->defaultNull()->validate()->always(Util::ensureString())->end()->end()
                                    ->scalarNode('meter_name')->defaultNull()->validate()->always(Util::ensureString())->end()->end()
                                    ->scalarNode('meter_version')->defaultNull()->validate()->always(Util::ensureString())->end()->end()
                                    ->scalarNode('meter_schema_url')->defaultNull()->validate()->always(Util::ensureString())->end()->end()
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
                ->append($registry->componentList('readers', MetricReader::class)->isRequired()->requiresAtLeastOneElement())
                ->enumNode('exemplar_filter')->values(['trace_based', 'always_on', 'always_off'])->defaultValue('trace_based')->end()
                ->arrayNode('meter_configurator/development')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append($this->getMeterConfiguratorConfig($builder, 'default_config'))
                        ->arrayNode('meters')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('name')->isRequired()->cannotBeEmpty()->validate()->always(Util::ensureString())->end()->end()
                                    ->append($this->getMeterConfiguratorConfig($builder, 'config')->isRequired())
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function getMeterConfiguratorConfig(NodeBuilder $builder, string $name): ArrayNodeDefinition {
        $node = $builder->arrayNode($name);
        $node
            ->children()
                ->booleanNode('enabled')->end()
            ->end()
        ;

        return $node;
    }

    private function getLoggerProviderConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition {
        $node = $builder->arrayNode('logger_provider');
        $node
            ->addDefaultsIfNotSet()
            ->children()
                ->arrayNode('limits')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('attribute_value_length_limit')->min(0)->defaultNull()->end()
                        ->integerNode('attribute_value_depth_limit')->min(1)->defaultNull()->end()
                        ->integerNode('attribute_count_limit')->min(0)->defaultNull()->end()
                    ->end()
                ->end()
                ->append($registry->componentList('processors', LogRecordProcessor::class)->isRequired()->requiresAtLeastOneElement())
                ->arrayNode('logger_configurator/development')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->append($this->getLoggerConfiguratorConfig($builder, 'default_config'))
                        ->arrayNode('loggers')
                            ->arrayPrototype()
                                ->children()
                                    ->scalarNode('name')->isRequired()->cannotBeEmpty()->validate()->always(Util::ensureString())->end()->end()
                                    ->append($this->getLoggerConfiguratorConfig($builder, 'config')->isRequired())
                                ->end()
                            ->end()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    private function getLoggerConfiguratorConfig(NodeBuilder $builder, string $name): ArrayNodeDefinition {
        $node = $builder->arrayNode($name);
        $node
            ->children()
                ->booleanNode('enabled')->end()
                ->enumNode('minimum_severity')->values(Util::severityValues())->validate()->always(Util::severityByName(...))->end()->end()
                ->booleanNode('trace_based')->end()
            ->end()
        ;

        return $node;
    }

    private function getInstrumentationConfig(ComponentProviderRegistry $registry, NodeBuilder $builder): ArrayNodeDefinition {
        $node = $builder->arrayNode('instrumentation/development');
        $node
            ->addDefaultsIfNotSet()
            ->ignoreExtraKeys()
            ->append($registry->componentMap('general', GeneralInstrumentationConfiguration::class)
                ->children()
                    ->scalarNode('stability_opt_in_list')->validate()->always(Util::ensureString())->end()->end()
                ->end()
                ->beforeNormalization()
                    ->ifArray()
                    ->then(static function(array $value): array {
                        if (!isset($value['stability_opt_in_list']) || !is_string($value['stability_opt_in_list']) || trim($value['stability_opt_in_list'], " \t") === '') {
                            return $value;
                        }

                        static $sectionMap = [
                            'database' => 'db',
                        ];

                        foreach (explode(',', $value['stability_opt_in_list']) as $entry) {
                            $name = rawurldecode(trim($entry, " \t"));
                            $section = strstr($name, '/', true);
                            if ($section === false) {
                                $section = $name;
                            }

                            $dualEmit = match ($name) {
                                $section => false,
                                $section . '/dup' => true,
                                default => throw new InvalidArgumentException(sprintf('Invalid value, expected either "%s" or "%s", got "%s"', $section, $section . '/dup', $name)),
                            };

                            $section = $sectionMap[$section] ?? $section;

                            $value[$section]['semconv'] ??= [
                                'dual_emit' => $dualEmit,
                            ];
                        }

                        unset($value['stability_opt_in_list']);

                        return $value;
                    })
                ->end()
            )
            ->append($registry->componentMap('php', InstrumentationConfiguration::class))
        ;

        return $node;
    }
}

<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Configuration\Internal\Config;

use Exception;
use Nevay\OTelSDK\Configuration\Env\EnvReader;
use Nevay\OTelSDK\Configuration\Internal\Config\NodeDefinition\ArrayNodeDefinition;
use Nevay\OTelSDK\Configuration\Internal\Config\NodeDefinition\BooleanNodeDefinition;
use Nevay\OTelSDK\Configuration\Internal\Config\NodeDefinition\EnumNodeDefinition;
use Nevay\OTelSDK\Configuration\Internal\Config\NodeDefinition\FloatNodeDefinition;
use Nevay\OTelSDK\Configuration\Internal\Config\NodeDefinition\IntegerNodeDefinition;
use Nevay\OTelSDK\Configuration\Internal\Config\NodeDefinition\ScalarNodeDefinition;
use Nevay\OTelSDK\Configuration\Internal\Config\NodeDefinition\StringNodeDefinition;
use Nevay\OTelSDK\Configuration\Internal\Config\NodeDefinition\VariableNodeDefinition;
use OpenTelemetry\API\Configuration\Config\ComponentPlugin;
use OpenTelemetry\API\Configuration\Config\ComponentProvider;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\DelegatingLoader;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\Config\Resource\SelfCheckingResourceChecker;
use Symfony\Component\Config\ResourceCheckerConfigCache;
use Symfony\Component\VarExporter\VarExporter;
use Throwable;
use function class_exists;
use function dirname;
use function error_reporting;
use function getcwd;
use function is_dir;
use function is_file;
use function serialize;
use function sprintf;
use function var_export;

/**
 * @template T
 *
 * @internal
 */
final class ConfigurationFactory {

    private readonly CompiledConfigurationFactory $compiledFactory;

    /**
     * @param iterable<ComponentProvider> $componentProviders
     * @param ComponentProvider<T> $rootComponent
     * @param EnvReader $envReader
     */
    public function __construct(
        private readonly iterable $componentProviders,
        private readonly ComponentProvider $rootComponent,
        private readonly EnvReader $envReader,
    ) {}

    /**
     * @param array $configs configs to process
     * @param ResourceCollection|null $resources resources that can be used for cache invalidation
     * @return ComponentPlugin<T> processed component plugin
     * @throws InvalidConfigurationException if the configuration is invalid
     */
    public function process(array $configs, ?ResourceCollection $resources = null): ComponentPlugin {
        return ($this->compiledFactory ??= $this->compileFactory())
            ->process($configs, $resources);
    }

    /**
     * @param string|list<string> $file path(s) to parse
     * @param string|null $cacheFile path to cache parsed configuration to
     * @param bool $debug will check for cache freshness if debug mode enabled
     * @return ComponentPlugin<T> parsed component plugin
     * @throws Exception if loading of a configuration file fails for any reason
     * @throws InvalidConfigurationException if the configuration is invalid
     *
     * The cache is opt-in: the `cacheFile` argument, or the
     * `OTEL_PHP_CONFIG_CACHE_FILE` environment variable the zero-code route
     * reads, is the single enable switch, and without them the parse runs
     * uncached, the behaviour before the cache existed. The value is the
     * cache file itself, an app-provided location used as given; a parent
     * directory that does not exist resolves to no cache rather than creating
     * directories inside a location the user chose, and no default location is
     * derived.
     *
     * The trust posture follows Symfony's container cache
     * (symfony/dependency-injection, `Kernel/KernelTrait::initializeContainer()`)
     * rather than hardening the cache path beyond it: the entry is served
     * through a guarded include - warnings suppressed around the include, and
     * the include, the shape check on the included value and the freshness
     * check behind one `Throwable` catch, falling through to a fresh compile
     * on any failure; freshness is checked per load through the resource
     * checker assembly below. Debug mode gates that check: with `debug: false`
     * the entry is served unconditionally, so a config edit - including the
     * file watcher's reload - is invisible until the cache file is removed;
     * the zero-code route keeps debug mode on, so freshness is rechecked per
     * request. Writing follows Symfony's dump+chmod: nothing is created
     * `O_EXCL` and no permission bits are pinned or repaired by this code -
     * Symfony's `write()` chmods the entry and both meta files to
     * `0666 & ~umask`, typically `0644`. The entry and the `<cache>.meta.json`
     * embed the substituted environment values, so the location may contain
     * secrets: choose a directory with the app's secret-file permissions.
     *
     * The cache never escalates a failure into a failed load: every cache
     * operation that can fail - the include of an existing entry, its
     * freshness check, the export and the write - sits behind a `Throwable`
     * guard, and any failure in any of them degrades to the in-memory compile
     * just computed. Same-second staleness is not accepted either: the
     * strict `FileResource` checker registered below invalidates an entry
     * whose config file was modified in the very second the entry was
     * written. The one race accepted is symmetric with Symfony's own
     * exposure: entry and meta files are written in place, without
     * temp+rename and without a lock, so a concurrent writer whose config
     * edit lands mid-write can leave a torn read - caught by the guarded
     * include, costing one wasted compile - or a cache/meta pair from
     * different compilations. The window is microseconds wide and needs a
     * concurrent writer plus a config edit mid-race.
     *
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.63.0/specification/configuration/sdk.md#parse
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.63.0/specification/configuration/data-model.md#file-based-configuration-model
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.63.0/specification/configuration/data-model.md#yaml-file-format
     * @see https://github.com/open-telemetry/opentelemetry-specification/blob/v1.63.0/specification/configuration/data-model.md#environment-variable-substitution for the substitution rules mandated by Parse
     */
    public function parseFile(
        string|array $file,
        ?string $cacheFile = null,
        bool $debug = true,
    ): ComponentPlugin {
        // The cache is fail-closed: a location whose parent directory does
        // not exist resolves to no cache rather than creating directories
        // inside a location the user chose. Null stays null: no cache.
        if ($cacheFile !== null && !is_dir(dirname($cacheFile))) {
            $cacheFile = null;
        }

        $cache = null;
        $resources = null;
        if ($cacheFile !== null) {
            $cache = new ResourceCheckerConfigCache($cacheFile, [
                // Strict FileResource freshness ahead of the
                // SelfCheckingResourceChecker, which takes the first
                // supporting checker: a config edit landing in the same second
                // as the cache write invalidates the entry instead of being
                // served stale forever - FileResource's own check compares the
                // mtime with `<=`, and a judged-fresh entry is served rather
                // than rewritten. Cost: at most one wasted recompile per
                // config file per second.
                new StrictFileResourceChecker(),
                new SelfCheckingResourceChecker(),
                new ArgumentResourceChecker($file),
                new EnvResourceChecker($this->envReader),
            ]);
            $cachePath = $cache->getPath();
            if (is_file($cachePath)) {
                // Symfony's container-cache posture for the guarded include
                // (Kernel/KernelTrait::initializeContainer()): suppress
                // E_WARNING around the include - not "@", which would
                // silence every warning level - and put the include, the
                // shape check and the freshness check behind one Throwable
                // catch, falling through to a fresh compile on any failure:
                // a torn read, a shape mismatch, or an unreadable meta file -
                // isFresh() reads it and throws an IOException for one. A
                // failed cache read costs one wasted compile, never a failed
                // load.
                $errorLevel = error_reporting();
                error_reporting($errorLevel & ~E_WARNING);
                try {
                    $included = include $cachePath;
                    if ($included instanceof ComponentPlugin && (!$debug || $cache->isFresh())) {
                        return $included;
                    }
                } catch (Throwable) {
                    // ignore: fall through to the fresh compile below
                } finally {
                    error_reporting($errorLevel);
                }
            }
            $resources = new ResourceCollection();
            $resources->addResource(new ArgumentResource($file));
            $resources->addClassResource(ComponentPlugin::class);
            $resources->addClassResource(VarExporter::class);
        }

        $paths = [];
        if (($cwd = getcwd()) !== false) {
            $paths[] = $cwd;
        }

        $loader = new ConfigurationLoader($resources);
        $locator = new FileLocator($paths);
        $fileLoader = new DelegatingLoader(new LoaderResolver([
            new YamlSymfonyFileLoader($loader, $locator),
            new YamlExtensionFileLoader($loader, $locator),
        ]));

        foreach ((array) $file as $path) {
            $fileLoader->load($path);
        }

        $configuration = ($this->compiledFactory ??= $this->compileFactory())
            ->process($loader->getConfigurations(), $resources);

        // The cache write is best-effort: a failing export or write degrades
        // to the in-memory compile just computed, never to a failed load.
        if ($cache !== null && $resources !== null) {
            try {
                $cache->write(
                    class_exists(VarExporter::class)
                        ? sprintf('<?php return %s;', VarExporter::export($configuration))
                        : sprintf('<?php return unserialize(%s);', var_export(serialize($configuration), true)),
                    $resources->toArray()
                );
            } catch (Throwable) {
                // ignore: the parse result is already usable
            }
        }

        return $configuration;
    }

    private function compileFactory(): CompiledConfigurationFactory {
        $envReader = new TrackingEnvReader($this->envReader);
        $normalizations = [
            // Parse MUST perform environment variable substitution.
            new SubstitutionNormalization($envReader),
        ];

        $builder = new class() extends NodeBuilder {
            public function node(?string $name, string $type): NodeDefinition {
                return parent::node($name, $type)->setPathSeparator("\0.");
            }
        };
        $builder->setNodeClass('variable', VariableNodeDefinition::class);
        $builder->setNodeClass('scalar', ScalarNodeDefinition::class);
        $builder->setNodeClass('boolean', BooleanNodeDefinition::class);
        $builder->setNodeClass('integer', IntegerNodeDefinition::class);
        $builder->setNodeClass('float', FloatNodeDefinition::class);
        $builder->setNodeClass('array', ArrayNodeDefinition::class);
        $builder->setNodeClass('enum', EnumNodeDefinition::class);
        $builder->setNodeClass('string', StringNodeDefinition::class);

        $registry = new ComponentProviderRegistry($normalizations, $builder);
        foreach ($this->componentProviders as $provider) {
            $registry->register($provider);
        }

        $node = $this->rootComponent
            ->getConfig($registry, $builder)
            ->getNode(forceRootNode: true);

        if ($node instanceof NormalizationsAware) {
            $node->setNormalizations($normalizations);
        }

        return new CompiledConfigurationFactory(
            $this->rootComponent,
            $node,
            [
                $registry,
                $envReader,
            ],
        );
    }
}

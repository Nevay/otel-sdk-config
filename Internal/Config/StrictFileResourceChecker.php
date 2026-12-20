<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Configuration\Internal\Config;

use Symfony\Component\Config\Resource\FileResource;
use Symfony\Component\Config\Resource\ResourceInterface;
use Symfony\Component\Config\ResourceCheckerInterface;
use function assert;
use function filemtime;

/**
 * Strict freshness for {@see FileResource}: the entry is fresh only when the
 * config file was modified strictly before the cache was written. The
 * resource's own check compares the mtime with `<=`, and a judged-fresh entry
 * is served rather than rewritten, so a config edit landing in the same
 * second as the cache write would stay invisible forever. Registered before
 * the SelfCheckingResourceChecker in {@see ConfigurationFactory::parseFile()},
 * which takes the first supporting checker; the cost is at most one wasted
 * recompile per config file per second.
 *
 * @internal
 */
final class StrictFileResourceChecker implements ResourceCheckerInterface {

    public function supports(ResourceInterface $metadata): bool {
        return $metadata instanceof FileResource;
    }

    public function isFresh(ResourceInterface $resource, int $timestamp): bool {
        assert($resource instanceof FileResource);

        $filemtime = @filemtime($resource->getResource());

        return false !== $filemtime && $filemtime < $timestamp;
    }
}

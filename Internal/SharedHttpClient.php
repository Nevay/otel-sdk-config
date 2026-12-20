<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Configuration\Internal;

use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClient;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Socket\Certificate;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use Nevay\SPI\ServiceProviderDependency\PackageDependency;
use WeakMap;

/**
 * The HttpClient of the OTLP exporters: one instance per distinct TLS
 * configuration, and one registry per configuration run.
 *
 * The registry stores its clients in a WeakMap: a client lives exactly as
 * long as the exporters that hold it and becomes collectable once they do.
 * The lifetime follows the SAPI. Under PHP-FPM no PHP-side state - statics
 * included - outlives the request, so the registry is request-scoped there
 * and the win is within-request sharing: the configuration path constructs
 * the SDK per request, and every exporter of one request that shares a TLS
 * configuration shares one client instead of each exporter opening its own
 * connections against a keep-alive collector. Under long-lived SAPIs
 * (Revolt, RoadRunner, Swoole) the instance lives with the worker, and the
 * WeakMap frees clients once their exporters die. Separate configuration
 * runs own separate registries, so they may build a duplicate client for
 * the same TLS configuration; the duplication is accepted.
 *
 * The registry key is the TLS fingerprint alone - the CA, certificate and
 * key files the pool's connection factory is built from. The endpoint is
 * not part of it: it is request-level state, passed per request as the URI,
 * and the pool multiplexes its connections per request authority, so one
 * client per TLS configuration serves every endpoint behind it with the
 * same per-host connection reuse. Keying by endpoint as well would only
 * bloat the registry - one client and pool per endpoint instead of per TLS
 * configuration. The pool shape (UnlimitedConnectionPool) and the retry
 * configuration (retry 0) are the one shape every construction site uses,
 * so they are pinned here rather than fingerprinted.
 *
 * Sharing is safe because nothing shuts a client down: an exporter shutdown
 * cancels its own pending requests and leaves the connections to the pool,
 * so a hot reload creating new exporters simply fetches the shared one.
 * What the exporters keep per instance (endpoint, headers, compression,
 * timeout) is request-level.
 *
 * @internal
 */
#[PackageDependency('amphp/http-client', '^5.0')]
#[PackageDependency('amphp/socket', '^2.0')]
final class SharedHttpClient implements ConfigurationExtension {

    /** @var WeakMap<HttpClient, array{?string, ?string, ?string}> */
    private WeakMap $clients;

    public function __construct(WeakMap $clients = new WeakMap()) {
        $this->clients = $clients;
    }

    /**
     * The client for the given TLS configuration: the same instance for the
     * same combination, a distinct one for any differing parameter. The
     * fingerprint is the effective TLS state - the CA and certificate files,
     * and the key only when a certificate is given, because the connection
     * factory builds the client certificate only with one - so a key without
     * a certificate does not split the registry. The endpoint is not part of
     * the key - it is request-level state, and the pool multiplexes its
     * connections per request authority, so one client serves every endpoint
     * behind the same TLS configuration.
     */
    public function get(?string $caFile = null, ?string $certFile = null, ?string $keyFile = null): HttpClient {
        $keyFile = $certFile === null ? null : $keyFile;

        $tls = [$caFile, $certFile, $keyFile];
        foreach ($this->clients as $client => $tlsConfig) {
            if ($tlsConfig === $tls) {
                return $client;
            }
        }

        $client = (new HttpClientBuilder())
            ->retry(0)
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(connectContext: (new ConnectContext())->withTlsContext(self::tlsContext($caFile, $certFile, $keyFile)))))
            ->build();

        $this->clients[$client] = $tls;

        return $client;
    }

    private static function tlsContext(?string $caFile, ?string $certFile, ?string $keyFile): ClientTlsContext {
        $tlsContext = new ClientTlsContext();
        if ($certFile) {
            $tlsContext = $tlsContext->withCertificate(new Certificate($certFile, $keyFile));
        }
        if ($caFile) {
            $tlsContext = $tlsContext->withCaFile($caFile);
        }

        return $tlsContext;
    }
}

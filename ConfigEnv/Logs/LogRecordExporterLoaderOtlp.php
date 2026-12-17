<?php declare(strict_types=1);
namespace Nevay\OTelSDK\Configuration\ConfigEnv\Logs;

use Amp\Http\Client\Connection\DefaultConnectionFactory;
use Amp\Http\Client\Connection\UnlimitedConnectionPool;
use Amp\Http\Client\HttpClientBuilder;
use Amp\Socket\Certificate;
use Amp\Socket\ClientTlsContext;
use Amp\Socket\ConnectContext;
use League\Uri;
use Nevay\OTelSDK\Configuration\Internal\Util;
use Nevay\OTelSDK\Logs\LogRecordExporter;
use Nevay\OTelSDK\Otlp\OtlpGrpcLogRecordExporter;
use Nevay\OTelSDK\Otlp\OtlpHttpLogRecordExporter;
use Nevay\OTelSDK\Otlp\ProtobufFormat;
use Nevay\SPI\ServiceProviderDependency\PackageDependency;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoader;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvComponentLoaderRegistry;
use OpenTelemetry\API\Configuration\ConfigEnv\EnvResolver;
use OpenTelemetry\API\Configuration\Context;
use function parse_url;
use function rtrim;
use const PHP_URL_SCHEME;

/**
 * @implements EnvComponentLoader<LogRecordExporter>
 */
#[PackageDependency('tbachert/otel-sdk-otlpexporter', '^0.1')]
#[PackageDependency('amphp/http-client', '^5.0')]
#[PackageDependency('amphp/socket', '^2.0')]
#[PackageDependency('league/uri', '^7.0')]
final class LogRecordExporterLoaderOtlp implements EnvComponentLoader {

    public function load(EnvResolver $env, EnvComponentLoaderRegistry $registry, Context $context): LogRecordExporter {
        $tlsContext = new ClientTlsContext();
        if ($clientCertificate = $env->string('OTEL_EXPORTER_OTLP_LOGS_CLIENT_CERTIFICATE') ?? $env->string('OTEL_EXPORTER_OTLP_CLIENT_CERTIFICATE')) {
            $tlsContext = $tlsContext->withCertificate(new Certificate(
                Util::makePathAbsolute($clientCertificate),
                Util::makePathAbsolute($env->string('OTEL_EXPORTER_OTLP_LOGS_CLIENT_KEY') ?? $env->string('OTEL_EXPORTER_OTLP_CLIENT_KEY')),
            ));
        }
        if ($certificate = $env->string('OTEL_EXPORTER_OTLP_LOGS_CERTIFICATE') ?? $env->string('OTEL_EXPORTER_OTLP_CERTIFICATE')) {
            $tlsContext = $tlsContext->withCaFile(Util::makePathAbsolute($certificate));
        }

        $client = (new HttpClientBuilder())
            ->retry(0)
            ->usingPool(new UnlimitedConnectionPool(new DefaultConnectionFactory(connectContext: (new ConnectContext())->withTlsContext($tlsContext))))
            ->build();

        $format = match ($env->enum('OTEL_EXPORTER_OTLP_LOGS_PROTOCOL', ['http/protobuf', 'http/json', 'grpc']) ?? $env->enum('OTEL_EXPORTER_OTLP_PROTOCOL', ['http/protobuf', 'http/json', 'grpc']) ?? 'http/protobuf') {
            'http/protobuf' => ProtobufFormat::Protobuf,
            'http/json' => ProtobufFormat::Json,
            'grpc' => null,
        };
        $endpoint = $format
            ? $env->string('OTEL_EXPORTER_OTLP_LOGS_ENDPOINT') ?? rtrim($env->string('OTEL_EXPORTER_OTLP_ENDPOINT') ?? 'http://localhost:4318', '/') . '/v1/logs'
            : $env->string('OTEL_EXPORTER_OTLP_LOGS_ENDPOINT') ?? $env->string('OTEL_EXPORTER_OTLP_ENDPOINT') ?? 'http://localhost:4317';
        $compression = match ($env->enum('OTEL_EXPORTER_OTLP_LOGS_COMPRESSION', ['gzip', 'zstd', 'none']) ?? $env->enum('OTEL_EXPORTER_OTLP_COMPRESSION', ['gzip', 'zstd', 'none'])) {
            'gzip' => 'gzip',
            'zstd' => 'zstd',
            default => null,
        };
        $headers = $env->map('OTEL_EXPORTER_OTLP_LOGS_HEADERS') ?? $env->map('OTEL_EXPORTER_OTLP_HEADERS') ?? [];
        $timeout = ($env->int('OTEL_EXPORTER_OTLP_LOGS_TIMEOUT') ?? $env->int('OTEL_EXPORTER_OTLP_TIMEOUT') ?? 10000) / 1e3;

        if (!$format && parse_url($endpoint, PHP_URL_SCHEME) === null) {
            $insecure = $env->bool('OTEL_EXPORTER_OTLP_LOGS_INSECURE') ?? $env->bool('OTEL_EXPORTER_OTLP_INSECURE') ?? false;
            $scheme = $insecure
                ? 'http'
                : 'https';

            $endpoint = $scheme . '://' . $endpoint;
        }

        return $format
            ? new OtlpHttpLogRecordExporter(
                client: $client,
                endpoint: Uri\Http::new($endpoint),
                format: $format,
                compression: $compression,
                headers: $headers,
                timeout: $timeout,
                meterProvider: $context->meterProvider,
                logger: $context->logger,
            )
            : new OtlpGrpcLogRecordExporter(
                client: $client,
                endpoint: Uri\Http::new($endpoint),
                compression: $compression,
                headers: $headers,
                timeout: $timeout,
                meterProvider: $context->meterProvider,
                logger: $context->logger,
            )
        ;
    }

    public function name(): string {
        return 'otlp';
    }
}

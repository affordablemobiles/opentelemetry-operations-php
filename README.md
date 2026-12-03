# OpenTelemetry Google Cloud Telemetry (OTLP) Exporter for PHP (`v2`)

Exports OpenTelemetry PHP traces directly to Google Cloud's native OTLP Telemetry API (`https://telemetry.googleapis.com/v1/traces`) while buffering spans in memory during the HTTP request so zero network or OAuth calls occur on the critical request path (or on unsampled requests).

## Requirements

- PHP `^8.3`
- `telemetry.googleapis.com` enabled on the target Google Cloud project (keep `cloudtrace.googleapis.com` enabled for Cloud Console viewing)
- Runtime Service Account granted `roles/telemetry.tracesWriter` (or `roles/editor`)

## Installation

```bash
composer require affordablemobiles/open-telemetry-operations-php:^2.0
```

## Usage

`v2` is a drop-in replacement for `v1` (`SpanExporterFactory::create()` and `Exporter::getSpans()` retain identical signatures):

```php
use AffordableMobiles\OpenTelemetry\CloudTrace\SpanExporterFactory;
use OpenTelemetry\SDK\Common\Attribute\Attributes;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Resource\ResourceInfoFactory;
use OpenTelemetry\SDK\Sdk;
use OpenTelemetry\SDK\Trace\Sampler\AlwaysOnSampler;
use OpenTelemetry\SDK\Trace\Sampler\ParentBased;
use OpenTelemetry\SDK\Trace\SpanProcessor\SimpleSpanProcessor;
use OpenTelemetry\SDK\Trace\TracerProviderBuilder;

$resource = ResourceInfoFactory::defaultResource()->merge(
    ResourceInfo::create(Attributes::create([
        'gcp.project_id'  => 'my-gcp-project-id',
        'service.name'    => 'default',
        'service.version' => '20261203t120000',
    ])),
);

$tracerProvider = (new TracerProviderBuilder())
    ->addSpanProcessor(new SimpleSpanProcessor((new SpanExporterFactory())->create()))
    ->setResource($resource)
    ->setSampler(new ParentBased(new AlwaysOnSampler()))
    ->build();

Sdk::builder()
    ->setTracerProvider($tracerProvider)
    ->setAutoShutdown(true)
    ->buildAndRegisterGlobal();
```

## Configuration Environment Variables

| Variable | Default | Description |
|---|---|---|
| `OTEL_EXPORTER_CLOUD_TRACE_ENDPOINT` | `https://telemetry.googleapis.com/v1/traces` | OTLP/HTTP trace ingestion endpoint (can be overridden for regional endpoints). |
| `OTEL_EXPORTER_CLOUD_TRACE_TIMEOUT` | `10` | HTTP export timeout in seconds. |
| `GOOGLE_CLOUD_PROJECT` | *(auto-detected)* | Fallback project ID injected as `gcp.project_id` if omitted from `ResourceInfo`. |

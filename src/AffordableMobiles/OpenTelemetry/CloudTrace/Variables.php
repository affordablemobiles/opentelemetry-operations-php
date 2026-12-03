<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

interface Variables
{
    public const OTEL_EXPORTER_CLOUD_TRACE_TIMEOUT  = 'OTEL_EXPORTER_CLOUD_TRACE_TIMEOUT';
    public const OTEL_EXPORTER_CLOUD_TRACE_ENDPOINT = 'OTEL_EXPORTER_CLOUD_TRACE_ENDPOINT';
    public const OTEL_EXPORTER_OTLP_TRACES_ENDPOINT = 'OTEL_EXPORTER_OTLP_TRACES_ENDPOINT';
    public const DEFAULT_OTLP_ENDPOINT              = 'https://telemetry.googleapis.com/v1/traces';
    public const TRACE_APPEND_SCOPE                 = 'https://www.googleapis.com/auth/trace.append';
}

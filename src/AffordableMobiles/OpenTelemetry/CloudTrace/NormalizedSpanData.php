<?php

declare(strict_types=1);

namespace AffordableMobiles\OpenTelemetry\CloudTrace;

use OpenTelemetry\API\Trace\SpanContextInterface;
use OpenTelemetry\SDK\Common\Attribute\AttributesInterface;
use OpenTelemetry\SDK\Common\Instrumentation\InstrumentationScopeInterface;
use OpenTelemetry\SDK\Resource\ResourceInfo;
use OpenTelemetry\SDK\Trace\EventInterface;
use OpenTelemetry\SDK\Trace\LinkInterface;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\StatusDataInterface;

/**
 * Immutable decorator over SpanDataInterface supplying normalized OTel attributes, events, links, and ResourceInfo.
 */
final class NormalizedSpanData implements SpanDataInterface
{
    /**
     * @param null|list<EventInterface> $events
     * @param null|list<LinkInterface>  $links
     */
    public function __construct(
        private readonly SpanDataInterface $delegate,
        private readonly AttributesInterface $attributes,
        private readonly ResourceInfo $resource,
        private readonly ?array $events = null,
        private readonly ?array $links = null,
    ) {}

    public function getName(): string
    {
        return $this->delegate->getName();
    }

    public function getKind(): int
    {
        return $this->delegate->getKind();
    }

    public function getContext(): SpanContextInterface
    {
        return $this->delegate->getContext();
    }

    public function getParentContext(): SpanContextInterface
    {
        return $this->delegate->getParentContext();
    }

    public function getParentSpanId(): string
    {
        return $this->delegate->getParentSpanId();
    }

    public function getSpanId(): string
    {
        return $this->delegate->getSpanId();
    }

    public function getTraceId(): string
    {
        return $this->delegate->getTraceId();
    }

    public function hasEnded(): bool
    {
        return $this->delegate->hasEnded();
    }

    public function getStartEpochNanos(): int
    {
        return $this->delegate->getStartEpochNanos();
    }

    public function getEndEpochNanos(): int
    {
        return $this->delegate->getEndEpochNanos();
    }

    public function getInstrumentationScope(): InstrumentationScopeInterface
    {
        return $this->delegate->getInstrumentationScope();
    }

    public function getResource(): ResourceInfo
    {
        return $this->resource;
    }

    public function getAttributes(): AttributesInterface
    {
        return $this->attributes;
    }

    public function getLinks(): array
    {
        return $this->links ?? $this->delegate->getLinks();
    }

    public function getEvents(): array
    {
        return $this->events ?? $this->delegate->getEvents();
    }

    public function getStatus(): StatusDataInterface
    {
        return $this->delegate->getStatus();
    }

    public function getTotalDroppedEvents(): int
    {
        return $this->delegate->getTotalDroppedEvents();
    }

    public function getTotalDroppedLinks(): int
    {
        return $this->delegate->getTotalDroppedLinks();
    }
}

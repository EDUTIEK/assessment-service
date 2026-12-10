<?php

declare(strict_types=1);

namespace Edutiek\AssessmentService\System\Api;

use Edutiek\AssessmentService\System\ConstraintHandling\ProviderFactory;
use Edutiek\AssessmentService\System\EventHandling\ObserverFactory;

class Factory
{
    private array $instances = [];

    public function __construct(private readonly Dependencies $dependencies)
    {
    }

    /**
     * Get the API for client systems
     */
    public function forClients(): ForClients
    {
        return $this->instances[ForClients::class] ??= new ForClients($this->dependencies, $this->internal());
    }

    /**
     * Get the API for event handling
     */
    public function forEvents(): ForEvents
    {
        return $this->instances[ForEvents::class] ??= new ForEvents($this->internal());
    }

    /**
     * Get the API for constraint collection
     * @param ProviderFactory[] $provider_factories
     */
    public function constraintCollectors(array $provider_factories): ConstraintCollectors
    {
        return $this->instances[ConstraintCollectors::class] ??= new ConstraintCollectors($provider_factories);
    }

    /**
     * Get the API for event dispatching
     * @param ObserverFactory[] $observer_factories
     */
    public function eventDispatchers(array $observer_factories): EventDispatchers
    {
        return $this->instances[EventDispatchers::class] ??= new EventDispatchers($observer_factories);
    }

    /**
     * Get the API for peer services
     */
    public function forServices(): ForServices
    {
        return $this->instances[ForServices::class] ??= new ForServices($this->dependencies, $this->internal());
    }

    private function internal(): Internal
    {
        return $this->instances[Internal::class] ??= new Internal($this->dependencies);
    }
}

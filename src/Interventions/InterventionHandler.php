<?php

declare(strict_types=1);

namespace Strands\Interventions;

use Strands\Agent\Agent;
use Strands\Hooks\AfterModelCallEvent;
use Strands\Hooks\AfterToolCallEvent;
use Strands\Hooks\BeforeInvocationEvent;
use Strands\Hooks\BeforeModelCallEvent;
use Strands\Hooks\BeforeToolCallEvent;
use Strands\Models\Model;
use Strands\Plugins\InterventionPlugin;

abstract class InterventionHandler implements InterventionPlugin
{
    public function onError(): OnError
    {
        return OnError::Throw;
    }

    public function decorateModel(Model $model): Model
    {
        return $model;
    }

    final public function initialize(Agent $agent): void
    {
        (new InterventionRegistry([$this]))->register($agent);
    }

    public function observeAgent(Agent $agent): void
    {
    }

    public function beforeInvocation(BeforeInvocationEvent $event): Proceed|Deny|Guide|Transform
    {
        return new Proceed();
    }

    public function beforeToolCall(BeforeToolCallEvent $event): Proceed|Deny|Guide|Confirm|Transform
    {
        return new Proceed();
    }

    public function afterToolCall(AfterToolCallEvent $event): Proceed|Transform
    {
        return new Proceed();
    }

    public function beforeModelCall(BeforeModelCallEvent $event): Proceed|Deny|Guide|Transform
    {
        return new Proceed();
    }

    public function afterModelCall(AfterModelCallEvent $event): Proceed|Guide|Transform
    {
        return new Proceed();
    }
}

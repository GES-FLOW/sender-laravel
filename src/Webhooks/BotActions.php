<?php

namespace Gesflow\Sender\Webhooks;

use Gesflow\Sender\Data\BotActionCall;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use LogicException;

/**
 * The handlers of the bot actions, by action name, declared with
 * GesflowSender::botAction(). The webhook route answers the platform with
 * what the handler returns: the bot reads it to reply to the customer.
 */
final class BotActions
{
    /** @var array<string, callable|class-string> */
    private array $handlers = [];

    public function __construct(private Container $container) {}

    /**
     * @param  callable|class-string  $handler  A callable, or an invokable class resolved from the container, receiving the BotActionCall
     */
    public function register(string $name, callable|string $handler): void
    {
        if (! is_callable($handler) && ! class_exists($handler)) {
            throw new InvalidArgumentException("Le gestionnaire de l'action « {$name} » doit être une fonction ou une classe invocable.");
        }

        $this->handlers[$name] = $handler;
    }

    public function has(string $name): bool
    {
        return isset($this->handlers[$name]);
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->handlers);
    }

    /**
     * Runs the handler of the action and returns its answer.
     */
    public function handle(BotActionCall $call): mixed
    {
        $handler = $this->handlers[$call->action] ?? throw new LogicException("Aucun gestionnaire pour l'action « {$call->action} ».");

        if (is_string($handler) && ! is_callable($handler)) {
            $handler = $this->container->make($handler);

            if (! is_callable($handler)) {
                throw new LogicException("La classe de l'action « {$call->action} » doit avoir une méthode __invoke().");
            }
        }

        return $handler($call);
    }

    public function forget(?string $name = null): void
    {
        if ($name === null) {
            $this->handlers = [];
        } else {
            unset($this->handlers[$name]);
        }
    }
}

<?php

namespace PowerComponents\Turbine\Components\Rules;

use Closure;
use InvalidArgumentException;
use PowerComponents\Turbine\Contracts\Definition;

/**
 * @codeCoverageIgnore
 */
class BaseRule implements Definition
{
    /** @var array<string, mixed> */
    public array $rule = [];

    public string $forAction = '';

    public string $column = '';

    private bool $hasCondition = false;

    public function setCondition(string $condition, Closure $closure): static
    {
        if ($this->hasCondition === true) {
            throw new InvalidArgumentException('A rule must have only one condition.');
        }

        $this->hasCondition = true;

        $this->rule[$condition] = $closure;

        return $this;
    }

    public function setModifier(string $modifier, mixed $arguments): void
    {
        $this->rule[$modifier] = $arguments;
    }

    /** @param  array<string, mixed>  $argument */
    public function pushModifier(string $modifier, array $argument): void
    {
        if (isset($this->rule[$modifier]) && is_array($this->rule[$modifier])) {
            $this->rule[$modifier][] = $argument;

            return;
        }

        $this->setModifier($modifier, [$argument]);
    }

    public function when(Closure $closure): static
    {
        $this->setCondition('when', $closure);

        return $this;
    }

    public function unless(Closure $closure): static
    {
        $this->setCondition('unless', $closure);

        return $this;
    }
}

# Turbine

The framework-agnostic data engine behind the Turbine table component.

It runs **search, filters, sort, pagination, and row transformations** over Eloquent, Query Builder, Collections, or Scout, and returns a typed **JSON envelope**. There is no Blade and no JavaScript in the box — feed Inertia (React / Vue), Livewire, REST APIs, or plain AJAX with the exact same engine.

> **You describe the grid once in PHP. The engine does the rest. Your front-end just renders JSON.**

`📚` Learn more in our [Documentation](https://powercomponents.netlify.app/turbine/).

## Requirements & Install

- PHP 8.3+
- Laravel 12 / 13 (`illuminate/*` components)

```bash
composer require power-components/turbine
```

Then follow the [Quickstart](https://powercomponents.netlify.app/turbine/#quickstart).

## Credits

Originally extracted from versions **6.x** and **7.x** of [Livewire PowerGrid](https://github.com/Power-Components/livewire-powergrid). Special thanks to all contributors!

## License

MIT

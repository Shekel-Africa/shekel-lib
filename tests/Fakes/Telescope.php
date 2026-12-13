<?php

// Minimal stand-in for laravel/telescope (not a dependency), loaded only when the real one is absent.
namespace Laravel\Telescope;

if (!class_exists(Telescope::class, false)) {
    class Telescope
    {
        public static array $hiddenRequestHeaders = [];
        public static array $filterUsing = [];

        public static function hideRequestHeaders(array $headers)
        {
            static::$hiddenRequestHeaders = array_values(array_unique(array_merge(static::$hiddenRequestHeaders, $headers)));

            return new static();
        }

        public static function filter(\Closure $callback)
        {
            static::$filterUsing[] = $callback;

            return new static();
        }
    }

    class IncomingEntry
    {
        public function __construct(public array $content, public string $type = 'request')
        {
        }
    }
}

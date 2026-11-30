<?php

namespace PhalconInertia;

/**
 * @method static Prop defer(callable $callback, string $group = 'default', bool $rescue = false) Load the prop right after the page renders
 * @method Prop defer(string $group = 'default') Load this prop right after the page renders, e.g. Prop::scroll($page)->defer()
 * @method static Prop live(mixed $value, string|string[] $on, string|Channel|array $channel, int|null $throttle = null) Reload the prop when one of the events is broadcast
 * @method Prop live(string|string[] $on, string|Channel|array $channel, int|null $throttle = null) Reload this prop when one of the events is broadcast, e.g. Prop::defer($callback)->live('OrderShipped', 'orders')
 */
class Prop
{
    const APPEND = 'append';

    const PREPEND = 'prepend';

    const DEEP = 'deep';

    private $value;

    private $always = false;

    private $optional = false;

    private $group;

    private $merge;

    private $matchOn = [];

    private $rescue = false;

    private $once = false;

    private $onceKey;

    private $expiresAt;

    private $fresh = false;

    private $scroll;

    private $listeners = [];

    private $throttle;

    private function __construct($value)
    {
        $this->value = $value;
    }

    /**
     * @param  mixed  $value
     * @return Prop
     */
    public static function always($value)
    {
        $prop = new self($value);
        $prop->always = true;

        return $prop;
    }

    /**
     * @param  callable  $callback
     * @return Prop
     */
    public static function optional($callback)
    {
        $prop = new self($callback);
        $prop->optional = true;

        return $prop;
    }

    /**
     * @param  mixed  $value
     * @return Prop
     */
    public static function value($value)
    {
        return new self($value);
    }

    /**
     * defer() and live() are both factories, Prop::defer($callback, $group, $rescue), and modifiers,
     * $prop->defer($group). PHP can't declare a static and an instance method with one name.
     *
     * @param  string  $name
     * @param  array  $arguments
     * @return Prop
     */
    public static function __callStatic($name, $arguments)
    {
        if ($name !== 'defer' && $name !== 'live') {
            throw new \BadMethodCallException('Call to undefined method '.__CLASS__.'::'.$name.'()');
        }

        $prop = new self(isset($arguments[0]) ? $arguments[0] : null);
        if ($name === 'live') {
            return $prop->__call('live', array_slice($arguments, 1));
        }

        $prop->rescue = isset($arguments[2]) && $arguments[2];

        return $prop->__call('defer', array_slice($arguments, 1, 1));
    }

    /**
     * @param  string  $name
     * @param  array  $arguments
     * @return $this
     */
    public function __call($name, $arguments)
    {
        if ($name === 'live') {
            return call_user_func_array([$this, 'listen'], $arguments);
        }

        if ($name !== 'defer') {
            throw new \BadMethodCallException('Call to undefined method '.__CLASS__.'::'.$name.'()');
        }

        $this->group = isset($arguments[0]) ? (string) $arguments[0] : 'default';

        return $this;
    }

    /**
     * Each call pairs its events with its own channels, so live() can be chained for different channels.
     *
     * @param  string|string[]  $on  Event names as the broadcaster sends them
     * @param  string|Channel|array  $channel
     * @param  int|null  $throttle  Milliseconds between reloads, the client defaults to 1000
     * @return $this
     */
    private function listen($on = null, $channel = null, $throttle = null)
    {
        $events = array_values(array_map('strval', (array) $on));
        $channels = is_array($channel) ? $channel : ($channel === null ? [] : [$channel]);
        if (! $events || ! $channels) {
            throw new Exception('A live prop needs at least one event and one channel.');
        }

        foreach ($channels as $item) {
            $item = $item instanceof Channel ? $item->toArray() : ['name' => (string) $item, 'type' => 'public'];
            $key = $item['type'].':'.$item['name'];
            $known = isset($this->listeners[$key]) ? $this->listeners[$key]['events'] : [];
            $this->listeners[$key] = ['channel' => $item, 'events' => array_values(array_unique(array_merge($known, $events)))];
        }

        if ($throttle !== null) {
            $this->throttle = (int) $throttle;
        }

        return $this;
    }

    /**
     * @param  mixed  $value  Phalcon paginator page, or data with the items under $wrapper
     * @param  string  $wrapper
     * @param  array|ProvidesScrollMetadata|callable|null  $metadata  currentPage, previousPage and nextPage, required
     *                                                                without a paginator. A callable gets the value.
     * @return Prop
     */
    public static function scroll($value, $wrapper = 'data', $metadata = null)
    {
        $prop = new self($value);
        $prop->scroll = ['wrapper' => (string) $wrapper, 'metadata' => $metadata];

        return $prop;
    }

    /**
     * @param  mixed  $value
     * @return Prop
     */
    public static function merge($value)
    {
        $prop = new self($value);

        return $prop->append();
    }

    /**
     * @param  mixed  $value
     * @return Prop
     */
    public static function deepMerge($value)
    {
        $prop = new self($value);

        return $prop->deep();
    }

    /**
     * @return $this
     */
    public function append()
    {
        $this->merge = self::APPEND;

        return $this;
    }

    /**
     * @return $this
     */
    public function prepend()
    {
        $this->merge = self::PREPEND;

        return $this;
    }

    /**
     * @return $this
     */
    public function deep()
    {
        $this->merge = self::DEEP;

        return $this;
    }

    /**
     * Merge items that share this field instead of appending duplicates.
     *
     * @param  string  $field
     * @return $this
     */
    public function matchOn($field)
    {
        $this->matchOn[] = (string) $field;

        return $this;
    }

    /**
     * @param  bool  $once
     * @return $this
     */
    public function once($once = true)
    {
        $this->once = (bool) $once;

        return $this;
    }

    /**
     * Share the once cache between props that use the same key.
     *
     * @param  string  $key
     * @return $this
     */
    public function key($key)
    {
        $this->once = true;
        $this->onceKey = (string) $key;

        return $this;
    }

    /**
     * Expire the once prop at a time, after an interval, or after a number of seconds.
     *
     * @param  \DateTimeInterface|\DateInterval|int  $time
     * @return $this
     */
    public function until($time)
    {
        $this->once = true;
        if ($time instanceof \DateInterval) {
            $now = new \DateTime;
            $time = $now->add($time);
        }
        $this->expiresAt = ($time instanceof \DateTimeInterface ? $time->getTimestamp() : time() + (int) $time) * 1000;

        return $this;
    }

    /**
     * Resolve a once prop again even when the client already has it.
     *
     * @param  bool  $fresh
     * @return $this
     */
    public function fresh($fresh = true)
    {
        $this->fresh = (bool) $fresh;

        return $this;
    }

    /**
     * @return mixed
     */
    public function get()
    {
        return $this->value;
    }

    /**
     * @return bool
     */
    public function isAlways()
    {
        return $this->always;
    }

    /**
     * @return bool
     */
    public function isOptional()
    {
        return $this->optional;
    }

    /**
     * @return string|null
     */
    public function group()
    {
        return $this->group;
    }

    /**
     * @return string|null One of APPEND, PREPEND or DEEP
     */
    public function mergeMode()
    {
        return $this->merge;
    }

    /**
     * @return string[]
     */
    public function matchFields()
    {
        return $this->matchOn;
    }

    /**
     * @return bool
     */
    public function shouldRescue()
    {
        return $this->rescue;
    }

    /**
     * @return bool
     */
    public function isOnce()
    {
        return $this->once;
    }

    /**
     * @param  string  $default
     * @return string
     */
    public function onceKey($default)
    {
        return $this->onceKey !== null ? $this->onceKey : (string) $default;
    }

    /**
     * @return int|null Milliseconds since the epoch
     */
    public function expiresAt()
    {
        return $this->expiresAt;
    }

    /**
     * @return bool
     */
    public function isFresh()
    {
        return $this->fresh;
    }

    /**
     * @return array|null The liveProps entry, null when the prop isn't live
     */
    public function liveOptions()
    {
        if (! $this->listeners) {
            return null;
        }

        $options = ['listeners' => array_values($this->listeners)];

        return $this->throttle === null ? $options : $options + ['throttle' => $this->throttle];
    }

    /**
     * @return array|null
     */
    public function scrollOptions()
    {
        return $this->scroll;
    }
}

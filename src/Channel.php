<?php

namespace PhalconInertia;

/**
 * A broadcast channel for live props. A plain string passed to live() is a public channel.
 * A constructor rather than Channel::private() because PHP 5.6 can't name a method "private".
 */
class Channel
{
    private $name;

    private $type;

    /**
     * @param  string  $name  Without a broadcaster prefix like "private-", the client transport adds it
     * @param  string  $type  public, private, presence or encrypted-private
     */
    public function __construct($name, $type = 'public')
    {
        $this->name = (string) $name;
        $this->type = (string) $type;
    }

    /**
     * @return array{name: string, type: string}
     */
    public function toArray()
    {
        return ['name' => $this->name, 'type' => $this->type];
    }
}

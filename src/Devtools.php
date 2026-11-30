<?php

namespace PhalconInertia;

use Phalcon\Di\Injectable;
use Phalcon\Http\ResponseInterface;
use Phalcon\Mvc\RouterInterface;

/**
 * Records requests for the Inertia DevTools extension, following
 * https://inertiajs.com/docs/v3/advanced/devtools-protocol. Entries live in the session,
 * so a browser can only read its own.
 */
class Devtools extends Injectable
{
    const SESSION_KEY = '_inertia_devtools';

    const PATH = '/_inertia/devtools/entries/';

    const TABS = 5;

    const SENSITIVE = '/password|secret|token|authorization|cookie|api[-_]?key/i';

    private $limit;

    /**
     * @param  int  $limit  Entries kept per browser tab
     */
    public function __construct($limit = 20)
    {
        $this->limit = max(1, (int) $limit);
    }

    /**
     * Add GET /_inertia/devtools/entries/{id}, the endpoint the extension reads entries from.
     *
     * @param  RouterInterface  $router
     * @return void
     */
    public static function route($router)
    {
        $router->addGet(self::PATH.'{id}', ['namespace' => __NAMESPACE__, 'controller' => 'devtools', 'action' => 'entry']);
    }

    /**
     * Stamp the devtools headers on the response and store its entry. Recording never fails the response.
     *
     * @param  ResponseInterface  $response
     * @param  array|null  $page  The page object, when an Inertia page was rendered
     * @param  array  $input  The request body
     * @return void
     */
    public function record($response, $page, array $input)
    {
        if (strpos((string) $this->request->getURI(), self::PATH) !== false) {
            return;
        }

        try {
            $this->stamp($response, $page === null ? null : json_decode(json_encode($page), true), $input);
        } catch (\Exception $e) {
        } catch (\Throwable $e) {
        }
    }

    /**
     * @param  string  $id
     * @return string|null The entry as JSON
     */
    public function entry($id)
    {
        foreach ($this->session->get(self::SESSION_KEY, []) as $entries) {
            if (isset($entries[$id])) {
                return $entries[$id];
            }
        }

        return null;
    }

    private function stamp($response, $page, array $input)
    {
        $request = $this->request;
        $id = bin2hex(function_exists('random_bytes') ? random_bytes(16) : openssl_random_pseudo_bytes(16));
        $isInertia = (bool) $request->getHeader('X-Inertia');
        $batch = $isInertia ? self::header($request, 'X-Inertia-Devtools-Parent') : null;
        $basePath = rtrim((string) parse_url((string) $this->url->getBaseUri(), PHP_URL_PATH), '/');
        $status = (int) $response->getStatusCode() ?: 200;

        $response->setHeader('X-Inertia-Devtools-Id', $id);
        // A prefetch hands back its own id so it doesn't move the batch root of the visits around it
        $response->setHeader('X-Inertia-Devtools-Parent-Out', $batch === null || $request->getHeader('Purpose') === 'prefetch' ? $id : $batch);
        if ($basePath !== '') {
            $response->setHeader('X-Inertia-Devtools-Base-Path', $basePath);
        }

        $content = (string) $response->getContent();
        $end = strrpos($content, '</body>');
        if (! $isInertia && $page !== null && $status === 200 && $end !== false) {
            $attribute = $basePath === '' ? '' : ' data-inertia-devtools-base-path="'.htmlspecialchars($basePath, ENT_QUOTES).'"';
            $response->setContent(substr_replace($content, '<script data-inertia-devtools-id'.$attribute.' type="application/json">'.json_encode($id).'</script>', $end, 0));
        }

        $props = self::props($page);
        if ($page !== null) {
            $page['props'] = (object) self::redact($page['props']);
        }

        $utime = microtime(true);
        $started = isset($_SERVER['REQUEST_TIME_FLOAT']) ? (float) $_SERVER['REQUEST_TIME_FLOAT'] : null;
        $headers = $response->getHeaders();
        $location = $headers->get('Location') ?: ($headers->get('X-Inertia-Location') ?: $headers->get('X-Inertia-Redirect'));

        $entry = [
            '__meta' => [
                'id' => $id,
                'tabUuid' => self::header($request, 'X-Inertia-Devtools-Tab'),
                'batchId' => $batch,
                'visitId' => self::header($request, 'X-Inertia-Devtools-Visit'),
                'timestamp' => gmdate('Y-m-d\TH:i:s', (int) $utime).sprintf('.%03dZ', ($utime - floor($utime)) * 1000),
                'utime' => $utime,
                'method' => $request->getMethod(),
                'url' => $request->getScheme().'://'.$request->getHttpHost().$request->getURI(),
                'component' => $page === null ? null : $page['component'],
                'requestType' => self::type($request, $isInertia, $page !== null),
                'status' => $status,
                'redirectLocation' => $location ? (string) $location : null,
                'serverTimingMs' => $started === null ? null : round(($utime - $started) * 1000, 2),
            ],
            'http' => [
                'requestHeaders' => (object) self::redact($request->getHeaders()),
                'responseHeaders' => (object) self::redact(array_filter($headers->toArray(), 'is_string')),
                'requestBody' => $input ? ['status' => 'present', 'value' => self::redact($input)] : ['status' => 'empty'],
                'responseBody' => $page !== null ? ['status' => 'present', 'value' => $page] : ['status' => 'omitted', 'reason' => 'non-inertia-response'],
            ],
            'props' => (object) $props,
            'propValues' => $page === null ? (object) [] : $page['props'],
            'route' => $this->matchedRoute(),
            'renderSource' => null,
            'componentPath' => null,
        ];

        $this->store($id, (string) $entry['__meta']['tabUuid'], json_encode($entry));
    }

    /**
     * Keep the newest entries of the newest tabs, so a busy tab can't push out another's history.
     */
    private function store($id, $tab, $json)
    {
        if ($json === false) {
            return;
        }

        $session = $this->session;
        $tabs = $session->get(self::SESSION_KEY, []);
        $entries = isset($tabs[$tab]) ? $tabs[$tab] : [];
        unset($tabs[$tab]);
        $entries[$id] = $json;
        $tabs[$tab] = array_slice($entries, -$this->limit, null, true);
        $session->set(self::SESSION_KEY, array_slice($tabs, -self::TABS, null, true));
    }

    private function matchedRoute()
    {
        $route = $this->router->getMatchedRoute();
        $dispatcher = $this->dispatcher;

        return [
            'uri' => $route ? (string) $route->getPattern() : '',
            'name' => $route && $route->getName() ? (string) $route->getName() : null,
            'action' => $dispatcher->getControllerName() ? $dispatcher->getHandlerClass().'::'.$dispatcher->getActionName() : null,
        ];
    }

    /**
     * Prop metadata read back from the page object, keyed by prop path.
     */
    private static function props($page)
    {
        if ($page === null) {
            return [];
        }

        $props = array_fill_keys(array_keys($page['props']), []);
        $lists = ['mergeProps' => 'append', 'prependProps' => 'prepend', 'deepMergeProps' => 'append'];
        $scroll = isset($page['scrollProps']) ? $page['scrollProps'] : [];

        foreach (isset($page['deferredProps']) ? $page['deferredProps'] : [] as $group => $paths) {
            foreach ($paths as $path) {
                $props[$path] = ['inertiaType' => 'defer', 'deferGroup' => (string) $group];
            }
        }

        foreach ($scroll as $path => $metadata) {
            $props[$path] = ['inertiaType' => 'scroll', 'reset' => ! empty($metadata['reset'])] + (isset($props[$path]) ? $props[$path] : []);
        }

        foreach ($lists as $list => $direction) {
            foreach (isset($page[$list]) ? $page[$list] : [] as $path) {
                // Scroll props merge their wrapper, e.g. feed.data, which belongs to the feed entry
                $parent = substr($path, 0, (int) strrpos($path, '.'));
                if (isset($scroll[$parent])) {
                    continue;
                }

                $props[$path] = (isset($props[$path]) ? $props[$path] : []) + ['inertiaType' => 'merge', 'mergeDirection' => $direction, 'deepMerge' => $list === 'deepMergeProps'];
            }
        }

        foreach (isset($page['onceProps']) ? $page['onceProps'] : [] as $once) {
            $props[$once['prop']] = (isset($props[$once['prop']]) ? $props[$once['prop']] : []) + ['inertiaType' => 'once', 'once' => true];
        }

        foreach (isset($page['liveProps']) ? array_keys($page['liveProps']) : [] as $path) {
            $props[$path] = ['live' => true] + (isset($props[$path]) ? $props[$path] : []);
        }

        foreach (isset($page['rescuedProps']) ? $page['rescuedProps'] : [] as $path) {
            $props[$path] = ['rescued' => true] + (isset($props[$path]) ? $props[$path] : []);
        }

        foreach (isset($page['sharedProps']) ? $page['sharedProps'] : [] as $key) {
            if (isset($props[$key])) {
                $props[$key]['shared'] = true;
            }
        }

        return array_map(function ($meta) {
            return (object) $meta;
        }, $props);
    }

    private static function type($request, $isInertia, $rendered)
    {
        if ($request->getHeader('Precognition')) {
            return 'precognition';
        }

        if (! $isInertia) {
            return $rendered ? 'initial' : 'http';
        }

        foreach (['X-Inertia-Devtools-Deferred' => 'deferred', 'X-Inertia-Devtools-Poll' => 'poll', 'X-Inertia-Partial-Component' => 'partial'] as $header => $type) {
            if ($request->getHeader($header)) {
                return $type;
            }
        }

        return $request->getHeader('Purpose') === 'prefetch' ? 'prefetch' : 'navigate';
    }

    private static function redact(array $values)
    {
        foreach ($values as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE, $key)) {
                $values[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $values[$key] = self::redact($value);
            }
        }

        return $values;
    }

    private static function header($request, $name)
    {
        $value = (string) $request->getHeader($name);

        return $value === '' ? null : $value;
    }
}

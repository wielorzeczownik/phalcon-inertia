<?php

namespace PhalconInertia\Tests;

use Phalcon\Mvc\Application;
use PhalconInertia\Devtools;
use PhalconInertia\Inertia;
use PhalconInertia\Tests\Fixtures\ArraySession;

class DevtoolsTest extends TestCase
{
    private $session;

    public function test_initial_page_gets_an_id_header_a_discovery_script_and_an_entry()
    {
        $response = $this->handle('/users/index', []);
        $id = $response->getHeaders()->get('X-Inertia-Devtools-Id');
        $entry = $this->entry($id);

        $this->assertSame(32, strlen($id));
        $this->assertSame($id, $response->getHeaders()->get('X-Inertia-Devtools-Parent-Out'));
        $this->assertHasText('<script data-inertia-devtools-id type="application/json">"'.$id.'"</script></body>', $response->getContent());
        $this->assertSame('initial', $entry['__meta']['requestType']);
        $this->assertSame('Users/Index', $entry['__meta']['component']);
        $this->assertSame(200, $entry['__meta']['status']);
        $this->assertNull($entry['__meta']['tabUuid']);
        $this->assertNull($entry['__meta']['batchId']);
        $this->assertSame('PhalconInertia\\Tests\\Fixtures\\UsersController::index', $entry['route']['action']);
        $this->assertSame([['id' => 1]], $entry['propValues']['users']);
        $this->assertSame('present', $entry['http']['responseBody']['status']);
    }

    public function test_inertia_requests_join_the_batch_and_carry_the_correlation_headers()
    {
        $response = $this->handle('/users/index', self::inertiaServer([
            'HTTP_X_INERTIA_PARTIAL_COMPONENT' => 'Users/Index',
            'HTTP_X_INERTIA_PARTIAL_DATA' => 'users',
            'HTTP_X_INERTIA_DEVTOOLS_TAB' => 'tab-1',
            'HTTP_X_INERTIA_DEVTOOLS_VISIT' => 'visit-1',
            'HTTP_X_INERTIA_DEVTOOLS_PARENT' => 'root',
            'HTTP_X_XSRF_TOKEN' => 'secret',
        ]));
        $entry = $this->entry($response->getHeaders()->get('X-Inertia-Devtools-Id'));

        $this->assertSame('root', $response->getHeaders()->get('X-Inertia-Devtools-Parent-Out'));
        $this->assertLacksText('data-inertia-devtools-id', $response->getContent());
        $this->assertSame(['tab-1', 'root', 'visit-1', 'partial'], [
            $entry['__meta']['tabUuid'], $entry['__meta']['batchId'], $entry['__meta']['visitId'], $entry['__meta']['requestType'],
        ]);
        $this->assertSame('[REDACTED]', $entry['http']['requestHeaders']['X-Xsrf-Token']);
    }

    public function test_prefetch_returns_its_own_id_as_the_parent()
    {
        $response = $this->handle('/users/index', self::inertiaServer(['HTTP_PURPOSE' => 'prefetch', 'HTTP_X_INERTIA_DEVTOOLS_PARENT' => 'root']));
        $id = $response->getHeaders()->get('X-Inertia-Devtools-Id');

        $this->assertSame($id, $response->getHeaders()->get('X-Inertia-Devtools-Parent-Out'));
        $this->assertSame('prefetch', $this->entry($id)['__meta']['requestType']);
    }

    public function test_redirects_are_recorded_without_a_page()
    {
        $response = $this->handle('/users/update', self::inertiaServer(['REQUEST_METHOD' => 'PUT']));
        $entry = $this->entry($response->getHeaders()->get('X-Inertia-Devtools-Id'));

        $this->assertSame(303, $entry['__meta']['status']);
        $this->assertNull($entry['__meta']['component']);
        $this->assertSame('navigate', $entry['__meta']['requestType']);
        $this->assertHasText('users/index', $entry['__meta']['redirectLocation']);
        $this->assertSame(['status' => 'omitted', 'reason' => 'non-inertia-response'], $entry['http']['responseBody']);
    }

    public function test_unknown_entries_are_not_found_and_each_tab_keeps_its_newest_entries()
    {
        $ids = [];
        foreach (range(1, 3) as $visit) {
            $ids[] = $this->handle('/users/index', self::inertiaServer(['HTTP_X_INERTIA_DEVTOOLS_TAB' => 'busy']), 2)
                ->getHeaders()->get('X-Inertia-Devtools-Id');
        }

        $this->assertSame(404, (int) $this->handle(Devtools::PATH.'nope', [])->getStatusCode());
        $this->assertSame(404, (int) $this->handle(Devtools::PATH.$ids[0], [])->getStatusCode());
        $this->assertSame($ids[2], $this->entry($ids[2])['__meta']['id']);
    }

    public function test_props_are_classified_from_the_page()
    {
        $inertia = $this->inertia()->devtools();
        $inertia->share('auth', ['user' => 'Ada', 'api_key' => 'k']);
        $response = $inertia->render('Dashboard', [
            'stats' => Inertia::defer(function () {
                return 1;
            }, 'aside'),
            'posts' => Inertia::merge([1])->prepend(),
            'plans' => Inertia::once(function () {
                return [];
            }),
            'feed' => Inertia::scroll(['data' => [1]], 'data', ['currentPage' => 1]),
        ]);
        $inertia->beforeSendResponse(null, null, $response);

        $devtools = new Devtools;
        $devtools->setDI($inertia->getDI());
        $entry = json_decode($devtools->entry($response->getHeaders()->get('X-Inertia-Devtools-Id')), true);

        $this->assertSame(['inertiaType' => 'defer', 'deferGroup' => 'aside'], $entry['props']['stats']);
        $this->assertSame(['inertiaType' => 'merge', 'mergeDirection' => 'prepend', 'deepMerge' => false], $entry['props']['posts']);
        $this->assertSame(['inertiaType' => 'once', 'once' => true], $entry['props']['plans']);
        $this->assertSame(['inertiaType' => 'scroll', 'reset' => false], $entry['props']['feed']);
        $this->assertSame(['shared' => true], $entry['props']['auth']);
        $this->assertArrayNotHasKey('feed.data', $entry['props']);
        $this->assertSame('[REDACTED]', $entry['propValues']['auth']['api_key']);
    }

    public function test_recording_is_off_by_default()
    {
        $response = $this->handle('/users/index', [], null);

        $this->assertEmpty($response->getHeaders()->get('X-Inertia-Devtools-Id'));
        $this->assertLacksText('data-inertia-devtools-id', $response->getContent());
    }

    private function entry($id)
    {
        $response = $this->handle(Devtools::PATH.$id, []);
        $this->assertSame(200, (int) $response->getStatusCode() ?: 200);
        $this->assertEmpty($response->getHeaders()->get('X-Inertia-Devtools-Id'));

        return json_decode($response->getContent(), true);
    }

    private function handle($uri, array $server, $limit = 20)
    {
        $di = $this->di(array_merge($server, ['REQUEST_URI' => $uri]));
        $this->session = $this->session ?: new ArraySession;
        $di->setShared('session', $this->session);
        $di->setShared('inertia', function () use ($limit) {
            $inertia = new Inertia(__DIR__.'/Fixtures/app.php', 'v1');

            return $limit === null ? $inertia : $inertia->devtools($limit);
        });
        $di->getShared('dispatcher')->setDefaultNamespace('PhalconInertia\Tests\Fixtures');
        Devtools::route($di->getShared('router'));

        $events = $di->getShared('eventsManager');
        $events->attach('application:beforeSendResponse', $di->getShared('inertia'));
        $di->getShared('dispatcher')->setEventsManager($events);

        $application = new Application($di);
        $application->useImplicitView(false);
        $application->setEventsManager($events);

        return $application->handle($uri);
    }
}

<?php

namespace PhalconInertia\Tests;

use Phalcon\Paginator\Adapter\NativeArray;
use PhalconInertia\Channel;
use PhalconInertia\Exception;
use PhalconInertia\Page;
use PhalconInertia\Prop;
use PhalconInertia\Tests\Fixtures\ScrollMetadata;
use PhalconInertia\Tests\Fixtures\UserResource;

class PageTest extends TestCase
{
    public function test_empty_props_encode_as_an_object()
    {
        $this->assertSame('{}', json_encode($this->build([])['props']));
    }

    public function test_closures_resolve_recursively()
    {
        $page = $this->build(['user' => function () {
            return ['name' => function () {
                return 'Ada';
            }];
        }]);

        $this->assertSame('{"user":{"name":"Ada"}}', json_encode($page['props']));
    }

    public function test_optional_and_deferred_props_are_skipped_on_first_load_without_being_called()
    {
        $calls = 0;
        $expensive = function () use (&$calls) {
            $calls++;

            return 1;
        };

        $page = $this->build([
            'plain' => 1,
            'optional' => Prop::optional($expensive),
            'stats' => Prop::defer($expensive),
            'sidebar' => Prop::defer($expensive, 'aside'),
        ]);

        $this->assertSame(0, $calls);
        $this->assertSame(['plain'], array_keys((array) $page['props']));
        $this->assertSame(['default' => ['stats'], 'aside' => ['sidebar']], $page['deferredProps']);
    }

    public function test_partial_reload_returns_requested_and_always_props_only()
    {
        $calls = 0;
        $page = $this->build([
            'a' => 1,
            'b' => function () use (&$calls) {
                $calls++;

                return 2;
            },
            'c' => Prop::always(3),
            'o' => Prop::optional(function () {
                return 4;
            }),
            'd' => Prop::defer(function () {
                return 5;
            }),
        ], $this->partial(['X-Inertia-Partial-Data' => 'a, o,d']));

        $this->assertSame(['a' => 1, 'c' => 3, 'o' => 4, 'd' => 5], (array) $page['props']);
        $this->assertSame(0, $calls);
        $this->assertArrayNotHasKey('deferredProps', $page);
    }

    public function test_partial_except_removes_keys_even_when_requested()
    {
        $page = $this->build(
            ['a' => 1, 'b' => 2, 'c' => Prop::always(3)],
            $this->partial(['X-Inertia-Partial-Data' => 'a,b,c', 'X-Inertia-Partial-Except' => 'b,c'])
        );

        $this->assertSame(['a' => 1, 'c' => 3], (array) $page['props']);
    }

    public function test_partial_headers_for_another_component_are_ignored()
    {
        $page = $this->build(
            ['a' => 1, 'b' => 2, 'o' => Prop::optional(function () {
                return 3;
            })],
            ['X-Inertia-Partial-Component' => 'Other', 'X-Inertia-Partial-Data' => 'a']
        );

        $this->assertSame(['a' => 1, 'b' => 2], (array) $page['props']);
    }

    public function test_merge_metadata_lists_included_props_and_skips_reset_ones()
    {
        $page = $this->build([
            'posts' => Prop::merge([1]),
            'feed' => Prop::merge([1])->prepend(),
            'settings' => Prop::deepMerge(['a' => 1]),
            'users' => Prop::merge([])->matchOn('id'),
            'reset' => Prop::merge([9]),
            'plain' => [1],
        ], ['X-Inertia-Reset' => 'reset']);

        $this->assertSame(['posts', 'users'], $page['mergeProps']);
        $this->assertSame(['feed'], $page['prependProps']);
        $this->assertSame(['settings'], $page['deepMergeProps']);
        $this->assertSame(['users.id'], $page['matchPropsOn']);
        $this->assertSame([9], $page['props']->reset);
    }

    public function test_props_left_out_of_the_first_visit_still_list_merge_and_once_metadata()
    {
        $props = [
            'comments' => Prop::defer(function () {
                return [1];
            })->append(),
            'plans' => Prop::optional(function () {
                return 1;
            })->once(),
        ];

        $first = $this->build($props);
        $partial = $this->build($props, $this->partial(['X-Inertia-Partial-Data' => 'comments']));

        $this->assertSame([], array_keys((array) $first['props']));
        $this->assertSame(['comments'], $first['mergeProps']);
        $this->assertSame('plans', $first['onceProps']->plans['prop']);
        $this->assertSame(['comments'], $partial['mergeProps']);
        $this->assertArrayNotHasKey('onceProps', $partial);
    }

    public function test_scroll_props_can_be_deferred()
    {
        $calls = 0;
        $prop = Prop::scroll(function () use (&$calls) {
            $calls++;

            return ['items' => [1]];
        }, 'items', ['currentPage' => 1])->defer('feed');

        $first = $this->build(['posts' => $prop]);
        $this->assertSame(0, $calls);
        $partial = $this->build(['posts' => $prop], $this->partial(['X-Inertia-Partial-Data' => 'posts']));

        $this->assertSame(1, $calls);
        $this->assertSame(['feed' => ['posts']], $first['deferredProps']);
        $this->assertSame(['posts.items'], $first['mergeProps']);
        $this->assertArrayNotHasKey('scrollProps', $first);
        $this->assertSame('{"posts":{"items":[1]}}', json_encode($partial['props']));
        $this->assertSame(1, $partial['scrollProps']->posts['currentPage']);
    }

    public function test_prop_defer_is_a_factory_and_a_modifier()
    {
        $factory = Prop::defer('strtoupper', 'aside', true);
        $modifier = Prop::merge([])->defer();

        $this->assertSame('aside', $factory->group());
        $this->assertTrue($factory->shouldRescue());
        $this->assertSame('default', $modifier->group());
        $this->assertSame(Prop::APPEND, $modifier->mergeMode());
        $this->expectException('BadMethodCallException');
        Prop::nope();
    }

    public function test_nested_deferred_props_wait_for_their_own_partial_reload()
    {
        $calls = 0;
        $props = ['user' => [
            'name' => 'Ada',
            'permissions' => Prop::defer(function () use (&$calls) {
                $calls++;

                return ['edit'];
            }),
        ]];

        $first = $this->build($props);
        $partial = $this->build($props, $this->partial(['X-Inertia-Partial-Data' => 'user.permissions']));

        $this->assertSame('{"user":{"name":"Ada"}}', json_encode($first['props']));
        $this->assertSame(['default' => ['user.permissions']], $first['deferredProps']);
        $this->assertSame('{"user":{"permissions":["edit"]}}', json_encode($partial['props']));
        $this->assertSame(1, $calls);
    }

    public function test_partial_paths_select_and_drop_nested_keys()
    {
        $props = [
            'user' => ['name' => 'Ada', 'email' => 'ada@example.com'],
            'team' => function () {
                return ['name' => 'Core', 'size' => 3];
            },
        ];

        $only = $this->build($props, $this->partial(['X-Inertia-Partial-Data' => 'user.name,team.name']));
        $except = $this->build($props, $this->partial(['X-Inertia-Partial-Except' => 'user.email,team']));

        $this->assertSame('{"user":{"name":"Ada"},"team":{"name":"Core","size":3}}', json_encode($only['props']));
        $this->assertSame('{"user":{"name":"Ada"}}', json_encode($except['props']));
    }

    public function test_dot_keys_unpack_into_nested_props()
    {
        $page = $this->build([
            'user' => function () {
                return ['name' => 'Ada'];
            },
            'user.permissions' => Prop::defer(function () {
                return ['edit'];
            }),
            'meta.title' => 'Users',
        ]);

        $this->assertSame('{"user":{"name":"Ada"},"meta":{"title":"Users"}}', json_encode($page['props']));
        $this->assertSame(['default' => ['user.permissions']], $page['deferredProps']);
    }

    public function test_nested_props_report_metadata_by_path()
    {
        $page = $this->build(['feed' => [
            'posts' => Prop::merge([1])->matchOn('id'),
            'plans' => Prop::value(1)->once(),
        ]]);
        $partial = $this->build(['feed' => [
            'posts' => Prop::merge([1]),
            'plans' => Prop::value(1)->once(),
        ]], $this->partial(['X-Inertia-Partial-Data' => 'feed.plans']));

        $this->assertSame(['feed.posts'], $page['mergeProps']);
        $this->assertSame(['feed.posts.id'], $page['matchPropsOn']);
        $this->assertSame('feed.plans', $page['onceProps']->{'feed.plans'}['prop']);
        $this->assertArrayNotHasKey('mergeProps', $partial);
        $this->assertSame(['feed.plans'], array_keys((array) $partial['onceProps']));
    }

    public function test_objects_provide_their_own_prop_value()
    {
        $page = $this->build([
            'team' => ['lead' => new UserResource('Ada'), 'size' => 3],
            'owner' => Prop::defer(function () {
                return new UserResource('Grace');
            }),
        ], $this->partial(['X-Inertia-Partial-Data' => 'team,owner']));

        $this->assertSame(['name' => 'Ada', 'path' => 'team.lead', 'siblings' => ['lead', 'size']], $page['props']->team['lead']);
        $this->assertSame('Grace', $page['props']->owner['name']);
    }

    public function test_history_flags_are_present_only_when_true()
    {
        $default = $this->build([]);
        $flagged = $this->build([], [], ['encryptHistory' => true, 'clearHistory' => true, 'preserveFragment' => true]);

        $this->assertArrayNotHasKey('encryptHistory', $default);
        $this->assertArrayNotHasKey('clearHistory', $default);
        $this->assertArrayNotHasKey('preserveFragment', $default);
        $this->assertTrue($flagged['encryptHistory']);
        $this->assertTrue($flagged['clearHistory']);
        $this->assertTrue($flagged['preserveFragment']);
    }

    public function test_big_integers_are_wrapped_only_when_preserved()
    {
        $big = PHP_INT_SIZE === 8 ? (int) '9007199254740993' : PHP_INT_MAX;
        $props = ['id' => $big, 'nested' => (object) ['ids' => [-$big, 1]], 'date' => new \DateTime('2026-01-01', new \DateTimeZone('UTC'))];

        $plain = $this->build($props, [], ['flash' => ['id' => $big]]);
        $preserved = $this->build($props, [], ['flash' => ['id' => $big], 'preserveBigIntegers' => true]);
        $json = json_encode($preserved);

        $this->assertArrayNotHasKey('preserveBigIntegers', $plain);
        $this->assertSame($big, $plain['props']->id);
        $this->assertTrue($preserved['preserveBigIntegers']);
        if (PHP_INT_SIZE === 8) {
            $this->assertHasText('"id":{"$bigint":"9007199254740993"}', $json);
            $this->assertHasText('"ids":[{"$bigint":"-9007199254740993"},1]', $json);
            $this->assertHasText('"flash":{"id":{"$bigint":"9007199254740993"}}', $json);
        }
        $this->assertHasText('"date":{"date":"2026-01-01', $json);
    }

    public function test_shared_props_and_flash_are_present_only_when_set()
    {
        $empty = $this->build([], [], ['sharedProps' => [], 'flash' => []]);
        $set = $this->build([], [], ['sharedProps' => ['auth'], 'flash' => ['status' => 'saved']]);

        $this->assertArrayNotHasKey('sharedProps', $empty);
        $this->assertArrayNotHasKey('flash', $empty);
        $this->assertSame(['auth'], $set['sharedProps']);
        $this->assertSame('{"status":"saved"}', json_encode($set['flash']));
    }

    public function test_rescued_deferred_props_are_left_out_and_listed()
    {
        $reported = [];
        $page = $this->build([
            'stats' => Prop::defer(function () {
                return 1;
            }),
            'permissions' => Prop::defer(function () {
                throw new \RuntimeException('down');
            }, 'default', true),
        ], $this->partial(['X-Inertia-Partial-Data' => 'stats,permissions']), ['report' => function ($e) use (&$reported) {
            $reported[] = $e->getMessage();
        }]);

        $this->assertSame('{"stats":1}', json_encode($page['props']));
        $this->assertSame(['permissions'], $page['rescuedProps']);
        $this->assertSame(['down'], $reported);
    }

    public function test_deferred_props_without_rescue_still_throw()
    {
        $this->expectException('RuntimeException');

        $this->build(['stats' => Prop::defer(function () {
            throw new \RuntimeException('down');
        })], $this->partial(['X-Inertia-Partial-Data' => 'stats']));
    }

    public function test_once_props_are_skipped_when_the_client_has_them()
    {
        $calls = 0;
        $plans = function () use (&$calls) {
            $calls++;

            return ['basic'];
        };

        $first = $this->build(['plans' => Prop::value($plans)->once()]);
        $again = $this->build(['plans' => Prop::value($plans)->once()], ['X-Inertia-Except-Once-Props' => 'plans']);
        $fresh = $this->build(['plans' => Prop::value($plans)->once()->fresh()], ['X-Inertia-Except-Once-Props' => 'plans']);

        $this->assertSame('{"plans":["basic"]}', json_encode($first['props']));
        $this->assertSame('{"plans":{"prop":"plans","expiresAt":null}}', json_encode($first['onceProps']));
        $this->assertSame('{}', json_encode($again['props']));
        $this->assertSame('{"plans":{"prop":"plans","expiresAt":null}}', json_encode($again['onceProps']));
        $this->assertSame('{"plans":["basic"]}', json_encode($fresh['props']));
        $this->assertSame(2, $calls);
    }

    public function test_once_props_take_a_custom_key_and_an_expiry()
    {
        $page = $this->build(['plans' => Prop::value(1)->key('billing')->until(60)]);
        $expiresAt = $page['onceProps']->billing['expiresAt'];

        $this->assertSame('plans', $page['onceProps']->billing['prop']);
        $this->assertGreaterThanOrEqual((time() + 59) * 1000, $expiresAt);
        $this->assertLessThanOrEqual((time() + 61) * 1000, $expiresAt);
    }

    public function test_partial_reloads_ignore_loaded_once_props_and_deferred_once_props_load_once()
    {
        $prop = Prop::defer(function () {
            return 1;
        })->once();

        $partial = $this->build(['plans' => $prop], $this->partial(['X-Inertia-Partial-Data' => 'plans', 'X-Inertia-Except-Once-Props' => 'plans']));
        $visit = $this->build(['plans' => $prop], ['X-Inertia-Except-Once-Props' => 'plans']);

        $this->assertSame('{"plans":1}', json_encode($partial['props']));
        $this->assertArrayNotHasKey('deferredProps', $visit);
    }

    public function test_scroll_props_read_a_phalcon_paginator_page()
    {
        $adapter = new NativeArray(['data' => [1, 2, 3, 4, 5], 'limit' => 2, 'page' => 2]);
        $paginated = method_exists($adapter, 'paginate') ? $adapter->paginate() : $adapter->getPaginate();

        $page = $this->build(['posts' => Prop::scroll($paginated)]);

        $this->assertSame('{"posts":{"data":[3,4]}}', json_encode($page['props']));
        $this->assertSame(['posts.data'], $page['mergeProps']);
        $this->assertSame(
            '{"posts":{"pageName":"page","previousPage":1,"nextPage":3,"currentPage":2,"reset":false}}',
            json_encode($page['scrollProps'])
        );
    }

    public function test_scroll_props_follow_the_merge_intent_and_reset()
    {
        $prop = Prop::scroll(['items' => [1]], 'items', ['currentPage' => 3, 'previousPage' => 2]);

        $prepend = $this->build(['feed' => $prop], ['X-Inertia-Infinite-Scroll-Merge-Intent' => 'prepend']);
        $reset = $this->build(['feed' => $prop], ['X-Inertia-Reset' => 'feed']);

        $this->assertSame(['feed.items'], $prepend['prependProps']);
        $this->assertArrayNotHasKey('mergeProps', $prepend);
        $this->assertArrayNotHasKey('mergeProps', $reset);
        $this->assertTrue($reset['scrollProps']->feed['reset']);
        $this->assertSame(['pageName' => 'page', 'previousPage' => 2, 'nextPage' => null, 'currentPage' => 3, 'reset' => false], $prepend['scrollProps']->feed);
    }

    public function test_scroll_metadata_can_come_from_a_callable_or_an_object()
    {
        $page = $this->build([
            'feed' => Prop::scroll(['items' => [1]], 'items', function ($value) {
                return new ScrollMetadata(count($value['items']));
            }),
            'log' => Prop::scroll(['items' => [1]], 'items', new ScrollMetadata(4)),
        ]);

        $this->assertSame(['pageName' => 'cursor', 'previousPage' => null, 'nextPage' => 2, 'currentPage' => 1, 'reset' => false], $page['scrollProps']->feed);
        $this->assertSame(4, $page['scrollProps']->log['currentPage']);
    }

    public function test_scroll_props_need_a_paginator_or_metadata()
    {
        $this->expectException('PhalconInertia\Exception');

        $this->build(['feed' => Prop::scroll([1, 2])]);
    }

    public function test_live_props_list_their_channels_and_events()
    {
        $page = $this->build([
            'orders' => Prop::live([1], ['OrderCreated', 'OrderShipped'], ['orders', new Channel('user.1', 'private')], 500),
            'stats' => Prop::defer(function () {
                return 1;
            })->live('StatsUpdated', 'stats')->live('StatsReset', 'stats'),
        ]);

        $this->assertSame([1], $page['props']->orders);
        $this->assertSame(
            '{"orders":{"listeners":[{"channel":{"name":"orders","type":"public"},"events":["OrderCreated","OrderShipped"]},'
            .'{"channel":{"name":"user.1","type":"private"},"events":["OrderCreated","OrderShipped"]}],"throttle":500},'
            .'"stats":{"listeners":[{"channel":{"name":"stats","type":"public"},"events":["StatsUpdated","StatsReset"]}]}}',
            json_encode($page['liveProps'])
        );
    }

    public function test_partial_reloads_list_live_props_they_resolve_only()
    {
        $props = [
            'orders' => Prop::live(1, 'OrderShipped', 'orders'),
            'stats' => Prop::live(2, 'StatsUpdated', 'stats'),
            'feed' => function () {
                return ['items' => Prop::live(3, 'FeedUpdated', 'feed')];
            },
        ];

        $partial = $this->build($props, $this->partial(['X-Inertia-Partial-Data' => 'orders,feed']));
        $plain = $this->build(['plain' => 1]);

        $this->assertSame(['orders', 'feed.items'], array_keys((array) $partial['liveProps']));
        $this->assertArrayNotHasKey('liveProps', $plain);
    }

    public function test_live_props_need_an_event_and_a_channel_and_no_merge()
    {
        $attempts = [
            function () {
                Prop::live(1, [], 'orders');
            },
            function () {
                Prop::live(1, 'OrderShipped', null);
            },
            function () {
                $this->build(['orders' => Prop::merge([1])->live('OrderCreated', 'orders')]);
            },
        ];

        $messages = [];
        foreach ($attempts as $attempt) {
            try {
                $attempt();
            } catch (Exception $e) {
                $messages[] = $e->getMessage();
            }
        }

        $this->assertSame([
            'A live prop needs at least one event and one channel.',
            'A live prop needs at least one event and one channel.',
            'Live updates are not supported on merge or scroll props: orders',
        ], $messages);
    }

    private function build(array $props, array $headers = [], array $options = [])
    {
        return Page::build('Users/Index', $props, '/users', 'v1', $headers, $options);
    }

    private function partial(array $headers)
    {
        return array_merge(['X-Inertia-Partial-Component' => 'Users/Index'], $headers);
    }
}

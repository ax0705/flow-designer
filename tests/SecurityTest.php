<?php

declare(strict_types=1);

namespace FlowDesigner\Tests;

use FlowDesigner\Actions\Action;
use FlowDesigner\Actions\ActionContext;
use FlowDesigner\Actions\ActionRegistry;
use FlowDesigner\Catalog;
use FlowDesigner\Config;
use FlowDesigner\Contracts\Directory;
use FlowDesigner\Contracts\UserFilter;
use FlowDesigner\Engine;
use FlowDesigner\Model\Instance;
use FlowDesigner\Schema;
use FlowDesigner\Support\Assignment;
use FlowDesigner\Support\TaskFinished;
use FlowDesigner\Support\Urls;

/** Hardening found by an independent review (1.2.0). */
final class SecurityTest extends EngineTestCase
{
    public function test_links_cannot_lead_off_site(): void
    {
        foreach (['/\\evil.com', "/\t/evil.com", '//evil.com', '/ /evil.com', 'javascript:alert(1)', 'http://x.com', "/a\n", 'https://', 'https://{data.x}'] as $bad) {
            $this->assertFalse(Urls::safe($bad), $bad);
        }
        foreach (['/deals/42', 'https://crm.example.com/deal?id=4', '/x'] as $good) {
            $this->assertTrue(Urls::safe($good), $good);
        }
        $graph = $this->schema->normalize(['nodes' => ['t' => ['type' => 'task', 'url' => '/\\evil.com'], 'u' => ['type' => 'task', 'url' => '/deals/{data.id}'],
            'v' => ['type' => 'task', 'url' => '{data.link}']], 'edges' => []]);
        $this->assertArrayNotHasKey('url', $graph['nodes']['t']);
        $this->assertSame('/deals/{data.id}', $graph['nodes']['u']['url']);

        $definition = $this->define('link', ['nodes' => ['start' => ['type' => 'start'], 'call' => ['type' => 'task', 'title' => 'Call', 'assignee' => ['actor' => true], 'url' => '{data.link}'],
            'end' => ['type' => 'end']], 'edges' => $this->line('start', 'call', 'end')]);
        $this->startSimple($definition, ['link' => "/\t/evil.com"]);
        $this->assertNull($this->tasks->for('starter')[0]->url);
    }

    public function test_named_people_are_checked_against_the_tenant(): void
    {
        $directory = new class implements Directory, UserFilter {
            public function resolve(string $tenant, array $selectors, Instance $instance, int $limit): Assignment
            {
                return Assignment::nobody();
            }

            public function allowedUsers(string $tenant, array $ids): array
            {
                return array_values(array_intersect($ids, ['mine']));
            }
        };
        $engine = new Engine($this->store, $this->config, $this->catalog, $directory, $this->tasks, $this->notifier, clock: $this->clock);
        $definition = $this->define('people', ['nodes' => ['start' => ['type' => 'start'], 'call' => ['type' => 'task', 'title' => 'Call', 'assignee' => ['users' => ['mine', 'other_tenant']]],
            'end' => ['type' => 'end']], 'edges' => $this->line('start', 'call', 'end')]);
        $engine->start($definition, 't1', ['type' => 'deal', 'ref' => 'd1'], []);
        $this->assertCount(1, $this->tasks->for('mine'));
        $this->assertCount(0, $this->tasks->for('other_tenant'));
    }

    public function test_selector_takes_only_declared_options(): void
    {
        $definition = $this->define('role', ['nodes' => ['start' => ['type' => 'start'], 'call' => ['type' => 'task', 'title' => 'Call', 'assignee' => ['role' => 'admins_of_everything']],
            'end' => ['type' => 'end']], 'edges' => $this->line('start', 'call', 'end')]);
        $instance = $this->startSimple($definition);
        $this->assertSame(Instance::FAILED, $this->fresh($instance)->status);
    }

    public function test_subprocess_fan_out_is_limited_per_call(): void
    {
        $engine = new Engine($this->store, new Config(locales: ['en'], locale: 'en', maxSubprocessesPerCall: 3), $this->catalog,
            new RoleDirectory([]), $this->tasks, $this->notifier, clock: $this->clock);
        $this->define('leaf', ['nodes' => ['start' => ['type' => 'start'], 'end' => ['type' => 'end']], 'edges' => $this->line('start', 'end')]);
        $nodes = ['start' => ['type' => 'start'], 'fan' => ['type' => 'parallel'], 'end' => ['type' => 'end']];
        $edges = [['from' => 'start', 'to' => 'fan']];
        for ($i = 1; $i <= 5; $i++) {
            $nodes['s' . $i] = ['type' => 'subprocess', 'process' => 'leaf', 'wait' => false];
            $edges[] = ['from' => 'fan', 'to' => 's' . $i];
        }
        $parent = $this->define('fan', ['nodes' => $nodes, 'edges' => $edges]);
        $instance = $engine->start($parent, 't1', ['type' => 'deal', 'ref' => 'd1'], []);
        $this->assertSame(Instance::FAILED, $this->fresh($instance)->status);
        $this->assertSame('subprocess_limit', $this->fresh($instance)->result);
        $this->assertSame(3, count(array_filter($this->instancesOf('t1'), static fn (Instance $i) => $i->key === 'leaf')));
    }

    public function test_event_ids_are_per_tenant_and_processed_once(): void
    {
        $this->define('won', ['nodes' => ['start' => ['type' => 'start'], 'end' => ['type' => 'end']], 'edges' => $this->line('start', 'end')], ['event' => 'deal.won']);
        $this->define('won', ['nodes' => ['start' => ['type' => 'start'], 'end' => ['type' => 'end']], 'edges' => $this->line('start', 'end')], ['event' => 'deal.won'], 't2');
        $subject = ['type' => 'deal', 'ref' => 'd1'];
        $this->assertSame(1, $this->engine->event('t1', 'deal.won', $subject, eventId: 'deal-won-1')['started']);
        $this->assertTrue($this->engine->event('t1', 'deal.won', $subject, eventId: 'deal-won-1')['duplicate']);
        $this->assertSame(1, $this->engine->event('t2', 'deal.won', $subject, eventId: 'deal-won-1')['started'], 'the same id in another tenant is another event');
    }

    public function test_a_person_cannot_pick_a_result_the_step_does_not_offer(): void
    {
        $definition = $this->define('plain', ['nodes' => ['start' => ['type' => 'start'], 'call' => ['type' => 'task', 'title' => 'Call', 'assignee' => ['actor' => true]],
            'won' => ['type' => 'end', 'result' => 'won'], 'end' => ['type' => 'end']],
            'edges' => [['from' => 'start', 'to' => 'call'], ['from' => 'call', 'to' => 'won', 'on' => 'approved'], ['from' => 'call', 'to' => 'end']]]);
        $instance = $this->startSimple($definition);
        $key = $this->tasks->for('starter')[0]->key;
        $this->assertFalse($this->engine->taskFinished(new TaskFinished('t1', $key, 'approved', 'starter')));
        $this->assertSame(['call'], $this->activeNodes($instance));
        $this->assertTrue($this->engine->taskFinished(new TaskFinished('t1', $key, 'done', 'starter')));
        $this->assertSame(Instance::COMPLETED, $this->fresh($instance)->status);
    }

    public function test_action_select_param_must_be_an_option_of_the_tenant(): void
    {
        $action = new class implements Action {
            public array $runs = [];

            public function key(): string
            {
                return 'test.mail';
            }

            public function describe(string $locale): array
            {
                return ['title' => 'Mail', 'description' => '', 'outcomes' => []];
            }

            public function params(string $tenant, string $locale): array
            {
                return [['name' => 'box', 'type' => 'select', 'label' => 'Mailbox', 'options' => [['value' => 'own', 'label' => 'Own']]]];
            }

            public function run(ActionContext $context): \FlowDesigner\Actions\ActionResult
            {
                $this->runs[] = $context->params['box'];

                return \FlowDesigner\Actions\ActionResult::done();
            }
        };
        $actions = new ActionRegistry();
        $actions->register($action);
        $catalog = (new Catalog($actions));
        $schema = new Schema($catalog, $this->config);
        $engine = new Engine($this->store, $this->config, $catalog, new RoleDirectory([]), $this->tasks, $this->notifier, clock: $this->clock);
        $graph = ['nodes' => ['start' => ['type' => 'start'], 'a' => ['type' => 'action', 'action' => 'test.mail', 'params' => ['box' => 'other_tenant_box'], 'on_fail' => 'line', 'retries' => 0],
            'ok' => ['type' => 'end', 'result' => 'sent'], 'bad' => ['type' => 'end', 'result' => 'not_sent']],
            'edges' => [['from' => 'start', 'to' => 'a'], ['from' => 'a', 'to' => 'bad', 'on' => 'failed'], ['from' => 'a', 'to' => 'ok']]];
        $definition = $this->store->addDefinition(new \FlowDesigner\Model\Definition(null, 't1', 'mail', 1, 'Mail', null, ['event' => 'manual'], $schema->normalize($graph)));
        $instance = $engine->start($definition, 't1', ['type' => 'deal', 'ref' => 'd1'], []);
        $this->assertSame([], $action->runs);
        $this->assertSame('not_sent', $this->fresh($instance)->result);
    }

    public function test_management_calls_can_be_bound_to_a_tenant(): void
    {
        $definition = $this->define('simple', ['nodes' => ['start' => ['type' => 'start'], 'call' => ['type' => 'task', 'title' => 'Call', 'assignee' => ['actor' => true]],
            'end' => ['type' => 'end']], 'edges' => $this->line('start', 'call', 'end')]);
        $instance = $this->startSimple($definition);
        $this->assertFalse($this->engine->cancel($instance->id, tenant: 't2'));
        $this->assertFalse($this->engine->pause($instance->id, tenant: 't2'));
        $this->assertSame(Instance::RUNNING, $this->fresh($instance)->status);
        $this->assertTrue($this->engine->cancel($instance->id, tenant: 't1'));
    }
}

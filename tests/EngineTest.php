<?php

declare(strict_types=1);

namespace FlowDesigner\Tests;

use FlowDesigner\Actions\ActionResult;
use FlowDesigner\Model\Instance;
use FlowDesigner\Support\TaskFinished;

final class EngineTest extends EngineTestCase
{
    private function line(string ...$nodes): array
    {
        $edges = [];
        for ($i = 0; $i < count($nodes) - 1; $i++) {
            $edges[] = ['from' => $nodes[$i], 'to' => $nodes[$i + 1]];
        }

        return $edges;
    }

    public function test_task_to_actor_then_end(): void
    {
        $definition = $this->define('simple', [
            'nodes' => [
                'start' => ['type' => 'start'],
                'call' => ['type' => 'task', 'title' => 'Call {subject} about {data.topic}', 'assignee' => ['actor' => true], 'due_hours' => 24],
                'end' => ['type' => 'end', 'result' => 'called'],
            ],
            'edges' => $this->line('start', 'call', 'end'),
        ]);
        $instance = $this->startSimple($definition, ['topic' => 'renewal']);

        $this->assertSame(Instance::RUNNING, $this->fresh($instance)->status);
        $tasks = $this->tasks->for('starter');
        $this->assertCount(1, $tasks);
        $this->assertSame('Call Deal #1 about renewal', $tasks[0]->title);
        $this->assertSame('flow:' . $instance->id . ':call', $tasks[0]->key, 'one assignee — no user suffix');
        $this->assertEquals($this->clock->now()->modify('+24 hours'), $tasks[0]->dueAt);

        $this->assertTrue($this->finish('starter'));
        $done = $this->fresh($instance);
        $this->assertSame(Instance::COMPLETED, $done->status);
        $this->assertSame('called', $done->result);
    }

    public function test_approval_by_role_routes_by_decision_and_closes_other_copies(): void
    {
        $definition = $this->define('approve', [
            'nodes' => [
                'start' => ['type' => 'start'],
                'ok' => ['type' => 'task', 'kind' => 'approval', 'title' => 'Approve', 'assignee' => ['role' => 'sales']],
                'yes' => ['type' => 'end', 'result' => 'approved'],
                'no' => ['type' => 'end', 'result' => 'rejected'],
            ],
            'edges' => [['from' => 'start', 'to' => 'ok'], ['from' => 'ok', 'to' => 'yes', 'on' => 'approved'], ['from' => 'ok', 'to' => 'no']],
        ]);
        $instance = $this->startSimple($definition);
        $this->assertCount(1, $this->tasks->for('u1'));
        $this->assertCount(1, $this->tasks->for('u2'));
        $this->assertTrue($this->tasks->for('u1')[0]->isApproval());

        $this->finish('u2', 'rejected');
        $this->assertSame('rejected', $this->fresh($instance)->result);
        $this->assertSame([], $this->tasks->for('u1'), 'the other copy is closed by the engine');
        $this->assertContains('cancelled', $this->tasks->closed);
    }

    public function test_queue_gives_one_task_to_the_group(): void
    {
        $definition = $this->define('queue', [
            'nodes' => ['start' => ['type' => 'start'], 'help' => ['type' => 'task', 'title' => 'Help', 'assignee' => ['team' => 'support']], 'end' => ['type' => 'end']],
            'edges' => $this->line('start', 'help', 'end'),
        ]);
        $this->startSimple($definition);
        $open = array_values($this->tasks->open);
        $this->assertCount(1, $open);
        $this->assertNull($open[0]->assignee);
        $this->assertSame('team:support', $open[0]->queue);
    }

    public function test_condition_picks_first_matching_rule(): void
    {
        $definition = $this->define('cond', [
            'nodes' => [
                'start' => ['type' => 'start'],
                'check' => ['type' => 'condition', 'rules' => [['if' => ['data.amount', '>=', '1000'], 'then' => 'big']], 'else' => 'small'],
                'big' => ['type' => 'end', 'result' => 'big'],
                'small' => ['type' => 'end', 'result' => 'small'],
            ],
            'edges' => [['from' => 'start', 'to' => 'check'], ['from' => 'check', 'to' => 'big', 'on' => 'big'], ['from' => 'check', 'to' => 'small', 'on' => 'small']],
        ]);
        $this->assertSame('big', $this->fresh($this->startSimple($definition, ['amount' => 5000]))->result);
        $this->assertSame('small', $this->fresh($this->engine->start($definition, 't1', ['type' => 'deal', 'ref' => 'd2'], ['amount' => 10]))->result);
    }

    public function test_parallel_and_join(): void
    {
        $definition = $this->define('par', [
            'nodes' => [
                'start' => ['type' => 'start'],
                'split' => ['type' => 'parallel'],
                'a' => ['type' => 'task', 'title' => 'A', 'assignee' => ['users' => ['ua']]],
                'b' => ['type' => 'task', 'title' => 'B', 'assignee' => ['users' => ['ub']]],
                'join' => ['type' => 'join'],
                'end' => ['type' => 'end'],
            ],
            'edges' => [['from' => 'start', 'to' => 'split'], ['from' => 'split', 'to' => 'a'], ['from' => 'split', 'to' => 'b'],
                ['from' => 'a', 'to' => 'join'], ['from' => 'b', 'to' => 'join'], ['from' => 'join', 'to' => 'end']],
        ]);
        $instance = $this->startSimple($definition);
        $this->assertEqualsCanonicalizing(['a', 'b'], $this->activeNodes($instance));
        $this->finish('ua');
        $this->assertSame(Instance::RUNNING, $this->fresh($instance)->status, 'waits for the second branch');
        $this->finish('ub');
        $this->assertSame(Instance::COMPLETED, $this->fresh($instance)->status);
    }

    public function test_timer_wakes_on_tick(): void
    {
        $definition = $this->define('timer', [
            'nodes' => ['start' => ['type' => 'start'], 'pause' => ['type' => 'timer', 'hours' => 2], 'end' => ['type' => 'end']],
            'edges' => $this->line('start', 'pause', 'end'),
        ]);
        $instance = $this->startSimple($definition);
        $this->engine->tick();
        $this->assertSame(['pause'], $this->activeNodes($instance));
        $this->clock->travel('+2 hours');
        $this->assertSame(1, $this->engine->tick()['woken']);
        $this->assertSame(Instance::COMPLETED, $this->fresh($instance)->status);
    }

    public function test_wait_for_event_or_timeout(): void
    {
        $graph = [
            'nodes' => [
                'start' => ['type' => 'start'],
                'wait' => ['type' => 'wait', 'events' => ['deal.won' => 'won', 'deal.lost' => 'lost'], 'timeout_hours' => 48],
                'won' => ['type' => 'end', 'result' => 'won'],
                'late' => ['type' => 'end', 'result' => 'late'],
            ],
            'edges' => [['from' => 'start', 'to' => 'wait'], ['from' => 'wait', 'to' => 'won', 'on' => 'won'], ['from' => 'wait', 'to' => 'late', 'on' => 'timeout']],
        ];
        $definition = $this->define('wait', $graph);
        $a = $this->startSimple($definition);
        $result = $this->engine->event('t1', 'deal.won', ['type' => 'deal', 'ref' => 'd1'], ['sum' => 1], eventId: 'e-1');
        $this->assertSame(1, $result['advanced']);
        $this->assertSame('won', $this->fresh($a)->result);
        $this->assertTrue($this->engine->event('t1', 'deal.won', ['type' => 'deal', 'ref' => 'd1'], eventId: 'e-1')['duplicate']);

        $b = $this->engine->start($definition, 't1', ['type' => 'deal', 'ref' => 'd9']);
        $this->clock->travel('+49 hours');
        $this->engine->tick();
        $this->assertSame('late', $this->fresh($b)->result);
    }

    public function test_event_closes_task_with_close_on(): void
    {
        $definition = $this->define('closeon', [
            'nodes' => [
                'start' => ['type' => 'start'],
                'sign' => ['type' => 'task', 'title' => 'Get it signed', 'assignee' => ['actor' => true], 'close_on' => ['doc.signed' => 'signed']],
                'end' => ['type' => 'end', 'result' => 'signed'],
            ],
            'edges' => $this->line('start', 'sign', 'end'),
        ]);
        $instance = $this->startSimple($definition);
        $this->engine->event('t1', 'doc.signed', ['type' => 'deal', 'ref' => 'd1']);
        $this->assertSame(Instance::COMPLETED, $this->fresh($instance)->status);
        $this->assertSame([], $this->tasks->for('starter'));
    }

    public function test_event_starts_process_once_per_subject(): void
    {
        $this->define('onwin', [
            'nodes' => ['start' => ['type' => 'start'], 'thanks' => ['type' => 'task', 'title' => 'Say thanks', 'assignee' => ['subject' => true]], 'end' => ['type' => 'end']],
            'edges' => $this->line('start', 'thanks', 'end'),
        ], ['event' => 'deal.won', 'once_per_subject' => true]);
        $this->assertSame(1, $this->engine->event('t1', 'deal.won', ['type' => 'deal', 'ref' => 'd5', 'user' => 'client7'])['started']);
        $this->assertSame(0, $this->engine->event('t1', 'deal.won', ['type' => 'deal', 'ref' => 'd5', 'user' => 'client7'])['started']);
        $this->assertCount(1, $this->tasks->for('client7'));
        $this->assertSame(0, $this->engine->event('t2', 'deal.won', ['type' => 'deal', 'ref' => 'd5'])['started'], 'another tenant has no process');
    }

    public function test_pause_defers_decisions_until_resume(): void
    {
        $definition = $this->define('pause', [
            'nodes' => ['start' => ['type' => 'start'], 'do' => ['type' => 'task', 'title' => 'Do', 'assignee' => ['actor' => true]], 'end' => ['type' => 'end']],
            'edges' => $this->line('start', 'do', 'end'),
        ]);
        $instance = $this->startSimple($definition);
        $this->assertTrue($this->engine->pause($instance, 'admin', 'Admin'));
        $this->finish('starter');
        $this->assertSame(Instance::RUNNING, $this->fresh($instance)->status);
        $this->assertSame('paused', $this->fresh($instance)->displayStatus());
        $this->assertTrue($this->engine->resume($instance, 'admin', 'Admin'));
        $this->assertSame(Instance::COMPLETED, $this->fresh($instance)->status);
    }

    public function test_cancel_closes_tasks(): void
    {
        $definition = $this->define('cancel', [
            'nodes' => ['start' => ['type' => 'start'], 'do' => ['type' => 'task', 'title' => 'Do', 'assignee' => ['actor' => true]], 'end' => ['type' => 'end']],
            'edges' => $this->line('start', 'do', 'end'),
        ]);
        $instance = $this->startSimple($definition);
        $this->assertTrue($this->engine->cancel($instance, 'admin', 'Admin'));
        $this->assertSame(Instance::CANCELLED, $this->fresh($instance)->status);
        $this->assertSame([], $this->tasks->for('starter'));
        $this->assertFalse($this->engine->taskFinished(new TaskFinished('t1', 'flow:' . $instance->id . ':do:starter', 'done', 'starter')));
    }

    public function test_subprocess_result_leads_the_parent(): void
    {
        $this->define('child', [
            'nodes' => ['start' => ['type' => 'start'], 'work' => ['type' => 'task', 'title' => 'Child work', 'assignee' => ['users' => ['c1']]], 'end' => ['type' => 'end', 'result' => 'ready']],
            'edges' => $this->line('start', 'work', 'end'),
        ]);
        $parent = $this->define('parent', [
            'nodes' => [
                'start' => ['type' => 'start'],
                'sub' => ['type' => 'subprocess', 'process' => 'child'],
                'ok' => ['type' => 'end', 'result' => 'all_ready'],
                'bad' => ['type' => 'end', 'result' => 'broken'],
            ],
            'edges' => [['from' => 'start', 'to' => 'sub'], ['from' => 'sub', 'to' => 'ok', 'on' => 'ready'], ['from' => 'sub', 'to' => 'bad']],
        ]);
        $instance = $this->startSimple($parent);
        $this->assertSame(['sub'], $this->activeNodes($instance));
        $this->finish('c1');
        $this->assertSame('all_ready', $this->fresh($instance)->result);
    }

    public function test_action_retries_then_succeeds_with_the_same_idempotency_key(): void
    {
        $this->ping->script = [ActionResult::retry('timeout'), ActionResult::done('pong')];
        $definition = $this->define('act', [
            'nodes' => [
                'start' => ['type' => 'start'],
                'ping' => ['type' => 'action', 'action' => 'test.ping', 'params' => ['target' => '{subject}'], 'retries' => 2, 'retry_minutes' => 5],
                'end' => ['type' => 'end', 'result' => 'pinged'],
            ],
            'edges' => [['from' => 'start', 'to' => 'ping'], ['from' => 'ping', 'to' => 'end', 'on' => 'pong']],
        ]);
        $instance = $this->startSimple($definition);
        $this->assertSame(['ping'], $this->activeNodes($instance));
        $this->clock->travel('+6 minutes');
        $this->engine->tick();
        $this->assertSame('pinged', $this->fresh($instance)->result);
        $this->assertCount(2, $this->ping->keys);
        $this->assertSame($this->ping->keys[0], $this->ping->keys[1]);
    }

    public function test_failed_action_gives_task_to_people_and_cancel_follows_failed_line(): void
    {
        $this->ping->script = [ActionResult::fail('no such target')];
        $definition = $this->define('actfail', [
            'nodes' => [
                'start' => ['type' => 'start'],
                'ping' => ['type' => 'action', 'action' => 'test.ping', 'params' => ['target' => 'x'], 'retries' => 0, 'fallback' => ['role' => 'boss']],
                'ok' => ['type' => 'end', 'result' => 'ok'],
                'bad' => ['type' => 'end', 'result' => 'gave_up'],
            ],
            'edges' => [['from' => 'start', 'to' => 'ping'], ['from' => 'ping', 'to' => 'ok', 'on' => 'pong'], ['from' => 'ping', 'to' => 'bad', 'on' => 'failed']],
        ]);
        $instance = $this->startSimple($definition);
        $task = $this->tasks->for('b1');
        $this->assertCount(1, $task);
        $this->assertStringContainsString('Ping', $task[0]->title);
        $this->finish('b1', 'cancelled');
        $this->assertSame('gave_up', $this->fresh($instance)->result);
    }

    public function test_notify_sends_texts_in_every_locale(): void
    {
        $definition = $this->define('note', [
            'nodes' => [
                'start' => ['type' => 'start'],
                'tell' => ['type' => 'notify', 'to' => ['role' => 'boss'], 'title' => ['en' => 'New: {subject}', 'uk' => 'Нове: {subject}'], 'body' => 'Look', 'channels' => ['email']],
                'end' => ['type' => 'end'],
            ],
            'edges' => $this->line('start', 'tell', 'end'),
        ]);
        $this->startSimple($definition);
        $this->assertCount(1, $this->notifier->sent);
        $sent = $this->notifier->sent[0];
        $this->assertSame(['b1'], $sent->users);
        $this->assertSame('Нове: Deal #1', $sent->titles['uk']);
        $this->assertSame(['email'], $sent->channels);
    }

    public function test_escalation_reminds_after_due(): void
    {
        $definition = $this->define('esc', [
            'nodes' => [
                'start' => ['type' => 'start'],
                'do' => ['type' => 'task', 'title' => 'Do', 'assignee' => ['actor' => true], 'escalate' => ['after_hours' => 4, 'to' => ['role' => 'boss']]],
                'end' => ['type' => 'end'],
            ],
            'edges' => $this->line('start', 'do', 'end'),
        ]);
        $this->startSimple($definition);
        $this->clock->travel('+5 hours');
        $this->assertSame(1, $this->engine->tick()['escalated']);
        $this->assertSame('escalation', $this->notifier->sent[0]->type);
        $this->assertSame(0, $this->engine->tick()['escalated'], 'only once');
    }

    public function test_task_without_anyone_fails_the_process(): void
    {
        $definition = $this->define('nobody', [
            'nodes' => ['start' => ['type' => 'start'], 'do' => ['type' => 'task', 'title' => 'Do', 'assignee' => ['role' => 'missing']], 'end' => ['type' => 'end']],
            'edges' => $this->line('start', 'do', 'end'),
        ]);
        $instance = $this->startSimple($definition);
        $this->assertSame(Instance::FAILED, $this->fresh($instance)->status);
        $this->assertSame('no_assignee', $this->fresh($instance)->result);
    }

    public function test_foreign_task_keys_are_ignored(): void
    {
        $this->assertFalse($this->engine->taskFinished(new TaskFinished('t1', 'other:123', 'done', 'u1')));
        $this->assertFalse($this->engine->taskFinished(new TaskFinished('t1', 'flow:nope:do', 'done', 'u1')));
    }
}

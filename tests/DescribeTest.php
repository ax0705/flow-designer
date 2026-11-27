<?php

declare(strict_types=1);

namespace FlowDesigner\Tests;

use FlowDesigner\Catalog;
use FlowDesigner\Config;
use FlowDesigner\Designer\Describe;
use FlowDesigner\Model\Definition;
use FlowDesigner\Support\Translator;
use PHPUnit\Framework\TestCase;

final class DescribeTest extends TestCase
{
    private function describe(): Describe
    {
        $catalog = (new Catalog())
            ->event('deal.won', ['en' => 'Deal won', 'uk' => 'Угоду виграно'])
            ->event('doc.signed', ['en' => 'Document signed', 'uk' => 'Документ підписано'])
            ->selector('role', ['en' => 'Role', 'uk' => 'Роль'], [['value' => 'sales', 'label' => ['en' => 'Sales', 'uk' => 'Продажі']]])
            ->selector('position', ['en' => 'Position', 'uk' => 'Посада'], queue: true)
            ->flag('owner', ['en' => 'Account owner', 'uk' => 'Власник'])
            ->channel('inbox', ['en' => 'In-app', 'uk' => 'У Системі'])->channel('email', 'E-mail')
            ->subprocesses(fn (string $tenant) => [['key' => 'onboarding', 'label' => 'Onboarding']]);

        return new Describe($catalog, new Config(locales: ['en', 'uk'], locale: 'en', defaultAssignee: ['owner' => true]));
    }

    private function definition(): Definition
    {
        return new Definition('1', 't1', 'deal', 1, ['en' => 'Deal', 'uk' => 'Угода'], null, ['event' => 'deal.won', 'once_per_subject' => true], [
            'nodes' => [
                'lost' => ['type' => 'task', 'name' => 'Orphan', 'assignee' => ['owner' => true]],
                's' => ['type' => 'start', 'name' => 'Start'],
                'end' => ['type' => 'end', 'name' => 'Finish', 'result' => 'done'],
                'a' => ['type' => 'task', 'kind' => 'approval', 'name' => ['en' => 'Approve', 'uk' => 'Погодити'], 'assignee' => ['role' => 'sales', 'subject' => true],
                    'fallback' => ['owner' => true], 'due_hours' => 48, 'escalate' => ['after_hours' => 30, 'to' => ['position' => 'k7qm']],
                    'close_on' => ['doc.signed' => 'done'], 'checklist' => ['Call', 'Mail']],
                'w' => ['type' => 'timer', 'name' => 'Pause', 'hours' => 0.5],
                'c' => ['type' => 'condition', 'name' => 'Check', 'rules' => [['if' => ['data.amount', '>', '100'], 'then' => 'big']], 'else' => 'small'],
                'n' => ['type' => 'notify', 'name' => 'Tell', 'to' => ['users' => ['5', '6']], 'channels' => ['inbox', 'email']],
                'p' => ['type' => 'subprocess', 'name' => 'Sub', 'process' => 'onboarding', 'wait' => false],
            ],
            'edges' => [
                ['from' => 's', 'to' => 'a'], ['from' => 'a', 'to' => 'w', 'on' => 'approved'], ['from' => 'a', 'to' => 'end', 'on' => 'rejected'],
                ['from' => 'a', 'to' => 'end', 'on' => 'returned'], ['from' => 'w', 'to' => 'c'], ['from' => 'c', 'to' => 'n', 'on' => 'big'],
                ['from' => 'c', 'to' => 'p', 'on' => 'small'], ['from' => 'n', 'to' => 'end'], ['from' => 'p', 'to' => 'end'],
            ],
        ]);
    }

    public function test_order_facts_and_exits(): void
    {
        $out = $this->describe()->describe($this->definition(), 't1', 'en', ['position' => [['value' => 'k7qm', 'label' => 'Head of sales']]]);

        $this->assertSame('Deal', $out['name']);
        $this->assertSame(['event' => 'deal.won', 'label' => 'Deal won', 'once' => true], $out['trigger']);
        $this->assertSame(['s', 'a', 'w', 'c', 'n', 'p', 'end', 'lost'], array_column($out['steps'], 'id'));
        $this->assertFalse($out['steps'][7]['reachable']);

        $approve = $out['steps'][1];
        $this->assertSame('Approval', $approve['type_label']);
        $facts = array_column($approve['facts'], 'value', 'key');
        $this->assertSame('Role: Sales; the person the process is about', $facts['who']);
        $this->assertSame('Account owner', $facts['fallback']);
        $this->assertSame('2 days', $facts['due']);
        $this->assertSame('Position: Head of sales — after 1 day 6 hours', $facts['escalate']);
        $this->assertSame('Document signed', $facts['close_on']);
        $this->assertSame(['Call', 'Mail'], $approve['facts'][5]['items']);
        $this->assertSame([['to' => 'w', 'outcomes' => ['approved'], 'to_name' => 'Pause', 'labels' => ['approved']],
            ['to' => 'end', 'outcomes' => ['rejected', 'returned'], 'to_name' => 'Finish', 'labels' => ['rejected', 'returned']]], $approve['exits']);

        $this->assertSame('30 minutes', $out['steps'][2]['facts'][0]['value']);
        $this->assertSame(['data.amount greater than 100 → big', 'small'], array_column($out['steps'][3]['facts'], 'value'));
        $this->assertSame(['people: 2', 'In-app, E-mail'], array_column($out['steps'][4]['facts'], 'value'));
        $this->assertSame('Onboarding · does not wait, moves on', $out['steps'][5]['facts'][0]['value']);
        $this->assertSame('onboarding', $out['steps'][5]['facts'][0]['process']);
        $this->assertSame('done', $out['steps'][6]['facts'][0]['value']);
    }

    public function test_translated_and_plain_text(): void
    {
        $d = $this->describe();
        $out = $d->describe($this->definition(), 't1', 'uk');
        $this->assertSame('Погодити', $out['steps'][1]['name']);
        $this->assertSame('2 дні', array_column($out['steps'][1]['facts'], 'value', 'key')['due']);
        $this->assertSame('Посада: k7qm — через 1 день 6 годин', array_column($out['steps'][1]['facts'], 'value', 'key')['escalate']);

        $text = $d->text($this->definition(), 't1', 'en');
        $this->assertStringContainsString("Starts when: Deal won. One run at a time for each person or object.", $text);
        $this->assertStringContainsString("2. Approval: Approve", $text);
        $this->assertStringContainsString("   → 7. Finish (rejected, returned)", $text);
        $this->assertStringContainsString("(cannot be reached from the start)", $text);
    }

    public function test_plural_rules(): void
    {
        $t = new Translator();
        $this->assertSame(['1 день', '3 дні', '11 днів', '21 день', '25 днів'], array_map(fn ($n) => $t->choice('describe.days', $n, [], 'uk'), [1, 3, 11, 21, 25]));
        $this->assertSame(['1 dzień', '2 dni', '5 dni'], array_map(fn ($n) => $t->choice('describe.days', $n, [], 'pl'), [1, 2, 5]));
        $this->assertSame(['1 day', '2 days'], array_map(fn ($n) => $t->choice('describe.days', $n, [], 'en'), [1, 2]));
        $this->assertSame('3 kün', $t->choice('describe.days', 3, [], 'crh'));
        $this->assertSame('0 dienu', $t->choice('describe.days', 0, [], 'lv'));
        $this->assertSame('4 days', $t->choice('describe.days', 4, [], 'xx'));
    }
}

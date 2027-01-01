<?php

declare(strict_types=1);

namespace App\Tests\Unit\Balance\Application;

use App\Balance\Application\HistoryPresenter;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class HistoryPresenterTest extends TestCase
{
    public function testAuditActionsHaveHumanReadableLabels(): void
    {
        $presenter = new HistoryPresenter(new NullLogger());
        foreach (['create', 'archive', 'restore', 'delete', 'configure', 'create_draft', 'delete_draft', 'post', 'target_prepared', 'closed', 'reopened', 'states_rebuilt', 'document_referenced', 'seed', 'system_seed', 'chart_sync', 'cash_history'] as $action) {
            $event = $presenter->event($action, [], [], [], 'RUB');
            self::assertNotSame('Изменение', $event['action'], $action);
            self::assertNotSame($action, $event['action']);
        }
        self::assertSame(['action' => 'Изменены настройки проводок ДДС', 'changes' => []], $presenter->event('cash_settings', ['reason' => 'access_revoked'], [], [], 'RUB'));
        foreach (['up' => 'Выше', 'down' => 'Ниже'] as $direction => $label) {
            self::assertSame([['label' => 'Порядок', 'before' => null, 'after' => $label]], $presenter->event('sort', ['before' => 10, 'after' => 20, 'direction' => $direction], [], [], 'RUB')['changes']);
        }
    }

    public function testOnlyChangedFieldsAndLegacyGrants(): void
    {
        $presenter = new HistoryPresenter(new NullLogger());
        $before = ['name' => 'Касса', 'allow_negative' => false, 'article_id' => 'a'];
        $after = ['name' => 'Касса', 'allow_negative' => 0, 'article_id' => 'b'];
        self::assertSame([['label' => 'Статья', 'before' => 'Удалённая статья', 'after' => 'Деньги']], $presenter->event('update', compact('before', 'after'), [], ['article' => ['b' => 'Деньги']], 'RUB')['changes']);
        $old = ['prepare' => true, 'post' => true];
        $new = ['prepare' => true, 'post' => false];
        foreach ([[$new, $old], [$new + ['before' => $old], []]] as [$values,$previous]) {
            self::assertSame([['label' => 'Проведение', 'before' => 'Да', 'after' => 'Нет']], $presenter->event('grant_changed', $values, $previous, [], 'RUB')['changes']);
        }
        $lines = [['accountId' => 'a', 'direction' => 'increase', 'amount' => '1200']];
        $event = $presenter->event('update_draft', [], compact('lines'), [], 'RUB');
        self::assertSame([['label' => 'Удалённый счёт', 'before' => '+12,00 ₽', 'after' => '—']], $event['changes']);
    }
}

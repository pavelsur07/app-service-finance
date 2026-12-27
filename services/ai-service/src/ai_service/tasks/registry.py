"""Все задачи сервиса. Новая ИИ-функция — новая папка в tasks/ и строка здесь."""

from ai_service.core.task import TaskRegistry
from ai_service.tasks.cash_rule_phrase import task as cash_rule_phrase
from ai_service.tasks.categorize_transactions import task as categorize_transactions
from ai_service.tasks.echo import task as echo
from ai_service.tasks.marketplace_source_type_draft import task as marketplace_source_type_draft
from ai_service.tasks.moysklad_store_account_suggest import task as moysklad_store_account_suggest
from ai_service.tasks.pl_advice import task as pl_advice
from ai_service.tasks.pl_duplicates import task as pl_duplicates


def build_registry() -> TaskRegistry:
    return TaskRegistry(
        [
            echo.build(),
            categorize_transactions.build(),
            cash_rule_phrase.build(),
            marketplace_source_type_draft.build(),
            moysklad_store_account_suggest.build(),
            pl_duplicates.build(),
            pl_advice.build(),
        ]
    )

"""Версия промпта категоризации в Symfony — та же, что в сервисе: по ней переспрашивается «нет ответа»."""

import re
from pathlib import Path

import pytest

from ai_service.tasks.categorize_transactions import task as categorize

SERVICE = Path(__file__).resolve().parents[2]
SITE = SERVICE.parents[1] / "site"
ACTION = SITE / "src/Cash/Application/AiCategorization/RequestCashAiCategorizationAction.php"


def test_symfony_knows_the_current_categorize_prompt_version() -> None:
    # Пропуск — только без site/: перенесённый файл должен ронять тест, а не выключать сверку.
    if not SITE.is_dir():
        pytest.skip("site/ не смонтирован (локальный контейнер сервиса)")
    match = re.search(r"PROMPT_VERSION = '([^']+)'", ACTION.read_text(encoding="utf-8"))

    assert match is not None
    assert match.group(1) == f"{categorize.TASK_TYPE}/{categorize.PROMPT_VERSION}"


STORE_ACTION = SERVICE.parents[1] / "site/src/MoySklad/Application/Action/RequestStoreAccountSuggestionsAction.php"


def test_symfony_knows_the_current_store_account_prompt_version() -> None:
    """По версии Symfony переспрашивает склады после смены промпта."""
    from ai_service.tasks.moysklad_store_account_suggest import task as store_account

    if not SITE.is_dir():
        pytest.skip("site/ не смонтирован (локальный контейнер сервиса)")
    match = re.search(r"PROMPT_VERSION = '([^']+)'", STORE_ACTION.read_text(encoding="utf-8"))

    assert match is not None
    assert match.group(1) == f"{store_account.TASK_TYPE}/{store_account.PROMPT_VERSION}"

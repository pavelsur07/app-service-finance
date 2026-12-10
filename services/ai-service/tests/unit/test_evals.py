import json
from pathlib import Path
from typing import Any

import pytest

from ai_service import __main__ as cli
from ai_service.core.pipeline import Pipeline
from ai_service.core.prompt import extract_data_block
from ai_service.evals import compare
from ai_service.evals.anonymize import ExportFormatError, anonymize_history
from ai_service.evals.sets import EvalSet, load_sets, write_set
from ai_service.llm.adapters.stub import StubAdapter
from ai_service.llm.gateway import LlmGateway
from ai_service.llm.routes import parse_routing
from ai_service.llm.types import LlmRequest, LlmResponse
from ai_service.tasks.categorize_transactions import task as categorize
from ai_service.tasks.registry import build_registry

RENT = "0192f0a0-0000-7000-8000-00000000c001"
SALES = "0192f0a0-0000-7000-8000-00000000c002"


def _operation(
    op_id: str, description: str | None, counterparty: str | None = None, direction: str = "outflow"
) -> dict[str, Any]:
    return {
        "id": op_id,
        "direction": direction,
        "amount": "85000.00",
        "currency": "RUB",
        "date": "2026-10-01",
        "description": description,
        "counterparty": counterparty,
    }


def _export(cases: list[dict[str, Any]]) -> dict[str, Any]:
    return {
        "format": "cash-categorize-history/v1",
        "exported_at": "2026-10-30T12:00:00+03:00",
        "categories": [
            {"id": RENT, "path": "Расходы / Аренда", "direction": "outflow"},
            {"id": SALES, "path": "Выручка", "direction": "inflow"},
        ],
        "cases": cases,
    }


def test_anonymize_masks_personal_data_and_long_numbers_and_renumbers_ids() -> None:
    export = _export(
        [
            {
                "operation": _operation(
                    "0192f0a0-0000-7000-8000-0000000000e1",
                    "Аренда по договору 2024001234 от Иванов Иван Иванович, тел. +7 (912) 345-67-89",
                    "ИП Петров П.П.",
                ),
                "expected_category_id": RENT,
            },
        ]
    )

    categories, cases = anonymize_history(export)

    assert categories == [
        {"id": "c-01", "path": "Расходы / Аренда", "direction": "outflow"},
        {"id": "c-02", "path": "Выручка", "direction": "inflow"},
    ]
    op = cases[0]["operation"]
    assert cases[0]["id"] == op["id"] == "h-0001"
    assert cases[0]["expected_category_id"] == "c-01"
    text = json.dumps(cases, ensure_ascii=False)
    for secret in ("2024001234", "Иванов", "912", "Петров", "0192f0a0"):
        assert secret not in text
    assert "[NUMBER]" in op["description"]
    assert op["amount"] == "85000.00"
    assert op["date"] == "2026-10-01"


def test_anonymize_drops_duplicates_and_cases_outside_the_tree() -> None:
    export = _export(
        [
            {
                "operation": _operation("0192f0a0-0000-7000-8000-0000000000e1", "Аренда офиса"),
                "expected_category_id": RENT,
            },
            {
                "operation": _operation("0192f0a0-0000-7000-8000-0000000000e2", "Аренда офиса"),
                "expected_category_id": RENT,
            },
            {
                "operation": _operation("0192f0a0-0000-7000-8000-0000000000e3", "Аренда офиса", direction="inflow"),
                "expected_category_id": SALES,
            },
            {
                "operation": _operation("0192f0a0-0000-7000-8000-0000000000e4", "Прочее"),
                "expected_category_id": "0192f0a0-0000-7000-8000-00000000c0ff",
            },
        ]
    )

    _, cases = anonymize_history(export)

    assert [c["id"] for c in cases] == ["h-0001", "h-0002"]


def test_anonymize_redacts_company_names_and_uuids() -> None:
    # Выгрузка Вумджой 31.10: своё название и бренд остались в 46 полях, номера счетов-UUID — в 8.
    export = _export(
        [
            {
                "operation": _operation(
                    "0192f0a0-0000-7000-8000-0000000000e1",
                    "Возврат ООО «РОГА И КОПЫТА» по счету № 3f2a9c1e-0b7d-4e21-9a5c-1d2e3f4a5b6c, аккаунт рогакопыта",
                    'ООО "Рога и копыта"',
                ),
                "expected_category_id": RENT,
            },
        ]
    )
    export["categories"][0]["path"] = "Расходы / Займы Рога И Копыта"

    categories, cases = anonymize_history(export, redact=["Рога и копыта", "рогакопыта"])

    text = json.dumps([categories, cases], ensure_ascii=False).lower()
    for secret in ("рога", "копыта", "3f2a9c1e"):
        assert secret not in text
    op = cases[0]["operation"]
    assert op["counterparty"] == 'ООО "[COMPANY]"'
    assert "№ [ID]" in op["description"]
    assert "аккаунт [COMPANY]" in op["description"]
    assert categories[0]["path"] == "Расходы / Займы [COMPANY]"


@pytest.mark.parametrize("term", ["", "  ", "ab"])
def test_anonymize_rejects_too_short_redact_term(term: str) -> None:
    with pytest.raises(ValueError, match="redact"):
        anonymize_history(_export([]), redact=[term])


def test_anonymize_rejects_unknown_format() -> None:
    with pytest.raises(ExportFormatError):
        anonymize_history({"format": "other", "categories": [], "cases": []})


def test_import_command_writes_a_loadable_set(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> None:
    export = tmp_path / "export.json"
    export.write_text(
        json.dumps(
            _export(
                [
                    {
                        "operation": _operation("0192f0a0-0000-7000-8000-0000000000e1", "Аренда"),
                        "expected_category_id": RENT,
                    }
                ]
            )
        ),
        encoding="utf-8",
    )
    monkeypatch.setenv("AI_SERVICE_EVALS_DIR", str(tmp_path))

    # Без --redact набор не пишется: своё название компании импорт сам не знает.
    with pytest.raises(SystemExit):
        cli.main(["evals-import", str(export), "--name", "acme-1"])
    assert cli.main(["evals-import", str(export), "--name", "acme-1", "--redact", "Акме"]) == 0
    assert cli.main(["evals-import", str(export), "--name", "../escape", "--redact", "Акме"]) == 2

    [loaded] = load_sets(tmp_path / "categorize_transactions")
    assert loaded.name == "history/acme-1"
    assert loaded.cases[0]["expected_category_id"] == "c-01"


def _stub_pipeline() -> Pipeline:
    routing = parse_routing(
        {
            "providers": {"stub": {"type": "stub"}},
            "tasks": {compare.TASK: {"mode": "single", "models": ["stub/categorize"]}},
        },
        {},
    )
    return Pipeline(build_registry(), LlmGateway(routing, {"stub": StubAdapter()}, retries_per_model=0))


def test_evaluate_splits_large_sets_into_contract_sized_batches_and_scores_answers() -> None:
    categories = [{"id": "rent", "path": "Расходы / Аренда", "direction": "outflow"}]
    cases: list[dict[str, Any]] = [
        {"id": f"h-{n:04d}", "operation": _operation(f"h-{n:04d}", "Оплата аренды"), "expected_category_id": "rent"}
        for n in range(1, 121)
    ]
    cases.append({"id": "trap", "operation": _operation("trap", None), "expected_category_id": None})

    score = compare.evaluate(_stub_pipeline(), EvalSet("big", categories, cases))

    assert score.batches == 3
    assert score.failed_batches == 0
    assert score.cases == 121
    assert score.labelled == 120
    assert score.traps == 1
    assert score.traps_ok == 1
    assert score.answered_correct == score.answered == 120
    assert score.correct == 121


def test_render_shows_cost_only_with_known_prices() -> None:
    score = compare.Score(
        cases=1000,
        correct=900,
        labelled=1000,
        answered=950,
        answered_correct=900,
        batches=20,
        input_tokens=2_000_000,
        output_tokens=500_000,
        latencies_ms=[1000, 2000, 3000],
    )

    table = compare.render(
        [("a/m", score), ("b/m", score)],
        compare.parse_prices({"a/m": {"input": 10, "output": 40}, "b/m": {"input": None, "output": None}}),
    )

    rows = table.splitlines()
    assert "| a/m | 1000 | 90% | 95% | 95% |" in rows[2]
    # (2 млн × 10 + 0,5 млн × 40) / 1 млн = 40 ₽ на 1000 операций.
    assert "| 40.00 |" in rows[2]
    assert "| — |" in rows[3]
    assert "2.0 / 3.0" in rows[2]


def test_write_and_load_round_trip(tmp_path: Path) -> None:
    write_set(
        tmp_path / "history" / "x",
        [{"id": "c-01", "path": "А", "direction": "any"}],
        [{"id": "h-0001", "operation": {}, "expected_category_id": None}],
    )
    [loaded] = load_sets(tmp_path)
    assert loaded.name == "history/x"


def test_anonymize_masks_personal_data_in_category_paths() -> None:
    export = _export([])
    export["categories"][0]["path"] = "Аренда / Иванов Иван Иванович +7 (912) 345-67-89"

    categories, _ = anonymize_history(export)

    assert "Иванов" not in categories[0]["path"]
    assert "912" not in categories[0]["path"]
    assert categories[0]["path"].startswith("Аренда / ")


def _pipeline(model: str, adapter: Any) -> Pipeline:
    routing = parse_routing(
        {
            "providers": {"stub": {"type": "stub"}},
            "tasks": {compare.TASK: {"mode": "single", "models": [f"stub/{model}"]}},
        },
        {},
    )
    return Pipeline(build_registry(), LlmGateway(routing, {"stub": adapter}, retries_per_model=0))


class _AlwaysRent:
    """Модель, уверенно отвечающая «аренда» на всё, включая ловушки."""

    def complete(self, model: str, request: LlmRequest) -> LlmResponse:
        operations = json.loads(extract_data_block(request.user))["operations"]
        items = [{"operation_id": o["id"], "category_id": "rent", "confidence": 0.99} for o in operations]
        return LlmResponse(json.dumps({"items": items}), f"stub/{model}", 0, 0, 0)


_CATEGORIES = [{"id": "rent", "path": "Расходы / Аренда", "direction": "outflow"}]
_CASES: list[dict[str, Any]] = [
    {"id": "ok", "operation": _operation("ok", "Оплата аренды"), "expected_category_id": "rent"},
    {"id": "trap", "operation": _operation("trap", None), "expected_category_id": None},
]


def test_unavailable_model_counts_as_failed_batch_and_traps_are_not_passed() -> None:
    score = compare.evaluate(_pipeline("fail", StubAdapter()), EvalSet("s", _CATEGORIES, _CASES))

    assert (score.batches, score.failed_batches) == (1, 1)
    assert score.cases == 2
    assert score.correct == 0
    assert (score.traps, score.traps_ok) == (1, 0)
    assert score.labelled == 1


def test_confident_wrong_answer_on_trap_counts_against_confident_precision() -> None:
    score = compare.evaluate(_pipeline("always-rent", _AlwaysRent()), EvalSet("s", _CATEGORIES, _CASES))

    assert (score.traps, score.traps_ok) == (1, 0)
    assert (score.confident, score.confident_correct) == (2, 1)
    assert (score.answered, score.answered_correct) == (1, 1)


_TWO_CATEGORIES = [
    {"id": "rent", "path": "Расходы / Аренда", "direction": "outflow"},
    {"id": "fuel", "path": "Расходы / Топливо", "direction": "outflow"},
]


def test_evaluate_collects_errors_by_expected_and_answered_category() -> None:
    cases: list[dict[str, Any]] = [
        {"id": "f1", "operation": _operation("f1", "Бензин"), "expected_category_id": "fuel"},
        {"id": "f2", "operation": _operation("f2", "АЗС"), "expected_category_id": "fuel"},
        {"id": "r1", "operation": _operation("r1", "Оплата аренды"), "expected_category_id": "rent"},
        *_CASES[1:],
    ]

    score = compare.evaluate(_pipeline("always-rent", _AlwaysRent()), EvalSet("s", _TWO_CATEGORIES, cases))

    assert score.by_expected == {"Расходы / Топливо": 2, "Расходы / Аренда": 1, compare.NO_CATEGORY: 1}
    assert score.errors == {
        ("Расходы / Топливо", "Расходы / Аренда"): ["s:f1", "s:f2"],
        (compare.NO_CATEGORY, "Расходы / Аренда"): ["s:trap"],
    }


def test_failed_batch_is_not_an_error_by_category() -> None:
    score = compare.evaluate(_pipeline("fail", StubAdapter()), EvalSet("s", _CATEGORIES, _CASES))

    assert score.errors == {}
    assert score.by_expected == {"Расходы / Аренда": 1, compare.NO_CATEGORY: 1}


def test_score_add_merges_errors() -> None:
    total = compare.Score()
    total.add(compare.Score(cases=1, by_expected={"А": 1}, errors={("А", "Б"): ["s:1"]}))
    total.add(compare.Score(cases=2, by_expected={"А": 2}, errors={("А", "Б"): ["t:1"], ("А", "В"): ["t:2"]}))

    assert total.cases == 3
    assert total.by_expected == {"А": 3}
    assert total.errors == {("А", "Б"): ["s:1", "t:1"], ("А", "В"): ["t:2"]}


def test_render_errors_lists_most_frequent_confusions_first_with_share_and_examples() -> None:
    score = compare.Score(
        by_expected={"А": 4, "Б": 2},
        errors={("Б", "А"): ["s:1"], ("А", "Б"): ["s:2", "s:3", "s:4", "s:5"]},
    )

    lines = compare.render_errors([("a/m", score), ("b/m", compare.Score())]).splitlines()

    assert lines[0] == "Ошибки a/m:"
    assert lines[3] == "| А | Б | 4 | 100% | s:2, s:3, s:4 … |"
    assert lines[4] == "| Б | А | 1 | 50% | s:1 |"
    assert "Ошибки b/m: нет" in lines


def test_render_errors_keeps_only_top_confusions() -> None:
    errors = {("А", f"Б{n}"): [f"s:{n}"] for n in range(compare.TOP_ERRORS + 5)}
    score = compare.Score(by_expected={"А": len(errors)}, errors=errors)

    table = compare.render_errors([("a/m", score)])

    assert table.count("| А | Б") == compare.TOP_ERRORS
    assert "ещё 5 пар" in table


def test_similar_examples_prefer_same_counterparty_and_never_leak_the_case_itself() -> None:
    def case(
        case_id: str, description: str, counterparty: str | None, expected: str | None, direction: str = "outflow"
    ) -> dict[str, Any]:
        return {
            "id": case_id,
            "operation": _operation(case_id, description, counterparty, direction),
            "expected_category_id": expected,
        }

    asked = case("q", "Оплата по счёту 7", "ООО Север", "rent")
    pool = [
        asked,
        case("same-cp", "Оплата по счёту 3", "ООО Север", "rent"),
        case("words", "Оплата по счёту 9", "ООО Юг", "other"),
        case("unrelated", "Зарплата за октябрь", "ИП Иванов", "salary"),
        case("trap", "Оплата по счёту 1", "ООО Север", None),
        case("inflow", "Оплата по счёту 2", "ООО Север", "sales", direction="inflow"),
    ]

    examples = compare.similar_examples([asked], pool)

    assert [e["category_id"] for e in examples] == ["rent", "other"]
    assert all(e["description"] != "Оплата по счёту 7" for e in examples)


def test_evaluate_with_examples_sends_them_in_the_payload() -> None:
    categories = [{"id": "rent", "path": "Расходы / Аренда", "direction": "outflow"}]
    cases = [
        {
            "id": f"c{n}",
            "operation": _operation(f"c{n}", "Оплата аренды офиса", "ООО Север"),
            "expected_category_id": "rent",
        }
        for n in range(60)
    ]
    seen: list[str] = []

    class Spy(StubAdapter):
        def complete(self, model: str, request: LlmRequest) -> LlmResponse:
            seen.append(extract_data_block(request.user))
            return super().complete(model, request)

    routing = parse_routing(
        {
            "providers": {"stub": {"type": "stub"}},
            "tasks": {"categorize_transactions": {"mode": "single", "models": ["stub/categorize"]}},
        },
        {},
    )
    pipeline = Pipeline(build_registry(), LlmGateway(routing, {"stub": Spy()}, retries_per_model=0))  # type: ignore[dict-item]

    compare.evaluate(pipeline, EvalSet("s", categories, cases), with_examples=True)

    assert len(seen) == 2
    first = json.loads(seen[0])
    assert 0 < len(first["examples"]) <= compare.EXAMPLES_PER_BATCH
    assert all(e["category_id"] == "rent" for e in first["examples"])


def _dated_case(
    case_id: str, counterparty: str | None, expected: str | None, day: str, direction: str = "outflow"
) -> dict[str, Any]:
    operation = _operation(case_id, "Оплата по счёту", counterparty, direction)
    operation["date"] = day
    return {"id": case_id, "operation": operation, "expected_category_id": expected}


def test_counterparty_history_counts_other_labelled_cases_and_never_the_case_itself() -> None:
    asked = _dated_case("q", "ООО Север", "rent", "2026-10-01")
    pool = [
        asked,
        _dated_case("a", "ООО Север", "rent", "2026-09-01"),
        _dated_case("b", "ООО Север", "rent", "2026-09-15"),
        _dated_case("c", "ООО Север", "storage", "2026-08-01"),
        _dated_case("d", "ООО Север", "phone", "2026-08-20"),
        _dated_case("other-cp", "ООО Юг", "salary", "2026-09-20"),
        _dated_case("trap", "ООО Север", None, "2026-09-25"),
        _dated_case("inflow", "ООО Север", "sales", "2026-09-30", direction="inflow"),
    ]

    # По убыванию числа, при равном числе свежее раньше — как в запросе сайта.
    assert compare.counterparty_history(asked, pool) == [
        {"category_id": "rent", "count": 2, "last_date": "2026-09-15"},
        {"category_id": "phone", "count": 1, "last_date": "2026-08-20"},
        {"category_id": "storage", "count": 1, "last_date": "2026-08-01"},
    ]
    assert compare.counterparty_history(_dated_case("x", None, "rent", "2026-10-01"), pool) == []
    assert compare.counterparty_history(_dated_case("y", "ООО Запад", "rent", "2026-10-01"), pool) == []


def test_counterparty_history_keeps_the_three_most_frequent_categories() -> None:
    asked = _dated_case("q", "ООО Север", "a", "2026-10-01")
    pool = [asked] + [
        _dated_case(f"{category}{n}", "ООО Север", category, "2026-09-01")
        for category, times in (("a", 1), ("b", 4), ("c", 3), ("d", 2))
        for n in range(times)
    ]

    assert [h["category_id"] for h in compare.counterparty_history(asked, pool)] == ["b", "c", "d"]


def _spied_payloads(
    cases: list[dict[str, Any]], category_ids: tuple[str, ...], *, with_history: bool
) -> list[dict[str, Any]]:
    categories = [{"id": c, "path": f"Расходы / {c}", "direction": "outflow"} for c in category_ids]
    seen: list[dict[str, Any]] = []

    class Spy(StubAdapter):
        def complete(self, model: str, request: LlmRequest) -> LlmResponse:
            seen.append(json.loads(extract_data_block(request.user)))
            return super().complete(model, request)

    routing = parse_routing(
        {
            "providers": {"stub": {"type": "stub"}},
            "tasks": {"categorize_transactions": {"mode": "single", "models": ["stub/categorize"]}},
        },
        {},
    )
    pipeline = Pipeline(build_registry(), LlmGateway(routing, {"stub": Spy()}, retries_per_model=0))  # type: ignore[dict-item]
    compare.evaluate(pipeline, EvalSet("s", categories, cases), with_history=with_history)
    return seen


def test_evaluate_with_history_sends_it_inside_operations_only_when_asked(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.setattr(compare, "BATCH_SIZE", 2)
    cases = [
        _dated_case("c0", "ООО Север", "rent", "2026-09-01"),
        _dated_case("c1", "ООО Север", "storage", "2026-09-02"),
        _dated_case("c2", "ООО Север", "rent", "2026-09-03"),
        _dated_case("alone", "ООО Юг", "rent", "2026-09-10"),
    ]
    categories = ("rent", "storage")

    plain = _spied_payloads(cases, categories, with_history=False)
    assert all("history" not in op for payload in plain for op in payload["operations"])

    payloads = _spied_payloads(cases, categories, with_history=True)
    operations = {op["id"]: op for payload in payloads for op in payload["operations"]}
    # В проде операции одной пачки ещё не разнесены: история — только из кейсов вне пачки,
    # иначе c0 увидел бы эталонную статью соседа c1, а c1 — статью c0.
    assert operations["c0"]["history"] == [{"category_id": "rent", "count": 1, "last_date": "2026-09-03"}]
    assert operations["c1"]["history"] == [{"category_id": "rent", "count": 1, "last_date": "2026-09-03"}]
    assert "history" not in operations["alone"]


def test_single_model_pipeline_runs_the_chosen_prompt_instead_of_the_current_one() -> None:
    raw_routes = {
        "providers": {"stub": {"type": "stub"}},
        "tasks": {"categorize_transactions": {"mode": "single", "models": ["stub/categorize"]}},
    }
    payload = {
        "categories": [{"id": "rent", "path": "Расходы / Аренда", "direction": "outflow"}],
        "operations": [_operation("c1", "Оплата аренды офиса")],
    }

    current = compare.single_model_pipeline(raw_routes, "stub/categorize", {}, 1.0)
    chosen = compare.single_model_pipeline(raw_routes, "stub/categorize", {}, 1.0, prompt_version="v1")

    assert current.run(compare.TASK, compare.EVAL_COMPANY, payload).prompt_version == (
        f"categorize_transactions/{categorize.PROMPT_VERSION}"
    )
    assert chosen.run(compare.TASK, compare.EVAL_COMPANY, payload).prompt_version == "categorize_transactions/v1"

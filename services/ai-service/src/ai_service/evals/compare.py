"""Сравнение моделей на eval-наборах: «модель × точность × стоимость × задержка» (ТЗ §8).

Каждая модель гоняется отдельно (маршрут single), наборы — пачками по лимиту контракта, через
тот же pipeline, что в проде: маскирование, промпт, проверки, вердикт. Пачка без результата
(модель недоступна, блокирующая проверка) засчитывается как ошибка по всем её операциям, в том
числе по ловушкам: отсутствие ответа — не ответ «недостаточно данных».

Разбивка ошибок — пары «ожидали → ответ модели» по путям статей (id статей в наборах свои, путь
однозначен между наборами) с id кейсов, чтобы найти операцию в cases.jsonl и отличить ошибку
модели от непоследовательной ручной разметки. Сбой пачки в разбивку не попадает — он в таблице.

С `with_examples` пачка получает примеры, как в проде (`examples` во входе, текущий промпт задачи): для каждой
операции — до трёх других размеченных кейсов того же набора с тем же контрагентом или общими словами
назначения. Сам кейс в примеры не попадает: ответ не подсказывается.

С `with_history` операция получает историю контрагента (`history`), как в проде: статьи размеченных
кейсов набора вне её пачки с тем же контрагентом и направлением, до трёх по убыванию числа. Кейсы той же
пачки в историю не входят: в проде они ещё не разнесены, а их статьи — ответы соседних операций. Набор
собран по N последних операций на статью, поэтому история в нём чище боевой: замер показывает, умеет ли
модель пользоваться историей, а не точность на проде.
"""

import re
import statistics
import time
from collections import Counter
from collections.abc import Iterator
from dataclasses import dataclass, field
from typing import Any

from ai_service.core.pipeline import Pipeline
from ai_service.core.task import TaskRegistry
from ai_service.evals.sets import EvalSet
from ai_service.llm.adapters import build_adapters
from ai_service.llm.gateway import LlmGateway
from ai_service.llm.routes import parse_routing
from ai_service.llm.types import LlmUnavailableError
from ai_service.tasks.categorize_transactions import task as categorize
from ai_service.tasks.registry import build_registry

TASK = "categorize_transactions"
BATCH_SIZE = 50
EVAL_COMPANY = "0192f0a0-0000-7000-8000-0000000000c1"
# Ловушка в эталоне и ответ «недостаточно данных» у модели — одна и та же «статья».
NO_CATEGORY = "без статьи"
TOP_ERRORS = 15
EXAMPLES = 3
EXAMPLES_PER_CASE = 3
EXAMPLES_PER_BATCH = 30
HISTORY_PER_CASE = 3
_WORD = re.compile(r"[a-zа-яё]{4,}")


@dataclass(slots=True)
class Score:
    cases: int = 0
    correct: int = 0
    # Не ловушки: ответ со статьёй и верный ответ со статьёй.
    labelled: int = 0
    answered: int = 0
    answered_correct: int = 0
    traps: int = 0
    traps_ok: int = 0
    # Ответы со статьёй и уверенностью не ниже порога, включая ответы на ловушки.
    confident: int = 0
    confident_correct: int = 0
    batches: int = 0
    failed_batches: int = 0
    input_tokens: int = 0
    output_tokens: int = 0
    latencies_ms: list[int] = field(default_factory=list)
    # Кейсов по ожидаемой статье; ошибки: (ожидали, ответ) → id кейсов «набор:кейс».
    by_expected: dict[str, int] = field(default_factory=dict)
    errors: dict[tuple[str, str], list[str]] = field(default_factory=dict)

    def add(self, other: "Score") -> None:
        for name in self.__slots__:
            value = getattr(other, name)
            if isinstance(value, list):
                getattr(self, name).extend(value)
            elif isinstance(value, dict):
                merged = getattr(self, name)
                for key, item in value.items():
                    merged[key] = merged.get(key, 0 if isinstance(item, int) else []) + item
            else:
                setattr(self, name, getattr(self, name) + value)


@dataclass(frozen=True, slots=True)
class Price:
    """₽ за 1 млн токенов."""

    input: float
    output: float


def single_model_pipeline(
    raw_routes: dict[str, Any], model: str, env: dict[str, str], timeout: float, prompt_version: str | None = None
) -> Pipeline:
    """`prompt_version` — промпт задачи для замера до того, как он станет текущим в проде."""
    provider = model.split("/", 1)[0]
    raw = {
        "providers": {provider: raw_routes["providers"][provider]},
        "tasks": {TASK: {"mode": "single", "models": [model]}},
    }
    routing = parse_routing(raw, env)
    registry = build_registry() if prompt_version is None else TaskRegistry([categorize.build(prompt_version)])
    return Pipeline(registry, LlmGateway(routing, build_adapters(routing, timeout), retries_per_model=1))


def available_models(raw_routes: dict[str, Any], env: dict[str, str]) -> list[str]:
    routing = parse_routing(raw_routes, env)
    return [ref.key for ref in routing.routes[TASK].models if routing.providers[ref.provider].available]


def evaluate(pipeline: Pipeline, eval_set: EvalSet, with_examples: bool = False, with_history: bool = False) -> Score:
    spec = build_registry().get(TASK)
    if spec is None:
        raise LookupError(TASK)
    threshold = spec.confidence_threshold
    paths = {c["id"]: c["path"] for c in eval_set.categories}
    score = Score()
    for chunk in _chunks(eval_set.cases, BATCH_SIZE):
        operations = [c["operation"] for c in chunk]
        if with_history:
            # В проде операции пачки ещё не разнесены: история — только из кейсов вне пачки.
            in_chunk = {c["id"] for c in chunk}
            outside = [c for c in eval_set.cases if c["id"] not in in_chunk]
            operations = [_with_history(c, outside) for c in chunk]
        payload: dict[str, Any] = {"categories": eval_set.categories, "operations": operations}
        if with_examples:
            payload["examples"] = similar_examples(chunk, eval_set.cases)
        score.batches += 1
        predicted: dict[str, tuple[str | None, float]] = {}
        started = time.monotonic()
        try:
            outcome = pipeline.run(TASK, EVAL_COMPANY, payload)
        except LlmUnavailableError as e:
            # Таймаут, 429, недоступный провайдер: сбой пачки, сравнение продолжается.
            score.failed_batches += 1
            score.input_tokens += sum(c.input_tokens for c in e.calls)
            score.output_tokens += sum(c.output_tokens for c in e.calls)
            score.latencies_ms.append(int((time.monotonic() - started) * 1000))
        else:
            score.input_tokens += outcome.input_tokens
            score.output_tokens += outcome.output_tokens
            score.latencies_ms.append(int(outcome.trace.get("latency_ms", 0)))
            if outcome.output is None:
                score.failed_batches += 1
            else:
                predicted = {
                    i["operation_id"]: (i["category_id"], float(i["confidence"])) for i in outcome.output["items"]
                }
        for case in chunk:
            answer = predicted.get(case["id"])
            _score_case(score, case, answer, threshold)
            _record_error(score, f"{eval_set.name}:{case['id']}", case["expected_category_id"], answer, paths)
    return score


def similar_examples(chunk: list[dict[str, Any]], pool: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """Примеры для пачки: размеченные кейсы набора, похожие на её операции (контрагент, затем общие слова)."""
    in_chunk = {c["id"] for c in chunk}
    labelled = [c for c in pool if c["expected_category_id"] is not None and c["id"] not in in_chunk]
    picked: dict[str, dict[str, Any]] = {}
    for case in chunk:
        op = case["operation"]
        counterparty = op.get("counterparty")
        words = _words(op.get("description"))
        ranked = sorted(
            (
                (
                    counterparty is not None and other["operation"].get("counterparty") == counterparty,
                    len(words & _words(other["operation"].get("description"))),
                    other,
                )
                for other in labelled
                if other["operation"]["direction"] == op["direction"]
            ),
            key=lambda r: (r[0], r[1]),
            reverse=True,
        )
        for same_counterparty, common, other in ranked[:EXAMPLES_PER_CASE]:
            if same_counterparty or common > 0:
                picked.setdefault(other["id"], other)
        if len(picked) >= EXAMPLES_PER_BATCH:
            break
    return [
        {
            "direction": c["operation"]["direction"],
            "description": c["operation"].get("description"),
            "counterparty": c["operation"].get("counterparty"),
            "category_id": c["expected_category_id"],
        }
        for c in list(picked.values())[:EXAMPLES_PER_BATCH]
    ]


def counterparty_history(case: dict[str, Any], pool: list[dict[str, Any]]) -> list[dict[str, Any]]:
    """История контрагента кейса: статьи остальных размеченных кейсов с тем же контрагентом и направлением."""
    op = case["operation"]
    counterparty = op.get("counterparty")
    if counterparty is None:
        return []
    counts: Counter[str] = Counter()
    last: dict[str, str] = {}
    for other in pool:
        other_op = other["operation"]
        category = other["expected_category_id"]
        if (
            other["id"] == case["id"]
            or category is None
            or other_op.get("counterparty") != counterparty
            or other_op["direction"] != op["direction"]
        ):
            continue
        counts[category] += 1
        # Даты — ISO-строки: сравниваются как текст.
        last[category] = max(last.get(category, ""), str(other_op["date"]))
    # Как в проде: по убыванию числа, при равенстве — свежее раньше.
    ranked = sorted(sorted(counts), key=lambda c: (counts[c], last[c]), reverse=True)
    return [{"category_id": c, "count": counts[c], "last_date": last[c]} for c in ranked[:HISTORY_PER_CASE]]


def _with_history(case: dict[str, Any], pool: list[dict[str, Any]]) -> dict[str, Any]:
    history = counterparty_history(case, pool)
    return {**case["operation"], "history": history} if history else case["operation"]


def _words(text: str | None) -> set[str]:
    return set(_WORD.findall((text or "").lower()))


def render(rows: list[tuple[str, Score]], prices: dict[str, Price]) -> str:
    columns = (
        "модель",
        "кейсов",
        "точность",
        "покрытие",
        "точность ответов",
        "точность ≥ порога (доля кейсов)",
        "ловушки",
        "сбои пачек",
        "токены вход/выход",
        "₽ на 1000 операций",
        "задержка пачки p50 / p95, с",
    )
    lines = ["| " + " | ".join(columns) + " |", "|" + "---|" * len(columns)]
    for model, s in rows:
        price = prices.get(model)
        cost = "—"
        if price is not None and s.cases:
            rub = (s.input_tokens * price.input + s.output_tokens * price.output) / 1_000_000
            cost = f"{rub / s.cases * 1000:.2f}"
        lines.append(
            f"| {model} | {s.cases} | {_pct(s.correct, s.cases)} | {_pct(s.answered, s.labelled)} "
            f"| {_pct(s.answered_correct, s.answered)} "
            f"| {_pct(s.confident_correct, s.confident)} ({_pct(s.confident, s.cases)}) "
            f"| {_pct(s.traps_ok, s.traps)} | {s.failed_batches}/{s.batches} | {s.input_tokens}/{s.output_tokens} "
            f"| {cost} | {_latency(s.latencies_ms)} |"
        )
    return "\n".join(lines)


def render_errors(rows: list[tuple[str, Score]]) -> str:
    """Частые ошибки каждой модели: доля — от кейсов ожидаемой статьи, примеры — id кейсов."""
    blocks: list[str] = []
    for model, s in rows:
        if not s.errors:
            blocks.append(f"Ошибки {model}: нет")
            continue
        ordered = sorted(s.errors.items(), key=lambda kv: (-len(kv[1]), kv[0]))
        lines = [
            f"Ошибки {model}:",
            "| ожидали | ответ модели | раз | доля от кейсов статьи | кейсы |",
            "|---|---|---|---|---|",
        ]
        for (expected, answered), ids in ordered[:TOP_ERRORS]:
            examples = ", ".join(ids[:EXAMPLES]) + (" …" if len(ids) > EXAMPLES else "")
            lines.append(
                f"| {expected} | {answered} | {len(ids)} | {_pct(len(ids), s.by_expected.get(expected, 0))} "
                f"| {examples} |"
            )
        if len(ordered) > TOP_ERRORS:
            rest = ordered[TOP_ERRORS:]
            lines.append(f"ещё {len(rest)} пар, {sum(len(ids) for _, ids in rest)} ошибок")
        blocks.append("\n".join(lines))
    return "\n\n".join(blocks)


def parse_prices(raw: Any) -> dict[str, Price]:
    prices: dict[str, Price] = {}
    for model, value in (raw or {}).items():
        if isinstance(value, dict) and value.get("input") is not None and value.get("output") is not None:
            prices[model] = Price(float(value["input"]), float(value["output"]))
    return prices


def _score_case(score: Score, case: dict[str, Any], answer: tuple[str | None, float] | None, threshold: float) -> None:
    expected = case["expected_category_id"]
    is_trap = expected is None
    score.cases += 1
    score.traps += int(is_trap)
    score.labelled += int(not is_trap)
    if answer is None:
        # Нет ответа (сбой пачки, операция пропущена) — ошибка; ловушка тоже не пройдена.
        return
    category, confidence = answer
    correct = category == expected
    score.correct += int(correct)
    if is_trap:
        score.traps_ok += int(correct)
    elif category is not None:
        score.answered += 1
        score.answered_correct += int(correct)
    # Уверенный ответ со статьёй — кандидат на автоприменение, в том числе ошибочный ответ на ловушку.
    if category is not None and confidence >= threshold:
        score.confident += 1
        score.confident_correct += int(correct)


def _record_error(
    score: Score, case_ref: str, expected_id: str | None, answer: tuple[str | None, float] | None, paths: dict[str, str]
) -> None:
    expected = _path(expected_id, paths)
    score.by_expected[expected] = score.by_expected.get(expected, 0) + 1
    if answer is None or answer[0] == expected_id:
        return
    score.errors.setdefault((expected, _path(answer[0], paths)), []).append(case_ref)


def _path(category_id: str | None, paths: dict[str, str]) -> str:
    if category_id is None:
        return NO_CATEGORY
    # Статья вне дерева набора — показываем id, чтобы не потерять ошибку.
    return paths.get(category_id, category_id)


def _chunks(items: list[dict[str, Any]], size: int) -> Iterator[list[dict[str, Any]]]:
    for start in range(0, len(items), size):
        yield items[start : start + size]


def _pct(part: int, whole: int) -> str:
    return "—" if whole == 0 else f"{100 * part / whole:.0f}%"


def _latency(values: list[int]) -> str:
    if not values:
        return "—"
    ordered = sorted(values)
    p95 = ordered[min(len(ordered) - 1, round(0.95 * (len(ordered) - 1)))]
    return f"{statistics.median(ordered) / 1000:.1f} / {p95 / 1000:.1f}"

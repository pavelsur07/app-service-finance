"""Вход и выход categorize_transactions (контракт ai-task/v1, $defs categorize_*)."""

from datetime import date
from typing import Literal, Self

from pydantic import BaseModel, ConfigDict, Field, field_validator, model_validator

MAX_OPERATIONS = 50
MAX_CATEGORIES = 1000
MAX_EXAMPLES = 50
MAX_HISTORY = 3

Direction = Literal["inflow", "outflow"]


class Category(BaseModel):
    model_config = ConfigDict(extra="forbid")

    id: str = Field(min_length=1, max_length=64)
    # Путь от корня: «Операционная деятельность / Расходы / Аренда».
    path: str = Field(min_length=1, max_length=500)
    direction: Literal["inflow", "outflow", "any"]
    # «Что входит и почему» — описание статьи компании; без него модель видит только путь.
    # Пустое не передаётся модели: вход компаний без описаний не меняется.
    description: str | None = Field(default=None, min_length=1, max_length=500, exclude_if=lambda v: v is None)


class HistoryItem(BaseModel):
    """Сколько раз люди компании относили контрагента операции (то же направление) в статью."""

    model_config = ConfigDict(extra="forbid")

    category_id: str = Field(min_length=1, max_length=64)
    count: int = Field(ge=1)
    last_date: date


class Operation(BaseModel):
    model_config = ConfigDict(extra="forbid")

    id: str = Field(min_length=1, max_length=64)
    direction: Direction
    # Деньги — десятичная строка (services/AGENTS.md §1.3); модель их не считает.
    amount: str = Field(pattern=r"^\d{1,16}\.\d{2}$")
    currency: str = Field(pattern=r"^[A-Z]{3}$")
    date: date
    description: str | None = Field(default=None, max_length=1024)
    counterparty: str | None = Field(default=None, max_length=255)
    # Нет истории — нет ключа: вход операций без истории не меняется.
    history: list[HistoryItem] | None = Field(
        default=None, min_length=1, max_length=MAX_HISTORY, exclude_if=lambda v: v is None
    )

    @field_validator("history", mode="before")
    @classmethod
    def _history_is_a_list_when_given(cls, value: object) -> object:
        # Схема контракта: поле либо отсутствует, либо массив. Умолчание валидатор не проходит.
        if value is None:
            raise ValueError("history must be a list when given")
        return value


class Example(BaseModel):
    """Как компания сама разнесла похожую операцию (человек, автоправило или подтверждённая подсказка ИИ)."""

    model_config = ConfigDict(extra="forbid")

    direction: Direction
    description: str | None = Field(default=None, max_length=1024)
    counterparty: str | None = Field(default=None, max_length=255)
    category_id: str = Field(min_length=1, max_length=64)


class CategorizeInput(BaseModel):
    model_config = ConfigDict(extra="forbid")

    categories: list[Category] = Field(min_length=1, max_length=MAX_CATEGORIES)
    operations: list[Operation] = Field(min_length=1, max_length=MAX_OPERATIONS)
    examples: list[Example] = Field(default_factory=list, max_length=MAX_EXAMPLES)

    @model_validator(mode="after")
    def _unique_ids(self) -> Self:
        if len({c.id for c in self.categories}) != len(self.categories):
            raise ValueError("category ids must be unique")
        if len({o.id for o in self.operations}) != len(self.operations):
            raise ValueError("operation ids must be unique")
        known = {c.id for c in self.categories}
        if any(e.category_id not in known for e in self.examples):
            # Рассинхрон справочника и примеров у отправителя — ошибка входа, а не ответ модели.
            raise ValueError("example category ids must be in categories")
        if any(h.category_id not in known for o in self.operations for h in o.history or []):
            raise ValueError("history category ids must be in categories")
        return self


class CategorizedItem(BaseModel):
    model_config = ConfigDict(extra="forbid")

    operation_id: str
    # null — «недостаточно данных»: модель не угадывает.
    category_id: str | None
    confidence: float = Field(ge=0.0, le=1.0)


class CategorizeOutput(BaseModel):
    model_config = ConfigDict(extra="forbid")

    items: list[CategorizedItem]

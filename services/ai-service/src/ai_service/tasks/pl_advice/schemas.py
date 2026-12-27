from typing import Literal

from pydantic import BaseModel, ConfigDict, Field

Kind = Literal["LEAF_INPUT", "SUBTOTAL", "KPI"]


class Row(BaseModel):
    model_config = ConfigDict(extra="forbid")
    path: str = Field(max_length=512)
    kind: Kind
    code: str | None = Field(max_length=64)
    flow: Literal["INCOME", "EXPENSE", "NONE"]


class AdviceInput(BaseModel):
    model_config = ConfigDict(extra="forbid")
    goal: Literal["create", "edit", "formula"]
    title: str = Field(max_length=255)
    instruction: str = Field(max_length=600)
    rows: list[Row] = Field(max_length=150)


class Proposal(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)
    reason: str = Field(min_length=1, max_length=400)
    question: str | None = Field(default=None, min_length=1, max_length=300)
    duplicate: int | None = Field(default=None, ge=0, lt=150)
    name: str | None = Field(default=None, min_length=1, max_length=255)
    parent: int | None = Field(default=None, ge=0, lt=150)
    code: str | None = Field(default=None, pattern="^[A-Za-z_][A-Za-z0-9_]{0,63}$")
    type: Kind | None = None
    flow: Literal["INCOME", "EXPENSE", "NONE"] | None = None
    expense_type: Literal["variable", "opex", "other"] | None = None
    format: Literal["MONEY", "PERCENT", "RATIO", "QTY"] | None = None
    formula: str | None = Field(default=None, min_length=1, max_length=512)

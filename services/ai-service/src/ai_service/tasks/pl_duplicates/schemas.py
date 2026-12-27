from typing import Literal

from pydantic import BaseModel, ConfigDict, Field


class Row(BaseModel):
    model_config = ConfigDict(extra="forbid")
    path: str = Field(min_length=1, max_length=512)
    kind: Literal["LEAF_INPUT", "SUBTOTAL", "KPI"]


class TreeInput(BaseModel):
    model_config = ConfigDict(extra="forbid")
    rows: list[Row] = Field(min_length=2, max_length=150)


class Pair(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)
    a: int = Field(ge=0, lt=150)
    b: int = Field(ge=0, lt=150)
    reason: str = Field(min_length=1, max_length=200)


class Matches(BaseModel):
    model_config = ConfigDict(extra="forbid")
    pairs: list[Pair] = Field(max_length=12)

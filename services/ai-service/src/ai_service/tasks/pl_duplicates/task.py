"""Поиск смысловых дублей ОПиУ."""

import json
from pathlib import Path

from ai_service.core.prompt import Prompt, data_block
from ai_service.core.task import Risk, TaskSpec
from ai_service.tasks.pl_duplicates.checks import valid_pairs
from ai_service.tasks.pl_duplicates.schemas import Matches, TreeInput

TASK_TYPE = "pl_duplicates"


def build_user(inp: TreeInput) -> str:
    return data_block(json.dumps(inp.model_dump(), ensure_ascii=False))


def build() -> TaskSpec[TreeInput, Matches]:
    return TaskSpec(
        task_type=TASK_TYPE,
        input_model=TreeInput,
        output_model=Matches,
        prompt=Prompt.load(TASK_TYPE, "v1", Path(__file__).parent / "prompts"),
        risk=Risk.HIGH,
        build_user=build_user,
        checks=(valid_pairs,),
        max_tokens=2048,
    )

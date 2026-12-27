"""Подсказки к карточке статьи ОПиУ."""

import json
from pathlib import Path

from ai_service.core.prompt import Prompt, data_block
from ai_service.core.task import Risk, TaskSpec
from ai_service.tasks.pl_advice.checks import valid_proposal
from ai_service.tasks.pl_advice.schemas import AdviceInput, Proposal

TASK_TYPE = "pl_advice"


def build_user(inp: AdviceInput) -> str:
    return data_block(json.dumps(inp.model_dump(), ensure_ascii=False))


def build() -> TaskSpec[AdviceInput, Proposal]:
    return TaskSpec(
        task_type=TASK_TYPE,
        input_model=AdviceInput,
        output_model=Proposal,
        prompt=Prompt.load(TASK_TYPE, "v1", Path(__file__).parent / "prompts"),
        risk=Risk.HIGH,
        build_user=build_user,
        checks=(valid_proposal,),
        max_tokens=1024,
    )

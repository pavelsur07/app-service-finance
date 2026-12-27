from ai_service.tasks.pl_advice.schemas import AdviceInput, Proposal
from ai_service.verification.checks import CheckContext, CheckResult, Severity


def valid_proposal(inp: AdviceInput, out: Proposal, _ctx: CheckContext) -> CheckResult:
    valid = bool(out.reason.strip())
    if out.parent is not None:
        valid &= out.parent < len(inp.rows) and inp.rows[out.parent].kind == "SUBTOTAL"
    if out.duplicate is not None:
        valid &= out.duplicate < len(inp.rows)
    if inp.goal != "create":
        valid &= out.code is None and out.flow is None
    if out.code:
        valid &= out.code.upper() not in {
            "VAT_RATE",
            "TAX_RATE",
            "FX_DIFFERENCE",
            *((r.code or "").upper() for r in inp.rows),
        }
    if inp.goal == "formula":
        valid &= bool(out.question or (out.formula and "/" not in out.formula))
    else:
        valid &= out.formula is None
    return CheckResult("allowed_proposal", valid, Severity.BLOCK)

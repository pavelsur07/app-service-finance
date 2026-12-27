from ai_service.tasks.pl_duplicates.schemas import Matches, TreeInput
from ai_service.verification.checks import CheckContext, CheckResult, Severity


def valid_pairs(inp: TreeInput, out: Matches, _ctx: CheckContext) -> CheckResult:
    seen: set[tuple[int, int]] = set()
    for pair in out.pairs:
        a, b = sorted((pair.a, pair.b))
        if (
            a == b
            or b >= len(inp.rows)
            or (a, b) in seen
            or not pair.reason.strip()
            or inp.rows[a].kind != inp.rows[b].kind
        ):
            return CheckResult("pairs", False, Severity.BLOCK)
        seen.add((a, b))
    return CheckResult("pairs", True, Severity.BLOCK)

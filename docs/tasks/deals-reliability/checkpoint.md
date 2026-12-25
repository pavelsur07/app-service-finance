## Current checkpoint

**Phase:** handoff
**Status:** done
**Stage base commit:** 2b69cbdac

### Checks and baseline
- Deals 65/65, unit, PHPStan, CS, strict types, Twig — без ошибок

### Review status
- internal: BLOCKER 0, IMPORTANT 0, MINOR 4 — исправлены
- external (Codex, 1 раунд): REVIEW_GREEN, MINOR 2 — исправлены, без повторного раунда

### Follow-up
- огромные числа переполняют numeric(18,2) и дают 500; `NumberType` ведёт сумму через float (заметно от ~10 трлн)
- повтор формы после удаления строки создаёт её заново

### Exact next action
- merge + deploy по решению Владельца, затем отдельный PR: карточка сделки на React с правкой черновика

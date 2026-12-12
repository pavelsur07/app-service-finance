#!/usr/bin/env python3
"""Regroup ARCHITECTURE.md by module without rewriting section text.

Usage: regroup.py <src ARCHITECTURE.md> <out ARCHITECTURE.md> <out changelog.md> [--plan]

Blocks (a heading of level 2/3 with its body) are moved verbatim. Only heading
levels change, and only where a former top-level section becomes a module
subsection. verify.py proves that no content line is lost.
"""
import re
import sys

SRC, OUT, CHANGELOG = sys.argv[1], sys.argv[2], sys.argv[3]
PLAN_ONLY = '--plan' in sys.argv

lines = open(SRC, encoding='utf-8').read().split('\n')
if lines and lines[-1] == '':
    lines.pop()

# ---------- parse ----------
nodes = []  # dict(level, title, head, body[list], parent(idx|None), line)
preamble = []
in_code = False
cur = None
for no, l in enumerate(lines, 1):
    if l.lstrip().startswith('```'):
        in_code = not in_code
    m = None if in_code else re.match(r'^(#{2,3}) (.+)$', l)
    if m:
        level = len(m.group(1))
        parent = None
        if level == 3:
            for i in range(len(nodes) - 1, -1, -1):
                if nodes[i]['level'] == 2:
                    parent = i
                    break
        cur = dict(level=level, title=m.group(2).strip(), body=[], parent=parent, line=no)
        nodes.append(cur)
    elif cur is None:
        preamble.append(l)
    else:
        cur['body'].append(l)
assert not in_code, 'unbalanced code fence'


def strip_tail(body):
    """Drop trailing blank lines and '---' separators."""
    b = list(body)
    while b and (b[-1].strip() == '' or b[-1].strip() == '---'):
        b.pop()
    while b and b[0].strip() == '':
        b.pop(0)
    return b


for n in nodes:
    n['body'] = strip_tail(n['body'])

# ---------- classification ----------
MODULES = [
    'Analytics', 'Api', 'Balance', 'BankSync', 'Billing', 'Budget', 'Cash', 'Company',
    'Finance', 'Ingestion', 'Inventory', 'Marketplace', 'MarketplaceAds',
    'MarketplaceAnalytics', 'MarketplaceEconomics', 'MarketplaceFunnel',
    'MarketplaceOperations', 'MarketplaceOrders', 'MarketplaceOzon',
    'MarketplacePlProjection', 'MarketplaceQuality', 'MarketplaceRawFacts',
    'MarketplaceSalesPlan', 'MarketplaceWb', 'Mcp', 'MoySklad', 'OneC',
    'ServiceGateway', 'Settlement', 'Telegram',
]

# Cross-cutting top-level sections, in output order: key -> heading text.
CROSS = [
    ('modules', 'Модули (`src/`)'),
    ('entity-status', 'Entity — статус миграции на `string $companyId`'),
    ('shared', 'Shared-сервисы (доступны во всех модулях)'),
    ('tagged', 'Tagged Services — текущие группы'),
    ('firewall', 'Firewall и роли безопасности'),
    ('module-roles', 'Модульные роли доступа (`src/Company/Security/`)'),
    ('routes', 'Маршруты — конвенция'),
    ('api-docs', 'API Documentation'),
    ('messenger-workers', 'Messenger: транспорты и воркеры'),
    ('messenger-failed', 'Messenger: очередь `failed` и её мониторинг (R-03)'),
    ('redis', 'Redis — три назначения'),
    ('cron', 'Cron-задачи'),
    ('config', 'Конфигурация — где что лежит'),
    ('encryption', 'Чувствительные данные — шифрование'),
    ('adr', 'ADR — Architecture Decision Records'),
    ('legacy-refactor', 'Рефакторинг legacy — приоритеты'),
]
CROSS_KEYS = {k for k, _ in CROSS}

# Former level-2 sections: title -> (target, mode)
#   mode 'self'   : the node IS the cross-cutting top-level section (children follow it)
#   mode 'module' : becomes a ### subsection of the module, children demoted to ####
#   mode 'container' : heading dropped, children classified one by one
#   mode 'drop'   : removed (stub)
L2 = {
    'Модули (`src/`)': ('modules', 'self'),
    'Entity — статус миграции на `string $companyId`': ('entity-status', 'self-nochildren'),
    'Facade — публичные методы': (None, 'container'),
    'Repository — ключевые методы MarketplaceAds': ('MarketplaceAds', 'module'),
    'Query — MarketplaceAds': ('MarketplaceAds', 'module'),
    'Query — Marketplace': ('Marketplace', 'module'),
    'Query — Inventory': ('Inventory', 'module'),
    'Telegram: фасад для других модулей': ('Telegram', 'module'),
    'Telegram → Cash: контракт интеграции': ('Telegram', 'module'),
    'Enum — актуальные значения': (None, 'container'),
    'Exceptions — MarketplaceAds': ('MarketplaceAds', 'module'),
    'Shared-сервисы (доступны во всех модулях)': ('shared', 'self'),
    'Tagged Services — текущие группы': ('tagged', 'self'),
    'Firewall и роли безопасности': ('firewall', 'self'),
    'Модульные роли доступа (`src/Company/Security/`)': ('module-roles', 'self'),
    'API Documentation': ('api-docs', 'self'),
    'Маршруты — конвенция': ('routes', 'self-nochildren'),
    'Inventory — Ozon stock normalization': ('Inventory', 'module'),
    'Inventory — Wildberries FBW stock normalization': ('Inventory', 'module'),
    'Messenger routing — Inventory': ('Inventory', 'module'),
    'Messenger routing — Marketplace (WB financial report day)': ('Marketplace', 'module'),
    'Messenger: очередь `failed` и её мониторинг (R-03)': ('messenger-failed', 'self'),
    'Redis — три назначения': ('redis', 'self'),
    'Диагностика производительности Marketplace M1': ('Marketplace', 'module'),
    'Конфигурация — где что лежит': ('config', 'self'),
    'Рефакторинг legacy — приоритеты': ('legacy-refactor', 'self'),
    'Решения принятых в Projects-чатах': (None, 'drop'),
    'Cron-задачи': ('cron', 'self'),
    'Чувствительные данные — шифрование': ('encryption', 'self'),
    'Changelog': (None, 'changelog'),
    'ADR — Architecture Decision Records': ('adr', 'self'),
    'Api — внешние Bearer-ключи и подготовленные права (api-management)': ('Api', 'module'),
    'MoySklad: подключение и проверка доступа': ('MoySklad', 'module'),
    'Settlement: ядро взаиморасчётов': ('Settlement', 'module-nochildren'),
}

# Explicit owners for level-3 nodes that are classified one by one.
L3_EXACT = {
    'Справочник проектов (`Company`)': 'Company',
    'Справочник контрагентов (`Company`)': 'Company',
    'Cash transaction auto-rule governance': 'Cash',
    'Analytics dashboard: валюта Cash-виджетов': 'Analytics',
    'Legacy dashboard: динамика остатка': 'Analytics',
    'Онбординг компании: `CompanyCreatedEvent` и дозаполнение': 'Company',
    'Удаление компании: запрос, срок ожидания, восстановление': 'Company',
    'Company → Cash: системные статьи ДДС и денежные счета по `CompanyCreatedEvent`': 'Cash',
    'BankSync → Cash: загрузка выписки': 'BankSync',
    'Cash → Analytics: событие `CashTransactionsChanged`': 'Cash',
    'Пользовательский MCP (`src/Mcp`)': 'Mcp',
    '`UnitEconomyCostMapping` — поля': 'MarketplaceAnalytics',
    '`MarketplaceConnection` — поля': 'Marketplace',
    '`InventorySnapshotSession` — поля': 'Inventory',
    '`InventoryRawSnapshot` — поля': 'Inventory',
    '`StockSnapshot` — поля': 'Inventory',
    '`Location` — Inventory': 'Inventory',
    '`AdLoadJob` — поля': 'MarketplaceAds',
    '`AdChunkProgress` — поля': 'MarketplaceAds',
    '`OzonAdPendingReport` — поля': 'MarketplaceAds',
    '`AdScheduledBatch` — поля': 'MarketplaceAds',
    '`src/Company/Security/Module.php`': 'module-roles',
    '`src/Company/Security/AccessLevel.php`': 'module-roles',
    'Inventory routes': 'Inventory',
    'Settlement source contracts': 'Settlement',
    'Settlement HTTP/UI': 'Settlement',
    'OneC — подключение Бухгалтерии предприятия 3.0 и приём пакетов': 'OneC',
}


def classify_l3(title):
    if title in L3_EXACT:
        return L3_EXACT[title]
    m = re.match(r'^([A-Za-z]+)\s*:', title)  # "Cash: ...", "Finance: ..."
    if m and m.group(1) in MODULES:
        return m.group(1)
    m = re.search(r'src/([A-Za-z]+)[/`)]', title)
    if m:
        mod = m.group(1)
        if mod == 'Shared':
            return 'shared'
        if mod in MODULES:
            return mod
    raise SystemExit(f'UNCLASSIFIED level-3 section: {title!r}')


# target -> list of (node, heading_level) in output order
placed = {k: [] for k in list(CROSS_KEYS) + MODULES}
changelog_node = None
dropped = []
notes = []  # intro notes of dissolved containers

for idx, n in enumerate(nodes):
    if n['level'] != 2:
        continue
    if n['title'] not in L2:
        raise SystemExit(f'UNMAPPED level-2 section: {n["title"]!r}')
    target, mode = L2[n['title']]
    children = [c for c in nodes if c['parent'] == idx]
    if mode == 'changelog':
        changelog_node = n
        assert not children
    elif mode == 'drop':
        dropped.append(n)
        assert not children
    elif mode == 'container':
        if n['body']:
            notes.append(n)
        for c in children:
            placed[classify_l3(c['title'])].append((c, 3))
    elif mode in ('self', 'self-nochildren'):
        placed[target].append((n, 2))
        for c in children:
            if mode == 'self':
                placed[target].append((c, 3))
            else:
                placed[classify_l3(c['title'])].append((c, 3))
    elif mode in ('module', 'module-nochildren'):
        placed[target].append((n, 3))
        for c in children:
            if mode == 'module':
                placed[target].append((c, 4))
            else:
                t = classify_l3(c['title'])
                placed[t].append((c, 4 if t == target else 3))
    else:
        raise SystemExit(mode)

if PLAN_ONLY:
    for key, title in CROSS:
        print(f'## {title}')
        for n, lvl in placed[key]:
            if lvl > 2:
                print(f'   {"#" * lvl} {n["title"][:90]}')
    for mod in MODULES:
        print(f'## Модуль {mod}  [{sum(len(chr(10).join(n["body"])) for n, _ in placed[mod])} симв.]')
        for n, lvl in placed[mod]:
            print(f'   {"#" * lvl} {n["title"][:90]}')
    print('DROPPED:', [d['title'] for d in dropped])
    print('NOTES:', [(x['title'], x['body']) for x in notes])
    sys.exit(0)


# ---------- emit ----------
def shift_inner(body, delta):
    """Demote #### headings inside a block when the block itself is demoted."""
    if delta <= 0:
        return body
    out, code = [], False
    for l in body:
        if l.lstrip().startswith('```'):
            code = not code
        if not code and re.match(r'^#{4,5} ', l):
            l = '#' * delta + l
        out.append(l)
    return out


def emit_block(out, n, level):
    delta = level - n['level']
    out.append('#' * level + ' ' + n['title'])
    out.append('')
    body = shift_inner(n['body'], delta)
    if body:
        out.extend(body)
        out.append('')


HEADER = open(sys.argv[4], encoding='utf-8').read().rstrip('\n').split('\n') if len(sys.argv) > 4 and not sys.argv[4].startswith('--') else preamble

out = list(HEADER)
while out and out[-1].strip() in ('', '---'):
    out.pop()
out.append('')

for key, title in CROSS:
    items = sorted(placed[key], key=lambda it: it[1] != 2)  # the ## node first, then its ### blocks in file order
    if key == 'messenger-workers':
        continue  # produced by the cron split below
    if not items:
        raise SystemExit(f'empty cross section {key}')
    for n, lvl in items:
        if key == 'cron' and lvl == 2:
            # split "Messenger: транспорты и воркеры" out of the cron section
            body = n['body']
            cut = next(i for i, l in enumerate(body) if l.startswith('**Messenger: транспорты и воркеры**'))
            workers = strip_tail(body[cut:])
            assert workers[0].startswith('**Messenger: транспорты и воркеры** (источник')
            workers[0] = 'Источник — `config/packages/messenger.yaml`, `docker-compose*.yml`.'
            cron_body = strip_tail(body[:cut])
            mw = dict(level=2, title='Messenger: транспорты и воркеры', body=workers)
            emit_block(out, mw, 2)
            failed = placed['messenger-failed']
            for fn, fl in failed:
                emit_block(out, fn, fl)
            for rn, rl in placed['redis']:
                emit_block(out, rn, rl)
            emit_block(out, dict(level=2, title=n['title'], body=cron_body), 2)
        elif key in ('messenger-failed', 'redis'):
            continue  # emitted next to the workers section
        else:
            emit_block(out, n, lvl)

for mod in MODULES:
    items = placed[mod]
    if not items:
        continue
    out.append(f'## Модуль {mod}')
    out.append('')
    for n, lvl in items:
        emit_block(out, n, lvl)

while out and out[-1] == '':
    out.pop()
open(OUT, 'w', encoding='utf-8').write('\n'.join(out) + '\n')

cl = ['# Changelog архитектуры — VashFinDir', '',
      '> История изменений контрактов из `ARCHITECTURE.md`: одна строка на изменение, новые — сверху.',
      '> Текущее состояние контрактов — в `ARCHITECTURE.md`; здесь только история.', '']
cl.extend(changelog_node['body'])
open(CHANGELOG, 'w', encoding='utf-8').write('\n'.join(cl) + '\n')
print('ok: blocks', len(nodes), 'dropped', [d['title'] for d in dropped], 'notes', [x['title'] for x in notes])

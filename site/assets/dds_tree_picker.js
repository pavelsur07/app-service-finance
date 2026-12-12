/**
 * Виджет «Статья ДДС»: выбор листа дерева (любая глубина групп) с поиском.
 * Эталон: docs/design-system/components/dds-tree-picker/, SPEC §3.
 *
 * Прогрессивное улучшение: исходный <select> (ChoiceType) остаётся в форме,
 * он же источник значения и граница допустимых значений при submit. Без JS
 * работает обычный select. Разметка — templates/partials/_dds_tree_picker.html.twig:
 *   <div data-dds-picker data-tree='[{"id","name","children":[…]}|{"id","name","flow"}]'
 *        data-placeholder="Не распределено"
 *        data-direction-source='[name="…[direction]"]' data-dir-in-value="0" data-dir-out-value="1">
 *     <select class="dds-picker__native" name="…">…</select>
 *   </div>
 *
 * Правила: выбрать можно только лист (узел без children), группа лишь
 * раскрывается; id листа == value option; flow листа "in" | "out" | "both";
 * при выбранном направлении показываются подходящие и "both"; при смене
 * направления несовместимая статья сбрасывается с заметкой.
 * События: `change` на select; `dds-picker:reset` на корне ({id, name, reason}).
 * Тексты узлов — только через textContent.
 *
 * Несколько экземпляров (строки коллекции): дерево одно на страницу —
 * `data-tree-source` (селектор <script type="application/json">) вместо `data-tree`;
 * открыт один popover за раз; `observeDdsTreePickers()` подключает виджет к
 * строкам, добавленным позже (data-prototype), и отключает у удалённых.
 * Подписи: `data-noun`, `data-not-found`, `data-flow-labels` ({in, out}),
 * `data-path-below` — путь листа строкой под полем.
 * `data-pick="any"` — выбирается любой узел, не только лист (поле «Родитель»):
 * группа раскрывается шевроном, щелчок по строке выбирает её.
 *
 * Окно — position: fixed от поля (не обрезается таблицей с прокруткой): вниз, если
 * помещается, иначе туда, где места больше; ширина 440 px, не уже поля и не шире экрана.
 */
import { placePopover } from './placement.js';

const POP_WIDTH = 440;
const SVG_NS = 'http://www.w3.org/2000/svg';
const FLOW_LABEL = { in: 'Приток', out: 'Отток', both: '' };

function icon(path, size = 14, extraClass = '') {
  const svg = document.createElementNS(SVG_NS, 'svg');
  svg.setAttribute('width', size);
  svg.setAttribute('height', size);
  svg.setAttribute('viewBox', '0 0 24 24');
  svg.setAttribute('fill', 'none');
  svg.setAttribute('stroke', 'currentColor');
  svg.setAttribute('stroke-width', '2');
  svg.setAttribute('stroke-linecap', 'round');
  svg.setAttribute('stroke-linejoin', 'round');
  svg.setAttribute('aria-hidden', 'true');
  if (extraClass) svg.setAttribute('class', extraClass);
  const p = document.createElementNS(SVG_NS, 'path');
  p.setAttribute('d', path);
  svg.appendChild(p);
  return svg;
}

function el(tag, attrs = {}, ...kids) {
  const node = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    node.setAttribute(k, v === true ? '' : v);
  }
  kids.flat().forEach((k) => node.append(k));
  return node;
}

let uidSeq = 0;
let openPicker = null;
const treeSources = new Map();

function readTree(root) {
  const source = root.dataset.treeSource;
  if (!source) return JSON.parse(root.dataset.tree || '[]');
  if (!treeSources.has(source)) {
    const node = document.querySelector(source);
    treeSources.set(source, node ? JSON.parse(node.textContent || '[]') : []);
  }
  return treeSources.get(source);
}

export class DdsTreePicker {
  constructor(root) {
    this.root = root;
    this.select = root.querySelector('select');
    this.tree = readTree(root);
    this.placeholder = root.dataset.placeholder || 'Не распределено';
    // Виджет годится и для плоских справочников (ЦФО): подписи — из data-noun / data-empty-note.
    this.noun = root.dataset.noun || 'статью';
    this.emptyNote = root.dataset.emptyNote ?? 'Без статьи операция попадёт в «Не распределено».';
    this.notFound = root.dataset.notFound || (root.dataset.noun ? 'Ничего не найдено. Проверьте название' : 'Статья не найдена. Проверьте название');
    this.flowLabels = { ...FLOW_LABEL, ...JSON.parse(root.dataset.flowLabels || '{}') };
    this.pathBelow = root.hasAttribute('data-path-below');
    this.selectAny = root.dataset.pick === 'any';
    this.dirSelector = root.dataset.directionSource || '';
    this.inValue = root.dataset.dirInValue ?? 'in';
    this.outValue = root.dataset.dirOutValue ?? 'out';
    uidSeq += 1;
    this.uid = `ddsp-${uidSeq}`;
    this.state = { open: false, q: '', cursor: -1, showAll: false, collapsed: new Set(), note: '' };
    this.byId = new Map();
    this.index(this.tree, []);
    this.buildDom();
    this.bind();
    this.syncField();
  }

  /* ---------- данные ---------- */
  index(nodes, trail) {
    nodes.forEach((n) => {
      if (n.children) {
        if (this.selectAny) this.byId.set(String(n.id), { node: n, path: trail.join(' › ') });
        this.index(n.children, trail.concat(n.name));
      } else this.byId.set(String(n.id), { node: n, path: trail.join(' › ') });
    });
  }

  get direction() {
    if (!this.dirSelector) return '';
    let v = '';
    document.querySelectorAll(this.dirSelector).forEach((n) => {
      const active = n.type === 'radio' || n.type === 'checkbox' ? n.checked : true;
      if (active && !v) v = n.value;
    });
    if (v === '') return '';
    if (v === this.inValue) return 'in';
    if (v === this.outValue) return 'out';
    return '';
  }

  get value() {
    return this.select ? this.select.value : '';
  }

  get disabled() {
    return !!this.select && this.select.disabled;
  }

  get canClear() {
    return !!this.select && [...this.select.options].some((o) => o.value === '');
  }

  flowOk(n) {
    const d = this.direction;
    return this.state.showAll || !d || n.flow === 'both' || n.flow === d;
  }

  /* ---------- DOM ---------- */
  buildDom() {
    // Подпись поля указывает на скрытый select: связываем её с кнопкой виджета.
    this.labelEl = this.select?.id ? document.querySelector(`label[for="${CSS.escape(this.select.id)}"]`) : null;
    if (this.labelEl && !this.labelEl.id) this.labelEl.id = `${this.uid}-label`;
    const labelId = this.labelEl?.id || null;
    this.valueEl = el('span', { class: 'dds-field__value' });
    this.pathEl = el(this.pathBelow ? 'div' : 'span', { class: this.pathBelow ? 'dds-field__path dds-field__path--below' : 'dds-field__path' });
    // Длинный путь обрезается с начала («… › Аренда»): контейнер rtl, текст внутри — ltr.
    this.pathText = el('span', { dir: 'ltr' });
    this.pathEl.append(this.pathText);
    this.btn = el(
      'button',
      {
        type: 'button',
        class: 'dds-field__main',
        'aria-haspopup': 'dialog',
        'aria-expanded': 'false',
        'aria-controls': `${this.uid}-pop`,
        'aria-labelledby': labelId ? `${labelId} ${this.uid}-value` : null,
      },
      this.valueEl,
      this.pathBelow ? '' : this.pathEl,
      icon('M6 9l6 6 6-6', 14, 'dds-field__chev'),
    );
    this.valueEl.id = `${this.uid}-value`;
    this.clearBtn = el(
      'button',
      { type: 'button', class: 'dds-field__clear', 'aria-label': `Очистить ${this.noun}`, hidden: true },
      icon('M6 6l12 12M18 6L6 18'),
    );
    this.field = el('div', { class: 'dds-field' }, this.btn, this.clearBtn);
    this.noteEl = el('div', { class: 'dds-field__note', role: 'status', hidden: true });

    this.input = el('input', {
      type: 'search',
      class: 'dds-pop__input',
      placeholder: `Найти ${this.noun}`,
      autocomplete: 'off',
      'aria-label': `Найти ${this.noun} по названию`,
      role: 'combobox',
      'aria-expanded': 'true',
      'aria-controls': `${this.uid}-tree`,
      'aria-autocomplete': 'list',
    });
    const search = el('div', { class: 'dds-pop__search' }, icon('M21 21l-4.3-4.3M11 18a7 7 0 100-14 7 7 0 000 14z', 16), this.input);
    this.dirNote = el('span');
    this.dirToggle = el('button', { type: 'button', class: 'dds-link' });
    this.expandBtn = el('button', { type: 'button', class: 'dds-link' }, 'Развернуть всё');
    this.collapseBtn = el('button', { type: 'button', class: 'dds-link' }, 'Свернуть всё');
    const hasGroups = this.collectGroups(this.tree).length > 0;
    this.meta = el(
      'div',
      { class: 'dds-pop__meta', hidden: !hasGroups && !this.dirSelector },
      el('span', {}, this.dirNote, ' ', this.dirToggle),
      hasGroups ? el('span', {}, this.expandBtn, ' · ', this.collapseBtn) : '',
    );
    const label = labelId ? document.getElementById(labelId)?.textContent.trim() : '';
    this.treeEl = el('div', { class: 'dds-tree', role: 'tree', id: `${this.uid}-tree`, 'aria-label': label || 'Статьи ДДС' });
    this.pop = el(
      'div',
      { class: 'dds-pop', id: `${this.uid}-pop`, role: 'dialog', 'aria-label': label ? `Выбор: ${label}` : 'Выбор статьи ДДС', hidden: true },
      el('div', { class: 'dds-pop__head' }, search, this.meta),
      this.treeEl,
      el('div', { class: 'dds-pop__foot' }, el('span', {}, '↑ ↓ — выбрать · Enter — подтвердить'), el('span', {}, 'Esc — закрыть')),
    );
    this.root.append(this.field, this.pathBelow ? this.pathEl : '', this.noteEl, this.pop);
    this.root.classList.add('is-ready');
  }

  /* ---------- события ---------- */
  bind() {
    this.btn.addEventListener('click', () => (this.state.open ? this.close(true) : this.openPop()));
    this.clearBtn.addEventListener('click', () => {
      this.setValue('', true);
      this.btn.focus();
    });
    this.input.addEventListener('input', () => {
      this.state.q = this.input.value;
      this.state.cursor = -1;
      this.render();
    });
    this.input.addEventListener('keydown', (e) => this.onKey(e));
    this.dirToggle.addEventListener('click', () => {
      this.state.showAll = !this.state.showAll;
      this.render();
    });
    this.expandBtn.addEventListener('click', () => {
      this.state.collapsed.clear();
      this.render();
    });
    this.collapseBtn.addEventListener('click', () => {
      this.collectGroups(this.tree).forEach((id) => this.state.collapsed.add(id));
      this.render();
    });
    this.onReflow = (e) => {
      // Прокрутка самого списка окно не двигает: пересчёт сбросил бы её позицию.
      if (!e || !(e.target instanceof Node) || !this.pop.contains(e.target)) this.place(true);
    };
    this.onDocDown = (e) => {
      if (this.state.open && !this.root.contains(e.target)) this.close(false);
    };
    document.addEventListener('mousedown', this.onDocDown);
    this.pop.addEventListener('keydown', (e) => {
      if (e.key === 'Escape') {
        e.preventDefault();
        this.close(true);
      }
    });
    if (this.dirSelector) {
      this.onDir = () => this.onDirectionChange();
      document.querySelectorAll(this.dirSelector).forEach((n) => n.addEventListener('change', this.onDir));
    }
    if (this.select) this.select.addEventListener('change', () => this.syncField());
    if (this.labelEl) {
      this.labelEl.addEventListener('click', (e) => {
        e.preventDefault();
        this.btn.focus();
      });
    }
  }

  destroy() {
    if (openPicker === this) openPicker = null;
    this.unlisten();
    document.removeEventListener('mousedown', this.onDocDown);
    if (this.onDir) document.querySelectorAll(this.dirSelector).forEach((n) => n.removeEventListener('change', this.onDir));
  }

  collectGroups(nodes, acc = []) {
    nodes.forEach((n) => {
      if (n.children) {
        acc.push(String(n.id));
        this.collectGroups(n.children, acc);
      }
    });
    return acc;
  }

  openPop() {
    if (this.disabled) return;
    if (openPicker && openPicker !== this) openPicker.close(false);
    openPicker = this;
    this.state.open = true;
    this.state.q = '';
    this.state.cursor = -1;
    this.input.value = '';
    this.pop.hidden = false;
    this.btn.setAttribute('aria-expanded', 'true');
    this.side = null;
    this.render();
    window.addEventListener('scroll', this.onReflow, { capture: true, passive: true });
    window.addEventListener('resize', this.onReflow);
    this.input.focus({ preventScroll: true });
    const sel = this.treeEl.querySelector('[aria-selected="true"]');
    if (sel) sel.scrollIntoView({ block: 'nearest' });
  }

  close(returnFocus) {
    if (openPicker === this) openPicker = null;
    this.state.open = false;
    this.pop.hidden = true;
    this.btn.setAttribute('aria-expanded', 'false');
    this.unlisten();
    if (returnFocus) this.btn.focus();
  }

  unlisten() {
    window.removeEventListener('scroll', this.onReflow, { capture: true });
    window.removeEventListener('resize', this.onReflow);
  }

  /**
   * Ставит открытое окно у поля: высота и ширина — по свободному месту экрана. Сторона
   * выбирается при открытии и при прокрутке/ресайзе (`reflow`), а не при каждой перерисовке:
   * иначе окно перескакивало бы под поле, пока в поиске сокращается список.
   */
  place(reflow = false) {
    if (!this.state.open) return;
    const view = document.documentElement;
    const anchor = this.field.getBoundingClientRect();
    // Поле ушло за экран (страницу прокрутили) — окно не висит над чужим содержимым.
    if (anchor.bottom < 0 || anchor.top > view.clientHeight) {
      this.close(false);
      return;
    }
    if (reflow) this.side = null;
    const s = this.pop.style;
    s.maxHeight = '';
    const p = placePopover({
      anchor,
      height: this.pop.offsetHeight,
      width: POP_WIDTH,
      viewport: { width: view.clientWidth, height: view.clientHeight },
      side: this.side || undefined,
    });
    this.side = p.up ? 'up' : 'down';
    s.top = p.top === null ? 'auto' : `${p.top}px`;
    s.bottom = p.bottom === null ? 'auto' : `${p.bottom}px`;
    s.left = `${p.left}px`;
    s.width = `${p.width}px`;
    s.maxHeight = `${p.maxHeight}px`;
    this.pop.classList.toggle('is-up', p.up);
  }

  setValue(id, fire) {
    if (!this.select) return;
    this.select.value = id;
    this.state.note = '';
    this.syncField();
    if (fire) this.select.dispatchEvent(new Event('change', { bubbles: true }));
  }

  syncField() {
    const cur = this.byId.get(String(this.value));
    // Сохранённое значение вне листьев дерева (группа, статья другой структуры) не
    // прячется за плейсхолдером: показываем текст варианта select'а как есть.
    const legacy = !cur && this.value !== '' ? this.select?.selectedOptions[0]?.textContent.replace(/^[\s\u00a0—-]+/, '') : '';
    this.valueEl.textContent = cur ? cur.node.name : legacy || this.placeholder;
    this.valueEl.classList.toggle('is-empty', !cur && !legacy);
    this.pathText.textContent = cur ? cur.path : '';
    this.pathEl.hidden = !(cur && cur.path);
    this.btn.title = cur && cur.path ? `${cur.path} › ${cur.node.name}` : '';
    this.btn.disabled = this.disabled;
    this.field.classList.toggle('is-disabled', this.disabled);
    this.field.classList.toggle('is-invalid', !!this.select?.classList.contains('is-invalid'));
    this.clearBtn.hidden = !(cur && this.canClear) || this.disabled;
    const note = this.state.note || (!cur ? this.emptyNote : '');
    this.noteEl.textContent = note;
    this.noteEl.hidden = !note;
    this.noteEl.classList.toggle('is-warn', !!this.state.note);
  }

  onDirectionChange() {
    const cur = this.byId.get(String(this.value));
    const d = this.direction;
    if (cur && d && cur.node.flow !== 'both' && cur.node.flow !== d && this.canClear) {
      const note = `Статья «${cur.node.name}» не подходит для ${d === 'in' ? 'притока' : 'оттока'} и сброшена. Выберите другую.`;
      this.setValue('', true);
      this.state.note = note;
      this.syncField();
      this.root.dispatchEvent(
        new CustomEvent('dds-picker:reset', { detail: { id: String(cur.node.id), name: cur.node.name, reason: 'direction' } }),
      );
    }
    if (this.state.open) this.render();
  }

  /* ---------- построение строк ---------- */
  build(nodes, depth, force, q) {
    const rows = [];
    let count = 0;
    nodes.forEach((n) => {
      const at = q ? n.name.toLowerCase().indexOf(q) : -1;
      if (n.children) {
        const sub = this.build(n.children, depth + 1, force || at >= 0, q);
        const self = this.selectAny && (!q || force || at >= 0);
        if (!sub.count && !self) return;
        const open = q ? true : !this.state.collapsed.has(String(n.id));
        // В режиме «любой узел» группа выбирается, только если сама подходит под поиск:
        // иначе Enter по первой строке выбрал бы предка найденной статьи.
        rows.push({ group: true, node: n, depth, count: sub.count, open, at, pickable: self });
        if (open) rows.push(...sub.rows);
        count += sub.count + (self ? 1 : 0);
      } else {
        if (!this.flowOk(n)) return;
        if (q && !force && at < 0) return;
        count += 1;
        rows.push({ leaf: true, node: n, depth, at, pickable: true });
      }
    });
    return { rows, count };
  }

  render() {
    const q = this.state.q.trim().toLowerCase();
    const { rows } = this.build(this.tree, 0, false, q);
    const d = this.direction;
    this.dirNote.textContent = d ? (this.state.showAll ? 'Показаны все статьи.' : `Статьи для ${d === 'in' ? 'притока' : 'оттока'}.`) : '';
    this.dirToggle.textContent = d ? (this.state.showAll ? 'Только подходящие' : 'Показать все') : '';
    this.dirToggle.hidden = !d;
    const leaves = rows.filter((r) => r.pickable);
    if (this.state.cursor < 0 && q && leaves.length) this.state.cursor = 0;
    if (this.state.cursor >= leaves.length) this.state.cursor = leaves.length - 1;
    this.leaves = leaves;
    this.treeEl.replaceChildren();
    if (!rows.length) {
      this.treeEl.append(
        el('div', { class: 'dds-pop__empty' }, `${this.notFound}${d && !this.state.showAll ? ' или покажите все статьи.' : '.'}`),
      );
      this.input.removeAttribute('aria-activedescendant');
      this.place();
      return;
    }
    const value = String(this.value);
    let li = -1;
    rows.forEach((r) => {
      const n = r.node;
      const name = el('span', { class: 'dds-tree__name' });
      if (r.at >= 0 && q) {
        name.append(n.name.slice(0, r.at), el('span', { class: 'dds-tree__hit' }, n.name.slice(r.at, r.at + q.length)), n.name.slice(r.at + q.length));
      } else {
        name.append(n.name);
      }
      const toggle = () => {
        const id = String(n.id);
        if (this.state.collapsed.has(id)) this.state.collapsed.delete(id);
        else this.state.collapsed.add(id);
        this.render();
        this.input.focus();
      };
      const attrs = { class: `dds-tree__row ${r.group ? 'dds-tree__group' : 'dds-tree__leaf'}`, role: 'treeitem', 'aria-level': r.depth + 1, 'data-d': r.depth, tabindex: '-1' };
      if (r.group) attrs['aria-expanded'] = String(r.open);
      let row;
      if (r.pickable) {
        li += 1;
        const isSel = String(n.id) === value;
        Object.assign(attrs, { id: `${this.uid}-i${li}`, 'aria-selected': String(isSel), 'data-cur': String(li === this.state.cursor) });
        const tail = [el('span', { class: 'dds-tree__check' }, isSel ? '✓' : '')];
        if (r.group) {
          // Группа, которую можно выбрать: шеврон — отдельная кнопка, строка выбирает.
          const chev = el('button', { type: 'button', class: 'dds-tree__toggle', tabindex: '-1', 'aria-label': r.open ? 'Свернуть' : 'Раскрыть' }, icon('M9 6l6 6-6 6', 14, 'dds-tree__chev'));
          chev.addEventListener('click', (e) => {
            e.stopPropagation();
            toggle();
          });
          row = el('div', attrs, chev, name, el('span', { class: 'dds-tree__count' }, String(r.count)), tail);
        } else {
          row = el('button', { type: 'button', ...attrs }, name, el('span', { class: 'dds-tree__tag' }, !d || this.state.showAll ? this.flowLabels[n.flow] || '' : ''), tail);
        }
        row.addEventListener('click', () => this.pick(n));
      } else {
        row = el('button', { type: 'button', ...attrs }, icon('M9 6l6 6-6 6', 14, 'dds-tree__chev'), name, el('span', { class: 'dds-tree__count' }, String(r.count)));
        row.addEventListener('click', toggle);
      }
      row.style.setProperty('--d', r.depth);
      this.treeEl.append(row);
    });
    this.place();
    if (this.state.cursor >= 0) {
      const cur = this.treeEl.querySelector('[data-cur="true"]');
      if (cur) {
        this.input.setAttribute('aria-activedescendant', cur.id);
        cur.scrollIntoView({ block: 'nearest' });
      }
    } else {
      this.input.removeAttribute('aria-activedescendant');
    }
  }

  pick(n) {
    this.setValue(String(n.id), true);
    this.close(true);
  }

  onKey(e) {
    const n = this.leaves ? this.leaves.length : 0;
    if (e.key === 'ArrowDown') {
      e.preventDefault();
      this.state.cursor = n ? (this.state.cursor + 1) % n : -1;
      this.render();
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      this.state.cursor = n ? (this.state.cursor <= 0 ? n - 1 : this.state.cursor - 1) : -1;
      this.render();
    } else if (e.key === 'Enter') {
      e.preventDefault();
      const i = this.state.cursor >= 0 ? this.state.cursor : this.state.q.trim() ? 0 : -1;
      if (i >= 0 && this.leaves[i]) this.pick(this.leaves[i].node);
    } else if (e.key === 'Escape') {
      e.preventDefault();
      this.close(true);
    }
  }
}

const instances = new WeakMap();

/** Подключает виджет ко всем `[data-dds-picker]` внутри root и к самому root (повторный вызов безопасен). */
export function initDdsTreePickers(root = document) {
  const nodes = [...root.querySelectorAll('[data-dds-picker]')];
  if (root instanceof Element && root.matches('[data-dds-picker]')) nodes.unshift(root);
  nodes.forEach((node) => {
    if (!instances.has(node)) instances.set(node, new DdsTreePicker(node));
  });
}

/** Следит за DOM: добавленные позже виджеты (строки из data-prototype, дубли) подключаются, удалённые — отключаются. */
export function observeDdsTreePickers(root = document.body) {
  const each = (node, fn) => {
    if (!(node instanceof Element)) return;
    if (node.matches('[data-dds-picker]')) fn(node);
    node.querySelectorAll('[data-dds-picker]').forEach(fn);
  };
  new MutationObserver((records) => {
    records.forEach((r) => {
      r.addedNodes.forEach((n) => each(n, (node) => initDdsTreePickers(node)));
      r.removedNodes.forEach((n) =>
        each(n, (node) => {
          if (node.isConnected) return;
          instances.get(node)?.destroy();
          instances.delete(node);
        }),
      );
    });
  }).observe(root, { childList: true, subtree: true });
}

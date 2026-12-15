import { Controller } from '@hotwired/stimulus';

const GROUP_LABELS = {
  REQUIRED: 'Все обязательные',
  ALTERNATIVE: 'Хотя бы одна альтернатива',
  EXCLUSION: 'Исключить при совпадении',
};

const PLACEHOLDERS = {
  CURRENCY: 'RUB',
  IMPORT_SOURCE: 'telegram или __MISSING__',
  IS_TRANSFER: 'true или false',
  DOCUMENT_TYPE: 'Платёжное поручение',
  MERCHANT_MCC: '7372',
  MERCHANT_TERMINAL: 'Идентификатор ТУ',
  MERCHANT_NAME: 'Название из выписки',
};

export default class extends Controller {
  static targets = ['collection', 'status', 'version', 'summary'];
  static values = { index: Number, prototype: String };

  connect() {
    this.collectionTarget.querySelectorAll('[data-auto-rule-condition]').forEach((item) => this.initialize(item));
    this.renumber();
    this.renderSummary();
  }

  add() {
    const template = document.createElement('template');
    template.innerHTML = this.prototypeValue.replace(/__name__/g, this.indexValue).trim();
    const item = template.content.firstElementChild;

    if (!item) {
      return;
    }

    this.indexValue += 1;
    this.collectionTarget.appendChild(item);
    this.initialize(item);
    this.renumber();
    this.renderSummary();
    item.querySelector('[id$="_field"]')?.focus();
    this.statusTarget.textContent = 'Условие добавлено.';
  }

  remove(event) {
    event.currentTarget.closest('[data-auto-rule-condition]')?.remove();
    this.renumber();
    this.renderSummary();
    this.statusTarget.textContent = 'Условие удалено.';
  }

  refresh() {
    this.collectionTarget.querySelectorAll('[data-auto-rule-condition]').forEach((item) => this.updateCondition(item));
    this.renderSummary();
  }

  initialize(item) {
    item.addEventListener('change', () => {
      this.updateCondition(item);
      this.renderSummary();
    });
    item.addEventListener('input', (event) => {
      if (event.target.matches('.condition-value-row input') && item.querySelector('[id$="_field"]').value === 'INN') {
        event.target.value = event.target.value.replace(/\D/g, '');
      }
      this.renderSummary();
    });
    this.updateCondition(item, true);
  }

  updateCondition(item, initial = false) {
    const field = item.querySelector('[id$="_field"]');
    const operator = item.querySelector('[id$="_operator"]');
    const operatorRow = item.querySelector('.condition-operator-row');
    const operatorCell = item.querySelector('.condition-operator-cell');
    const counterpartyRow = item.querySelector('.condition-counterparty-row');
    const moneyAccountRow = item.querySelector('.condition-money-account-row');
    const valueRow = item.querySelector('.condition-value-row');
    const valueToRow = item.querySelector('.condition-value-to-row');
    const valueToInput = valueToRow?.querySelector('input');
    const versionKey = this.versionTarget.value === '2' ? 'normalizedOperators' : 'legacyOperators';

    if (!field || !operator) {
      return;
    }

    Array.from(field.options).forEach((option) => {
      option.disabled = !option.dataset[versionKey];
      option.hidden = option.disabled;
    });
    if (field.selectedOptions[0]?.disabled) {
      field.value = Array.from(field.options).find((option) => !option.disabled)?.value ?? '';
    }

    const allowed = field.selectedOptions[0]?.dataset[versionKey]?.split(',') ?? [];
    Array.from(operator.options).forEach((option) => {
      option.disabled = !allowed.includes(option.value);
      option.hidden = option.disabled;
    });
    if (!allowed.includes(operator.value)) {
      operator.value = allowed[0] ?? '';
    }

    const isCounterparty = ['COUNTERPARTY', 'MERCHANT_COUNTERPARTY'].includes(field.value);
    const isMoneyAccount = 'MONEY_ACCOUNT' === field.value;
    const usesRange = ['DATE', 'AMOUNT'].includes(field.value) && 'BETWEEN' === operator.value;
    const valueless = operator.selectedOptions[0]?.dataset.valueless === '1';
    const phraseList = operator.selectedOptions[0]?.dataset.phraseList === '1';

    const hideOperator = 1 === allowed.length;
    operatorRow.hidden = hideOperator;
    if (operatorCell) {
      operatorCell.hidden = hideOperator;
    }
    this.changeValueControl(valueRow, field.value, phraseList, initial);
    this.toggleRow(counterpartyRow, isCounterparty, !isCounterparty);
    this.toggleRow(moneyAccountRow, isMoneyAccount, !isMoneyAccount);
    this.toggleRow(valueRow, !isCounterparty && !isMoneyAccount && !valueless, isCounterparty || isMoneyAccount || valueless);
    this.toggleRow(valueToRow, usesRange, !usesRange);

    if (valueToInput) {
      valueToInput.type = 'DATE' === field.value ? 'date' : 'text';
      if ('AMOUNT' === field.value) {
        valueToInput.inputMode = 'decimal';
      } else {
        valueToInput.removeAttribute('inputmode');
      }
    }
  }

  changeValueControl(row, field, phraseList, initial) {
    let control = row?.querySelector('input, textarea, select');
    if (!control) {
      return;
    }

    const tag = phraseList ? 'textarea' : field === 'CARD_OPERATION' ? 'select' : 'input';
    if (tag !== control.localName) {
      const replacement = document.createElement(tag);
      for (const attribute of control.attributes) {
        if (!['type', 'rows'].includes(attribute.name)) {
          replacement.setAttribute(attribute.name, attribute.value);
        }
      }
      if ('select' === tag) {
        replacement.classList.replace('form-control', 'form-select');
        replacement.add(new Option('Выберите вид операции', ''));
        replacement.add(new Option('Покупка', 'PURCHASE'));
        replacement.add(new Option('Возврат', 'REFUND'));
      } else if (replacement.classList.contains('form-select')) {
        replacement.classList.replace('form-select', 'form-control');
      }
      // HTML input удаляет переводы строк из .value, но сохраняет их в исходном атрибуте.
      replacement.value = initial && phraseList ? (control.getAttribute('value') ?? control.value) : control.value;
      control.replaceWith(replacement);
      control = replacement;
    }

    if ('textarea' === tag) {
      control.rows = 3;
      control.placeholder = 'По одной фразе на строку';
    } else if ('input' === tag) {
      control.type = 'DATE' === field ? 'date' : 'text';
      control.placeholder = PLACEHOLDERS[field] ?? '';
      if (['INN', 'MERCHANT_MCC', 'MERCHANT_TERMINAL'].includes(field)) {
        control.inputMode = 'numeric';
      } else if ('AMOUNT' === field) {
        control.inputMode = 'decimal';
      } else {
        control.removeAttribute('inputmode');
      }
    }
  }

  renderSummary() {
    const groups = new Map(Object.keys(GROUP_LABELS).map((group) => [group, []]));
    this.collectionTarget.querySelectorAll('[data-auto-rule-condition]').forEach((item) => {
      const group = item.querySelector('[id$="_group"]')?.value;
      const field = item.querySelector('[id$="_field"]')?.selectedOptions[0];
      const operator = item.querySelector('[id$="_operator"]')?.selectedOptions[0];
      const value = item.querySelector('.condition-value-cell > :not([hidden]) input, .condition-value-cell > :not([hidden]) textarea, .condition-value-cell > :not([hidden]) select');
      if (!groups.has(group) || !field || !operator) {
        return;
      }

      const label = value?.selectedOptions ? value.selectedOptions[0]?.textContent : value?.value;
      const detail = label?.trim().replace(/\s+/gu, ' ');
      const rangeEnd = item.querySelector('.condition-value-to-row:not([hidden]) input')?.value;
      const comparator = field.value === 'INN' ? 'равно' : operator.textContent.trim().toLowerCase();
      groups.get(group).push([field.textContent.trim(), comparator, detail, rangeEnd && 'до ' + rangeEnd].filter(Boolean).join(' '));
    });

    this.summaryTarget.replaceChildren();
    for (const [group, conditions] of groups) {
      if (conditions.length > 0) {
        const summary = document.createElement('div');
        summary.textContent = GROUP_LABELS[group] + ' · ' + conditions.join(' · ');
        this.summaryTarget.append(summary);
      }
    }
  }

  toggleRow(row, visible, clear) {
    if (!row) {
      return;
    }

    row.hidden = !visible;
    row.querySelectorAll('input, select, textarea').forEach((control) => {
      control.disabled = !visible;
      if (clear && !visible) {
        control.value = '';
      }
    });
  }

  renumber() {
    this.collectionTarget.querySelectorAll('[data-auto-rule-condition]').forEach((item, index) => {
      const number = index + 1;
      const title = item.querySelector('[data-condition-title]');
      const remove = item.querySelector('[data-remove-condition]');
      if (title) {
        title.textContent = String(number);
        title.setAttribute('aria-label', `Условие ${number}`);
      }
      if (remove) {
        remove.setAttribute('aria-label', `Удалить условие ${number}`);
      }
    });
  }
}

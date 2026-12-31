import { apiFetch } from '@/api/client';
import { Controller } from '@hotwired/stimulus';

// Не заменяем форму даты и элементы, с которыми работает пользователь.
export default class extends Controller {
  static targets = ['panel', 'notice'];

  connect() {
    this.timer = setInterval(() => this.refresh(), 15000);
  }

  disconnect() {
    clearInterval(this.timer);
    this.request?.abort();
  }

  async refresh() {
    if (this.request || document.hidden || this.panelTarget.contains(document.activeElement)) return;
    this.request = new AbortController();
    try {
      const url = new URL(window.location.href);
      url.searchParams.set('panel', '1');
      const { html } = await apiFetch(url.pathname + url.search, { signal: this.request.signal });
      const page = new DOMParser().parseFromString(html, 'text/html');
      const panel = page.querySelector('[data-balance-sync-target="panel"]');
      if (!panel || panel.dataset.company !== this.panelTarget.dataset.company) throw new Error();
      if (!this.panelTarget.contains(document.activeElement)) this.panelTarget.replaceWith(panel);
      this.noticeTarget.hidden = true;
    } catch (error) {
      if (error.name !== 'AbortError' && this.hasNoticeTarget) {
        this.noticeTarget.textContent = 'Не удалось обновить статусы. Показаны данные предыдущей проверки.';
        this.noticeTarget.hidden = false;
      }
    } finally {
      this.request = null;
    }
  }
}

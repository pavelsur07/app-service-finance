/**
 * Страница помнит, для какой компании открыта (data-page-company, _layout/legacy.html.twig), и называет её
 * в каждом изменяющем запросе к сайту: в POST-форме — полем, в fetch — заголовком. Если активна уже другая
 * компания (соседняя вкладка, закрытый доступ, «Назад»), сервер запрос отклонит — StalePageWriteSubscriber.
 * Отказ скрипту поясняет плашка: экраны показывают свои тексты ошибок. Ведёт она на главную, как и отказ форме:
 * по адресу этой страницы в новой компании может ничего не быть.
 */
const FIELD = '_page_company';
const HEADER = 'X-Page-Company';
const REJECTED = ['company_changed', 'active_company_replaced'];
const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

function showRejection(document, message) {
  if (document.querySelector('[data-page-company-rejected]')) return;
  const box = document.createElement('div');
  box.className = 'toast-container position-fixed top-0 start-50 translate-middle-x p-3';
  box.dataset.pageCompanyRejected = '';
  const alert = document.createElement('div');
  alert.className = 'alert alert-danger bg-white shadow mb-0';
  alert.setAttribute('role', 'alert');
  const text = document.createElement('p');
  text.textContent = message;
  const link = document.createElement('a');
  link.href = '/';
  link.className = 'btn btn-danger';
  link.textContent = 'На главную';
  alert.append(text, link);
  box.append(alert);
  document.body.append(box);
}

async function explainRejection(document, response) {
  if (response.status !== 409) return;
  const error = await response.clone().json().then((data) => data?.error, () => null);
  if (REJECTED.includes(error?.code)) showRejection(document, error.message);
}

export function bindPageToCompany(page) {
  const { document, location } = page;
  const company = document.querySelector('[data-page-company]')?.dataset.pageCompany;
  if (!company) return;

  const sameOrigin = (url) => new URL(url, location.href).origin === location.origin;

  // formdata приходит и при обычной отправке формы, и при new FormData(form) в скрипте страницы.
  document.addEventListener('formdata', (event) => {
    const form = event.target;
    if (form.getAttribute('method')?.toLowerCase() !== 'post' || !sameOrigin(form.getAttribute('action') || location.href)) return;
    event.formData.set(FIELD, company);
  });

  const send = page.fetch;
  page.fetch = async (input, init) => {
    const request = input instanceof Request ? input : null;
    const method = (init?.method ?? request?.method ?? 'GET').toUpperCase();
    if (SAFE_METHODS.includes(method) || !sameOrigin(request?.url ?? input)) return send.call(page, input, init);

    const headers = new Headers(init?.headers ?? request?.headers);
    headers.set(HEADER, company);
    const response = await send.call(page, input, { ...init, headers });
    await explainRejection(document, response);
    return response;
  };
}

if (typeof window !== 'undefined') bindPageToCompany(window);

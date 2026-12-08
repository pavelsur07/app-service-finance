-- +goose Up
-- Взаиморасчёты: 404 «finance document not found» (документа за месяц ещё нет)
-- считался окончательным отказом, и месяц, запрошенный 1-го числа, больше не
-- загружался (прод 08.12.2026: октябрь и ноябрь у всех кабинетов). Теперь это
-- not_ready; потерянные месяцы возвращаются в очередь.
-- Отсрочка на час: миграция идёт до замены контейнера, прежний код снова
-- записал бы failed_permanent.
UPDATE fetch_task
SET status = 'pending', next_run_at = now() + interval '1 hour', attempts = 0, cursor = NULL, next_page_no = 1, page_hashes = '',
    last_error_class = NULL, updated_at = now()
WHERE resource_type = 'ozon.finance.mutual-settlement' AND status = 'failed_permanent';

-- +goose Down
-- Повтор — штатная загрузка; возвращать месяцы в ошибку не нужно.
SELECT 1;

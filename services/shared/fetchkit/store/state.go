package store

import (
	"context"
	"fmt"
	"time"
)

// Limit — сохранённый лимит пары (кабинет, endpoint); 0 — не задано.
type Limit struct {
	ConnectionRef string  `json:"-"`
	Endpoint      string  `json:"endpoint"`
	Override      float64 `json:"rps_override"`
	Current       float64 `json:"rps_current"`
}

// LoadLimits — все сохранённые лимиты (для ratelimit.Registry.Seed при старте).
func (t *Tasks) LoadLimits(ctx context.Context) ([]Limit, error) {
	rows, err := t.pool.Query(ctx, `
		SELECT connection_ref, endpoint, COALESCE(rps_override, 0)::float8, COALESCE(rps_current, 0)::float8
		FROM connection_limit`)
	if err != nil {
		return nil, fmt.Errorf("store: load limits: %w", err)
	}
	defer rows.Close()
	var limits []Limit
	for rows.Next() {
		var l Limit
		if err := rows.Scan(&l.ConnectionRef, &l.Endpoint, &l.Override, &l.Current); err != nil {
			return nil, fmt.Errorf("store: scan limit: %w", err)
		}
		limits = append(limits, l)
	}
	if err := rows.Err(); err != nil {
		return nil, fmt.Errorf("store: load limits: %w", err)
	}
	return limits, nil
}

// SaveCurrentRate — адаптированная скорость пары (ratelimit OnChange).
func (t *Tasks) SaveCurrentRate(ctx context.Context, connectionRef, endpoint string, rps float64) error {
	if _, err := t.pool.Exec(ctx, `
		INSERT INTO connection_limit (connection_ref, endpoint, rps_current, updated_at) VALUES ($1, $2, $3, now())
		ON CONFLICT (connection_ref, endpoint) DO UPDATE SET rps_current = EXCLUDED.rps_current, updated_at = now()`,
		connectionRef, endpoint, rps); err != nil {
		return fmt.Errorf("store: save rate: %w", err)
	}
	return nil
}

// SetOverride — ручное значение лимита пары (0 — снять).
func (t *Tasks) SetOverride(ctx context.Context, connectionRef, endpoint string, rps float64) error {
	if _, err := t.pool.Exec(ctx, `
		INSERT INTO connection_limit (connection_ref, endpoint, rps_override, updated_at) VALUES ($1, $2, NULLIF($3, 0::float8), now())
		ON CONFLICT (connection_ref, endpoint) DO UPDATE SET rps_override = EXCLUDED.rps_override, updated_at = now()`,
		connectionRef, endpoint, rps); err != nil {
		return fmt.Errorf("store: set override: %w", err)
	}
	return nil
}

// SuspendConnection — пауза кабинета (auth): задачи не выдаются до until.
func (t *Tasks) SuspendConnection(ctx context.Context, connectionRef, reason string, until time.Time) error {
	if _, err := t.pool.Exec(ctx, `
		INSERT INTO connection_state (connection_ref, suspended_until, suspend_reason, updated_at) VALUES ($1, $2, $3, now())
		ON CONFLICT (connection_ref) DO UPDATE SET suspended_until = EXCLUDED.suspended_until,
			suspend_reason = EXCLUDED.suspend_reason, updated_at = now()`,
		connectionRef, until, reason); err != nil {
		return fmt.Errorf("store: suspend connection: %w", err)
	}
	return nil
}

// RecordAuthFailure — отказ ключа кабинета: счётчик подряд +1 и пауза до
// until (длина паузы зависит от счётчика — решает вызывающий через pauseFor).
// Возвращает номер отказа подряд.
func (t *Tasks) RecordAuthFailure(ctx context.Context, connectionRef string, now time.Time, pauseFor func(failures int) time.Duration) (int, error) {
	tx, err := t.pool.Begin(ctx)
	if err != nil {
		return 0, fmt.Errorf("store: auth failure begin: %w", err)
	}
	defer func() { _ = tx.Rollback(ctx) }()

	var failures int
	if err := tx.QueryRow(ctx, `
		INSERT INTO connection_state (connection_ref, auth_failures, updated_at) VALUES ($1, 1, $2)
		ON CONFLICT (connection_ref) DO UPDATE SET auth_failures = connection_state.auth_failures + 1, updated_at = $2
		RETURNING auth_failures`, connectionRef, now).Scan(&failures); err != nil {
		return 0, fmt.Errorf("store: auth failure count: %w", err)
	}
	if _, err := tx.Exec(ctx, `
		UPDATE connection_state SET suspended_until = $2, suspend_reason = 'auth' WHERE connection_ref = $1`,
		connectionRef, now.Add(pauseFor(failures))); err != nil {
		return 0, fmt.Errorf("store: auth failure pause: %w", err)
	}
	if err := tx.Commit(ctx); err != nil {
		return 0, fmt.Errorf("store: auth failure commit: %w", err)
	}
	return failures, nil
}

// ResumeConnection снимает паузу и сбрасывает счётчик отказов ключа
// (успешный запрос после смены ключа).
func (t *Tasks) ResumeConnection(ctx context.Context, connectionRef string) error {
	if _, err := t.pool.Exec(ctx, `
		UPDATE connection_state SET suspended_until = NULL, suspend_reason = NULL, auth_failures = 0, updated_at = now()
		WHERE connection_ref = $1 AND (suspended_until IS NOT NULL OR auth_failures > 0)`, connectionRef); err != nil {
		return fmt.Errorf("store: resume connection: %w", err)
	}
	return nil
}

// ResumeAuthPaused — ключ кабинета сменился (новый снимок подключения): пауза кабинета и задач по отказу
// ключа снимается сразу, без ожидания своего срока (до AuthSuspend). Счётчик отказов не сбрасывается:
// успех сбросит его сам (ResumeConnection), а неподошедший новый ключ снова уйдёт в длинную паузу.
// Возвращает, была ли что снимать.
func (t *Tasks) ResumeAuthPaused(ctx context.Context, connectionRef string, now time.Time) (bool, error) {
	tx, err := t.pool.Begin(ctx)
	if err != nil {
		return false, fmt.Errorf("store: resume auth paused begin: %w", err)
	}
	defer func() { _ = tx.Rollback(ctx) }()

	cabinet, err := tx.Exec(ctx, `
		UPDATE connection_state SET suspended_until = NULL, suspend_reason = NULL, updated_at = $2
		WHERE connection_ref = $1 AND suspend_reason = 'auth' AND suspended_until > $2`, connectionRef, now)
	if err != nil {
		return false, fmt.Errorf("store: resume auth paused cabinet: %w", err)
	}
	// Задачи со своим ключом (отдельный слот): пауза записана в next_run_at задачи.
	tasks, err := tx.Exec(ctx, `
		UPDATE fetch_task SET next_run_at = $2, updated_at = $2
		WHERE connection_ref = $1 AND status IN ('pending', 'failed_retryable') AND last_error_class = 'auth' AND next_run_at > $2`,
		connectionRef, now)
	if err != nil {
		return false, fmt.Errorf("store: resume auth paused tasks: %w", err)
	}
	if err := tx.Commit(ctx); err != nil {
		return false, fmt.Errorf("store: resume auth paused commit: %w", err)
	}
	return cabinet.RowsAffected()+tasks.RowsAffected() > 0, nil
}

// StopResource — ресурс снят у провайдера: задачи не выдаются ни одному кабинету.
func (t *Tasks) StopResource(ctx context.Context, resourceType, reason string) error {
	if _, err := t.pool.Exec(ctx, `
		INSERT INTO resource_stop (resource_type, reason) VALUES ($1, $2) ON CONFLICT (resource_type) DO NOTHING`,
		resourceType, reason); err != nil {
		return fmt.Errorf("store: stop resource: %w", err)
	}
	return nil
}

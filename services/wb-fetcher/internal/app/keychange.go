package app

import (
	"context"
	"log/slog"
	"time"

	"github.com/pavelsur07/app-service-finance/services/wb-fetcher/internal/connections"
)

type authResumer interface {
	ResumeAuthPaused(ctx context.Context, connectionRef string, now time.Time) (bool, error)
}

// keyWatch снимает паузу по отказу ключа, как только в снимке Symfony сменился
// updated_at подключения (новый ключ), — не ждёт её срока (до 6 ч).
// ponytail: память процесса — ключ, сменённый во время рестарта сервиса, ждёт паузу до конца;
// хранить updated_at в connection_state, если это начнёт мешать.
type keyWatch struct {
	tasks  authResumer
	logger *slog.Logger
	now    func() time.Time
	seen   map[string]time.Time
}

func (w *keyWatch) check(ctx context.Context, cabinets []connections.Cabinet) {
	if w.seen == nil {
		w.seen = map[string]time.Time{}
	}
	for _, cab := range cabinets {
		prev, known := w.seen[cab.Ref]
		if known && cab.UpdatedAt.Equal(prev) {
			continue
		}
		if known {
			resumed, err := w.tasks.ResumeAuthPaused(ctx, cab.Ref, w.now())
			if err != nil {
				w.logger.Warn("auth pause resume failed", slog.String("stage", "connections"),
					slog.String("connection_ref", cab.Ref), slog.String("error", err.Error()))
				continue // повтор на следующем обходе
			}
			if resumed {
				w.logger.Info("cabinet key changed, auth pause lifted", slog.String("stage", "connections"),
					slog.String("connection_ref", cab.Ref))
			}
		}
		w.seen[cab.Ref] = cab.UpdatedAt
	}
}

func (w *keyWatch) run(ctx context.Context, cabinets *connections.Cache, every time.Duration) {
	ticker := time.NewTicker(every)
	defer ticker.Stop()
	for {
		if cabinets.Ready() {
			w.check(ctx, cabinets.List())
		}
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}

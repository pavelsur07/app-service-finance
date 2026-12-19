package app

import (
	"context"
	"io"
	"log/slog"
	"testing"
	"time"

	"github.com/stretchr/testify/assert"

	"github.com/pavelsur07/app-service-finance/services/wb-fetcher/internal/connections"
)

type fakeResumer struct{ refs []string }

func (f *fakeResumer) ResumeAuthPaused(_ context.Context, ref string, _ time.Time) (bool, error) {
	f.refs = append(f.refs, ref)
	return true, nil
}

func TestKeyWatchResumesOnlyWhenCabinetUpdatedAtChanges(t *testing.T) {
	t0 := time.Date(2026, 12, 19, 10, 0, 0, 0, time.UTC)
	f := &fakeResumer{}
	w := &keyWatch{tasks: f, logger: slog.New(slog.NewTextHandler(io.Discard, nil)), now: func() time.Time { return t0 }}

	w.check(context.Background(), []connections.Cabinet{{Ref: "a", UpdatedAt: t0}, {Ref: "b", UpdatedAt: t0}})
	assert.Empty(t, f.refs, "первый снимок после старта — сравнивать не с чем")

	w.check(context.Background(), []connections.Cabinet{{Ref: "a", UpdatedAt: t0.Add(time.Minute)}, {Ref: "b", UpdatedAt: t0}})
	assert.Equal(t, []string{"a"}, f.refs, "ключ сменился только у a")

	w.check(context.Background(), []connections.Cabinet{{Ref: "a", UpdatedAt: t0.Add(time.Minute)}, {Ref: "b", UpdatedAt: t0}})
	assert.Equal(t, []string{"a"}, f.refs, "без изменений — повторно не снимаем")
}

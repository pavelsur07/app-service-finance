package executor

import (
	"bytes"
	"context"
	"log/slog"
	"strings"
	"testing"
	"time"

	"github.com/stretchr/testify/assert"
	"github.com/stretchr/testify/require"

	"github.com/pavelsur07/app-service-finance/services/shared/fetchkit/fetch"
	"github.com/pavelsur07/app-service-finance/services/shared/fetchkit/store"
	"github.com/pavelsur07/app-service-finance/services/wb-fetcher/internal/connections"
	"github.com/pavelsur07/app-service-finance/services/wb-fetcher/internal/wb"
)

type fakeBalance struct{ calls []string }

// Snapshot — как wb.Balance: день сверяется с часами t0 (МСК), прошедший — ошибка без запроса.
func (f *fakeBalance) Snapshot(_ context.Context, ref, token, day string) ([]byte, error) {
	if day != t0.In(moscow).Format(time.DateOnly) {
		return nil, wb.ErrSnapshotDayPassed
	}
	f.calls = append(f.calls, ref+" "+token+" "+day)
	return []byte(`{"schema":"wb-balance-v1","fetched_at":"2026-11-02T09:00:00Z","balance":{"current":1}}`), nil
}

var balanceCab = connections.Cabinet{Ref: "wb-1", CompanyID: "c1", Token: "tok", ResourceTypes: []string{ResourceDaily, ResourceBalance}}

func runBalance(t *testing.T, f *fakeBalance, period string, c connections.Cabinet) (fetch.Result, *harness) {
	t.Helper()
	tk := store.Task{TaskKey: store.TaskKey{ConnectionRef: "wb-1", ResourceType: ResourceBalance, PeriodKey: period},
		AttemptID: "att", Attempts: 1, NextPageNo: 1}
	h := &harness{tasks: &fakeTasks{}, raw: &fakeRaw{}, logs: &bytes.Buffer{}}
	exec := New(DefaultConfig(), h.tasks, h.raw, &fakeReport{}, noRefresh{}, slog.New(slog.NewJSONHandler(h.logs, nil)),
		func() time.Time { return t0 }, func(time.Duration) time.Duration { return 0 }).WithBalance(f)
	return exec.Run(context.Background(), tk, c, "trace"), h
}

func TestBalanceSnapshotOfTodayIsOnePage(t *testing.T) {
	f := &fakeBalance{}

	res, h := runBalance(t, f, "2026-11-02", balanceCab) // t0 = 12:00 МСК 02.11

	assert.Equal(t, "done", res.Outcome)
	assert.Equal(t, []string{"wb-1 tok 2026-11-02"}, f.calls)
	require.Len(t, h.raw.keys, 1)
	assert.True(t, strings.HasPrefix(h.raw.keys[0], "wb/wb-1/wb.finance.balance/2026-11-02/"), h.raw.keys[0])
}

func TestBalanceSnapshotOfPastDayFailsWithoutRequest(t *testing.T) {
	f := &fakeBalance{}

	res, h := runBalance(t, f, "2026-11-01", balanceCab)

	assert.Equal(t, "snapshot_day_passed", res.Outcome)
	assert.Empty(t, f.calls, "снимок «сейчас» под прошлой датой не пишется")
	assert.Empty(t, h.raw.keys)
}

func TestBalanceRetryAfterMidnightWithStoredPageFinishesWithoutRequest(t *testing.T) {
	f := &fakeBalance{}
	tk := store.Task{TaskKey: store.TaskKey{ConnectionRef: "wb-1", ResourceType: ResourceBalance, PeriodKey: "2026-11-01"},
		AttemptID: "att", Attempts: 2, NextPageNo: 2, PageHashes: []string{"sha"}}
	h := &harness{tasks: &fakeTasks{}, raw: &fakeRaw{}, logs: &bytes.Buffer{}}
	exec := New(DefaultConfig(), h.tasks, h.raw, &fakeReport{}, noRefresh{}, slog.New(slog.NewJSONHandler(h.logs, nil)),
		func() time.Time { return t0 }, func(time.Duration) time.Duration { return 0 }).WithBalance(f)

	res := exec.Run(context.Background(), tk, balanceCab, "trace")

	assert.Equal(t, "done", res.Outcome, "снимок своего дня уже сохранён — записать только итог")
	assert.Empty(t, f.calls)
}

func TestBalanceNotEnabledForCabinet(t *testing.T) {
	f := &fakeBalance{}
	_, h := runBalance(t, f, "2026-11-02", funnelCab)
	assert.Empty(t, f.calls)
	assert.Empty(t, h.raw.keys)
}

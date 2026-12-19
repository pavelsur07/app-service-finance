package wb

import (
	"context"
	"errors"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"

	"github.com/stretchr/testify/assert"
	"github.com/stretchr/testify/require"

	"github.com/pavelsur07/app-service-finance/services/shared/fetchkit/apierr"
)

func serveBalance(t *testing.T, h http.HandlerFunc) (*Balance, *observed) {
	t.Helper()
	srv := httptest.NewServer(h)
	t.Cleanup(srv.Close)
	lim := &observed{}
	return NewBalance(srv.URL, srv.Client(), func() time.Time { return t0 }, time.UTC).WithLimiter(lim), lim
}

const day0 = "2026-11-02" // день t0 в UTC

func TestBalanceSnapshotWrapsResponseAsIs(t *testing.T) {
	b, lim := serveBalance(t, func(w http.ResponseWriter, r *http.Request) {
		assert.Equal(t, http.MethodGet, r.Method)
		assert.Equal(t, EndpointBalance, r.URL.Path)
		assert.Equal(t, token, r.Header.Get("Authorization"))
		_, _ = w.Write([]byte(`{"currency":"RUB","current":12345.67,"for_withdraw":1000}`))
	})

	page, err := b.Snapshot(context.Background(), "ref-1", token, day0)

	require.NoError(t, err)
	assert.JSONEq(t, `{"schema":"wb-balance-v1","fetched_at":"`+t0.UTC().Format(time.RFC3339)+`",
		"balance":{"currency":"RUB","current":12345.67,"for_withdraw":1000}}`, string(page))
	assert.Equal(t, []string{"ref-1 " + EndpointBalance}, lim.waits)
	require.Len(t, lim.observes, 1)
	assert.Nil(t, lim.observes[0])
}

func TestBalanceSnapshotAcceptsNumericString(t *testing.T) {
	b, _ := serveBalance(t, func(w http.ResponseWriter, _ *http.Request) {
		_, _ = w.Write([]byte(`{"currency":"RUB","current":"10.5","for_withdraw":"0"}`))
	})
	_, err := b.Snapshot(context.Background(), "ref-1", token, day0)
	require.NoError(t, err)
}

func TestBalanceSnapshotErrors(t *testing.T) {
	for name, tc := range map[string]struct {
		status int
		body   string
		class  apierr.Class
	}{
		"no current":   {200, `{"currency":"RUB"}`, apierr.ClassInvalidResponse},
		"null current": {200, `{"current":null}`, apierr.ClassInvalidResponse},
		"NaN current":  {200, `{"current":"NaN"}`, apierr.ClassInvalidResponse},
		"Inf current":  {200, `{"current":"Inf"}`, apierr.ClassInvalidResponse},
		"not object":   {200, `[]`, apierr.ClassInvalidResponse},
		"empty 204":    {204, ``, apierr.ClassInvalidResponse},
		"rate limit":   {429, `{}`, apierr.ClassRateLimit},
		"unauthorized": {401, `{}`, apierr.ClassAuth},
	} {
		t.Run(name, func(t *testing.T) {
			b, _ := serveBalance(t, func(w http.ResponseWriter, _ *http.Request) {
				w.WriteHeader(tc.status)
				_, _ = w.Write([]byte(tc.body))
			})
			_, err := b.Snapshot(context.Background(), "ref-1", token, day0)
			var apiErr *apierr.APIError
			require.True(t, errors.As(err, &apiErr), "%v", err)
			assert.Equal(t, tc.class, apiErr.Class)
			assert.Equal(t, EndpointBalance, apiErr.Endpoint)
		})
	}
}

// limiter, ожидание которого переходит через полночь пояса снимка.
type midnightLimiter struct{ clock *time.Time }

func (m midnightLimiter) Wait(context.Context, string, string) error {
	*m.clock = m.clock.Add(time.Hour)
	return nil
}
func (midnightLimiter) Observe(string, string, *apierr.APIError) {}

func TestBalanceSnapshotDayCheckedAfterLimiterWait(t *testing.T) {
	requests := 0
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		requests++
		_, _ = w.Write([]byte(`{"current":1}`))
	}))
	t.Cleanup(srv.Close)
	clock := time.Date(2026, 11, 2, 23, 30, 0, 0, time.UTC)
	b := NewBalance(srv.URL, srv.Client(), func() time.Time { return clock }, time.UTC).WithLimiter(midnightLimiter{&clock})

	_, err := b.Snapshot(context.Background(), "ref-1", token, "2026-11-02")

	assert.ErrorIs(t, err, ErrSnapshotDayPassed)
	assert.Zero(t, requests, "баланс следующего дня под прошлой датой не запрашивается")
}

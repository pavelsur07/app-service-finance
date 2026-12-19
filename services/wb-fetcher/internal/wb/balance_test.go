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
	return NewBalance(srv.URL, srv.Client(), func() time.Time { return t0 }).WithLimiter(lim), lim
}

func TestBalanceSnapshotWrapsResponseAsIs(t *testing.T) {
	b, lim := serveBalance(t, func(w http.ResponseWriter, r *http.Request) {
		assert.Equal(t, http.MethodGet, r.Method)
		assert.Equal(t, EndpointBalance, r.URL.Path)
		assert.Equal(t, token, r.Header.Get("Authorization"))
		_, _ = w.Write([]byte(`{"currency":"RUB","current":12345.67,"for_withdraw":1000}`))
	})

	page, err := b.Snapshot(context.Background(), "ref-1", token)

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
	_, err := b.Snapshot(context.Background(), "ref-1", token)
	require.NoError(t, err)
}

func TestBalanceSnapshotErrors(t *testing.T) {
	for name, tc := range map[string]struct {
		status int
		body   string
		class  apierr.Class
	}{
		"no current":   {200, `{"currency":"RUB"}`, apierr.ClassInvalidResponse},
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
			_, err := b.Snapshot(context.Background(), "ref-1", token)
			var apiErr *apierr.APIError
			require.True(t, errors.As(err, &apiErr), "%v", err)
			assert.Equal(t, tc.class, apiErr.Class)
			assert.Equal(t, EndpointBalance, apiErr.Endpoint)
		})
	}
}

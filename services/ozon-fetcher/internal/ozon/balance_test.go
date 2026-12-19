package ozon

import (
	"context"
	"encoding/json"
	"io"
	"net/http"
	"testing"

	"github.com/stretchr/testify/assert"
	"github.com/stretchr/testify/require"
)

func TestFetchFinanceBalance(t *testing.T) {
	const body = `{"cashflows":{"services":[]},"total":{"opening_balance":{"currency_code":"RUB","value":10},"closing_balance":{"currency_code":"RUB","value":12.5},"payments":[]}}`
	var request map[string]string
	page, err := clientFor(t, http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		assert.Equal(t, EndpointFinanceBalance, r.URL.Path)
		raw, _ := io.ReadAll(r.Body)
		require.NoError(t, json.Unmarshal(raw, &request))
		_, _ = w.Write([]byte(body))
	})).FetchFinanceBalance(context.Background(), testCreds, "conn-1", "2026-12-18")

	require.NoError(t, err)
	assert.Equal(t, map[string]string{"date_from": "2026-12-18", "date_to": "2026-12-18"}, request, "окно — ровно день")
	assert.Equal(t, body, string(page.Body), "страница — ответ байт в байт")
	assert.Equal(t, 1, page.No)

	for name, tc := range map[string]struct {
		status int
		body   string
		want   Class
	}{
		"нет total":         {200, `{"cashflows":{}}`, ClassInvalidResponse},
		"нет конца периода": {200, `{"total":{"opening_balance":{"value":1}}}`, ClassInvalidResponse},
		"конец не объект":   {200, `{"total":{"closing_balance":5}}`, ClassInvalidResponse},
		"не json":           {200, `<html>`, ClassInvalidResponse},
		"плохой запрос":     {400, `{"code":3,"message":"bad"}`, ClassInvalidRequest},
		"лимит":             {429, "", ClassRateLimit},
	} {
		t.Run(name, func(t *testing.T) {
			_, err := clientFor(t, http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
				w.WriteHeader(tc.status)
				_, _ = w.Write([]byte(tc.body))
			})).FetchFinanceBalance(context.Background(), testCreds, "conn-1", "2026-12-18")
			var apiErr *APIError
			require.ErrorAs(t, err, &apiErr)
			assert.Equal(t, tc.want, apiErr.Class)
		})
	}
}

package wb

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"strconv"
	"strings"
	"time"

	"github.com/pavelsur07/app-service-finance/services/shared/fetchkit/apierr"
)

const (
	// EndpointBalance — баланс продавца «сейчас» (хост finance-api, токен «Финансы»,
	// 1 запрос в минуту): currency, current, for_withdraw. Истории и даты у метода нет.
	EndpointBalance = "/api/v1/account/balance"
	// BalanceSchema — форма страницы снимка баланса в raw S3 и в фактах.
	BalanceSchema = "wb-balance-v1"
)

// Balance — клиент баланса продавца.
type Balance struct {
	baseURL string
	http    *http.Client
	now     func() time.Time
	limiter Limiter
}

func NewBalance(baseURL string, httpClient *http.Client, now func() time.Time) *Balance {
	return &Balance{baseURL: strings.TrimRight(baseURL, "/"), http: httpClient, now: now}
}

// WithLimiter — темп метода баланса на кабинет (не квота отчёта Symfony: метод другой).
func (b *Balance) WithLimiter(l Limiter) *Balance {
	b.limiter = l
	return b
}

// Snapshot — баланс кабинета на момент запроса:
// {"schema":"wb-balance-v1","fetched_at":RFC3339,"balance":ответ WB как есть}.
// Ответ без числового current — invalid_response.
func (b *Balance) Snapshot(ctx context.Context, ref, token string) ([]byte, error) {
	if b.limiter != nil {
		if err := b.limiter.Wait(ctx, ref, EndpointBalance); err != nil {
			return nil, err
		}
	}
	fetchedAt := b.now()
	body, err := roundTrip(ctx, b.http, b.now, http.MethodGet, b.baseURL+EndpointBalance, nil, token, EndpointBalance)
	if b.limiter != nil {
		var apiErr *apierr.APIError
		if errors.As(err, &apiErr) {
			b.limiter.Observe(ref, EndpointBalance, apiErr)
		} else if err == nil {
			b.limiter.Observe(ref, EndpointBalance, nil)
		}
	}
	if err != nil {
		return nil, err
	}
	var v struct {
		Current json.RawMessage `json:"current"`
	}
	if json.Unmarshal(body, &v) != nil || !numeric(v.Current) {
		return nil, invalidAds(EndpointBalance, errors.New("balance has no numeric current"))
	}
	page, err := json.Marshal(map[string]any{"schema": BalanceSchema, "fetched_at": fetchedAt.UTC().Format(time.RFC3339), "balance": json.RawMessage(body)})
	if err != nil {
		return nil, fmt.Errorf("wb: encode balance: %w", err)
	}
	return page, nil
}

// numeric — JSON-число или строка с числом.
func numeric(raw json.RawMessage) bool {
	var n json.Number
	if json.Unmarshal(raw, &n) == nil {
		return true
	}
	var s string
	if json.Unmarshal(raw, &s) != nil {
		return false
	}
	_, err := strconv.ParseFloat(strings.TrimSpace(s), 64)
	return err == nil
}

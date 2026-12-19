package wb

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"net/http"
	"regexp"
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

// ErrSnapshotDayPassed — день снимка закончился до запроса (в том числе пока ждали лимит):
// баланс «сейчас» под прошлой датой исказил бы историю.
var ErrSnapshotDayPassed = errors.New("wb: balance snapshot day has passed")

// decimal — число JSON или строка с ним: без null, NaN и Inf.
var decimal = regexp.MustCompile(`^-?[0-9]+(\.[0-9]+)?([eE][+-]?[0-9]+)?$`)

// Balance — клиент баланса продавца.
type Balance struct {
	baseURL string
	http    *http.Client
	now     func() time.Time
	loc     *time.Location
	limiter Limiter
}

// NewBalance — loc — пояс дня снимка (Europe/Moscow).
func NewBalance(baseURL string, httpClient *http.Client, now func() time.Time, loc *time.Location) *Balance {
	return &Balance{baseURL: strings.TrimRight(baseURL, "/"), http: httpClient, now: now, loc: loc}
}

// WithLimiter — темп метода баланса на кабинет (не квота отчёта Symfony: метод другой).
func (b *Balance) WithLimiter(l Limiter) *Balance {
	b.limiter = l
	return b
}

// Snapshot — баланс кабинета на момент запроса за день day (YYYY-MM-DD в поясе loc):
// {"schema":"wb-balance-v1","fetched_at":RFC3339,"balance":ответ WB как есть}.
// День проверяется после ожидания лимита, перед самим запросом: позже — ErrSnapshotDayPassed.
// Ответ без числового current — invalid_response.
func (b *Balance) Snapshot(ctx context.Context, ref, token, day string) ([]byte, error) {
	if b.limiter != nil {
		if err := b.limiter.Wait(ctx, ref, EndpointBalance); err != nil {
			return nil, err
		}
	}
	fetchedAt := b.now()
	if fetchedAt.In(b.loc).Format(time.DateOnly) != day {
		return nil, ErrSnapshotDayPassed
	}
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

// numeric — JSON-число или строка с десятичным числом; null, "NaN", "Inf" — нет.
func numeric(raw json.RawMessage) bool {
	var s string
	if json.Unmarshal(raw, &s) == nil {
		return decimal.MatchString(s)
	}
	return decimal.Match(raw)
}

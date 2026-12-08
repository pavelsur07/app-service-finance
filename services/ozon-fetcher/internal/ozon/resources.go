package ozon

import (
	"bytes"
	"context"
	"encoding/csv"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"slices"
	"strings"
	"time"

	"github.com/pavelsur07/app-service-finance/services/shared/fetchkit/fetch"
)

// Endpoints ресурсов первой волны (docs/ozon-api.md).
const (
	EndpointAccrualByDay     = "/v1/finance/accrual/by-day"
	EndpointAccrualTypes     = "/v1/finance/accrual/types"
	EndpointRealizationList  = "/v1/report/finance/realization/list"
	EndpointRealization      = "/v1/report/finance/realization/number/create"
	EndpointMutualSettlement = "/v1/finance/mutual-settlement"
	EndpointReportInfo       = "/v1/report/info"
)

// MaxAccrualPages — защитный предел страниц дня. На проде день — одна
// страница; достижение предела с непустым курсором — ошибка, не обрезка дня.
const MaxAccrualPages = 100

// Page — страница ответа: исходные байты без перекодирования.
type Page = fetch.Page

// PageHandler сохраняет страницу до запроса следующей. Ошибка останавливает обход.
type PageHandler func(Page) error

// InvalidResponse — invalid_response для проверок ответа вне пакета
// (пагинация, которую ведёт исполнитель).
func InvalidResponse(endpoint, reason string) *APIError { return invalidResponse(endpoint, reason) }

func invalidResponse(endpoint, reason string) *APIError {
	return &APIError{Source: Source, Class: ClassInvalidResponse, Endpoint: endpoint, Status: http.StatusOK, Err: errors.New(reason)}
}

func notReady(endpoint string, status int, reason string) *APIError {
	return &APIError{Source: Source, Class: ClassNotReady, Endpoint: endpoint, Status: status, Err: errors.New(reason)}
}

// FetchAccrualByDay выгружает начисления дня (YYYY-MM-DD) постранично, начиная
// с fromCursor ("" — с начала). Номер первой страницы — firstPageNo.
func (c *Client) FetchAccrualByDay(ctx context.Context, creds Credentials, connectionRef, day, fromCursor string, firstPageNo int, onPage PageHandler) error {
	cursor := strings.TrimSpace(fromCursor)
	seen := map[string]bool{}
	if cursor != "" {
		seen[cursor] = true
	}

	for no := firstPageNo; ; no++ {
		if no-firstPageNo >= MaxAccrualPages {
			return invalidResponse(EndpointAccrualByDay, fmt.Sprintf("more than %d pages with a non-empty cursor", MaxAccrualPages))
		}

		req := map[string]string{"date": day}
		if cursor != "" {
			req["last_id"] = cursor
		}
		resp, err := c.Post(ctx, creds, connectionRef, EndpointAccrualByDay, req)
		if err != nil {
			return err
		}

		var shape struct {
			Accruals json.RawMessage `json:"accruals"`
			LastID   *string         `json:"last_id"`
		}
		if err := json.Unmarshal(resp.Body, &shape); err != nil || !isJSONArray(shape.Accruals) {
			return invalidResponse(EndpointAccrualByDay, `response has no "accruals" array`)
		}

		next := ""
		if shape.LastID != nil {
			next = strings.TrimSpace(*shape.LastID)
		}
		if next != "" && seen[next] {
			return invalidResponse(EndpointAccrualByDay, fmt.Sprintf("repeated pagination cursor on page %d", no))
		}
		seen[next] = true

		if err := onPage(Page{No: no, Body: resp.Body, Cursor: next, ContentType: "application/json"}); err != nil {
			return err
		}
		if next == "" {
			return nil
		}
		cursor = next
	}
}

// FetchAccrualTypes — справочник типов начислений.
func (c *Client) FetchAccrualTypes(ctx context.Context, creds Credentials, connectionRef string) (Page, error) {
	resp, err := c.Post(ctx, creds, connectionRef, EndpointAccrualTypes, struct{}{})
	if err != nil {
		return Page{}, err
	}
	var shape struct {
		Types json.RawMessage `json:"accrual_types"`
	}
	if err := json.Unmarshal(resp.Body, &shape); err != nil || !isJSONArray(shape.Types) {
		return Page{}, invalidResponse(EndpointAccrualTypes, `response has no "accrual_types" array`)
	}
	return Page{No: 1, Body: resp.Body, ContentType: "application/json"}, nil
}

// ReportPoll — опрос асинхронного отчёта: интервал растёт ×2 до Max, общий
// предел — Deadline. Не готов к дедлайну — not_ready, отчёт заказывается снова.
type ReportPoll struct {
	Initial  time.Duration
	Max      time.Duration
	Deadline time.Duration
}

// DefaultReportPoll — как в последней версии PHP-клиента (2 с → 60 с).
var DefaultReportPoll = ReportPoll{Initial: 2 * time.Second, Max: 30 * time.Second, Deadline: 60 * time.Second}

// FetchRealization — отчёт о реализации за закрытый месяц: номер отчёта → заказ →
// опрос /v1/report/info → CSV. Raw — байты файла. Нет номера или строк — not_ready.
//
// Прежний /v2/finance/realization за ноябрь 2026 отдаёт пустые rows при готовом
// отчёте и отключается 17.01.2027 (docs/ozon-api.md).
func (c *Client) FetchRealization(ctx context.Context, creds Credentials, connectionRef string, year, month int, poll ReportPoll, sleep func(context.Context, time.Duration) error) (Page, error) {
	from := time.Date(year, time.Month(month), 1, 0, 0, 0, 0, time.UTC)
	to := from.AddDate(0, 1, -1)
	list, err := c.Post(ctx, creds, connectionRef, EndpointRealizationList, map[string]string{
		"from": from.Format(time.DateOnly),
		"to":   to.Format(time.DateOnly),
	})
	if err != nil {
		return Page{}, notFoundIsNotReady(err)
	}
	var shape struct {
		Reports []struct {
			Number string `json:"number"`
			From   string `json:"from"`
			To     string `json:"to"`
		} `json:"reports"`
	}
	if err := json.Unmarshal(list.Body, &shape); err != nil {
		return Page{}, invalidResponse(EndpointRealizationList, "unexpected reports list")
	}
	if len(shape.Reports) == 0 {
		return Page{}, notReady(EndpointRealizationList, list.Status, "no reports for the month")
	}
	// Несколько отчётов или часть месяца: как их складывать, Ozon не описал —
	// неполный месяц не сохраняется как полный.
	report := shape.Reports[0]
	if len(shape.Reports) != 1 || report.Number == "" || !sameReportDay(report.From, from) || !sameReportDay(report.To, to) {
		return Page{}, invalidResponse(EndpointRealizationList, "expected one full-month report")
	}

	resp, err := c.Post(ctx, creds, connectionRef, EndpointRealization, map[string]string{"number": report.Number})
	if err != nil {
		return Page{}, notFoundIsNotReady(err)
	}
	page, err := c.awaitReport(ctx, creds, connectionRef, EndpointRealization, resp.Body, poll, sleep)
	if err != nil {
		return Page{}, err
	}
	// ReadAll сверяет число ячеек каждой строки с заголовком: оборванный файл — ошибка.
	records, err := csv.NewReader(bytes.NewReader(page.Body)).ReadAll()
	if err != nil || len(records) == 0 || !slices.Contains(records[0], "item_sku") {
		return Page{}, invalidResponse(EndpointRealization, "report file is not a realization CSV")
	}
	if len(records) == 1 {
		return Page{}, notReady(EndpointRealization, http.StatusOK, "empty rows")
	}
	page.ContentType = "text/csv"
	return page, nil
}

// sameReportDay — Ozon отдаёт день без ведущего нуля: "2026-11-1".
func sameReportDay(value string, day time.Time) bool {
	parsed, err := time.Parse("2006-1-2", value)
	return err == nil && parsed.Equal(day)
}

// codeNotFound — gRPC NotFound в конверте ошибки Ozon; у 404 самого шлюза (нет метода) кода нет.
const codeNotFound = 5

// notFoundIsNotReady — 404 на заказ отчёта значит «документа за месяц ещё нет»
// (замер 08.12.2026: code 5, "finance document not found"). Без этого месяц,
// запрошенный 1-го числа, навсегда уходил в failed_permanent.
func notFoundIsNotReady(err error) error {
	var apiErr *APIError
	if errors.As(err, &apiErr) && apiErr.Class == ClassInvalidRequest && apiErr.Status == http.StatusNotFound && apiErr.Code == codeNotFound {
		return notReady(apiErr.Endpoint, apiErr.Status, "report is not formed yet")
	}
	return err
}

// FetchMutualSettlement — отчёт «Взаиморасчёты» за месяц: заказ → опрос
// /v1/report/info → скачивание файла (XLSX). Raw — байты файла.
func (c *Client) FetchMutualSettlement(ctx context.Context, creds Credentials, connectionRef string, year, month int, poll ReportPoll, sleep func(context.Context, time.Duration) error) (Page, error) {
	resp, err := c.Post(ctx, creds, connectionRef, EndpointMutualSettlement, map[string]string{
		"date":     fmt.Sprintf("%04d-%02d", year, month),
		"language": "DEFAULT",
	})
	if err != nil {
		return Page{}, notFoundIsNotReady(err)
	}
	return c.awaitReport(ctx, creds, connectionRef, EndpointMutualSettlement, resp.Body, poll, sleep)
}

// awaitReport — код отчёта из ответа на заказ → опрос статуса → файл.
func (c *Client) awaitReport(ctx context.Context, creds Credentials, connectionRef, endpoint string, order []byte, poll ReportPoll, sleep func(context.Context, time.Duration) error) (Page, error) {
	code := firstString(order, []string{"result", "code"}, []string{"code"}, []string{"report_code"})
	if code == "" {
		return Page{}, invalidResponse(endpoint, "response has no report code")
	}

	// Дедлайн опроса — по реальному времени: включает запросы статуса и
	// ожидание лимитера, а не только паузы между ними.
	pollCtx, cancel := context.WithTimeout(ctx, poll.Deadline)
	defer cancel()
	pollExpired := func(err error) bool {
		return ctx.Err() == nil && errors.Is(err, context.DeadlineExceeded) && pollCtx.Err() != nil
	}

	delay, waited := poll.Initial, time.Duration(0)
	for {
		if err := sleep(pollCtx, delay); err != nil {
			if pollExpired(err) {
				return Page{}, notReady(EndpointReportInfo, 0, "report is not ready before deadline")
			}
			return Page{}, err
		}
		waited += delay

		info, err := c.Post(pollCtx, creds, connectionRef, EndpointReportInfo, map[string]string{"code": code})
		if err != nil {
			if pollExpired(err) {
				return Page{}, notReady(EndpointReportInfo, 0, "report is not ready before deadline")
			}
			return Page{}, err
		}
		switch strings.ToLower(firstString(info.Body, []string{"result", "status"}, []string{"status"})) {
		case "success", "completed":
			file := firstString(info.Body, []string{"result", "file"}, []string{"file"})
			if file == "" {
				return Page{}, invalidResponse(EndpointReportInfo, "ready report has no file link")
			}
			return c.download(ctx, connectionRef, file)
		case "failed", "error":
			return Page{}, &APIError{Source: Source, Class: ClassTransient, Endpoint: EndpointReportInfo, Status: info.Status, Err: errors.New("report generation failed")}
		}

		if waited >= poll.Deadline || pollCtx.Err() != nil {
			return Page{}, notReady(EndpointReportInfo, info.Status, "report is not ready before deadline")
		}
		delay = min(delay*2, poll.Max, poll.Deadline-waited)
	}
}

// download — GET по pre-signed ссылке без ключей кабинета; только https.
func (c *Client) download(ctx context.Context, connectionRef, link string) (Page, error) {
	const endpoint = "report-file"
	u, err := url.Parse(link)
	if err != nil || u.Scheme != "https" || u.Host == "" {
		return Page{}, invalidResponse(endpoint, "report file link is not an https URL")
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, u.String(), nil)
	if err != nil {
		return Page{}, fmt.Errorf("ozon: build download request: %w", err)
	}

	started := c.now()
	resp, err := c.http.Do(req)
	if err != nil {
		if ctxErr := ctx.Err(); ctxErr != nil {
			return Page{}, ctxErr
		}
		c.log(ctx, connectionRef, endpoint, 0, c.now().Sub(started), string(ClassTransient))
		return Page{}, &APIError{Source: Source, Class: ClassTransient, Endpoint: endpoint, Err: withoutURL(err)}
	}
	defer func() { _ = resp.Body.Close() }()

	raw, err := io.ReadAll(io.LimitReader(resp.Body, MaxBodyBytes+1))
	duration := c.now().Sub(started)
	switch {
	case err != nil:
		if ctxErr := ctx.Err(); ctxErr != nil {
			return Page{}, ctxErr
		}
		c.log(ctx, connectionRef, endpoint, resp.StatusCode, duration, string(ClassTransient))
		return Page{}, &APIError{Source: Source, Class: ClassTransient, Endpoint: endpoint, Status: resp.StatusCode, Err: withoutURL(err)}
	case len(raw) > MaxBodyBytes:
		c.log(ctx, connectionRef, endpoint, resp.StatusCode, duration, string(ClassInvalidResponse))
		return Page{}, &APIError{Source: Source, Class: ClassInvalidResponse, Endpoint: endpoint, Status: resp.StatusCode, Err: ErrBodyTooLarge}
	case resp.StatusCode >= 500:
		c.log(ctx, connectionRef, endpoint, resp.StatusCode, duration, string(ClassTransient))
		return Page{}, &APIError{Source: Source, Class: ClassTransient, Endpoint: endpoint, Status: resp.StatusCode, Err: errors.New("report file download failed")}
	case resp.StatusCode != http.StatusOK:
		// Истёкшая pre-signed ссылка: отчёт заказывается заново на следующей попытке.
		c.log(ctx, connectionRef, endpoint, resp.StatusCode, duration, string(ClassNotReady))
		return Page{}, notReady(endpoint, resp.StatusCode, "report file is not available")
	}

	c.log(ctx, connectionRef, endpoint, resp.StatusCode, duration, "ok")
	contentType := resp.Header.Get("Content-Type")
	// Ozon отдаёт отчёт как application/octet-stream (замер 17.10.2026);
	// отчёт взаиморасчётов — XLSX, узнаём по сигнатуре zip.
	if !strings.Contains(contentType, "spreadsheetml") && bytes.HasPrefix(raw, []byte("PK\x03\x04")) {
		contentType = "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
	}
	return Page{No: 1, Body: raw, ContentType: contentType}, nil
}

// withoutURL убирает из ошибки транспорта адрес запроса: pre-signed ссылка
// несёт подпись в query, и она не должна попасть в лог через APIError.Error().
func withoutURL(err error) error {
	var urlErr *url.Error
	if errors.As(err, &urlErr) {
		return fmt.Errorf("%s report file: %w", urlErr.Op, urlErr.Err)
	}
	return err
}

// SleepContext — пауза с отменой по контексту.
func SleepContext(ctx context.Context, d time.Duration) error {
	if d <= 0 {
		return ctx.Err()
	}
	t := time.NewTimer(d)
	defer t.Stop()
	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-t.C:
		return nil
	}
}

func isJSONArray(raw json.RawMessage) bool {
	trimmed := strings.TrimSpace(string(raw))
	return strings.HasPrefix(trimmed, "[") && json.Valid(raw)
}

// firstString — первое непустое строковое (или числовое) значение по путям.
func firstString(body []byte, paths ...[]string) string {
	var doc any
	if json.Unmarshal(body, &doc) != nil {
		return ""
	}
	for _, path := range paths {
		node := doc
		for _, key := range path {
			obj, ok := node.(map[string]any)
			if !ok {
				node = nil
				break
			}
			node = obj[key]
		}
		switch v := node.(type) {
		case string:
			if s := strings.TrimSpace(v); s != "" {
				return s
			}
		case float64:
			return fmt.Sprintf("%.0f", v)
		}
	}
	return ""
}

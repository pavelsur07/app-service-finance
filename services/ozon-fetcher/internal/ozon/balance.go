package ozon

import (
	"context"
	"encoding/json"
)

// EndpointFinanceBalance — отчёт о балансе («Финансы → Баланс»,
// docs/tasks/ozon-finance-balance/plan.md): остаток на начало и конец
// периода, начислено и выплачено.
const EndpointFinanceBalance = "/v1/finance/balance"

// FetchFinanceBalance — баланс дня (YYYY-MM-DD): окно date_from = date_to =
// день. Выплаты в ответе без дат — дата выплаты есть только у окна дня.
func (c *Client) FetchFinanceBalance(ctx context.Context, creds Credentials, connectionRef, day string) (Page, error) {
	resp, err := c.Post(ctx, creds, connectionRef, EndpointFinanceBalance, map[string]string{"date_from": day, "date_to": day})
	if err != nil {
		return Page{}, err
	}
	var shape struct {
		Total *struct {
			Closing *struct{} `json:"closing_balance"`
		} `json:"total"`
	}
	if err := json.Unmarshal(resp.Body, &shape); err != nil || shape.Total == nil || shape.Total.Closing == nil {
		return Page{}, invalidResponse(EndpointFinanceBalance, `response has no "total.closing_balance" object`)
	}
	return Page{No: 1, Body: resp.Body, ContentType: "application/json"}, nil
}

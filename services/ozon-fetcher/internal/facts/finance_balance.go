package facts

import (
	"encoding/json"
	"errors"
	"fmt"

	fkhttp "github.com/pavelsur07/app-service-finance/services/shared/fetchkit/httpapi"
)

// ResourceFinanceBalance — баланс дня Ozon (executor.ResourceFinanceBalance).
const ResourceFinanceBalance = "ozon.finance.balance"

// financeBalanceKey — у дня одна запись: ответ целиком.
const financeBalanceKey = "ozon:finance-balance"

func splitFinanceBalance(page []byte) ([]fkhttp.FactRecord, error) {
	var shape struct {
		Total json.RawMessage `json:"total"`
	}
	if err := json.Unmarshal(page, &shape); err != nil {
		return nil, fmt.Errorf("facts: finance-balance page: %w", err)
	}
	if len(shape.Total) == 0 || shape.Total[0] != '{' {
		return nil, errors.New(`facts: finance-balance page has no "total" object`)
	}
	return []fkhttp.FactRecord{{SourceKey: financeBalanceKey, Payload: json.RawMessage(page)}}, nil
}

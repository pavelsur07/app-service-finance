package facts

import (
	"encoding/json"
	"errors"
	"fmt"

	fkhttp "github.com/pavelsur07/app-service-finance/services/shared/fetchkit/httpapi"
)

// Заказы — отправления дня создания (executor.ResourceOrdersFBO/FBS).
const (
	ResourceOrdersFBO = "ozon.orders.fbo"
	ResourceOrdersFBS = "ozon.orders.fbs"
)

const ordersKeyPrefix = "ozon:orders:"

// orderFact — запись факта: номер, статус, дата создания и товары с ценой и
// валютой (services/AGENTS.md §1.3: деньги — строкой вместе с валютой). Остальное
// (substatus, analytics_data, financial_data, данные покупателя) не берётся:
// оно меняется без смены статуса и меняло бы хеш при каждом перечитывании дня.
// RawMessage сохраняет типы источника, отсутствующее поле — null.
type orderFact struct {
	PostingNumber json.RawMessage `json:"posting_number"`
	Status        json.RawMessage `json:"status"`
	CreatedAt     json.RawMessage `json:"created_at"`
	Products      []struct {
		SKU      json.RawMessage `json:"sku"`
		OfferID  json.RawMessage `json:"offer_id"`
		Quantity json.RawMessage `json:"quantity"`
		Price    json.RawMessage `json:"price"`
		Currency json.RawMessage `json:"currency_code"`
	} `json:"products"`
}

// splitOrders — запись = отправление, ключ ozon:orders:{posting_number}.
// Страница — {"postings": [...]} на верхнем уровне или в result (как
// ozon.parsePostingPage).
func splitOrders(page []byte) ([]fkhttp.FactRecord, error) {
	var shape struct {
		Postings []json.RawMessage `json:"postings"`
		Result   *struct {
			Postings []json.RawMessage `json:"postings"`
		} `json:"result"`
	}
	if err := json.Unmarshal(page, &shape); err != nil {
		return nil, fmt.Errorf("facts: orders page: %w", err)
	}
	postings := shape.Postings
	if postings == nil && shape.Result != nil {
		postings = shape.Result.Postings
	}
	if postings == nil {
		return nil, errors.New(`facts: orders page has no "postings" array`)
	}
	out := make([]fkhttp.FactRecord, 0, len(postings))
	seen := make(map[string]bool, len(postings))
	for i, raw := range postings {
		var fact orderFact
		if err := json.Unmarshal(raw, &fact); err != nil {
			return nil, fmt.Errorf("facts: posting %d: %w", i, err)
		}
		var number string
		if json.Unmarshal(fact.PostingNumber, &number) != nil || !keyPart.MatchString(number) {
			return nil, fmt.Errorf("facts: posting %d has no usable posting_number", i)
		}
		// Повтор номера в странице дал бы две действующие версии одного ключа.
		if seen[number] {
			return nil, fmt.Errorf("facts: posting %s repeats on the page", number)
		}
		seen[number] = true
		payload, err := json.Marshal(fact)
		if err != nil {
			return nil, fmt.Errorf("facts: posting %s: %w", number, err)
		}
		out = append(out, fkhttp.FactRecord{SourceKey: ordersKeyPrefix + number, Payload: payload})
	}
	return out, nil
}

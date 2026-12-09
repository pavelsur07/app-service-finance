package facts

import (
	"encoding/json"
	"errors"
	"fmt"
	"strings"

	fkhttp "github.com/pavelsur07/app-service-finance/services/shared/fetchkit/httpapi"
)

// ResourceAdsExpense — расход аккаунта Performance за день по кампаниям
// (executor.ResourceAdsExpense): деньгами, бонусами и из предоплаты.
const ResourceAdsExpense = "ozon.ads.expense"

// ResourceAdsCampaigns — снимок кампаний дня (executor.ResourceAdsCampaigns):
// вид кампании для расхода из предоплаты.
const ResourceAdsCampaigns = "ozon.ads.campaigns"

const (
	adsExpenseKeyPrefix   = "ozon:ads-expense:"
	adsCampaignsKeyPrefix = "ozon:ads-campaigns:"
)

// splitAdsExpense — запись = строка кампании за день как в ответе ({"rows": [...]}).
func splitAdsExpense(page []byte) ([]fkhttp.FactRecord, error) {
	var shape struct {
		Rows []json.RawMessage `json:"rows"`
	}
	if err := json.Unmarshal(page, &shape); err != nil {
		return nil, fmt.Errorf("facts: ads expense page: %w", err)
	}
	if shape.Rows == nil {
		return nil, errors.New(`facts: ads expense page has no "rows" array`)
	}
	return keyedByID(shape.Rows, adsExpenseKeyPrefix, false)
}

// splitAdsCampaigns — запись = кампания, кроме архивных: {"id","advObjectType","state"}
// как в ответе. Остальные поля (бюджеты, даты изменения) меняются без смены
// вида и не передаются; архивные кампании не тратят — вид берётся из снимка дня.
func splitAdsCampaigns(page []byte) ([]fkhttp.FactRecord, error) {
	var shape struct {
		List []json.RawMessage `json:"list"`
	}
	if err := json.Unmarshal(page, &shape); err != nil {
		return nil, fmt.Errorf("facts: ads campaigns page: %w", err)
	}
	if shape.List == nil {
		return nil, errors.New(`facts: ads campaigns page has no "list" array`)
	}
	return keyedByID(shape.List, adsCampaignsKeyPrefix, true)
}

func keyedByID(rows []json.RawMessage, prefix string, campaigns bool) ([]fkhttp.FactRecord, error) {
	out := make([]fkhttp.FactRecord, 0, len(rows))
	seen := map[string]int{}
	for i, raw := range rows {
		var row struct {
			ID            json.RawMessage `json:"id"`
			AdvObjectType json.RawMessage `json:"advObjectType"`
			State         json.RawMessage `json:"state"`
		}
		if err := json.Unmarshal(raw, &row); err != nil {
			return nil, fmt.Errorf("facts: row %d: %w", i, err)
		}
		payload := []byte(raw)
		if campaigns {
			var state string
			_ = json.Unmarshal(row.State, &state)
			if state == "CAMPAIGN_STATE_ARCHIVED" {
				continue
			}
			var err error
			if payload, err = json.Marshal(map[string]json.RawMessage{"id": row.ID, "advObjectType": row.AdvObjectType, "state": row.State}); err != nil {
				return nil, err
			}
		}
		// ID строкой или числом — как записан: через float64 большое число стало бы «1.3e+07».
		key := prefix + safePart(strings.Trim(string(row.ID), `"`), payload)
		// Повтор кампании в ответе — отдельная запись по порядку.
		seen[key]++
		if n := seen[key]; n > 1 {
			key = fmt.Sprintf("%s:%d", key, n)
		}
		out = append(out, fkhttp.FactRecord{SourceKey: key, Payload: payload})
	}
	return out, nil
}

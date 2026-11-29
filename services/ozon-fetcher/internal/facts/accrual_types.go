package facts

import (
	"bytes"
	"encoding/json"
	"errors"
	"fmt"
	"reflect"
	"strconv"

	fkhttp "github.com/pavelsur07/app-service-finance/services/shared/fetchkit/httpapi"
)

// ResourceAccrualTypes — справочник начислений Ozon (executor.ResourceAccrualTypes).
const ResourceAccrualTypes = "ozon.finance.accrual-types"

func splitAccrualTypes(page []byte) ([]fkhttp.FactRecord, error) {
	var snapshot struct {
		Types []json.RawMessage `json:"accrual_types"`
	}
	if err := json.Unmarshal(page, &snapshot); err != nil {
		return nil, fmt.Errorf("facts: accrual-types snapshot: %w", err)
	}
	if len(snapshot.Types) == 0 {
		return nil, errors.New(`facts: accrual-types snapshot requires a nonempty "accrual_types" array`)
	}

	records := make([]fkhttp.FactRecord, 0, len(snapshot.Types))
	seen := make(map[uint64]json.RawMessage, len(snapshot.Types))
	for i, raw := range snapshot.Types {
		var row struct {
			ID json.RawMessage `json:"id"`
		}
		if err := json.Unmarshal(raw, &row); err != nil {
			return nil, fmt.Errorf("facts: accrual-types row %d: %w", i, err)
		}
		var idText string
		if err := json.Unmarshal(row.ID, &idText); err != nil {
			idText = string(row.ID)
		}
		id, err := strconv.ParseUint(idText, 10, 64)
		if err != nil || id == 0 {
			return nil, fmt.Errorf("facts: accrual-types row %d has no positive integer id", i)
		}
		if previous, ok := seen[id]; ok {
			if !sameAccrualTypeRow(previous, raw) {
				return nil, fmt.Errorf("facts: accrual-types row %d has conflicting id %d", i, id)
			}
			continue
		}
		seen[id] = raw
		records = append(records, fkhttp.FactRecord{SourceKey: "ozon:accrual-types:" + strconv.FormatUint(id, 10), Payload: raw})
	}
	return records, nil
}

func sameAccrualTypeRow(first, second json.RawMessage) bool {
	if bytes.Equal(first, second) {
		return true
	}
	var rows [2]map[string]any
	for i, raw := range [2]json.RawMessage{first, second} {
		decoder := json.NewDecoder(bytes.NewReader(raw))
		// Числа остаются точными, включая целые за пределами float64.
		decoder.UseNumber()
		if err := decoder.Decode(&rows[i]); err != nil {
			return false
		}
	}
	return reflect.DeepEqual(rows[0], rows[1])
}

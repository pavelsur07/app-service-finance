package facts

import (
	"testing"

	"github.com/stretchr/testify/assert"
	"github.com/stretchr/testify/require"
)

func TestSplitAccrualTypesKeepsOfficialRowsAndStableKeys(t *testing.T) {
	page := `{"accrual_types":[
		{"id":139,"name":"PenaltyFeeShipmentTimeExceeded","description":"Сбор за увеличенное время на отгрузку"},
		{"id":"0140","name":"AnotherService","description":"Официальное описание"},
		{"id":139,"name":"PenaltyFeeShipmentTimeExceeded","description":"Сбор за увеличенное время на отгрузку"}
	]}`

	records, err := Split("ozon.finance.accrual-types", []byte(page))
	require.NoError(t, err)
	require.Len(t, records, 2)
	assert.Equal(t, "ozon:accrual-types:139", records[0].SourceKey)
	assert.Equal(t, `{"id":139,"name":"PenaltyFeeShipmentTimeExceeded","description":"Сбор за увеличенное время на отгрузку"}`, string(records[0].Payload))
	assert.Equal(t, "ozon:accrual-types:140", records[1].SourceKey)
	assert.Equal(t, `{"id":"0140","name":"AnotherService","description":"Официальное описание"}`, string(records[1].Payload))
}

func TestSplitAccrualTypesDeduplicatesDifferentJSONFormatting(t *testing.T) {
	first := `{"id":139, "details": {"label": "Fee", "number": 9007199254740992}}`
	same := `{"details":{"number":9007199254740992,"label":"Fee"},"id":139}`
	page := `{"accrual_types":[` + first + `,` + same + `]}`

	records, err := Split(ResourceAccrualTypes, []byte(page))
	require.NoError(t, err)
	require.Len(t, records, 1)
	assert.Equal(t, first, string(records[0].Payload))
}

func TestSplitAccrualTypesDistinguishesLargeNumbers(t *testing.T) {
	page := `{"accrual_types":[{"id":139,"number":9007199254740992},{"id":139,"number":9007199254740993}]}`

	_, err := Split(ResourceAccrualTypes, []byte(page))
	require.ErrorContains(t, err, "conflicting id 139")
}

func TestSplitAccrualTypesRejectsInvalidSnapshots(t *testing.T) {
	for name, page := range map[string]string{
		"нет массива":           `{"types":[{"id":139}]}`,
		"null вместо массива":   `{"accrual_types":null}`,
		"пустой снимок":         `{"accrual_types":[]}`,
		"вместо строки число":   `{"accrual_types":[139]}`,
		"нет id":                `{"accrual_types":[{"name":"Fee"}]}`,
		"строковый ноль":        `{"accrual_types":[{"id":"0"}]}`,
		"отрицательный id":      `{"accrual_types":[{"id":-139}]}`,
		"дробный id":            `{"accrual_types":[{"id":139.5}]}`,
		"некорректный id":       `{"accrual_types":[{"id":"139abc"}]}`,
		"противоречивый повтор": `{"accrual_types":[{"id":139,"name":"Fee"},{"id":"139","name":"Different"}]}`,
	} {
		t.Run(name, func(t *testing.T) {
			records, err := Split("ozon.finance.accrual-types", []byte(page))
			require.ErrorContains(t, err, "facts: accrual-types")
			assert.Empty(t, records)
		})
	}
}

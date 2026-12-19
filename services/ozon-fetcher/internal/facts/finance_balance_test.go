package facts

import (
	"testing"

	"github.com/stretchr/testify/assert"
	"github.com/stretchr/testify/require"
)

func TestSplitFinanceBalance(t *testing.T) {
	page := `{"cashflows":{"services":[]},"total":{"closing_balance":{"currency_code":"RUB","value":12.5},"payments":[{"currency_code":"RUB","value":100}]}}`

	records, err := Split(ResourceFinanceBalance, []byte(page))
	require.NoError(t, err)
	require.Len(t, records, 1, "день — одна запись")
	assert.Equal(t, "ozon:finance-balance", records[0].SourceKey)
	assert.JSONEq(t, page, string(records[0].Payload), "ответ уходит целиком")

	for name, body := range map[string]string{
		"не json":         `nope`,
		"нет total":       `{"cashflows":{}}`,
		"total не объект": `{"total":[]}`,
		"total null":      `{"total":null}`,
	} {
		t.Run(name, func(t *testing.T) {
			_, err := Split(ResourceFinanceBalance, []byte(body))
			require.Error(t, err)
		})
	}
}

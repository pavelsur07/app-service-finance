package facts

import (
	"fmt"
	"testing"

	"github.com/stretchr/testify/assert"
	"github.com/stretchr/testify/require"
)

const ordersPage = `{"postings":[
	{"posting_number":"0110-1","order_id":1,"status":"delivered","substatus":"posting_received","created_at":"2026-11-01T09:00:00Z","in_process_at":"2026-11-01T09:01:00Z",
	 "products":[{"sku":11,"offer_id":"A-1","name":"Товар","quantity":2,"price":"1990.0000","currency_code":"RUB"}],
	 "analytics_data":{"city":"Москва"},"financial_data":{"products":[]},"cancellation":null},
	{"posting_number":"0110-2","status":"cancelled","created_at":"2026-11-01T10:00:00Z","products":[{"sku":12,"offer_id":"B","quantity":1}]}
],"has_next":false,"cursor":""}`

func TestSplitOrdersOneRecordPerPosting(t *testing.T) {
	for _, resource := range []string{ResourceOrdersFBO, ResourceOrdersFBS} {
		records, err := Split(resource, []byte(ordersPage))

		require.NoError(t, err, resource)
		require.Len(t, records, 2)
		assert.Equal(t, "ozon:orders:0110-1", records[0].SourceKey)
		assert.JSONEq(t, `{"posting_number":"0110-1","status":"delivered","created_at":"2026-11-01T09:00:00Z",
			"products":[{"sku":11,"offer_id":"A-1","quantity":2,"price":"1990.0000","currency_code":"RUB"}]}`, string(records[0].Payload),
			"только статус, дата и товары; типы — как в источнике")
		assert.Equal(t, "ozon:orders:0110-2", records[1].SourceKey)
		assert.JSONEq(t, `{"posting_number":"0110-2","status":"cancelled","created_at":"2026-11-01T10:00:00Z",
			"products":[{"sku":12,"offer_id":"B","quantity":1,"price":null,"currency_code":null}]}`, string(records[1].Payload), "товар без цены — null")
	}
}

// Перечитывание дня без смены статуса не должно менять хеш записи.
func TestSplitOrdersPayloadIgnoresVolatileFields(t *testing.T) {
	base := `{"postings":[{"posting_number":"P1","status":"delivering","substatus":"%s","created_at":"c","products":[],"analytics_data":{"warehouse":"%s"},"customer":{"name":"%s"}}]}`
	one, err := Split(ResourceOrdersFBO, []byte(fmt.Sprintf(base, "a", "w1", "Иван")))
	require.NoError(t, err)
	two, err := Split(ResourceOrdersFBO, []byte(fmt.Sprintf(base, "b", "w2", "Пётр")))
	require.NoError(t, err)
	assert.Equal(t, one, two)
	assert.NotContains(t, string(one[0].Payload), "Иван", "данные покупателя не попадают в факт")

	delivered, err := Split(ResourceOrdersFBO, []byte(`{"postings":[{"posting_number":"P1","status":"delivered","created_at":"c","products":[]}]}`))
	require.NoError(t, err)
	assert.NotEqual(t, one[0].Payload, delivered[0].Payload, "смена статуса — новая запись")
}

func TestSplitOrdersPageShapes(t *testing.T) {
	inResult, err := Split(ResourceOrdersFBS, []byte(`{"result":{"postings":[{"posting_number":"P1","status":"s","created_at":"c","products":[]}],"has_next":false}}`))
	require.NoError(t, err)
	require.Len(t, inResult, 1, "форма с result")

	empty, err := Split(ResourceOrdersFBO, []byte(`{"postings":[],"has_next":false,"cursor":""}`))
	require.NoError(t, err)
	assert.Empty(t, empty, "день без заказов")

	for name, page := range map[string]string{
		"не json":               `nope`,
		"нет postings":          `{"has_next":false}`,
		"postings не массив":    `{"postings":{}}`,
		"отправление не объект": `{"postings":[1]}`,
		"нет номера":            `{"postings":[{"status":"s"}]}`,
		"номер с пробелом":      `{"postings":[{"posting_number":"a b"}]}`,
		"номер числом":          `{"postings":[{"posting_number":1}]}`,
		"товары не массив":      `{"postings":[{"posting_number":"P1","products":{}}]}`,
		"номер повторяется":     `{"postings":[{"posting_number":"P1","status":"a"},{"posting_number":"P1","status":"b"}]}`,
	} {
		t.Run(name, func(t *testing.T) {
			_, err := Split(ResourceOrdersFBO, []byte(page))
			require.Error(t, err)
		})
	}
}

package facts

import (
	"testing"

	"github.com/stretchr/testify/assert"
	"github.com/stretchr/testify/require"
)

func TestSplitAdsExpenseRowsAsIs(t *testing.T) {
	numeric, err := Split(ResourceAdsExpense, []byte(`{"rows":[{"id":13075769}]}`))
	require.NoError(t, err)
	assert.Equal(t, "ozon:ads-expense:13075769", numeric[0].SourceKey)

	page := `{"rows":[{"id":"13075769","title":"T","date":"2026-11-01","moneySpent":"0","bonusSpent":"0","prepaymentSpent":"10357,36"},{"id":"5","moneySpent":"1"}]}`
	records, err := Split(ResourceAdsExpense, []byte(page))
	require.NoError(t, err)
	require.Len(t, records, 2)
	assert.Equal(t, "ozon:ads-expense:13075769", records[0].SourceKey)
	assert.JSONEq(t, `{"id":"13075769","title":"T","date":"2026-11-01","moneySpent":"0","bonusSpent":"0","prepaymentSpent":"10357,36"}`, string(records[0].Payload))

	empty, err := Split(ResourceAdsExpense, []byte(`{"rows":[]}`))
	require.NoError(t, err)
	assert.Empty(t, empty)
	_, err = Split(ResourceAdsExpense, []byte(`{"list":[]}`))
	require.Error(t, err)
}

func TestSplitAdsCampaignsKeepsTypeOfNonArchived(t *testing.T) {
	page := `{"list":[{"id":"1","advObjectType":"SKU","state":"CAMPAIGN_STATE_RUNNING","budget":"0"},{"id":"2","advObjectType":"SKU","state":"CAMPAIGN_STATE_ARCHIVED"},{"id":"3","advObjectType":"SEARCH_PROMO","state":"CAMPAIGN_STATE_STOPPED"}],"total":"3"}`
	records, err := Split(ResourceAdsCampaigns, []byte(page))
	require.NoError(t, err)
	require.Len(t, records, 2)
	assert.Equal(t, "ozon:ads-campaigns:1", records[0].SourceKey)
	assert.JSONEq(t, `{"id":"1","advObjectType":"SKU","state":"CAMPAIGN_STATE_RUNNING"}`, string(records[0].Payload), "без бюджетов и дат")
	assert.Equal(t, "ozon:ads-campaigns:3", records[1].SourceKey)
}

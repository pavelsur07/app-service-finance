package planner

import (
	"testing"

	"github.com/stretchr/testify/assert"
	"github.com/stretchr/testify/require"

	"github.com/pavelsur07/app-service-finance/services/ozon-fetcher/internal/connections"
	"github.com/pavelsur07/app-service-finance/services/ozon-fetcher/internal/executor"
)

func TestProductsSnapshotOnlyForTodayWithoutRefresh(t *testing.T) {
	cabs := []connections.Cabinet{seller("a", executor.ResourceProductsList, executor.ResourceProductsInfo)}
	// 00:05 МСК 22.10 — первый проход нового дня.
	p := Build(at("2026-10-22 00:05"), cabs, DefaultConfig(msk))

	for _, r := range []string{executor.ResourceProductsList, executor.ResourceProductsInfo} {
		assert.Equal(t, []string{"2026-10-22"}, periods(p.Ensure, r), r)
		s := specFor(p.Ensure, r, "2026-10-22")
		require.NotNil(t, s, r)
		assert.False(t, s.Refresh, "снимок дня — один раз")
		assert.Equal(t, PriorityRoutine, s.Priority)
		if r == executor.ResourceProductsInfo {
			assert.Equal(t, at("2026-10-22 00:06"), s.RunAt, "подробности — после списка")
		}
		for _, rf := range p.Refreshes {
			assert.Empty(t, periods(rf.Specs, r), "каталог не перечитывается")
		}
	}
}

func TestProductsNotPlannedWithoutResource(t *testing.T) {
	p := Build(at("2026-10-22 12:00"), []connections.Cabinet{seller("a", allFinance...)}, DefaultConfig(msk))
	assert.Empty(t, periods(p.Ensure, executor.ResourceProductsList))
	assert.Empty(t, periods(p.Ensure, executor.ResourceProductsInfo))

	onlyInfo := Build(at("2026-10-22 12:00"), []connections.Cabinet{seller("a", executor.ResourceProductsInfo)}, DefaultConfig(msk))
	assert.Empty(t, periods(onlyInfo.Ensure, executor.ResourceProductsInfo), "подробности — только со списком")
}

func TestProductsDoNotChangeOtherPlans(t *testing.T) {
	base := []string{executor.ResourceOrdersFBO, executor.ResourceAccrualPostings}
	base = append(base, allFinance...)
	without := Build(at("2026-10-22 03:00"), []connections.Cabinet{seller("a", base...)}, DefaultConfig(msk))
	with := Build(at("2026-10-22 03:00"), []connections.Cabinet{seller("a", append(base, executor.ResourceProductsList, executor.ResourceProductsInfo)...)}, DefaultConfig(msk))

	assert.Len(t, with.Ensure, len(without.Ensure)+2)
	assert.Equal(t, without.Refreshes, with.Refreshes)
}

func TestStocksSnapshotTodayFrom0500(t *testing.T) {
	cabs := []connections.Cabinet{seller("a", executor.ResourceStocks)}

	for _, now := range []string{"2026-10-22 00:05", "2026-10-25 12:00", "2026-10-26 00:05"} {
		p := Build(at(now), cabs, DefaultConfig(msk))
		day := now[:10]
		assert.Equal(t, []string{day}, periods(p.Ensure, executor.ResourceStocks), now)
		s := specFor(p.Ensure, executor.ResourceStocks, day)
		require.NotNil(t, s)
		assert.Equal(t, at(day+" 05:00"), s.RunAt, "и в воскресенье, и в понедельник — один снимок в 05:00")
		assert.False(t, s.Refresh)
		assert.Len(t, p.Ensure, 1, "отдельного снимка конца недели нет")
	}
}

func TestStocksRemovedWeekCloseFromStaleSnapshotIsIgnored(t *testing.T) {
	// Снимок кабинетов, закэшированный до снятия ресурса, ещё объявляет его.
	p := Build(at("2026-10-25 12:00"), []connections.Cabinet{seller("a", executor.ResourceStocks, "ozon.stocks.week-close")}, DefaultConfig(msk))
	assert.Equal(t, []string{"2026-10-25"}, periods(p.Ensure, executor.ResourceStocks))
	assert.Empty(t, periods(p.Ensure, "ozon.stocks.week-close"))
}

func TestStocksNotPlannedWithoutResource(t *testing.T) {
	p := Build(at("2026-10-25 12:00"), []connections.Cabinet{seller("a", allFinance...)}, DefaultConfig(msk))
	assert.Empty(t, periods(p.Ensure, executor.ResourceStocks))
}

func TestPricesAndWarehouseStocksSnapshotsFrom0500(t *testing.T) {
	cabs := []connections.Cabinet{seller("a", executor.ResourceStocks, executor.ResourceStocksWarehouses, executor.ResourcePrices)}

	p := Build(at("2026-10-25 00:05"), cabs, DefaultConfig(msk))

	day := "2026-10-25"
	assert.Equal(t, []string{day}, periods(p.Ensure, executor.ResourcePrices))
	assert.Equal(t, []string{day}, periods(p.Ensure, executor.ResourceStocksWarehouses))
	prices := specFor(p.Ensure, executor.ResourcePrices, day)
	require.NotNil(t, prices)
	assert.Equal(t, at(day+" 05:00"), prices.RunAt)
	assert.False(t, prices.Refresh)
	wh := specFor(p.Ensure, executor.ResourceStocksWarehouses, day)
	require.NotNil(t, wh)
	assert.Equal(t, at(day+" 05:01"), wh.RunAt, "минутой позже снимка остатков: SKU берутся из него")
	assert.Empty(t, p.Refreshes)
}

func TestWarehouseStocksNeedStocksResource(t *testing.T) {
	p := Build(at("2026-10-25 12:00"), []connections.Cabinet{seller("a", executor.ResourceStocksWarehouses, executor.ResourcePrices)}, DefaultConfig(msk))
	assert.Empty(t, periods(p.Ensure, executor.ResourceStocksWarehouses), "без снимка остатков нет SKU")
	assert.Equal(t, []string{"2026-10-25"}, periods(p.Ensure, executor.ResourcePrices), "цены от остатков не зависят")
}

func TestSearchAnalyticsBackfillFromDefaultAndTail(t *testing.T) {
	cabs := []connections.Cabinet{seller("a", executor.ResourceStocks, executor.ResourceSearchQueries, executor.ResourceSearchDetails)}

	p := Build(at("2026-10-24 12:00"), cabs, DefaultConfig(msk))

	for _, resource := range []string{executor.ResourceSearchQueries, executor.ResourceSearchDetails} {
		days := periods(p.Ensure, resource)
		require.NotEmpty(t, days, resource)
		assert.Equal(t, "2026-09-21", days[0], "догон с самого раннего дня")
		assert.Equal(t, "2026-10-22", days[len(days)-1], "до D−2")
		s := specFor(p.Ensure, resource, "2026-10-01")
		require.NotNil(t, s)
		assert.Equal(t, PriorityBackfill, s.Priority)
	}
	var tail *Refresh
	for i := range p.Refreshes {
		if p.Refreshes[i].Kind == KindSearchTail {
			tail = &p.Refreshes[i]
		}
	}
	require.NotNil(t, tail)
	assert.Len(t, tail.Specs, 2*SearchTailDays)
	assert.Equal(t, "2026-10-21", tail.Specs[0].PeriodKey)
	assert.True(t, tail.Specs[0].Refresh)
}

func TestSearchAnalyticsBackfillNotDeeperThanHistory(t *testing.T) {
	cabs := []connections.Cabinet{seller("a", executor.ResourceStocks, executor.ResourceSearchQueries)}
	p := Build(at("2026-11-30 12:00"), cabs, DefaultConfig(msk))
	days := periods(p.Ensure, executor.ResourceSearchQueries)
	require.NotEmpty(t, days)
	assert.Equal(t, "2026-10-28", days[0], "не глубже D−33")
}

func TestSearchAnalyticsNeedStocks(t *testing.T) {
	p := Build(at("2026-10-24 12:00"), []connections.Cabinet{seller("a", executor.ResourceSearchQueries)}, DefaultConfig(msk))
	assert.Empty(t, periods(p.Ensure, executor.ResourceSearchQueries))
	for _, r := range p.Refreshes {
		assert.NotEqual(t, KindSearchTail, r.Kind)
	}
}

func TestReturnsBackfillAndTail(t *testing.T) {
	p := Build(at("2026-10-24 12:00"), []connections.Cabinet{seller("a", executor.ResourceReturns)}, DefaultConfig(msk))

	days := periods(p.Ensure, executor.ResourceReturns)
	require.NotEmpty(t, days)
	assert.Equal(t, "2026-08-01", days[0])
	assert.Equal(t, "2026-10-23", days[len(days)-1], "сегодня не грузится")
	tail := refresh(p, KindReturnsTail)
	require.NotNil(t, tail)
	assert.Len(t, tail.Specs, ReturnsTailDays)
	assert.Equal(t, "2026-10-23", tail.Specs[0].PeriodKey)
	assert.True(t, tail.Specs[0].Refresh)

	none := Build(at("2026-10-24 12:00"), []connections.Cabinet{seller("a", allFinance...)}, DefaultConfig(msk))
	assert.Empty(t, periods(none.Ensure, executor.ResourceReturns))
	assert.Nil(t, refresh(none, KindReturnsTail))
}

func TestBalanceBackfillAndTail(t *testing.T) {
	p := Build(at("2026-12-19 12:00"), []connections.Cabinet{seller("a", executor.ResourceFinanceBalance)}, DefaultConfig(msk))

	days := periods(p.Ensure, executor.ResourceFinanceBalance)
	require.Len(t, days, 79, "2026-10-01 … 2026-12-18")
	assert.Equal(t, "2026-10-01", days[0])
	assert.Equal(t, "2026-12-18", days[len(days)-1], "сегодня не грузится")
	for _, s := range p.Ensure {
		if s.ResourceType == executor.ResourceFinanceBalance && s.PeriodKey == "2026-12-18" {
			assert.Equal(t, PriorityRoutine, s.Priority, "вчера — не в хвосте догона")
		}
	}
	tail := refresh(p, KindBalanceTail)
	require.NotNil(t, tail)
	assert.Len(t, tail.Specs, BalanceTailDays)
	assert.Equal(t, "2026-12-18", tail.Specs[0].PeriodKey)
	assert.Equal(t, "2026-12-12", tail.Specs[BalanceTailDays-1].PeriodKey)
	assert.True(t, tail.Specs[0].Refresh)

	early := Build(at("2026-10-03 12:00"), []connections.Cabinet{seller("a", executor.ResourceFinanceBalance)}, DefaultConfig(msk))
	assert.Len(t, refresh(early, KindBalanceTail).Specs, 2, "хвост не глубже первого дня")

	none := Build(at("2026-12-19 12:00"), []connections.Cabinet{seller("a", allFinance...)}, DefaultConfig(msk))
	assert.Empty(t, periods(none.Ensure, executor.ResourceFinanceBalance))
	assert.Nil(t, refresh(none, KindBalanceTail))
}

func TestReferenceSnapshotsTodayFrom0500(t *testing.T) {
	cabs := []connections.Cabinet{seller("a", executor.ResourceActions, executor.ResourceSupplies, executor.ResourceClusters)}
	p := Build(at("2026-10-24 01:00"), cabs, DefaultConfig(msk))
	for _, resource := range []string{executor.ResourceActions, executor.ResourceSupplies, executor.ResourceClusters} {
		assert.Equal(t, []string{"2026-10-24"}, periods(p.Ensure, resource), resource)
		s := specFor(p.Ensure, resource, "2026-10-24")
		require.NotNil(t, s, resource)
		assert.Equal(t, at("2026-10-24 05:00"), s.RunAt, resource)
	}
	none := Build(at("2026-10-24 01:00"), []connections.Cabinet{seller("a", allFinance...)}, DefaultConfig(msk))
	assert.Empty(t, periods(none.Ensure, executor.ResourceActions))
}

func TestFunnelBackfillAndTail(t *testing.T) {
	p := Build(at("2026-11-18 12:00"), []connections.Cabinet{seller("a", executor.ResourceFunnel)}, DefaultConfig(msk))

	days := periods(p.Ensure, executor.ResourceFunnel)
	require.Len(t, days, FunnelDepthDays)
	assert.Equal(t, "2026-10-19", days[0], "догон не глубже FunnelDepthDays")
	assert.Equal(t, "2026-11-17", days[len(days)-1], "вчера; сегодня — день неполный")
	tail := refresh(p, KindFunnelTail)
	require.NotNil(t, tail)
	assert.Len(t, tail.Specs, FunnelTailDays, "отмены и возвраты Ozon пишет на день заказа")
	assert.Equal(t, "2026-11-17", tail.Specs[0].PeriodKey)

	none := Build(at("2026-11-18 12:00"), []connections.Cabinet{seller("a", allFinance...)}, DefaultConfig(msk))
	assert.Empty(t, periods(none.Ensure, executor.ResourceFunnel))
	assert.Nil(t, refresh(none, KindFunnelTail))
}

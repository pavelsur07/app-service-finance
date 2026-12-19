// Package planner — план загрузки WB: какие задачи поставить на момент now
// (docs/tasks/wb-fetcher-finance/stages/stage-2.md). Только постановка, без
// загрузки; цикл — fetchkit/schedule.
package planner

import (
	"log/slog"
	"time"

	"github.com/pavelsur07/app-service-finance/services/shared/fetchkit/schedule"
	"github.com/pavelsur07/app-service-finance/services/shared/fetchkit/store"
	"github.com/pavelsur07/app-service-finance/services/wb-fetcher/internal/connections"
	"github.com/pavelsur07/app-service-finance/services/wb-fetcher/internal/executor"
)

// Приоритеты: вчерашний день раньше прошлой недели, неделя раньше хвостов.
const (
	PriorityYesterday = 10
	PriorityWeek      = 7
	PriorityTail      = 5
	PriorityHistory   = 1
)

// KindDailyTail — суточное перечитывание вчера и хвоста: WB дописывает строки
// отчёта задним числом (Symfony перечитывает 14 дней каждый час).
const KindDailyTail = "wb_daily_tail"

// KindWeeklyTail — суточное перечитывание трёх последних недель: недельный
// отчёт — эталон сверки, WB правит его задним числом.
const KindWeeklyTail = "wb_weekly_tail"

// RefreshWeeks — последних полных недель в загрузке и перечитывании.
const RefreshWeeks = 3

// DefaultTailDays — дней перед вчера в окне загрузки и перечитывания.
const DefaultTailDays = 14

// DailyHistoryDays — дней дневного отчёта до вчера включительно, загружаемых однократно: новый
// контур считает ОПиУ и экономику за прошлые месяцы, окна перечитывания для этого мало.
const DailyHistoryDays = 90

// DefaultDailyStart — с этого часа МСК грузится отчёт за вчера: ночью WB его
// ещё не опубликовал (Symfony — 03:10), пустой ответ закрыл бы день до завтра.
const DefaultDailyStart = 4 * time.Hour

// KindAdsTail — суточное перечитывание рекламы за вчера и AdsRefreshDays: списания
// WB проводит с задержкой.
const KindAdsTail = "wb_ads_tail"

// AdsHistoryDays — дней рекламы, загружаемых однократно (окно сверки и ночной перезагрузки
// нового контура); AdsRefreshDays — из них перечитываются каждые сутки.
const (
	AdsHistoryDays = 45
	AdsRefreshDays = 7
)

// KindFunnelTail — суточное перечитывание воронки: выкупы и отмены WB пишет на
// день заказа, поэтому прошедшие дни меняются.
const KindFunnelTail = "wb_funnel_tail"

// FunnelDays — дней воронки до вчера включительно: загружаются и перечитываются
// каждые сутки (запрос на день — до 1000 карточек). Глубже — только после
// живой проверки метода (docs/tasks/marketplace-funnel/TASK.md, этап 1).
const FunnelDays = 30

// KindSearchTail — суточное перечитывание хвоста поиска.
const KindSearchTail = "wb_search_tail"

// SearchDays — дней поиска до вчера включительно, загружаемых один раз;
// SearchRefreshDays — из них перечитываются каждые сутки: вчерашний день WB
// досчитывает, а кабинету без «Джема» перечитывание заменит служебную страницу
// данными, когда подписка появится. Прошлые дни поиска не меняются (выкупов в
// нём нет), поэтому хвост короче, чем у воронки.
const (
	SearchDays        = 30
	SearchRefreshDays = 7
)

// BalanceAt — с этого часа МСК снимок дня берётся повторно (один раз): запись дня — вечерний баланс,
// с запасом на повторы до полуночи (после неё задача дня — snapshot_day_passed). Первый снимок — сразу.
const BalanceAt = 21 * time.Hour

// KindBalanceEvening — вечерний повтор снимка баланса.
const KindBalanceEvening = "wb_balance_evening"

// PriorityBalance — выше вчерашнего отчёта: снимок годен только сегодня, слот кабинета общий с отчётом;
// выше прежнего приоритета задачи — значит, её время запуска переносится на «сейчас».
const PriorityBalance = 11

// Config — параметры окна.
type Config struct {
	Location    *time.Location // Europe/Moscow
	TailDays    int            // дней перед вчера
	HistoryDays int            // дней до вчера включительно, загружаемых один раз; 0 — только окно
	DailyStart  time.Duration  // смещение от полуночи МСК для вчера и перечитывания
}

func DefaultConfig(loc *time.Location) Config {
	return Config{Location: loc, TailDays: DefaultTailDays, DailyStart: DefaultDailyStart}
}

// Build — задачи для кабинетов на момент now.
func Build(now time.Time, cabinets []connections.Cabinet, cfg Config) schedule.Plan {
	local := now.In(cfg.Location)
	today := time.Date(local.Year(), local.Month(), local.Day(), 0, 0, 0, 0, cfg.Location)
	yesterday := today.AddDate(0, 0, -1)
	runDate := today.Format(time.DateOnly)
	start := today.Add(cfg.DailyStart)
	if now.After(start) {
		start = now
	}
	// Понедельник прошлой недели и самой старой перечитываемой.
	lastWeek := today.AddDate(0, 0, -(int(today.Weekday())+6)%7-7)
	oldestWeek := lastWeek.AddDate(0, 0, -7*(RefreshWeeks-1))

	var plan schedule.Plan
	for _, cab := range cabinets {
		weekly := cab.Supports(executor.ResourceWeekly)
		if cab.Supports(executor.ResourceDaily) {
			// Обе стороны сверки недели свежие одновременно: дневное окно не
			// короче перечитываемых недель.
			days := cfg.TailDays
			if back := int(yesterday.Sub(oldestWeek).Hours()/24 + 0.5); weekly && back > days {
				days = back
			}
			tail := schedule.Refresh{Kind: KindDailyTail, RunDate: runDate, ConnectionRef: cab.Ref}
			for i := 0; i <= days; i++ {
				k := key(cab.Ref, executor.ResourceDaily, yesterday.AddDate(0, 0, -i).Format(time.DateOnly))
				ensure := store.TaskSpec{TaskKey: k, Priority: PriorityTail, RunAt: now}
				if i == 0 {
					ensure.Priority, ensure.RunAt = PriorityYesterday, start
				}
				plan.Ensure = append(plan.Ensure, ensure)
				tail.Specs = append(tail.Specs, store.TaskSpec{TaskKey: k, Priority: ensure.Priority, Refresh: true, RunAt: start})
			}
			for i := days + 1; i < cfg.HistoryDays; i++ {
				k := key(cab.Ref, executor.ResourceDaily, yesterday.AddDate(0, 0, -i).Format(time.DateOnly))
				plan.Ensure = append(plan.Ensure, store.TaskSpec{TaskKey: k, Priority: PriorityHistory, RunAt: now})
			}
			plan.Refreshes = append(plan.Refreshes, tail)
		}
		if cab.Supports(executor.ResourceAds) {
			tail := schedule.Refresh{Kind: KindAdsTail, RunDate: runDate, ConnectionRef: cab.Ref}
			for i := 0; i < AdsHistoryDays; i++ {
				k := key(cab.Ref, executor.ResourceAds, yesterday.AddDate(0, 0, -i).Format(time.DateOnly))
				ensure := store.TaskSpec{TaskKey: k, Priority: PriorityTail, RunAt: now}
				if i == 0 {
					ensure.Priority, ensure.RunAt = PriorityYesterday, start
				}
				plan.Ensure = append(plan.Ensure, ensure)
				if i <= AdsRefreshDays {
					tail.Specs = append(tail.Specs, store.TaskSpec{TaskKey: k, Priority: ensure.Priority, Refresh: true, RunAt: start})
				}
			}
			plan.Refreshes = append(plan.Refreshes, tail)
		}
		if cab.Supports(executor.ResourceFunnel) {
			tail := schedule.Refresh{Kind: KindFunnelTail, RunDate: runDate, ConnectionRef: cab.Ref}
			for i := 0; i < FunnelDays; i++ {
				// Ниже отчёта и рекламы: воронка делит с отчётом слот кабинета.
				k := key(cab.Ref, executor.ResourceFunnel, yesterday.AddDate(0, 0, -i).Format(time.DateOnly))
				plan.Ensure = append(plan.Ensure, store.TaskSpec{TaskKey: k, Priority: PriorityHistory, RunAt: start})
				tail.Specs = append(tail.Specs, store.TaskSpec{TaskKey: k, Priority: PriorityHistory, Refresh: true, RunAt: start})
			}
			plan.Refreshes = append(plan.Refreshes, tail)
		}
		if cab.Supports(executor.ResourceSearch) {
			tail := schedule.Refresh{Kind: KindSearchTail, RunDate: runDate, ConnectionRef: cab.Ref}
			for i := 0; i < SearchDays; i++ {
				k := key(cab.Ref, executor.ResourceSearch, yesterday.AddDate(0, 0, -i).Format(time.DateOnly))
				plan.Ensure = append(plan.Ensure, store.TaskSpec{TaskKey: k, Priority: PriorityHistory, RunAt: start})
				if i < SearchRefreshDays {
					tail.Specs = append(tail.Specs, store.TaskSpec{TaskKey: k, Priority: PriorityHistory, Refresh: true, RunAt: start})
				}
			}
			plan.Refreshes = append(plan.Refreshes, tail)
		}
		if cab.Supports(executor.ResourceBalance) {
			k := key(cab.Ref, executor.ResourceBalance, runDate)
			plan.Ensure = append(plan.Ensure, store.TaskSpec{TaskKey: k, Priority: PriorityBalance, RunAt: now})
			if !now.Before(today.Add(BalanceAt)) {
				plan.Refreshes = append(plan.Refreshes, schedule.Refresh{Kind: KindBalanceEvening, RunDate: runDate, ConnectionRef: cab.Ref,
					Specs: []store.TaskSpec{{TaskKey: k, Priority: PriorityBalance, Refresh: true, RunAt: now}}})
			}
		}
		if weekly {
			tail := schedule.Refresh{Kind: KindWeeklyTail, RunDate: runDate, ConnectionRef: cab.Ref}
			for i := 0; i < RefreshWeeks; i++ {
				k := key(cab.Ref, executor.ResourceWeekly, executor.WeekKey(lastWeek.AddDate(0, 0, -7*i)))
				ensure := store.TaskSpec{TaskKey: k, Priority: PriorityTail, RunAt: now}
				if i == 0 {
					ensure.Priority, ensure.RunAt = PriorityWeek, start
				}
				plan.Ensure = append(plan.Ensure, ensure)
				tail.Specs = append(tail.Specs, store.TaskSpec{TaskKey: k, Priority: ensure.Priority, Refresh: true, RunAt: start})
			}
			plan.Refreshes = append(plan.Refreshes, tail)
		}
	}
	return plan
}

func key(ref, resource, period string) store.TaskKey {
	return store.TaskKey{ConnectionRef: ref, ResourceType: resource, PeriodKey: period}
}

// NewScheduler — цикл планировщика ядра с планом WB.
func NewScheduler(cfg Config, every time.Duration, tasks schedule.TaskStore, cabinets schedule.Cabinets[connections.Cabinet],
	logger *slog.Logger, now func() time.Time) *schedule.Scheduler[connections.Cabinet] {
	return schedule.NewScheduler(func(at time.Time, list []connections.Cabinet) schedule.Plan { return Build(at, list, cfg) },
		every, tasks, cabinets, logger, now)
}

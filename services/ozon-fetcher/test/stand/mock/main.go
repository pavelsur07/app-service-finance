// Мок стенда (этапы 11, 13): фейковый Symfony (/internal/marketplace-connections)
// и Ozon Seller API с детерминированными обезличенными ответами.
//
// Кабинеты: cab-ok (обычный), cab-429 (каждый 3-й запрос by-day — 429 с
// Retry-After: 1), cab-401 (ключ отклонён). Счётчики — GET /stats.
//
// REAL_CLIENT_ID + REAL_API_KEY: снимок отдаёт один реальный кабинет с этими
// ключами (проверка на настоящем Ozon; OZON_BASE_URL сервиса — по умолчанию).
// Ключи живут только в env контейнера и не логируются.
package main

import (
	"encoding/json"
	"fmt"
	"log"
	"net/http"
	"os"
	"strings"
	"sync"
	"time"
)

var (
	mu    sync.Mutex
	stats = map[string]int{}
)

func count(key string) int {
	mu.Lock()
	defer mu.Unlock()
	stats[key]++
	return stats[key]
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(v)
}

func cabinet(ref string) map[string]any {
	return map[string]any{
		"connection_ref": ref, "company_id": "company-" + ref, "provider": "ozon",
		"updated_at":     "2026-10-17T09:00:00+03:00",
		"credentials":    map[string]any{"seller": map[string]string{"client_id": "client-" + ref, "api_key": "key-" + ref}, "performance": nil},
		"resource_types": []string{"ozon.finance.accrual-by-day", "ozon.finance.accrual-types", "ozon.finance.realization", "ozon.finance.mutual-settlement", "ozon.finance.balance"},
	}
}

func main() {
	token := os.Getenv("INTERNAL_AUTH_TOKEN")
	mux := http.NewServeMux()

	mux.HandleFunc("GET /internal/marketplace-connections", func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer "+token {
			writeJSON(w, 401, map[string]any{"error": map[string]string{"code": "internal_auth_required"}})
			return
		}
		count("snapshot")
		if id, key := os.Getenv("REAL_CLIENT_ID"), os.Getenv("REAL_API_KEY"); id != "" && key != "" {
			real := cabinet("cab-real")
			real["credentials"] = map[string]any{"seller": map[string]string{"client_id": id, "api_key": key}, "performance": nil}
			writeJSON(w, 200, map[string]any{"schema_version": "1", "generated_at": time.Now().Format(time.RFC3339), "connections": []any{real}})
			return
		}
		writeJSON(w, 200, map[string]any{
			"schema_version": "1", "generated_at": time.Now().Format(time.RFC3339),
			"connections": []any{cabinet("cab-ok"), cabinet("cab-429"), cabinet("cab-401")},
		})
	})

	ozon := func(handler func(w http.ResponseWriter, r *http.Request, ref string, body map[string]any)) http.HandlerFunc {
		return func(w http.ResponseWriter, r *http.Request) {
			ref := strings.TrimPrefix(r.Header.Get("Client-Id"), "client-")
			if r.Header.Get("Api-Key") != "key-"+ref || ref == "cab-401" {
				count(ref + " 401")
				writeJSON(w, 401, map[string]any{"code": 16, "message": "Invalid Api-Key"})
				return
			}
			var body map[string]any
			_ = json.NewDecoder(r.Body).Decode(&body)
			handler(w, r, ref, body)
		}
	}

	mux.HandleFunc("POST /v1/finance/accrual/by-day", ozon(func(w http.ResponseWriter, _ *http.Request, ref string, body map[string]any) {
		n := count(ref + " by-day")
		if ref == "cab-429" && n%3 == 0 {
			count(ref + " 429")
			w.Header().Set("Retry-After", "1")
			writeJSON(w, 429, map[string]any{"code": 8, "message": "rate limit"})
			return
		}
		day, _ := body["date"].(string)
		cursor, _ := body["last_id"].(string)
		if cursor == "" {
			writeJSON(w, 200, map[string]any{"accruals": []any{map[string]any{"accrual_id": day + "-1", "accrued_category": "POSTING"}}, "last_id": day + "-c1"})
			return
		}
		writeJSON(w, 200, map[string]any{"accruals": []any{map[string]any{"accrual_id": day + "-2", "accrued_category": "ITEM"}}, "last_id": ""})
	}))
	mux.HandleFunc("POST /v1/finance/accrual/types", ozon(func(w http.ResponseWriter, _ *http.Request, ref string, _ map[string]any) {
		count(ref + " types")
		writeJSON(w, 200, map[string]any{"accrual_types": []any{map[string]any{"id": 1, "name": "Acquiring"}}})
	}))
	mux.HandleFunc("POST /v1/report/finance/realization/list", ozon(func(w http.ResponseWriter, _ *http.Request, ref string, body map[string]any) {
		count(ref + " realization-list")
		writeJSON(w, 200, map[string]any{"reports": []any{map[string]any{"number": "1", "from": body["from"], "to": body["to"]}}})
	}))
	mux.HandleFunc("POST /v1/report/finance/realization/number/create", ozon(func(w http.ResponseWriter, _ *http.Request, ref string, _ map[string]any) {
		count(ref + " realization")
		writeJSON(w, 200, map[string]any{"code": "rep-" + ref})
	}))
	mux.HandleFunc("POST /v1/finance/mutual-settlement", ozon(func(w http.ResponseWriter, _ *http.Request, ref string, _ map[string]any) {
		count(ref + " mutual-settlement")
		writeJSON(w, 200, map[string]any{"result": map[string]any{"code": "rep-" + ref}})
	}))
	mux.HandleFunc("POST /v1/finance/balance", ozon(func(w http.ResponseWriter, _ *http.Request, ref string, _ map[string]any) {
		count(ref + " balance")
		money := map[string]any{"currency_code": "RUB", "value": 0}
		writeJSON(w, 200, map[string]any{"total": map[string]any{"opening_balance": money, "closing_balance": money, "accrued": money, "payments": []any{}}, "cashflows": map[string]any{}})
	}))
	mux.HandleFunc("POST /v1/report/info", ozon(func(w http.ResponseWriter, _ *http.Request, ref string, _ map[string]any) {
		count(ref + " report-info")
		// Отчёт не формируется на стенде: проверяем исход not_ready.
		writeJSON(w, 200, map[string]any{"result": map[string]any{"status": "processing"}})
	}))
	mux.HandleFunc("GET /stats", func(w http.ResponseWriter, _ *http.Request) {
		mu.Lock()
		defer mu.Unlock()
		writeJSON(w, 200, stats)
	})

	addr := ":8090"
	log.Printf("stand mock listening on %s", addr)
	server := &http.Server{Addr: addr, Handler: mux, ReadHeaderTimeout: 5 * time.Second}
	if err := server.ListenAndServe(); err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}

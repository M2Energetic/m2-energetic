package pipeline

import (
	"context"
	"database/sql/driver"
	"reflect"
	"testing"

	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
)

func TestFetchRowsKeepsFirstValueForDuplicateColumns(t *testing.T) {
	query := "SELECT child.entity_id, weee_child.*, weee_parent.*"
	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   query,
			Columns: []string{"entity_id", "weee_min_price", "entity_id", "value", "entity_id", "value"},
			Rows: [][]driver.Value{
				{int64(1387), "10.00", int64(9999), "child-weee", int64(1402), "parent-weee"},
			},
		},
	})
	defer db.Close()

	rows, columns, err := fetchRows(context.Background(), db, query)
	if err != nil {
		t.Fatalf("fetchRows failed: %v", err)
	}
	state.AssertConsumed(t)

	if !reflect.DeepEqual(columns, []string{"entity_id", "weee_min_price", "entity_id", "value", "entity_id", "value"}) {
		t.Fatalf("unexpected columns: %#v", columns)
	}
	if len(rows) != 1 {
		t.Fatalf("expected one row, got %d", len(rows))
	}
	if got := rows[0]["entity_id"]; got != int64(1387) {
		t.Fatalf("expected first entity_id to be kept, got %#v", got)
	}
	if got := rows[0]["value"]; got != "child-weee" {
		t.Fatalf("expected first value column to be kept, got %#v", got)
	}

	columnValues := buildResultColumnValues(columns, rows)
	if got := []interface{}(columnValues["entity_id"]); !reflect.DeepEqual(got, []interface{}{int64(1387)}) {
		t.Fatalf("unexpected entity_id column values: %#v", got)
	}

	cacheValue, err := buildCacheEntry(&QueryData{
		ResultType: "fetchCol",
		AllColumns: []string{
			"entity_id",
			"weee_min_price",
			"value",
		},
	}, rows)
	if err != nil {
		t.Fatalf("buildCacheEntry failed: %v", err)
	}
	if !reflect.DeepEqual(cacheValue, []interface{}{int64(1387)}) {
		t.Fatalf("unexpected fetchCol cache value: %#v", cacheValue)
	}
}

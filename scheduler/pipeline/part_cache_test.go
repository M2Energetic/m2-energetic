package pipeline

import (
	"reflect"
	"testing"
)

func TestBuildPartCacheValueKeepsLegacyValueWhenTablesBlacklistDisabled(t *testing.T) {
	cacheValue := []map[string]interface{}{
		{"entity_id": int64(10)},
	}
	queryData := &QueryData{
		AllTables: []string{"catalog_product_entity"},
	}

	got := buildPartCacheValue(false, queryData, cacheValue)

	if !reflect.DeepEqual(got, cacheValue) {
		t.Fatalf("unexpected legacy cache value: %#v", got)
	}
}

func TestBuildPartCacheValueWrapsCacheValueAndTablesWhenTablesBlacklistEnabled(t *testing.T) {
	cacheValue := []map[string]interface{}{
		{"entity_id": int64(10)},
	}
	queryData := &QueryData{
		AllTables: []string{"catalog_product_entity", "catalog_product_index_price"},
	}

	got := buildPartCacheValue(true, queryData, cacheValue)

	want := map[string]interface{}{
		"cache_value": cacheValue,
		"all_tables":  []string{"catalog_product_entity", "catalog_product_index_price"},
	}
	if !reflect.DeepEqual(got, want) {
		t.Fatalf("unexpected wrapped cache value:\ngot:  %#v\nwant: %#v", got, want)
	}
}

func TestNormalizeCacheValueConvertsStringSlices(t *testing.T) {
	got := normalizeCacheValue([]string{"catalog_product_entity", "catalog_product_index_price"})
	want := []interface{}{"catalog_product_entity", "catalog_product_index_price"}

	if !reflect.DeepEqual(got, want) {
		t.Fatalf("unexpected normalized string slice:\ngot:  %#v\nwant: %#v", got, want)
	}
}

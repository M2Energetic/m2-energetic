package overrides

import (
	"context"
	"database/sql/driver"
	"testing"

	schedulerdb "github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
)

var (
	hyvaActiveThemeSQL = schedulerThemeSQL(
		"SELECT value\n" +
			"FROM `mage_core_config_data`\n" +
			"WHERE path = ?\n" +
			"\tAND (\n" +
			"\t\t(scope = 'stores' AND scope_id = ?)\n" +
			"\t\tOR (scope = 'websites' AND scope_id = ?)\n" +
			"\t\tOR (scope = 'default' AND scope_id = 0)\n" +
			"\t)\n" +
			"ORDER BY CASE scope\n" +
			"\tWHEN 'stores' THEN 0\n" +
			"\tWHEN 'websites' THEN 1\n" +
			"\tELSE 2\n" +
			"END\n" +
			"LIMIT 1\n" +
			"-- initiator: M2Energetic scheduler",
	)
	hyvaThemeDataSQL = schedulerThemeSQL(
		"SELECT theme_id, parent_id, theme_path\n" +
			"FROM `mage_theme`\n" +
			"WHERE theme_id = ?\n" +
			"LIMIT 1\n" +
			"-- initiator: M2Energetic scheduler",
	)
)

func schedulerThemeSQL(query string) string {
	return schedulerdb.OneLineSQL(query)
}

func TestApplyHyvaThemeOverridesDetectsCustomChildThemePerStore(t *testing.T) {
	storeID := int64(3)
	websiteID := int64(1)
	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   hyvaActiveThemeSQL,
			Args:    []driver.Value{hyvaThemeConfigPath, storeID, websiteID},
			Columns: []string{"value"},
			Rows: [][]driver.Value{
				{"10"},
			},
		},
		{
			Query:   hyvaThemeDataSQL,
			Args:    []driver.Value{int64(10)},
			Columns: []string{"theme_id", "parent_id", "theme_path"},
			Rows: [][]driver.Value{
				{int64(10), int64(7), "Vendor/custom_hyva_child"},
			},
		},
		{
			Query:   hyvaThemeDataSQL,
			Args:    []driver.Value{int64(7)},
			Columns: []string{"theme_id", "parent_id", "theme_path"},
			Rows: [][]driver.Value{
				{int64(7), nil, "Hyva/default"},
			},
		},
	})
	defer db.Close()

	parsedPayload := ParsedPayload{
		ScheduleName: "default_luma/magento",
		TablePrefix:  "mage_",
		StoreID:      &storeID,
		WebsiteID:    &websiteID,
	}
	if err := ApplyHyvaThemeOverrides(context.Background(), db, &parsedPayload); err != nil {
		t.Fatalf("unexpected Hyva theme override error: %v", err)
	}
	state.AssertConsumed(t)

	if !parsedPayload.IsHyva {
		t.Fatal("expected Hyva flag on parsed payload")
	}
	if parsedPayload.ScheduleName != "default_hyva/magento" {
		t.Fatalf("unexpected schedule name: %q", parsedPayload.ScheduleName)
	}
}

func TestApplyHyvaThemeOverridesDetectsNonHyvaStore(t *testing.T) {
	storeID := int64(4)
	websiteID := int64(1)
	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   hyvaActiveThemeSQL,
			Args:    []driver.Value{hyvaThemeConfigPath, storeID, websiteID},
			Columns: []string{"value"},
			Rows: [][]driver.Value{
				{"3"},
			},
		},
		{
			Query:   hyvaThemeDataSQL,
			Args:    []driver.Value{int64(3)},
			Columns: []string{"theme_id", "parent_id", "theme_path"},
			Rows: [][]driver.Value{
				{int64(3), nil, "Magento/luma"},
			},
		},
	})
	defer db.Close()

	parsedPayload := ParsedPayload{
		ScheduleName: "default_luma/magento",
		TablePrefix:  "mage_",
		StoreID:      &storeID,
		WebsiteID:    &websiteID,
	}
	if err := ApplyHyvaThemeOverrides(context.Background(), db, &parsedPayload); err != nil {
		t.Fatalf("unexpected Hyva theme override error: %v", err)
	}
	state.AssertConsumed(t)

	if parsedPayload.IsHyva {
		t.Fatal("did not expect Hyva flag on parsed payload")
	}
	if parsedPayload.ScheduleName != "default_luma/magento" {
		t.Fatalf("unexpected schedule name: %q", parsedPayload.ScheduleName)
	}
}

func TestApplyHyvaThemeOverridesKeepsCustomScheduleName(t *testing.T) {
	storeID := int64(3)
	websiteID := int64(1)
	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   hyvaActiveThemeSQL,
			Args:    []driver.Value{hyvaThemeConfigPath, storeID, websiteID},
			Columns: []string{"value"},
			Rows: [][]driver.Value{
				{"10"},
			},
		},
		{
			Query:   hyvaThemeDataSQL,
			Args:    []driver.Value{int64(10)},
			Columns: []string{"theme_id", "parent_id", "theme_path"},
			Rows: [][]driver.Value{
				{int64(10), nil, "Hyva/default"},
			},
		},
	})
	defer db.Close()

	parsedPayload := ParsedPayload{
		ScheduleName: "output_rzonca",
		TablePrefix:  "mage_",
		StoreID:      &storeID,
		WebsiteID:    &websiteID,
	}
	if err := ApplyHyvaThemeOverrides(context.Background(), db, &parsedPayload); err != nil {
		t.Fatalf("unexpected Hyva theme override error: %v", err)
	}
	state.AssertConsumed(t)

	if !parsedPayload.IsHyva {
		t.Fatal("expected Hyva flag on parsed payload")
	}
	if parsedPayload.ScheduleName != "output_rzonca" {
		t.Fatalf("unexpected schedule name: %q", parsedPayload.ScheduleName)
	}
}

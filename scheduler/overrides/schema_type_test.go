package overrides

import (
	"context"
	"database/sql/driver"
	"testing"

	schedulerdb "github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
)

var (
	schemaTypeColumnExistsSQL = schedulerdb.OneLineSQL(`
		SELECT COLUMN_NAME
		FROM INFORMATION_SCHEMA.COLUMNS
		WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = ?
			AND COLUMN_NAME = ?
		LIMIT 1
		-- initiator: M2Energetic scheduler
	`)
	schemaTypeTableExistsSQL = schedulerdb.OneLineSQL(`
		SELECT TABLE_NAME
		FROM INFORMATION_SCHEMA.TABLES
		WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = ?
		LIMIT 1
		-- initiator: M2Energetic scheduler
	`)
)

func withMageOSSchemaType(t *testing.T, schemaType string, ok bool) {
	t.Helper()

	previous := mageOSSchemaTypeProvider
	mageOSSchemaTypeProvider = func() (string, bool) {
		return schemaType, ok
	}
	t.Cleanup(func() {
		mageOSSchemaTypeProvider = previous
	})
}

func TestApplySchemaTypeAppendsDefaultScheduleSchemaType(t *testing.T) {
	parsedPayload := ParsedPayload{
		ScheduleType: ScheduleTypeDefault,
		TablePrefix:  "mage_",
	}

	withMageOSSchemaType(t, SchemaTypeMageOS, true)
	if err := ApplySchemaType(context.Background(), nil, &parsedPayload); err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	if parsedPayload.ScheduleName != "default_luma/mageos" {
		t.Fatalf("unexpected schedule name: %q", parsedPayload.ScheduleName)
	}
	if parsedPayload.SchemaType != SchemaTypeMageOS {
		t.Fatalf("unexpected schema type: %q", parsedPayload.SchemaType)
	}
}

func TestApplySchemaTypeKeepsCustomScheduleTypeAsScheduleName(t *testing.T) {
	withMageOSSchemaType(t, "", false)

	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   schemaTypeColumnExistsSQL,
			Args:    []driver.Value{"mage_catalog_product_entity", "row_id"},
			Columns: []string{"COLUMN_NAME"},
		},
	})
	defer db.Close()

	parsedPayload := ParsedPayload{
		ScheduleType: "output_rzonca",
		TablePrefix:  "mage_",
	}

	if err := ApplySchemaType(context.Background(), db, &parsedPayload); err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	state.AssertConsumed(t)

	if parsedPayload.ScheduleName != "output_rzonca" {
		t.Fatalf("unexpected schedule name: %q", parsedPayload.ScheduleName)
	}
	if parsedPayload.SchemaType != SchemaTypeMagento {
		t.Fatalf("unexpected schema type: %q", parsedPayload.SchemaType)
	}
}

func TestApplySchemaTypeResolvesAutoB2B(t *testing.T) {
	withMageOSSchemaType(t, "", false)

	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   schemaTypeColumnExistsSQL,
			Args:    []driver.Value{"mage_catalog_product_entity", "row_id"},
			Columns: []string{"COLUMN_NAME"},
			Rows: [][]driver.Value{
				{"row_id"},
			},
		},
		{
			Query:   schemaTypeTableExistsSQL,
			Args:    []driver.Value{"mage_company_advanced_customer_entity"},
			Columns: []string{"TABLE_NAME"},
			Rows: [][]driver.Value{
				{"mage_company_advanced_customer_entity"},
			},
		},
	})
	defer db.Close()

	parsedPayload := ParsedPayload{
		ScheduleType: ScheduleTypeDefault,
		TablePrefix:  "mage_",
	}

	if err := ApplySchemaType(context.Background(), db, &parsedPayload); err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	state.AssertConsumed(t)

	if parsedPayload.SchemaType != SchemaTypeB2B {
		t.Fatalf("unexpected schema type: %q", parsedPayload.SchemaType)
	}
	if parsedPayload.ScheduleName != "default_luma/b2b" {
		t.Fatalf("unexpected schedule name: %q", parsedPayload.ScheduleName)
	}
}

func TestApplySchemaTypeResolvesAutoEE(t *testing.T) {
	withMageOSSchemaType(t, "", false)

	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   schemaTypeColumnExistsSQL,
			Args:    []driver.Value{"mage_catalog_product_entity", "row_id"},
			Columns: []string{"COLUMN_NAME"},
			Rows: [][]driver.Value{
				{"row_id"},
			},
		},
		{
			Query:   schemaTypeTableExistsSQL,
			Args:    []driver.Value{"mage_company_advanced_customer_entity"},
			Columns: []string{"TABLE_NAME"},
		},
	})
	defer db.Close()

	parsedPayload := ParsedPayload{
		ScheduleType: ScheduleTypeDefault,
		TablePrefix:  "mage_",
	}

	if err := ApplySchemaType(context.Background(), db, &parsedPayload); err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	state.AssertConsumed(t)

	if parsedPayload.SchemaType != SchemaTypeEE {
		t.Fatalf("unexpected schema type: %q", parsedPayload.SchemaType)
	}
	if parsedPayload.ScheduleName != "default_luma/ee" {
		t.Fatalf("unexpected schedule name: %q", parsedPayload.ScheduleName)
	}
}

func TestApplySchemaTypeResolvesAutoMageOS(t *testing.T) {
	withMageOSSchemaType(t, SchemaTypeMageOS, true)

	parsedPayload := ParsedPayload{
		ScheduleType: ScheduleTypeDefault,
		TablePrefix:  "mage_",
	}

	if err := ApplySchemaType(context.Background(), nil, &parsedPayload); err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	if parsedPayload.SchemaType != SchemaTypeMageOS {
		t.Fatalf("unexpected schema type: %q", parsedPayload.SchemaType)
	}
	if parsedPayload.ScheduleName != "default_luma/mageos" {
		t.Fatalf("unexpected schedule name: %q", parsedPayload.ScheduleName)
	}
}

func TestApplySchemaTypeResolvesAutoMagento(t *testing.T) {
	withMageOSSchemaType(t, "", false)

	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   schemaTypeColumnExistsSQL,
			Args:    []driver.Value{"mage_catalog_product_entity", "row_id"},
			Columns: []string{"COLUMN_NAME"},
		},
	})
	defer db.Close()

	parsedPayload := ParsedPayload{
		ScheduleType: ScheduleTypeDefault,
		TablePrefix:  "mage_",
	}

	if err := ApplySchemaType(context.Background(), db, &parsedPayload); err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	state.AssertConsumed(t)

	if parsedPayload.SchemaType != SchemaTypeMagento {
		t.Fatalf("unexpected schema type: %q", parsedPayload.SchemaType)
	}
	if parsedPayload.ScheduleName != "default_luma/magento" {
		t.Fatalf("unexpected schedule name: %q", parsedPayload.ScheduleName)
	}
}

func TestMageOSDistributionNamePattern(t *testing.T) {
	tests := []struct {
		name  string
		raw   []byte
		match bool
	}{
		{
			name:  "two spaces",
			raw:   []byte(`const DISTRIBUTION_NAME  = 'Mage-OS';`),
			match: true,
		},
		{
			name:  "double quotes",
			raw:   []byte(`const DISTRIBUTION_NAME = "Mage-OS";`),
			match: true,
		},
		{
			name:  "other distribution",
			raw:   []byte(`const DISTRIBUTION_NAME = 'Magento';`),
			match: false,
		},
		{
			name:  "not a const",
			raw:   []byte(`$distributionName = 'Mage-OS';`),
			match: false,
		},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			if got := mageOSDistributionNamePattern.Match(tt.raw); got != tt.match {
				t.Fatalf("unexpected MageOS distribution name match: got %t, want %t", got, tt.match)
			}
		})
	}
}

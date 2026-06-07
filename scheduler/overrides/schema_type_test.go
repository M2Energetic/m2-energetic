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

func withComposerSchemaType(t *testing.T, schemaType string, ok bool) {
	t.Helper()

	previous := composerSchemaTypeProvider
	composerSchemaTypeProvider = func() (string, bool) {
		return schemaType, ok
	}
	t.Cleanup(func() {
		composerSchemaTypeProvider = previous
	})
}

func TestApplySchemaTypeAppendsDefaultScheduleSchemaType(t *testing.T) {
	parsedPayload := ParsedPayload{
		ScheduleName: "default_luma",
		SchemaType:   SchemaTypeMageOS,
	}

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

func TestApplySchemaTypeRejectsAutoForCustomSchedule(t *testing.T) {
	parsedPayload := ParsedPayload{
		ScheduleName: "custom",
		SchemaType:   SchemaTypeAuto,
	}

	if err := ApplySchemaType(context.Background(), nil, &parsedPayload); err == nil {
		t.Fatal("expected error")
	}
}

func TestApplySchemaTypeResolvesAutoB2B(t *testing.T) {
	withComposerSchemaType(t, "", false)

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
		ScheduleName: "default_luma",
		SchemaType:   SchemaTypeAuto,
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
	withComposerSchemaType(t, "", false)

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
		ScheduleName: "default_luma",
		SchemaType:   SchemaTypeAuto,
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
	withComposerSchemaType(t, SchemaTypeMageOS, true)

	parsedPayload := ParsedPayload{
		ScheduleName: "default_luma",
		SchemaType:   SchemaTypeAuto,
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
	withComposerSchemaType(t, "", false)

	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   schemaTypeColumnExistsSQL,
			Args:    []driver.Value{"mage_catalog_product_entity", "row_id"},
			Columns: []string{"COLUMN_NAME"},
		},
	})
	defer db.Close()

	parsedPayload := ParsedPayload{
		ScheduleName: "default_luma",
		SchemaType:   SchemaTypeAuto,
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

func TestSchemaTypeFromComposerInstalled(t *testing.T) {
	tests := []struct {
		name       string
		composer   []byte
		wantType   string
		wantExists bool
	}{
		{
			name:       "mageos",
			composer:   []byte(`'mage-os/product-community-edition' => array()`),
			wantType:   SchemaTypeMageOS,
			wantExists: true,
		},
		{
			name:       "b2b",
			composer:   []byte(`'magento/product-enterprise-edition' => array(), 'magento/extension-b2b' => array()`),
			wantType:   SchemaTypeB2B,
			wantExists: true,
		},
		{
			name:       "ee",
			composer:   []byte(`'magento/product-enterprise-edition' => array()`),
			wantType:   SchemaTypeEE,
			wantExists: true,
		},
		{
			name:       "magento",
			composer:   []byte(`'magento/product-community-edition' => array()`),
			wantType:   SchemaTypeMagento,
			wantExists: true,
		},
		{
			name:       "unknown",
			composer:   []byte(`'vendor/package' => array()`),
			wantType:   "",
			wantExists: false,
		},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			gotType, gotExists := schemaTypeFromComposerInstalled(tt.composer)
			if gotType != tt.wantType || gotExists != tt.wantExists {
				t.Fatalf("unexpected schema type result: got (%q, %t), want (%q, %t)", gotType, gotExists, tt.wantType, tt.wantExists)
			}
		})
	}
}

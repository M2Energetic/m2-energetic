package overrides

import (
	"context"
	"database/sql/driver"
	"path/filepath"
	"reflect"
	"testing"

	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
)

func TestSystemEntitiesProviderProvide(t *testing.T) {
	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query: "SELECT entity_type_id, attribute_code, attribute_id FROM `mage_eav_attribute` WHERE entity_type_id IN (?, ?) AND attribute_code IN (?, ?, ?, ?, ?) -- initiator: M2Energetic scheduler",
			Args: []driver.Value{
				int64(systemEntityTypeIDCategory),
				int64(SystemEntityTypeIDProduct),
				"is_active",
				"status",
				"visibility",
				"manufacturer",
				"media_gallery",
			},
			Columns: []string{"entity_type_id", "attribute_code", "attribute_id"},
			Rows: [][]driver.Value{
				{int64(systemEntityTypeIDCategory), "is_active", int64(42)},
				{int64(SystemEntityTypeIDProduct), "status", int64(97)},
				{int64(SystemEntityTypeIDProduct), "visibility", int64(99)},
				{int64(SystemEntityTypeIDProduct), "manufacturer", int64(83)},
				{int64(SystemEntityTypeIDProduct), "media_gallery", int64(90)},
			},
		},
		{
			Query: "SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM `mage_eav_attribute` AS ea JOIN `mage_catalog_eav_attribute` AS cea ON cea.attribute_id = ea.attribute_id WHERE ea.entity_type_id = ? AND cea.used_in_product_listing = 1 AND ea.backend_type <> 'static' GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
			Args:  []driver.Value{int64(SystemEntityTypeIDProduct)},
			Columns: []string{
				"backend_type",
				"attribute_ids",
			},
			Rows: [][]driver.Value{
				{"decimal", "77,90"},
				{"int", "97,99"},
				{"varchar", "83"},
			},
		},
		{
			Query: "SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM `mage_eav_attribute` AS ea JOIN `mage_catalog_eav_attribute` AS cea ON cea.attribute_id = ea.attribute_id WHERE ea.entity_type_id = ? AND cea.used_in_product_listing = 1 AND ea.backend_type <> 'static' AND ea.attribute_code <> ? GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
			Args:  []driver.Value{int64(SystemEntityTypeIDProduct), systemProductAttributeCodePrice},
			Columns: []string{
				"backend_type",
				"attribute_ids",
			},
			Rows: [][]driver.Value{
				{"decimal", "90"},
			},
		},
		{
			Query:   "SELECT sg.root_category_id FROM `mage_store` AS s JOIN `mage_store_group` AS sg ON sg.group_id = s.group_id WHERE s.store_id = ? -- initiator: M2Energetic scheduler",
			Args:    []driver.Value{int64(1)},
			Columns: []string{"root_category_id"},
			Rows: [][]driver.Value{
				{int64(2)},
			},
		},
	})
	defer db.Close()

	provider := &SystemEntitiesProvider{DB: db, TablePrefix: "mage_"}
	result, err := provider.Provide(context.Background(), 1)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	expected := SystemEntitiesData{
		Attributes: SystemEntitiesAttributes{
			Product: map[string]int64{
				"status":        97,
				"visibility":    99,
				"manufacturer":  83,
				"media_gallery": 90,
			},
			Category: map[string]int64{
				"is_active": 42,
			},
			UsedInProductListingAttributesIDsPerBackend: map[string][]string{
				"decimal": {"77", "90"},
				"int":     {"97", "99"},
				"varchar": {"83"},
			},
			UsedInProductListingDecimalAttributesWithoutPriceIDs: []string{"90"},
		},
		RootCategoryID: 2,
	}
	if !reflect.DeepEqual(result, expected) {
		t.Fatalf("unexpected system entities:\nexpected: %#v\nactual:   %#v", expected, result)
	}

	cachedResult, err := provider.Provide(context.Background(), 1)
	if err != nil {
		t.Fatalf("unexpected cache read error: %v", err)
	}
	if !reflect.DeepEqual(cachedResult, expected) {
		t.Fatalf("unexpected cached system entities:\nexpected: %#v\nactual:   %#v", expected, cachedResult)
	}
	state.AssertConsumed(t)
}

func TestSystemEntitiesProviderRejectsInvalidTablePrefix(t *testing.T) {
	db, _ := helper.OpenQuerySequenceTestDB(t, nil)
	defer db.Close()

	provider := &SystemEntitiesProvider{DB: db, TablePrefix: "mage;_"}
	if _, err := provider.Provide(context.Background(), 1); err == nil {
		t.Fatal("expected invalid table prefix error")
	}
}

func TestApplySystemEntitiesOverrides(t *testing.T) {
	fixturePath := filepath.Join("..", "testdata", "system_entities_provider", "fixture.json")
	fixture := loadSystemEntitiesProviderFixture(t, fixturePath)

	db, state := helper.OpenQuerySequenceTestDB(t, SystemEntitiesFixtureQueries(fixture))
	defer db.Close()

	contextOverrides := ContextOverrides{
		"existing": "value",
	}
	parsedPayload := ParsedPayload{
		StoreID:     &fixture.StoreID,
		TablePrefix: fixture.TablePrefix,
	}

	provider := &SystemEntitiesProvider{
		DB:          db,
		TablePrefix: fixture.TablePrefix,
	}
	if err := ApplySystemEntitiesOverrides(context.Background(), provider, contextOverrides, &parsedPayload); err != nil {
		t.Fatalf("unexpected system entities override error: %v", err)
	}
	state.AssertConsumed(t)

	if contextOverrides["existing"] != "value" {
		t.Fatalf("expected existing override to be preserved, got %#v", contextOverrides["existing"])
	}
	if contextOverrides["any.category_id.default_root"] != int64(2) {
		t.Fatalf("unexpected root category override: %#v", contextOverrides["any.category_id.default_root"])
	}
}

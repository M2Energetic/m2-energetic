package current_product_provider

import (
	"context"
	"database/sql/driver"
	"path/filepath"
	"reflect"
	"testing"

	"github.com/PCODE-pl/M2Energetic/scheduler/context_overrides"
	"github.com/PCODE-pl/M2Energetic/scheduler/system_entities_provider"
	"github.com/PCODE-pl/M2Energetic/scheduler/test_utils"
)

func TestCurrentProductProviderProvide(t *testing.T) {
	db, state := test_utils.OpenQuerySequenceTestDB(t, []test_utils.QuerySequenceTestQuery{
		{
			Query:   "SELECT attribute_set_id, type_id, sku FROM `mage_catalog_product_entity` WHERE entity_id = ? -- initiator: M2Energetic scheduler",
			Args:    []driver.Value{int64(1234)},
			Columns: []string{"attribute_set_id", "type_id", "sku"},
			Rows: [][]driver.Value{
				{int64(4), "simple", "test-product-1234"},
			},
		},
		{
			Query:   "SELECT GROUP_CONCAT(category_id SEPARATOR ',') AS category_ids FROM `mage_catalog_category_product` WHERE product_id = ? -- initiator: M2Energetic scheduler",
			Args:    []driver.Value{int64(1234)},
			Columns: []string{"category_ids"},
			Rows: [][]driver.Value{
				{"12,15"},
			},
		},
		{
			Query:   "SELECT entity_id, path FROM `mage_catalog_category_entity` WHERE entity_id IN (?, ?) -- initiator: M2Energetic scheduler",
			Args:    []driver.Value{"12", "15"},
			Columns: []string{"entity_id", "path"},
			Rows: [][]driver.Value{
				{int64(12), "1/2/12"},
				{int64(15), "1/2/12/15"},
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
		{
			Query:   "SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM `mage_eav_entity_attribute` AS eea JOIN `mage_eav_attribute` AS ea ON ea.attribute_id = eea.attribute_id WHERE eea.attribute_set_id = ? AND ea.entity_type_id = ? AND ea.backend_type <> 'static' GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
			Args:    []driver.Value{int64(4), int64(system_entities_provider.SystemEntityTypeIDProduct)},
			Columns: []string{"backend_type", "attribute_ids"},
			Rows: [][]driver.Value{
				{"decimal", "77,78"},
				{"int", "83,97"},
				{"varchar", "90"},
			},
		},
		{
			Query:   "SELECT value FROM `mage_catalog_product_entity_int` WHERE store_id = ? AND attribute_id = ? AND entity_id = ? -- initiator: M2Energetic scheduler",
			Args:    []driver.Value{int64(0), int64(83), int64(1234)},
			Columns: []string{"value"},
			Rows: [][]driver.Value{
				{int64(7)},
			},
		},
	})
	defer db.Close()

	systemEntitiesProvider := &system_entities_provider.SystemEntitiesProvider{
		DB:          db,
		TablePrefix: "mage_",
		Cache: &system_entities_provider.SystemEntitiesData{
			Attributes: system_entities_provider.SystemEntitiesAttributes{
				Product: map[string]int64{
					system_entities_provider.SystemProductAttributeCodeManufacturer: 83,
				},
			},
		},
	}
	provider := &CurrentProductProvider{
		DB:                     db,
		TablePrefix:            "mage_",
		SystemEntitiesProvider: systemEntitiesProvider,
	}

	result, err := provider.Provide(context.Background(), 1, 1234)
	if err != nil {
		t.Fatalf("unexpected error: %v", err)
	}

	expected := CurrentProductData{
		EntityID:    1234,
		ProductType: "simple",
		SKU:         "test-product-1234",
		AttributesIDsPerBackend: map[string][]string{
			"decimal": {"77", "78"},
			"int":     {"83", "97"},
			"varchar": {"90"},
		},
		ManufacturerAttributeOptionID: 7,
		CategoriesIDs:                 []int64{12, 15},
		CategoriesPaths: map[int64][]string{
			12: {"12"},
			15: {"12", "15"},
		},
	}
	if !reflect.DeepEqual(result, expected) {
		t.Fatalf("unexpected current product data:\nexpected: %#v\nactual:   %#v", expected, result)
	}

	cachedResult, err := provider.Provide(context.Background(), 1, 1234)
	if err != nil {
		t.Fatalf("unexpected cache read error: %v", err)
	}
	if !reflect.DeepEqual(cachedResult, expected) {
		t.Fatalf("unexpected cached current product data:\nexpected: %#v\nactual:   %#v", expected, cachedResult)
	}
	state.AssertConsumed(t)
}

func TestCurrentProductDataToOverrides(t *testing.T) {
	data := CurrentProductData{
		EntityID: 1234,
		AttributesIDsPerBackend: map[string][]string{
			"decimal": {"77", "78"},
			"int":     {"83", "97"},
		},
		ManufacturerAttributeOptionID: 7,
		CategoriesIDs:                 []int64{12, 15},
		CategoriesPaths: map[int64][]string{
			12: {"12"},
			15: {"12", "15"},
		},
	}

	overrides := data.ToOverrides()
	expected := map[string]interface{}{
		"any.entity_id.current_product":                                  int64(1234),
		"any.attributes_ids.current_product_decimal_attributes_ids":      []string{"77", "78"},
		"any.attributes_ids.current_product_int_attributes_ids":          []string{"83", "97"},
		"any.option_id.current_product_manufacturer_attribute_option_id": int64(7),
		"any.categories_ids.current_product_categories_ids":              []int64{12, 15},
		"any.categories_ids.current_product_category_0_paths":            []string{"12"},
		"any.categories_ids.current_product_category_1_paths":            []string{"12", "15"},
	}
	if !reflect.DeepEqual(overrides, expected) {
		t.Fatalf("unexpected current product overrides:\nexpected: %#v\nactual:   %#v", expected, overrides)
	}

	payload := UpdateTriggerPayloadWithCurrentProduct(map[string]interface{}{"existing": "value"}, data)
	if payload["existing"] != "value" {
		t.Fatalf("expected existing payload value to be preserved, got %#v", payload["existing"])
	}
	for key, expectedValue := range expected {
		if !reflect.DeepEqual(payload[key], expectedValue) {
			t.Fatalf("unexpected payload value for %s: expected %#v, got %#v", key, expectedValue, payload[key])
		}
	}
}

func TestApplyCurrentProductOverrides(t *testing.T) {
	fixturePath := filepath.Join("..", "testdata", "current_product_provider", "fixture.json")
	fixture := loadCurrentProductProviderFixture(t, fixturePath)

	db, state := test_utils.OpenQuerySequenceTestDB(t, currentProductFixtureQueries(fixture))
	defer db.Close()

	overrides := context_overrides.ContextOverrides{
		"existing": "value",
	}

	if err := context_overrides.ApplyCurrentStoreOverrides(overrides, &fixture.StoreID); err != nil {
		t.Fatalf("unexpected current store override error: %v", err)
	}

	if err := ApplyCurrentProductOverrides(context.Background(), db, overrides, &fixture.ProductID, fixture.TablePrefix); err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	state.AssertConsumed(t)

	if overrides["existing"] != "value" {
		t.Fatalf("expected existing override to be preserved, got %#v", overrides["existing"])
	}

	expected := map[string]interface{}{
		"any.current_store_id":                                           int64(1),
		"any.entity_id.current_product":                                  int64(1234),
		"any.attributes_ids.current_product_decimal_attributes_ids":      []string{"77", "78"},
		"any.attributes_ids.current_product_int_attributes_ids":          []string{"83", "97"},
		"any.attributes_ids.current_product_varchar_attributes_ids":      []string{"90"},
		"any.option_id.current_product_manufacturer_attribute_option_id": int64(7),
		"any.categories_ids.current_product_categories_ids":              []int64{12, 15},
		"any.categories_ids.current_product_category_0_paths":            []string{"12"},
		"any.categories_ids.current_product_category_1_paths":            []string{"12", "15"},
	}
	for key, expectedValue := range expected {
		if !reflect.DeepEqual(overrides[key], expectedValue) {
			t.Fatalf("unexpected override value for %s: expected %#v, got %#v", key, expectedValue, overrides[key])
		}
	}
}

func TestCurrentProductProviderRejectsInvalidTablePrefix(t *testing.T) {
	db, _ := test_utils.OpenQuerySequenceTestDB(t, nil)
	defer db.Close()

	provider := &CurrentProductProvider{DB: db, TablePrefix: "mage;_"}
	if _, err := provider.Provide(context.Background(), 1, 1234); err == nil {
		t.Fatal("expected invalid table prefix error")
	}
}

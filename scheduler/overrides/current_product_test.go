package overrides

import (
	"context"
	"database/sql/driver"
	"path/filepath"
	"reflect"
	"testing"

	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
)

func TestCurrentProductProviderProvide(t *testing.T) {
	db, state := helper.OpenQuerySequenceTestDB(t, []helper.QuerySequenceTestQuery{
		{
			Query:   "SELECT attribute_set_id, type_id, sku FROM `mage_catalog_product_entity` WHERE entity_id = ? -- initiator: M2Energetic scheduler",
			Args:    []driver.Value{int64(1234)},
			Columns: []string{"attribute_set_id", "type_id", "sku"},
			Rows: [][]driver.Value{
				{int64(4), "configurable", "test-product-1234"},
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
			Query:   "SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM `mage_eav_entity_attribute` AS eea JOIN `mage_eav_attribute` AS ea ON ea.attribute_id = eea.attribute_id WHERE eea.attribute_set_id = ? AND ea.entity_type_id = ? AND ea.backend_type <> 'static' GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
			Args:    []driver.Value{int64(4), int64(SystemEntityTypeIDProduct)},
			Columns: []string{"backend_type", "attribute_ids"},
			Rows: [][]driver.Value{
				{"decimal", "77,78"},
				{"int", "83,97"},
				{"varchar", "90"},
			},
		},
		{
			Query:   "SELECT ea.attribute_id, values_by_attribute.value FROM `mage_eav_entity_attribute` AS eea JOIN `mage_eav_attribute` AS ea ON ea.attribute_id = eea.attribute_id JOIN `mage_catalog_eav_attribute` AS cea ON cea.attribute_id = ea.attribute_id LEFT JOIN (SELECT attribute_id, COALESCE(MAX(CASE WHEN store_id = ? THEN value END), MAX(CASE WHEN store_id = 0 THEN value END)) AS value FROM `mage_catalog_product_entity_int` WHERE entity_id = ? AND store_id IN (0, ?) GROUP BY attribute_id UNION ALL SELECT attribute_id, COALESCE(MAX(CASE WHEN store_id = ? THEN value END), MAX(CASE WHEN store_id = 0 THEN value END)) AS value FROM `mage_catalog_product_entity_text` WHERE entity_id = ? AND store_id IN (0, ?) GROUP BY attribute_id UNION ALL SELECT attribute_id, COALESCE(MAX(CASE WHEN store_id = ? THEN value END), MAX(CASE WHEN store_id = 0 THEN value END)) AS value FROM `mage_catalog_product_entity_varchar` WHERE entity_id = ? AND store_id IN (0, ?) GROUP BY attribute_id) AS values_by_attribute ON values_by_attribute.attribute_id = ea.attribute_id WHERE eea.attribute_set_id = ? AND ea.entity_type_id = ? AND cea.is_visible_on_front = 1 AND ea.frontend_input IN ('select', 'multiselect') ORDER BY ea.attribute_id -- initiator: M2Energetic scheduler",
			Args:    []driver.Value{int64(1), int64(1234), int64(1), int64(1), int64(1234), int64(1), int64(1), int64(1234), int64(1), int64(4), int64(SystemEntityTypeIDProduct)},
			Columns: []string{"attribute_id", "value"},
			Rows: [][]driver.Value{
				{int64(135), "9,16,5,11"},
				{int64(137), "44,45,48"},
				{int64(152), nil},
			},
		},
		{
			Query:   "SELECT COALESCE(store_value.value, default_value.value) AS option_id FROM `mage_catalog_product_super_attribute` AS super_attribute INNER JOIN `mage_catalog_product_super_link` AS product_link ON product_link.parent_id = super_attribute.product_id LEFT JOIN `mage_catalog_product_entity_int` AS default_value ON default_value.entity_id = product_link.product_id AND default_value.attribute_id = super_attribute.attribute_id AND default_value.store_id = 0 LEFT JOIN `mage_catalog_product_entity_int` AS store_value ON store_value.entity_id = product_link.product_id AND store_value.attribute_id = super_attribute.attribute_id AND store_value.store_id = ? WHERE super_attribute.product_id = ? AND COALESCE(store_value.value, default_value.value) IS NOT NULL ORDER BY product_link.product_id ASC, super_attribute.position ASC, super_attribute.product_super_attribute_id ASC -- initiator: M2Energetic scheduler",
			Args:    []driver.Value{int64(1), int64(1234)},
			Columns: []string{"option_id"},
			Rows: [][]driver.Value{
				{"166"},
				{"49"},
				{"50"},
				{"49"},
				{"167"},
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

	systemEntitiesProvider := &SystemEntitiesProvider{
		DB:          db,
		TablePrefix: "mage_",
		Cache: &SystemEntitiesData{
			Attributes: SystemEntitiesAttributes{
				Product: map[string]int64{
					SystemProductAttributeCodeManufacturer: 83,
				},
			},
			RootCategoryID: 2,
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
		ProductType: "configurable",
		SKU:         "test-product-1234",
		AttributesIDsPerBackend: map[string][]string{
			"decimal": {"77", "78"},
			"int":     {"83", "97"},
			"varchar": {"90"},
		},
		AttributeOptionIDs: map[string][]string{
			"135": {"9", "16", "5", "11"},
			"137": {"44", "45", "48"},
			"152": {""},
		},
		ConfigurableSwatchOptionIDs:   []string{"166", "49", "50", "167"},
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
		AttributeOptionIDs: map[string][]string{
			"135": {"9", "16", "5", "11"},
			"137": {"44", "45", "48"},
			"152": {""},
		},
		ConfigurableSwatchOptionIDs:   []string{"166", "49", "50"},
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
		"any.option_ids.current_product_configurable_swatch_option_ids":  []string{"166", "49", "50"},
		"any.option_id.current_product_manufacturer_attribute_option_id": int64(7),
		"any.categories_ids.current_product_categories_ids":              []int64{12, 15},
		"any.categories_ids.current_product_category_0_paths":            []string{"12"},
		"any.categories_ids.current_product_category_1_paths":            []string{"12", "15"},
	}
	if !reflect.DeepEqual(overrides, expected) {
		t.Fatalf("unexpected current product overrides:\nexpected: %#v\nactual:   %#v", expected, overrides)
	}

	payload := updateTriggerPayloadWithCurrentProduct(map[string]interface{}{"existing": "value"}, data)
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

	db, state := helper.OpenQuerySequenceTestDB(t, currentProductFixtureQueries(fixture))
	defer db.Close()

	contextOverrides := ContextOverrides{
		"existing": "value",
	}

	parsedPayload := ParsedPayload{
		CurrentProductID: &fixture.ProductID,
		StoreID:          &fixture.StoreID,
		TablePrefix:      fixture.TablePrefix,
	}

	if err := ApplyCurrentStoreOverrides(contextOverrides, &parsedPayload); err != nil {
		t.Fatalf("unexpected current store override error: %v", err)
	}

	systemEntitiesProvider := &SystemEntitiesProvider{
		DB:          db,
		TablePrefix: fixture.TablePrefix,
	}
	if err := ApplyCurrentProductOverrides(context.Background(), db, systemEntitiesProvider, contextOverrides, &parsedPayload); err != nil {
		t.Fatalf("unexpected error: %v", err)
	}
	state.AssertConsumed(t)
	if parsedPayload.ProductType != "simple" {
		t.Fatalf("unexpected product type in parsed payload: %q", parsedPayload.ProductType)
	}

	if contextOverrides["existing"] != "value" {
		t.Fatalf("expected existing override to be preserved, got %#v", contextOverrides["existing"])
	}

	expected := map[string]interface{}{
		"any.current_store_id":                                           int64(1),
		"store.store_ids.0_and_current":                                  []int64{0, 1},
		"store.store_ids.current_and_0":                                  []int64{1, 0},
		"any.entity_id.current_product":                                  int64(1234),
		"any.attributes_ids.current_product_decimal_attributes_ids":      []string{"77", "78"},
		"any.attributes_ids.current_product_int_attributes_ids":          []string{"83", "97"},
		"any.attributes_ids.current_product_varchar_attributes_ids":      []string{"90"},
		"any.attributes_ids.current_product_text_attributes_ids":         []string{"135", "137", "152"},
		"any.option_id.current_product_manufacturer_attribute_option_id": int64(7),
		"any.option_ids.current_product_configurable_swatch_option_ids":  []string{"166", "49", "50", "167"},
		"any.categories_ids.current_product_categories_ids":              []int64{12, 15},
		"any.categories_ids.current_product_category_0_paths":            []string{"12"},
		"any.categories_ids.current_product_category_1_paths":            []string{"12", "15"},
	}
	for key, expectedValue := range expected {
		if !reflect.DeepEqual(contextOverrides[key], expectedValue) {
			t.Fatalf("unexpected override value for %s: expected %#v, got %#v", key, expectedValue, contextOverrides[key])
		}
	}
}

func TestApplySystemEntitiesAndCurrentProductOverridesShareSystemEntitiesCache(t *testing.T) {
	fixturePath := filepath.Join("..", "testdata", "current_product_provider", "fixture.json")
	fixture := loadCurrentProductProviderFixture(t, fixturePath)

	queries := append(
		SystemEntitiesFixtureQueries(fixture.systemEntitiesFixture()),
		currentProductFixtureQueriesWithoutSystemEntities(fixture)...,
	)
	db, state := helper.OpenQuerySequenceTestDB(t, queries)
	defer db.Close()

	contextOverrides := ContextOverrides{}
	parsedPayload := ParsedPayload{
		CurrentProductID: &fixture.ProductID,
		StoreID:          &fixture.StoreID,
		TablePrefix:      fixture.TablePrefix,
	}
	systemEntitiesProvider := &SystemEntitiesProvider{
		DB:          db,
		TablePrefix: fixture.TablePrefix,
	}

	if err := ApplySystemEntitiesOverrides(context.Background(), systemEntitiesProvider, contextOverrides, &parsedPayload); err != nil {
		t.Fatalf("unexpected system entities override error: %v", err)
	}
	if err := ApplyCurrentProductOverrides(context.Background(), db, systemEntitiesProvider, contextOverrides, &parsedPayload); err != nil {
		t.Fatalf("unexpected current product override error: %v", err)
	}
	state.AssertConsumed(t)

	if contextOverrides["any.category_id.default_root"] != int64(2) {
		t.Fatalf("unexpected root category override: %#v", contextOverrides["any.category_id.default_root"])
	}
	if contextOverrides["any.entity_id.current_product"] != int64(1234) {
		t.Fatalf("unexpected current product override: %#v", contextOverrides["any.entity_id.current_product"])
	}
}

func TestCurrentProductProviderRejectsInvalidTablePrefix(t *testing.T) {
	db, _ := helper.OpenQuerySequenceTestDB(t, nil)
	defer db.Close()

	provider := &CurrentProductProvider{DB: db, TablePrefix: "mage;_"}
	if _, err := provider.Provide(context.Background(), 1, 1234); err == nil {
		t.Fatal("expected invalid table prefix error")
	}
}

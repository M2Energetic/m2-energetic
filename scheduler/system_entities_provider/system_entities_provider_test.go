package system_entities_provider

import (
	"context"
	"database/sql/driver"
	"reflect"
	"testing"

	"github.com/PCODE-pl/M2Energetic/scheduler/test_utils"
)

func TestSystemEntitiesProviderProvide(t *testing.T) {
	db, state := test_utils.OpenQuerySequenceTestDB(t, []test_utils.QuerySequenceTestQuery{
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
	})
	defer db.Close()

	provider := &SystemEntitiesProvider{DB: db, TablePrefix: "mage_"}
	result, err := provider.Provide(context.Background())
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
	}
	if !reflect.DeepEqual(result, expected) {
		t.Fatalf("unexpected system entities:\nexpected: %#v\nactual:   %#v", expected, result)
	}

	cachedResult, err := provider.Provide(context.Background())
	if err != nil {
		t.Fatalf("unexpected cache read error: %v", err)
	}
	if !reflect.DeepEqual(cachedResult, expected) {
		t.Fatalf("unexpected cached system entities:\nexpected: %#v\nactual:   %#v", expected, cachedResult)
	}
	state.AssertConsumed(t)
}

func TestSystemEntitiesProviderRejectsInvalidTablePrefix(t *testing.T) {
	db, _ := test_utils.OpenQuerySequenceTestDB(t, nil)
	defer db.Close()

	provider := &SystemEntitiesProvider{DB: db, TablePrefix: "mage;_"}
	if _, err := provider.Provide(context.Background()); err == nil {
		t.Fatal("expected invalid table prefix error")
	}
}

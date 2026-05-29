package overrides

import (
	"database/sql/driver"
	"fmt"
	"sort"
	"strconv"
	"strings"

	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
)

type SystemEntitiesProviderFixture struct {
	TablePrefix         string                                      `json:"table_prefix"`
	StoreID             int64                                       `json:"store_id"`
	EAVAttribute        []SystemEntitiesProviderFixtureAttribute    `json:"eav_attribute"`
	CatalogEAVAttribute []SystemEntitiesProviderFixtureCatalogEntry `json:"catalog_eav_attribute"`
	Store               []SystemEntitiesProviderFixtureStore        `json:"store"`
	StoreGroup          []SystemEntitiesProviderFixtureStoreGroup   `json:"store_group"`
}

type SystemEntitiesProviderFixtureAttribute struct {
	EntityTypeID  int64  `json:"entity_type_id"`
	AttributeCode string `json:"attribute_code"`
	AttributeID   int64  `json:"attribute_id"`
	BackendType   string `json:"backend_type"`
	FrontendInput string `json:"frontend_input"`
}

type SystemEntitiesProviderFixtureCatalogEntry struct {
	AttributeID          int64 `json:"attribute_id"`
	UsedInProductListing int64 `json:"used_in_product_listing"`
	IsVisibleOnFront     int64 `json:"is_visible_on_front"`
}

type SystemEntitiesProviderFixtureStore struct {
	StoreID int64 `json:"store_id"`
	GroupID int64 `json:"group_id"`
}

type SystemEntitiesProviderFixtureStoreGroup struct {
	GroupID        int64 `json:"group_id"`
	RootCategoryID int64 `json:"root_category_id"`
}

func SystemEntitiesFixtureQueries(fixture SystemEntitiesProviderFixture) []helper.QuerySequenceTestQuery {
	attributeCodes := append([]string{}, systemCategoryAttributeCodes...)
	attributeCodes = append(attributeCodes, systemProductAttributeCodes...)

	args := []driver.Value{
		int64(systemEntityTypeIDCategory),
		int64(SystemEntityTypeIDProduct),
	}
	for _, attributeCode := range attributeCodes {
		args = append(args, attributeCode)
	}

	return []helper.QuerySequenceTestQuery{
		{
			Query: fmt.Sprintf(
				"SELECT entity_type_id, attribute_code, attribute_id FROM `%seav_attribute` WHERE entity_type_id IN (?, ?) AND attribute_code IN (?, ?, ?, ?, ?) -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
			),
			Args:    args,
			Columns: []string{"entity_type_id", "attribute_code", "attribute_id"},
			Rows:    systemEntitiesKnownAttributeRows(fixture),
		},
		{
			Query: fmt.Sprintf(
				"SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM `%seav_attribute` AS ea JOIN `%scatalog_eav_attribute` AS cea ON cea.attribute_id = ea.attribute_id WHERE ea.entity_type_id = ? AND cea.used_in_product_listing = 1 AND ea.backend_type <> 'static' GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
				fixture.TablePrefix,
			),
			Args:    []driver.Value{int64(SystemEntityTypeIDProduct)},
			Columns: []string{"backend_type", "attribute_ids"},
			Rows:    systemEntitiesUsedInProductListingRows(fixture, ""),
		},
		{
			Query: fmt.Sprintf(
				"SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM `%seav_attribute` AS ea JOIN `%scatalog_eav_attribute` AS cea ON cea.attribute_id = ea.attribute_id WHERE ea.entity_type_id = ? AND cea.used_in_product_listing = 1 AND ea.backend_type <> 'static' AND ea.attribute_code <> ? GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
				fixture.TablePrefix,
			),
			Args:    []driver.Value{int64(SystemEntityTypeIDProduct), systemProductAttributeCodePrice},
			Columns: []string{"backend_type", "attribute_ids"},
			Rows:    systemEntitiesUsedInProductListingRows(fixture, systemProductAttributeCodePrice),
		},
		{
			Query: fmt.Sprintf(
				"SELECT sg.root_category_id FROM `%sstore` AS s JOIN `%sstore_group` AS sg ON sg.group_id = s.group_id WHERE s.store_id = ? -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
				fixture.TablePrefix,
			),
			Args:    []driver.Value{fixture.StoreID},
			Columns: []string{"root_category_id"},
			Rows:    systemEntitiesRootCategoryRows(fixture),
		},
	}
}

func systemEntitiesRootCategoryRows(fixture SystemEntitiesProviderFixture) [][]driver.Value {
	var groupID int64
	foundStore := false
	for _, row := range fixture.Store {
		if row.StoreID == fixture.StoreID {
			groupID = row.GroupID
			foundStore = true
			break
		}
	}
	if !foundStore {
		return nil
	}

	for _, row := range fixture.StoreGroup {
		if row.GroupID == groupID {
			return [][]driver.Value{{row.RootCategoryID}}
		}
	}

	return nil
}

func systemEntitiesKnownAttributeRows(fixture SystemEntitiesProviderFixture) [][]driver.Value {
	allowedCodes := map[string]bool{}
	for _, attributeCode := range systemCategoryAttributeCodes {
		allowedCodes[attributeCode] = true
	}
	for _, attributeCode := range systemProductAttributeCodes {
		allowedCodes[attributeCode] = true
	}

	rows := [][]driver.Value{}
	for _, row := range fixture.EAVAttribute {
		if row.EntityTypeID != systemEntityTypeIDCategory && row.EntityTypeID != SystemEntityTypeIDProduct {
			continue
		}
		if !allowedCodes[row.AttributeCode] {
			continue
		}
		rows = append(rows, []driver.Value{row.EntityTypeID, row.AttributeCode, row.AttributeID})
	}

	return rows
}

func systemEntitiesUsedInProductListingRows(fixture SystemEntitiesProviderFixture, excludeAttributeCode string) [][]driver.Value {
	grouped := map[string][]int64{}
	for _, row := range fixture.EAVAttribute {
		if row.EntityTypeID != SystemEntityTypeIDProduct {
			continue
		}
		if row.BackendType == "static" {
			continue
		}
		if excludeAttributeCode != "" && row.AttributeCode == excludeAttributeCode {
			continue
		}
		if !fixtureAttributeUsedInProductListing(fixture, row.AttributeID) {
			continue
		}
		grouped[row.BackendType] = append(grouped[row.BackendType], row.AttributeID)
	}

	backendTypes := make([]string, 0, len(grouped))
	for backendType := range grouped {
		backendTypes = append(backendTypes, backendType)
	}
	sort.Strings(backendTypes)

	rows := [][]driver.Value{}
	for _, backendType := range backendTypes {
		attributeIDs := grouped[backendType]
		sort.Slice(attributeIDs, func(i, j int) bool {
			return attributeIDs[i] < attributeIDs[j]
		})

		parts := make([]string, 0, len(attributeIDs))
		for _, attributeID := range attributeIDs {
			parts = append(parts, strconv.FormatInt(attributeID, 10))
		}
		rows = append(rows, []driver.Value{backendType, strings.Join(parts, ",")})
	}

	return rows
}

func fixtureAttributeUsedInProductListing(fixture SystemEntitiesProviderFixture, attributeID int64) bool {
	for _, row := range fixture.CatalogEAVAttribute {
		if row.AttributeID == attributeID {
			return row.UsedInProductListing == 1
		}
	}
	return false
}

package overrides

import (
	"database/sql/driver"
	"fmt"
	"sort"
	"strconv"
	"strings"

	schedulerdb "github.com/PCODE-pl/M2Energetic/scheduler/db"
	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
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
			Query:   systemEntitiesKnownAttributesQuery(fixture.TablePrefix, len(attributeCodes)),
			Args:    args,
			Columns: []string{"entity_type_id", "attribute_code", "attribute_id"},
			Rows:    systemEntitiesKnownAttributeRows(fixture),
		},
		{
			Query:   systemEntitiesUsedInProductListingQuery(fixture.TablePrefix, ""),
			Args:    []driver.Value{int64(SystemEntityTypeIDProduct)},
			Columns: []string{"backend_type", "attribute_ids"},
			Rows:    systemEntitiesUsedInProductListingRows(fixture, ""),
		},
		{
			Query:   systemEntitiesUsedInProductListingQuery(fixture.TablePrefix, systemProductAttributeCodePrice),
			Args:    []driver.Value{int64(SystemEntityTypeIDProduct), systemProductAttributeCodePrice},
			Columns: []string{"backend_type", "attribute_ids"},
			Rows:    systemEntitiesUsedInProductListingRows(fixture, systemProductAttributeCodePrice),
		},
		{
			Query:   systemEntitiesRootCategoryQuery(fixture.TablePrefix),
			Args:    []driver.Value{fixture.StoreID},
			Columns: []string{"root_category_id"},
			Rows:    systemEntitiesRootCategoryRows(fixture),
		},
	}
}

func systemEntitiesKnownAttributesQuery(tablePrefix string, attributeCodesCount int) string {
	eavAttributeTable := fmt.Sprintf("`%seav_attribute`", tablePrefix)

	return schedulerdb.OneLineSQL(fmt.Sprintf(
		`
			SELECT entity_type_id, attribute_code, attribute_id
			FROM %s
			WHERE entity_type_id IN (?, ?)
				AND attribute_code IN (%s)
			-- initiator: M2Energetic scheduler
		`,
		eavAttributeTable,
		magento.SqlPlaceholders(attributeCodesCount),
	))
}

func systemEntitiesUsedInProductListingQuery(tablePrefix, excludeAttributeCode string) string {
	whereParts := []string{
		"ea.entity_type_id = ?",
		"cea.used_in_product_listing = 1",
		"ea.backend_type <> 'static'",
	}
	if excludeAttributeCode != "" {
		whereParts = append(whereParts, "ea.attribute_code <> ?")
	}
	eavAttributeTable := fmt.Sprintf("`%seav_attribute`", tablePrefix)
	catalogEAVAttributeTable := fmt.Sprintf("`%scatalog_eav_attribute`", tablePrefix)

	return schedulerdb.OneLineSQL(fmt.Sprintf(
		`
			SELECT
				ea.backend_type,
				GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids
			FROM %s AS ea
			JOIN %s AS cea ON cea.attribute_id = ea.attribute_id
			WHERE %s
			GROUP BY ea.backend_type
			-- initiator: M2Energetic scheduler
		`,
		eavAttributeTable,
		catalogEAVAttributeTable,
		magento.SqlAndConditions(whereParts),
	))
}

func systemEntitiesRootCategoryQuery(tablePrefix string) string {
	storeTable := fmt.Sprintf("`%sstore`", tablePrefix)
	storeGroupTable := fmt.Sprintf("`%sstore_group`", tablePrefix)

	return schedulerdb.OneLineSQL(fmt.Sprintf(
		`
			SELECT sg.root_category_id
			FROM %s AS s
			JOIN %s AS sg ON sg.group_id = s.group_id
			WHERE s.store_id = ?
			-- initiator: M2Energetic scheduler
		`,
		storeTable,
		storeGroupTable,
	))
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

package overrides

import (
	"context"
	"database/sql/driver"
	"encoding/json"
	"fmt"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"sort"
	"strconv"
	"strings"
	"testing"

	"github.com/PCODE-pl/M2Energetic/scheduler/helper"
	"github.com/PCODE-pl/M2Energetic/scheduler/magento"
)

func TestCurrentProductProviderPHPContract(t *testing.T) {
	if os.Getenv("M2ENERGETIC_CONTRACT") != "1" {
		t.Skip("set M2ENERGETIC_CONTRACT=1 to run PHP <-> Go contract test")
	}

	fixturePath := filepath.Join("..", "testdata", "current_product_provider", "fixture.json")
	fixture := loadCurrentProductProviderFixture(t, fixturePath)

	db, state := helper.OpenQuerySequenceTestDB(t, currentProductFixtureQueries(fixture))
	defer db.Close()

	goProvider := &CurrentProductProvider{DB: db, TablePrefix: fixture.TablePrefix}
	goResult, err := goProvider.Provide(context.Background(), fixture.StoreID, fixture.ProductID)
	if err != nil {
		t.Fatalf("unexpected Go provider error: %v", err)
	}
	state.AssertConsumed(t)

	phpResult := runPHPCurrentProductProviderContract(t, fixturePath)
	goJSONResult := helper.CanonicalJSONValue(t, goResult)
	if !reflect.DeepEqual(goJSONResult, phpResult) {
		t.Fatalf("PHP and Go current product differ\nGo:  %s\nPHP: %s", helper.PrettyJSON(t, goJSONResult), helper.PrettyJSON(t, phpResult))
	}
}

func runPHPCurrentProductProviderContract(t *testing.T, fixturePath string) interface{} {
	t.Helper()

	runnerPath, err := filepath.Abs(filepath.Join("..", "testdata", "current_product_provider", "php_contract_runner.php"))
	if err != nil {
		t.Fatalf("failed to build PHP contract runner path: %v", err)
	}
	absFixturePath, err := filepath.Abs(fixturePath)
	if err != nil {
		t.Fatalf("failed to build fixture path: %v", err)
	}
	moduleRoot, err := filepath.Abs(filepath.Join("..", ".."))
	if err != nil {
		t.Fatalf("failed to build module root path: %v", err)
	}
	magentoRoot := helper.FindMagentoRoot(t)

	cmd := exec.Command("php", runnerPath, absFixturePath, magentoRoot, moduleRoot)
	cmd.Env = append(os.Environ(), "XDEBUG_MODE=off")
	output, err := cmd.CombinedOutput()
	if err != nil {
		t.Fatalf("PHP contract runner failed: %v\n%s", err, output)
	}

	var result interface{}
	if err := json.Unmarshal(output, &result); err != nil {
		t.Fatalf("failed to decode PHP contract output: %v\n%s", err, output)
	}

	return result
}

type currentProductProviderFixture struct {
	TablePrefix                  string                                       `json:"table_prefix"`
	StoreID                      int64                                        `json:"store_id"`
	ProductID                    int64                                        `json:"product_id"`
	CatalogProductEntity         []currentProductFixtureProductEntity         `json:"catalog_product_entity"`
	EAVAttribute                 []SystemEntitiesProviderFixtureAttribute     `json:"eav_attribute"`
	CatalogEAVAttribute          []SystemEntitiesProviderFixtureCatalogEntry  `json:"catalog_eav_attribute"`
	EAVEntityAttribute           []currentProductFixtureEAVEntityAttribute    `json:"eav_entity_attribute"`
	CatalogProductEntityInt      []currentProductFixtureProductEntityInt      `json:"catalog_product_entity_int"`
	CatalogProductEntityText     []currentProductFixtureProductEntityString   `json:"catalog_product_entity_text"`
	CatalogProductEntityVarchar  []currentProductFixtureProductEntityString   `json:"catalog_product_entity_varchar"`
	CatalogProductSuperAttribute []currentProductFixtureProductSuperAttribute `json:"catalog_product_super_attribute"`
	CatalogProductSuperLink      []currentProductFixtureProductSuperLink      `json:"catalog_product_super_link"`
	CatalogCategoryProduct       []currentProductFixtureCategoryProduct       `json:"catalog_category_product"`
	CatalogCategoryEntity        []currentProductFixtureCategoryEntity        `json:"catalog_category_entity"`
	Store                        []currentProductFixtureStore                 `json:"store"`
	StoreGroup                   []currentProductFixtureStoreGroup            `json:"store_group"`
}

type currentProductFixtureProductEntity struct {
	EntityID       int64  `json:"entity_id"`
	AttributeSetID int64  `json:"attribute_set_id"`
	TypeID         string `json:"type_id"`
	SKU            string `json:"sku"`
}

type currentProductFixtureEAVEntityAttribute struct {
	AttributeSetID int64 `json:"attribute_set_id"`
	AttributeID    int64 `json:"attribute_id"`
}

type currentProductFixtureProductEntityInt struct {
	StoreID     int64 `json:"store_id"`
	AttributeID int64 `json:"attribute_id"`
	EntityID    int64 `json:"entity_id"`
	Value       int64 `json:"value"`
}

type currentProductFixtureProductEntityString struct {
	StoreID     int64  `json:"store_id"`
	AttributeID int64  `json:"attribute_id"`
	EntityID    int64  `json:"entity_id"`
	Value       string `json:"value"`
}

type currentProductFixtureProductSuperAttribute struct {
	ProductSuperAttributeID int64 `json:"product_super_attribute_id"`
	ProductID               int64 `json:"product_id"`
	AttributeID             int64 `json:"attribute_id"`
	Position                int64 `json:"position"`
}

type currentProductFixtureProductSuperLink struct {
	ParentID  int64 `json:"parent_id"`
	ProductID int64 `json:"product_id"`
}

type currentProductFixtureCategoryProduct struct {
	ProductID  int64 `json:"product_id"`
	CategoryID int64 `json:"category_id"`
}

type currentProductFixtureCategoryEntity struct {
	EntityID int64  `json:"entity_id"`
	Path     string `json:"path"`
}

type currentProductFixtureStore struct {
	StoreID int64 `json:"store_id"`
	GroupID int64 `json:"group_id"`
}

type currentProductFixtureStoreGroup struct {
	GroupID        int64 `json:"group_id"`
	RootCategoryID int64 `json:"root_category_id"`
}

func loadCurrentProductProviderFixture(t *testing.T, path string) currentProductProviderFixture {
	t.Helper()

	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatalf("failed to read current product provider fixture: %v", err)
	}

	var fixture currentProductProviderFixture
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatalf("failed to decode current product provider fixture: %v", err)
	}

	return fixture
}

func currentProductFixtureQueries(fixture currentProductProviderFixture) []helper.QuerySequenceTestQuery {
	return currentProductFixtureQueriesWithSystemEntities(fixture, true)
}

func currentProductFixtureQueriesWithoutSystemEntities(fixture currentProductProviderFixture) []helper.QuerySequenceTestQuery {
	return currentProductFixtureQueriesWithSystemEntities(fixture, false)
}

func currentProductFixtureQueriesWithSystemEntities(fixture currentProductProviderFixture, includeSystemEntities bool) []helper.QuerySequenceTestQuery {
	categoryIDs := currentProductFixtureCategoryIDStrings(fixture)
	queries := []helper.QuerySequenceTestQuery{
		{
			Query: fmt.Sprintf(
				"SELECT attribute_set_id, type_id, sku FROM `%scatalog_product_entity` WHERE entity_id = ? -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
			),
			Args:    []driver.Value{fixture.ProductID},
			Columns: []string{"attribute_set_id", "type_id", "sku"},
			Rows:    currentProductFixtureBaseDataRows(fixture),
		},
		{
			Query: fmt.Sprintf(
				"SELECT GROUP_CONCAT(category_id SEPARATOR ',') AS category_ids FROM `%scatalog_category_product` WHERE product_id = ? -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
			),
			Args:    []driver.Value{fixture.ProductID},
			Columns: []string{"category_ids"},
			Rows: [][]driver.Value{
				{strings.Join(categoryIDs, ",")},
			},
		},
	}

	if len(categoryIDs) > 0 {
		args := make([]driver.Value, 0, len(categoryIDs))
		for _, categoryID := range categoryIDs {
			args = append(args, categoryID)
		}

		queries = append(queries, helper.QuerySequenceTestQuery{
			Query: fmt.Sprintf(
				"SELECT entity_id, path FROM `%scatalog_category_entity` WHERE entity_id IN (%s) -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
				magento.SqlPlaceholders(len(categoryIDs)),
			),
			Args:    args,
			Columns: []string{"entity_id", "path"},
			Rows:    currentProductFixtureCategoryRows(fixture, categoryIDs),
		})
	}

	if includeSystemEntities {
		queries = append(queries, SystemEntitiesFixtureQueries(fixture.systemEntitiesFixture())...)
	}

	attributeSetID := currentProductFixtureAttributeSetID(fixture)
	queries = append(queries,
		helper.QuerySequenceTestQuery{
			Query: fmt.Sprintf(
				"SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM `%seav_entity_attribute` AS eea JOIN `%seav_attribute` AS ea ON ea.attribute_id = eea.attribute_id WHERE eea.attribute_set_id = ? AND ea.entity_type_id = ? AND ea.backend_type <> 'static' GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
				fixture.TablePrefix,
			),
			Args:    []driver.Value{attributeSetID, int64(SystemEntityTypeIDProduct)},
			Columns: []string{"backend_type", "attribute_ids"},
			Rows:    currentProductFixtureAttributesIDsPerBackendRows(fixture, attributeSetID),
		},
		helper.QuerySequenceTestQuery{
			Query:   currentProductFrontendAttributeOptionIDsQuery(fixture.TablePrefix),
			Args:    []driver.Value{fixture.StoreID, fixture.ProductID, fixture.StoreID, fixture.StoreID, fixture.ProductID, fixture.StoreID, fixture.StoreID, fixture.ProductID, fixture.StoreID, attributeSetID, int64(SystemEntityTypeIDProduct)},
			Columns: []string{"attribute_id", "value"},
			Rows:    currentProductFixtureFrontendAttributeOptionRows(fixture),
		},
		helper.QuerySequenceTestQuery{
			Query:   currentProductConfigurableSwatchOptionIDsQuery(fixture.TablePrefix),
			Args:    []driver.Value{fixture.StoreID, fixture.ProductID},
			Columns: []string{"option_id"},
			Rows:    currentProductFixtureConfigurableSwatchOptionRows(fixture),
		},
	)

	manufacturerAttributeID := currentProductFixtureProductAttributeID(fixture, SystemProductAttributeCodeManufacturer)
	queries = append(queries, helper.QuerySequenceTestQuery{
		Query: fmt.Sprintf(
			"SELECT value FROM `%scatalog_product_entity_int` WHERE store_id = ? AND attribute_id = ? AND entity_id = ? -- initiator: M2Energetic scheduler",
			fixture.TablePrefix,
		),
		Args:    []driver.Value{int64(0), manufacturerAttributeID, fixture.ProductID},
		Columns: []string{"value"},
		Rows:    currentProductFixtureProductIntRows(fixture, 0, manufacturerAttributeID),
	})

	return queries
}

func currentProductFrontendAttributeOptionIDsQuery(tablePrefix string) string {
	return fmt.Sprintf(
		"SELECT ea.attribute_id, values_by_attribute.value FROM `%seav_entity_attribute` AS eea JOIN `%seav_attribute` AS ea ON ea.attribute_id = eea.attribute_id JOIN `%scatalog_eav_attribute` AS cea ON cea.attribute_id = ea.attribute_id LEFT JOIN (SELECT attribute_id, COALESCE(MAX(CASE WHEN store_id = ? THEN value END), MAX(CASE WHEN store_id = 0 THEN value END)) AS value FROM `%scatalog_product_entity_int` WHERE entity_id = ? AND store_id IN (0, ?) GROUP BY attribute_id UNION ALL SELECT attribute_id, COALESCE(MAX(CASE WHEN store_id = ? THEN value END), MAX(CASE WHEN store_id = 0 THEN value END)) AS value FROM `%scatalog_product_entity_text` WHERE entity_id = ? AND store_id IN (0, ?) GROUP BY attribute_id UNION ALL SELECT attribute_id, COALESCE(MAX(CASE WHEN store_id = ? THEN value END), MAX(CASE WHEN store_id = 0 THEN value END)) AS value FROM `%scatalog_product_entity_varchar` WHERE entity_id = ? AND store_id IN (0, ?) GROUP BY attribute_id) AS values_by_attribute ON values_by_attribute.attribute_id = ea.attribute_id WHERE eea.attribute_set_id = ? AND ea.entity_type_id = ? AND cea.is_visible_on_front = 1 AND ea.frontend_input IN ('select', 'multiselect') ORDER BY ea.attribute_id -- initiator: M2Energetic scheduler",
		tablePrefix,
		tablePrefix,
		tablePrefix,
		tablePrefix,
		tablePrefix,
		tablePrefix,
	)
}

func currentProductConfigurableSwatchOptionIDsQuery(tablePrefix string) string {
	return fmt.Sprintf(
		"SELECT COALESCE(store_value.value, default_value.value) AS option_id FROM `%scatalog_product_super_attribute` AS super_attribute INNER JOIN `%scatalog_product_super_link` AS product_link ON product_link.parent_id = super_attribute.product_id LEFT JOIN `%scatalog_product_entity_int` AS default_value ON default_value.entity_id = product_link.product_id AND default_value.attribute_id = super_attribute.attribute_id AND default_value.store_id = 0 LEFT JOIN `%scatalog_product_entity_int` AS store_value ON store_value.entity_id = product_link.product_id AND store_value.attribute_id = super_attribute.attribute_id AND store_value.store_id = ? WHERE super_attribute.product_id = ? AND COALESCE(store_value.value, default_value.value) IS NOT NULL ORDER BY product_link.product_id ASC, super_attribute.position ASC, super_attribute.product_super_attribute_id ASC -- initiator: M2Energetic scheduler",
		tablePrefix,
		tablePrefix,
		tablePrefix,
		tablePrefix,
	)
}

func (fixture currentProductProviderFixture) systemEntitiesFixture() SystemEntitiesProviderFixture {
	return SystemEntitiesProviderFixture{
		TablePrefix:         fixture.TablePrefix,
		StoreID:             fixture.StoreID,
		EAVAttribute:        fixture.EAVAttribute,
		CatalogEAVAttribute: fixture.CatalogEAVAttribute,
		Store:               currentProductFixtureSystemEntitiesStores(fixture),
		StoreGroup:          currentProductFixtureSystemEntitiesStoreGroups(fixture),
	}
}

func currentProductFixtureFrontendAttributeOptionRows(fixture currentProductProviderFixture) [][]driver.Value {
	rowsByAttributeID := map[int64]string{}
	for _, row := range fixture.CatalogProductEntityInt {
		if row.EntityID != fixture.ProductID {
			continue
		}
		if row.StoreID != 0 && row.StoreID != fixture.StoreID {
			continue
		}
		if row.StoreID == 0 {
			if _, ok := rowsByAttributeID[row.AttributeID]; ok {
				continue
			}
		}
		rowsByAttributeID[row.AttributeID] = strconv.FormatInt(row.Value, 10)
	}
	for _, row := range append(fixture.CatalogProductEntityText, fixture.CatalogProductEntityVarchar...) {
		if row.EntityID != fixture.ProductID {
			continue
		}
		if row.StoreID != 0 && row.StoreID != fixture.StoreID {
			continue
		}
		if row.StoreID == 0 {
			if _, ok := rowsByAttributeID[row.AttributeID]; ok {
				continue
			}
		}
		rowsByAttributeID[row.AttributeID] = row.Value
	}

	attributeSetID := currentProductFixtureAttributeSetID(fixture)
	attributeIDs := make([]int64, 0, len(fixture.EAVEntityAttribute))
	for _, entityAttribute := range fixture.EAVEntityAttribute {
		if entityAttribute.AttributeSetID != attributeSetID {
			continue
		}
		attribute, ok := currentProductFixtureAttribute(fixture, entityAttribute.AttributeID)
		if !ok {
			continue
		}
		if attribute.EntityTypeID != SystemEntityTypeIDProduct {
			continue
		}
		if attribute.FrontendInput != "select" && attribute.FrontendInput != "multiselect" {
			continue
		}
		if !currentProductFixtureAttributeVisibleOnFront(fixture, entityAttribute.AttributeID) {
			continue
		}
		attributeIDs = append(attributeIDs, entityAttribute.AttributeID)
	}
	sort.Slice(attributeIDs, func(i, j int) bool {
		return attributeIDs[i] < attributeIDs[j]
	})

	rows := [][]driver.Value{}
	for _, attributeID := range attributeIDs {
		value, ok := rowsByAttributeID[attributeID]
		if !ok {
			rows = append(rows, []driver.Value{attributeID, nil})
			continue
		}
		rows = append(rows, []driver.Value{attributeID, value})
	}

	return rows
}

func currentProductFixtureConfigurableSwatchOptionRows(fixture currentProductProviderFixture) [][]driver.Value {
	superAttributes := []currentProductFixtureProductSuperAttribute{}
	for _, row := range fixture.CatalogProductSuperAttribute {
		if row.ProductID != fixture.ProductID {
			continue
		}
		superAttributes = append(superAttributes, row)
	}

	links := []currentProductFixtureProductSuperLink{}
	for _, row := range fixture.CatalogProductSuperLink {
		if row.ParentID != fixture.ProductID {
			continue
		}
		links = append(links, row)
	}

	sort.Slice(superAttributes, func(i, j int) bool {
		if superAttributes[i].Position != superAttributes[j].Position {
			return superAttributes[i].Position < superAttributes[j].Position
		}
		return superAttributes[i].ProductSuperAttributeID < superAttributes[j].ProductSuperAttributeID
	})
	sort.Slice(links, func(i, j int) bool {
		return links[i].ProductID < links[j].ProductID
	})

	rows := [][]driver.Value{}
	for _, link := range links {
		for _, superAttribute := range superAttributes {
			value, ok := currentProductFixtureProductIntValue(
				fixture,
				link.ProductID,
				superAttribute.AttributeID,
				fixture.StoreID,
			)
			if !ok {
				continue
			}
			rows = append(rows, []driver.Value{strconv.FormatInt(value, 10)})
		}
	}

	return rows
}

func currentProductFixtureSystemEntitiesStores(fixture currentProductProviderFixture) []SystemEntitiesProviderFixtureStore {
	result := make([]SystemEntitiesProviderFixtureStore, 0, len(fixture.Store))
	for _, row := range fixture.Store {
		result = append(result, SystemEntitiesProviderFixtureStore{
			StoreID: row.StoreID,
			GroupID: row.GroupID,
		})
	}
	return result
}

func currentProductFixtureSystemEntitiesStoreGroups(fixture currentProductProviderFixture) []SystemEntitiesProviderFixtureStoreGroup {
	result := make([]SystemEntitiesProviderFixtureStoreGroup, 0, len(fixture.StoreGroup))
	for _, row := range fixture.StoreGroup {
		result = append(result, SystemEntitiesProviderFixtureStoreGroup{
			GroupID:        row.GroupID,
			RootCategoryID: row.RootCategoryID,
		})
	}
	return result
}

func currentProductFixtureCategoryIDStrings(fixture currentProductProviderFixture) []string {
	result := []string{}
	for _, row := range fixture.CatalogCategoryProduct {
		if row.ProductID != fixture.ProductID {
			continue
		}
		result = append(result, strconv.FormatInt(row.CategoryID, 10))
	}

	return result
}

func currentProductFixtureCategoryRows(fixture currentProductProviderFixture, categoryIDs []string) [][]driver.Value {
	allowedCategoryIDs := map[int64]bool{}
	for _, categoryID := range categoryIDs {
		parsed, err := strconv.ParseInt(categoryID, 10, 64)
		if err == nil {
			allowedCategoryIDs[parsed] = true
		}
	}

	rows := [][]driver.Value{}
	for _, row := range fixture.CatalogCategoryEntity {
		if !allowedCategoryIDs[row.EntityID] {
			continue
		}
		rows = append(rows, []driver.Value{row.EntityID, row.Path})
	}

	return rows
}

func currentProductFixtureAttributeSetID(fixture currentProductProviderFixture) int64 {
	for _, row := range fixture.CatalogProductEntity {
		if row.EntityID == fixture.ProductID {
			return row.AttributeSetID
		}
	}

	return 0
}

func currentProductFixtureBaseDataRows(fixture currentProductProviderFixture) [][]driver.Value {
	for _, row := range fixture.CatalogProductEntity {
		if row.EntityID == fixture.ProductID {
			return [][]driver.Value{{row.AttributeSetID, row.TypeID, row.SKU}}
		}
	}

	return nil
}

func currentProductFixtureAttributesIDsPerBackendRows(
	fixture currentProductProviderFixture,
	attributeSetID int64,
) [][]driver.Value {
	grouped := map[string][]int64{}
	for _, entityAttribute := range fixture.EAVEntityAttribute {
		if entityAttribute.AttributeSetID != attributeSetID {
			continue
		}

		attribute, ok := currentProductFixtureAttribute(fixture, entityAttribute.AttributeID)
		if !ok {
			continue
		}
		if attribute.EntityTypeID != SystemEntityTypeIDProduct {
			continue
		}
		if attribute.BackendType == "static" {
			continue
		}

		grouped[attribute.BackendType] = append(grouped[attribute.BackendType], attribute.AttributeID)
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

func currentProductFixtureProductAttributeID(fixture currentProductProviderFixture, attributeCode string) int64 {
	for _, row := range fixture.EAVAttribute {
		if row.EntityTypeID != SystemEntityTypeIDProduct {
			continue
		}
		if row.AttributeCode == attributeCode {
			return row.AttributeID
		}
	}

	return 0
}

func currentProductFixtureProductIntRows(
	fixture currentProductProviderFixture,
	storeID int64,
	attributeID int64,
) [][]driver.Value {
	for _, row := range fixture.CatalogProductEntityInt {
		if row.StoreID != storeID {
			continue
		}
		if row.AttributeID != attributeID {
			continue
		}
		if row.EntityID != fixture.ProductID {
			continue
		}

		return [][]driver.Value{{row.Value}}
	}

	return nil
}

func currentProductFixtureProductIntValue(
	fixture currentProductProviderFixture,
	entityID int64,
	attributeID int64,
	storeID int64,
) (int64, bool) {
	var defaultValue int64
	defaultFound := false
	for _, row := range fixture.CatalogProductEntityInt {
		if row.AttributeID != attributeID || row.EntityID != entityID {
			continue
		}
		if row.StoreID == storeID {
			return row.Value, true
		}
		if row.StoreID == 0 {
			defaultValue = row.Value
			defaultFound = true
		}
	}

	return defaultValue, defaultFound
}

func currentProductFixtureAttribute(
	fixture currentProductProviderFixture,
	attributeID int64,
) (SystemEntitiesProviderFixtureAttribute, bool) {
	for _, row := range fixture.EAVAttribute {
		if row.AttributeID == attributeID {
			return row, true
		}
	}

	return SystemEntitiesProviderFixtureAttribute{}, false
}

func currentProductFixtureAttributeVisibleOnFront(fixture currentProductProviderFixture, attributeID int64) bool {
	for _, row := range fixture.CatalogEAVAttribute {
		if row.AttributeID == attributeID {
			return row.IsVisibleOnFront == 1
		}
	}

	return false
}

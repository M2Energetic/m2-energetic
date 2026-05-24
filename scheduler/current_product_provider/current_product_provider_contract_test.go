package current_product_provider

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

	"github.com/PCODE-pl/M2Energetic/scheduler/magento_utils"
	"github.com/PCODE-pl/M2Energetic/scheduler/system_entities_provider"
	"github.com/PCODE-pl/M2Energetic/scheduler/test_utils"
)

func TestCurrentProductProviderPHPContract(t *testing.T) {
	if os.Getenv("M2ENERGETIC_CONTRACT") != "1" {
		t.Skip("set M2ENERGETIC_CONTRACT=1 to run PHP <-> Go contract test")
	}

	fixturePath := filepath.Join("..", "testdata", "current_product_provider", "fixture.json")
	fixture := loadCurrentProductProviderFixture(t, fixturePath)

	db, state := test_utils.OpenQuerySequenceTestDB(t, currentProductFixtureQueries(fixture))
	defer db.Close()

	goProvider := &CurrentProductProvider{DB: db, TablePrefix: fixture.TablePrefix}
	goResult, err := goProvider.Provide(context.Background(), fixture.StoreID, fixture.ProductID)
	if err != nil {
		t.Fatalf("unexpected Go provider error: %v", err)
	}
	state.AssertConsumed(t)

	phpResult := runPHPCurrentProductProviderContract(t, fixturePath)
	goJSONResult := test_utils.CanonicalJSONValue(t, goResult)
	if !reflect.DeepEqual(goJSONResult, phpResult) {
		t.Fatalf("PHP and Go current product differ\nGo:  %s\nPHP: %s", test_utils.PrettyJSON(t, goJSONResult), test_utils.PrettyJSON(t, phpResult))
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
	magentoRoot := test_utils.FindMagentoRoot(t)

	cmd := exec.Command("php", runnerPath, absFixturePath, magentoRoot, moduleRoot)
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
	TablePrefix             string                                                               `json:"table_prefix"`
	StoreID                 int64                                                                `json:"store_id"`
	ProductID               int64                                                                `json:"product_id"`
	CatalogProductEntity    []currentProductFixtureProductEntity                                 `json:"catalog_product_entity"`
	EAVAttribute            []system_entities_provider.SystemEntitiesProviderFixtureAttribute    `json:"eav_attribute"`
	CatalogEAVAttribute     []system_entities_provider.SystemEntitiesProviderFixtureCatalogEntry `json:"catalog_eav_attribute"`
	EAVEntityAttribute      []currentProductFixtureEAVEntityAttribute                            `json:"eav_entity_attribute"`
	CatalogProductEntityInt []currentProductFixtureProductEntityInt                              `json:"catalog_product_entity_int"`
	CatalogCategoryProduct  []currentProductFixtureCategoryProduct                               `json:"catalog_category_product"`
	CatalogCategoryEntity   []currentProductFixtureCategoryEntity                                `json:"catalog_category_entity"`
	Store                   []currentProductFixtureStore                                         `json:"store"`
	StoreGroup              []currentProductFixtureStoreGroup                                    `json:"store_group"`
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

func currentProductFixtureQueries(fixture currentProductProviderFixture) []test_utils.QuerySequenceTestQuery {
	categoryIDs := currentProductFixtureCategoryIDStrings(fixture)
	queries := []test_utils.QuerySequenceTestQuery{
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

		queries = append(queries, test_utils.QuerySequenceTestQuery{
			Query: fmt.Sprintf(
				"SELECT entity_id, path FROM `%scatalog_category_entity` WHERE entity_id IN (%s) -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
				magento_utils.SqlPlaceholders(len(categoryIDs)),
			),
			Args:    args,
			Columns: []string{"entity_id", "path"},
			Rows:    currentProductFixtureCategoryRows(fixture, categoryIDs),
		})
	}

	attributeSetID := currentProductFixtureAttributeSetID(fixture)
	queries = append(queries,
		test_utils.QuerySequenceTestQuery{
			Query: fmt.Sprintf(
				"SELECT sg.root_category_id FROM `%sstore` AS s JOIN `%sstore_group` AS sg ON sg.group_id = s.group_id WHERE s.store_id = ? -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
				fixture.TablePrefix,
			),
			Args:    []driver.Value{fixture.StoreID},
			Columns: []string{"root_category_id"},
			Rows:    currentProductFixtureRootCategoryRows(fixture),
		},
		test_utils.QuerySequenceTestQuery{
			Query: fmt.Sprintf(
				"SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM `%seav_entity_attribute` AS eea JOIN `%seav_attribute` AS ea ON ea.attribute_id = eea.attribute_id WHERE eea.attribute_set_id = ? AND ea.entity_type_id = ? AND ea.backend_type <> 'static' GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
				fixture.TablePrefix,
			),
			Args:    []driver.Value{attributeSetID, int64(system_entities_provider.SystemEntityTypeIDProduct)},
			Columns: []string{"backend_type", "attribute_ids"},
			Rows:    currentProductFixtureAttributesIDsPerBackendRows(fixture, attributeSetID),
		},
	)

	queries = append(queries, system_entities_provider.SystemEntitiesFixtureQueries(fixture.systemEntitiesFixture())...)

	manufacturerAttributeID := currentProductFixtureProductAttributeID(fixture, system_entities_provider.SystemProductAttributeCodeManufacturer)
	queries = append(queries, test_utils.QuerySequenceTestQuery{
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

func (fixture currentProductProviderFixture) systemEntitiesFixture() system_entities_provider.SystemEntitiesProviderFixture {
	return system_entities_provider.SystemEntitiesProviderFixture{
		TablePrefix:         fixture.TablePrefix,
		EAVAttribute:        fixture.EAVAttribute,
		CatalogEAVAttribute: fixture.CatalogEAVAttribute,
	}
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

func currentProductFixtureRootCategoryRows(fixture currentProductProviderFixture) [][]driver.Value {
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
		if attribute.EntityTypeID != system_entities_provider.SystemEntityTypeIDProduct {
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
		if row.EntityTypeID != system_entities_provider.SystemEntityTypeIDProduct {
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

func currentProductFixtureAttribute(
	fixture currentProductProviderFixture,
	attributeID int64,
) (system_entities_provider.SystemEntitiesProviderFixtureAttribute, bool) {
	for _, row := range fixture.EAVAttribute {
		if row.AttributeID == attributeID {
			return row, true
		}
	}

	return system_entities_provider.SystemEntitiesProviderFixtureAttribute{}, false
}

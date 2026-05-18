package main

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
)

// run with:
// M2ENERGETIC_CONTRACT=1 go test -run TestSystemEntitiesProviderPHPContract -count=1
// to run all PHP <-> Go contract tests
// M2ENERGETIC_CONTRACT=1 go test -run PHPContract -count=1

func TestSystemEntitiesProviderPHPContract(t *testing.T) {
	if os.Getenv("M2ENERGETIC_CONTRACT") != "1" {
		t.Skip("set M2ENERGETIC_CONTRACT=1 to run PHP <-> Go contract test")
	}

	fixturePath := filepath.Join("testdata", "system_entities_provider", "fixture.json")
	fixture := loadSystemEntitiesProviderFixture(t, fixturePath)

	db, state := openQuerySequenceTestDB(t, systemEntitiesFixtureQueries(fixture))
	defer db.Close()

	goProvider := &SystemEntitiesProvider{DB: db, TablePrefix: fixture.TablePrefix}
	goResult, err := goProvider.Provide(context.Background())
	if err != nil {
		t.Fatalf("unexpected Go provider error: %v", err)
	}
	state.assertConsumed(t)

	phpResult := runPHPSystemEntitiesProviderContract(t, fixturePath)
	goJSONResult := canonicalJSONValue(t, goResult)
	if !reflect.DeepEqual(goJSONResult, phpResult) {
		t.Fatalf("PHP and Go system entities differ\nGo:  %s\nPHP: %s", prettyJSON(t, goJSONResult), prettyJSON(t, phpResult))
	}
}

func runPHPSystemEntitiesProviderContract(t *testing.T, fixturePath string) interface{} {
	t.Helper()

	runnerPath, err := filepath.Abs(filepath.Join("testdata", "system_entities_provider", "php_contract_runner.php"))
	if err != nil {
		t.Fatalf("failed to build PHP contract runner path: %v", err)
	}
	absFixturePath, err := filepath.Abs(fixturePath)
	if err != nil {
		t.Fatalf("failed to build fixture path: %v", err)
	}
	moduleRoot, err := filepath.Abs("..")
	if err != nil {
		t.Fatalf("failed to build module root path: %v", err)
	}
	magentoRoot := findMagentoRoot(t)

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

func canonicalJSONValue(t *testing.T, value interface{}) interface{} {
	t.Helper()

	encoded, err := json.Marshal(value)
	if err != nil {
		t.Fatalf("failed to encode canonical JSON value: %v", err)
	}

	var result interface{}
	if err := json.Unmarshal(encoded, &result); err != nil {
		t.Fatalf("failed to decode canonical JSON value: %v", err)
	}

	return result
}

func prettyJSON(t *testing.T, value interface{}) string {
	t.Helper()

	encoded, err := json.MarshalIndent(value, "", "  ")
	if err != nil {
		t.Fatalf("failed to encode pretty JSON: %v", err)
	}

	return string(encoded)
}

func findMagentoRoot(t *testing.T) string {
	t.Helper()

	dir, err := os.Getwd()
	if err != nil {
		t.Fatalf("failed to get working directory: %v", err)
	}

	for {
		resourceConnectionPath := filepath.Join(dir, "vendor", "magento", "framework", "App", "ResourceConnection.php")
		if _, err := os.Stat(resourceConnectionPath); err == nil {
			return dir
		}

		parent := filepath.Dir(dir)
		if parent == dir {
			t.Fatal("failed to find Magento root with vendor/magento/framework/App/ResourceConnection.php")
		}
		dir = parent
	}
}

type systemEntitiesProviderFixture struct {
	TablePrefix         string                                      `json:"table_prefix"`
	EAVAttribute        []systemEntitiesProviderFixtureAttribute    `json:"eav_attribute"`
	CatalogEAVAttribute []systemEntitiesProviderFixtureCatalogEntry `json:"catalog_eav_attribute"`
}

type systemEntitiesProviderFixtureAttribute struct {
	EntityTypeID  int64  `json:"entity_type_id"`
	AttributeCode string `json:"attribute_code"`
	AttributeID   int64  `json:"attribute_id"`
	BackendType   string `json:"backend_type"`
}

type systemEntitiesProviderFixtureCatalogEntry struct {
	AttributeID          int64 `json:"attribute_id"`
	UsedInProductListing int64 `json:"used_in_product_listing"`
}

func loadSystemEntitiesProviderFixture(t *testing.T, path string) systemEntitiesProviderFixture {
	t.Helper()

	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatalf("failed to read system entities provider fixture: %v", err)
	}

	var fixture systemEntitiesProviderFixture
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatalf("failed to decode system entities provider fixture: %v", err)
	}

	return fixture
}

func systemEntitiesFixtureQueries(fixture systemEntitiesProviderFixture) []querySequenceTestQuery {
	attributeCodes := append([]string{}, systemCategoryAttributeCodes...)
	attributeCodes = append(attributeCodes, systemProductAttributeCodes...)

	args := []driver.Value{
		int64(systemEntityTypeIDCategory),
		int64(systemEntityTypeIDProduct),
	}
	for _, attributeCode := range attributeCodes {
		args = append(args, attributeCode)
	}

	return []querySequenceTestQuery{
		{
			query: fmt.Sprintf(
				"SELECT entity_type_id, attribute_code, attribute_id FROM `%seav_attribute` WHERE entity_type_id IN (?, ?) AND attribute_code IN (?, ?, ?, ?, ?) -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
			),
			args:    args,
			columns: []string{"entity_type_id", "attribute_code", "attribute_id"},
			rows:    systemEntitiesKnownAttributeRows(fixture),
		},
		{
			query: fmt.Sprintf(
				"SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM `%seav_attribute` AS ea JOIN `%scatalog_eav_attribute` AS cea ON cea.attribute_id = ea.attribute_id WHERE ea.entity_type_id = ? AND cea.used_in_product_listing = 1 AND ea.backend_type <> 'static' GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
				fixture.TablePrefix,
			),
			args:    []driver.Value{int64(systemEntityTypeIDProduct)},
			columns: []string{"backend_type", "attribute_ids"},
			rows:    systemEntitiesUsedInProductListingRows(fixture, ""),
		},
		{
			query: fmt.Sprintf(
				"SELECT ea.backend_type, GROUP_CONCAT(ea.attribute_id ORDER BY ea.attribute_id SEPARATOR ',') AS attribute_ids FROM `%seav_attribute` AS ea JOIN `%scatalog_eav_attribute` AS cea ON cea.attribute_id = ea.attribute_id WHERE ea.entity_type_id = ? AND cea.used_in_product_listing = 1 AND ea.backend_type <> 'static' AND ea.attribute_code <> ? GROUP BY ea.backend_type -- initiator: M2Energetic scheduler",
				fixture.TablePrefix,
				fixture.TablePrefix,
			),
			args:    []driver.Value{int64(systemEntityTypeIDProduct), systemProductAttributeCodePrice},
			columns: []string{"backend_type", "attribute_ids"},
			rows:    systemEntitiesUsedInProductListingRows(fixture, systemProductAttributeCodePrice),
		},
	}
}

func systemEntitiesKnownAttributeRows(fixture systemEntitiesProviderFixture) [][]driver.Value {
	allowedCodes := map[string]bool{}
	for _, attributeCode := range systemCategoryAttributeCodes {
		allowedCodes[attributeCode] = true
	}
	for _, attributeCode := range systemProductAttributeCodes {
		allowedCodes[attributeCode] = true
	}

	rows := [][]driver.Value{}
	for _, row := range fixture.EAVAttribute {
		if row.EntityTypeID != systemEntityTypeIDCategory && row.EntityTypeID != systemEntityTypeIDProduct {
			continue
		}
		if !allowedCodes[row.AttributeCode] {
			continue
		}
		rows = append(rows, []driver.Value{row.EntityTypeID, row.AttributeCode, row.AttributeID})
	}

	return rows
}

func systemEntitiesUsedInProductListingRows(fixture systemEntitiesProviderFixture, excludeAttributeCode string) [][]driver.Value {
	grouped := map[string][]int64{}
	for _, row := range fixture.EAVAttribute {
		if row.EntityTypeID != systemEntityTypeIDProduct {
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

func fixtureAttributeUsedInProductListing(fixture systemEntitiesProviderFixture, attributeID int64) bool {
	for _, row := range fixture.CatalogEAVAttribute {
		if row.AttributeID == attributeID {
			return row.UsedInProductListing == 1
		}
	}
	return false
}

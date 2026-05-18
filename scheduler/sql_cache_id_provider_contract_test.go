package main

import (
	"encoding/json"
	"os"
	"os/exec"
	"path/filepath"
	"reflect"
	"testing"
)

// run with:
// M2ENERGETIC_CONTRACT=1 go test -run TestSqlCacheIdProviderPHPContract -count=1
// to run all PHP <-> Go contract tests:
// M2ENERGETIC_CONTRACT=1 go test -run PHPContract -count=1

func TestSqlCacheIdProviderPHPContract(t *testing.T) {
	if os.Getenv("M2ENERGETIC_CONTRACT") != "1" {
		t.Skip("set M2ENERGETIC_CONTRACT=1 to run PHP <-> Go contract test")
	}

	fixturePath := filepath.Join("testdata", "sql_cache_id_provider", "fixture.json")
	fixture := loadSqlCacheIDProviderFixture(t, fixturePath)
	phpResults := runPHPSqlCacheIDProviderContract(t, fixturePath)

	for _, fixtureCase := range fixture.Cases {
		fixtureCase := fixtureCase
		t.Run(fixtureCase.Name, func(t *testing.T) {
			cacheID, cacheIDParts, err := buildCacheID(&QueryData{
				SQL:  fixtureCase.SQL,
				Bind: fixtureCase.Bind,
			}, fixture.SessionID, true)
			if err != nil {
				t.Fatalf("unexpected Go cache ID error: %v", err)
			}

			goResult := canonicalJSONValue(t, sqlCacheIDProviderContractResult{
				CacheID: cacheID,
				Parts:   cacheIDParts,
			})
			phpResult, ok := phpResults[fixtureCase.Name]
			if !ok {
				t.Fatalf("missing PHP contract result for case %q", fixtureCase.Name)
			}
			if !reflect.DeepEqual(goResult, phpResult) {
				t.Fatalf("PHP and Go SQL cache ID differ\nGo:  %s\nPHP: %s", prettyJSON(t, goResult), prettyJSON(t, phpResult))
			}
		})
	}
}

type sqlCacheIDProviderFixture struct {
	SessionID string                          `json:"session_id"`
	Cases     []sqlCacheIDProviderFixtureCase `json:"cases"`
}

type sqlCacheIDProviderFixtureCase struct {
	Name string                 `json:"name"`
	SQL  string                 `json:"sql"`
	Bind map[string]interface{} `json:"bind"`
}

type sqlCacheIDProviderContractResult struct {
	CacheID string       `json:"cache_id"`
	Parts   CacheIdParts `json:"parts"`
}

type phpSqlCacheIDProviderContractCase struct {
	Name   string      `json:"name"`
	Result interface{} `json:"result"`
}

func loadSqlCacheIDProviderFixture(t *testing.T, path string) sqlCacheIDProviderFixture {
	t.Helper()

	data, err := os.ReadFile(path)
	if err != nil {
		t.Fatalf("failed to read SQL cache ID provider fixture: %v", err)
	}

	var fixture sqlCacheIDProviderFixture
	if err := json.Unmarshal(data, &fixture); err != nil {
		t.Fatalf("failed to decode SQL cache ID provider fixture: %v", err)
	}

	return fixture
}

func runPHPSqlCacheIDProviderContract(t *testing.T, fixturePath string) map[string]interface{} {
	t.Helper()

	runnerPath, err := filepath.Abs(filepath.Join("testdata", "sql_cache_id_provider", "php_contract_runner.php"))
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

	var phpCases []phpSqlCacheIDProviderContractCase
	if err := json.Unmarshal(output, &phpCases); err != nil {
		t.Fatalf("failed to decode PHP contract output: %v\n%s", err, output)
	}

	results := map[string]interface{}{}
	for _, phpCase := range phpCases {
		results[phpCase.Name] = phpCase.Result
	}

	return results
}
